<?php

// R74 (review round 32, CI of medium 1): with the tracing JIT on (opcache.jit=1235, setup-php's default, also common in
// production) QrCode broke two ways. PHP 8.4/8.5 spun forever in the finder-pattern loops once they were hot: My account's
// TOTP page of a long-running server ran into the time limit (500) and no second factor could be set up. PHP 8.1–8.3 got
// the Reed–Solomon generator wrong on a process's first call, so its first QR code (a payment or TOTP code) had wrong check
// bytes. A child PHP renders TOTP and payment codes of every size many times with the JIT on, within a time limit, and must
// produce the same symbols, the first one included, as without the JIT.
echo "\n--- R74 QR code: the encoder finishes under the PHP JIT ---\n";
$r74qChild = <<<'PHP'
require $argv[1] . '/src/QrCode.php';
require $argv[1] . '/src/Totp.php';
set_time_limit(20);
$texts = [];
for ($len = 1; $len <= 400; $len += 9) {
    $texts[] = substr(str_repeat('SPD*1.0*ACC:CZ6508000000192000145399*AM:480.50*CC:CZK*X-VS:1234567890*', 10), 0, $len);
    $texts[] = substr(str_repeat('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:', 10), 0, $len);
}
$hash = '';
for ($round = 0; $round < 4; $round++) {
    foreach ($texts as $text) $hash = md5($hash . json_encode(QrCode::matrix($text)));
}
for ($i = 0; $i < 150; $i++) QrCode::svg(Totp::provisioningUri(Totp::generateSecret(), $i % 2 ? 'r74-evil' : 'r74-owner'), 'TOTP');
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
echo json_encode(['hash' => $hash, 'jit' => is_array($status) && !empty($status['jit']['on'])]);
PHP;
$r74qRun = static function (array $ini) use ($r74qChild): array {
    $process = proc_open(array_merge([PHP_BINARY], $ini, ['-r', $r74qChild, dirname(TEST_CLI_DIR)]),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) return ['', 'proc_open failed'];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $deadline = microtime(true) + 60;
    while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        usleep(50000);
    }
    if (proc_get_status($process)['running']) {
        proc_terminate($process, 9);
        $err .= ' (killed after 60 s)';
    }
    $out .= (string)stream_get_contents($pipes[1]);
    $err .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return [$out, $err];
};
[$r74qPlainOut, $r74qPlainErr] = $r74qRun(['-d', 'opcache.enable_cli=0']);
[$r74qJitOut, $r74qJitErr] = $r74qRun(['-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=1235', '-d', 'opcache.jit_buffer_size=64M']);
$r74qPlain = json_decode($r74qPlainOut, true);
$r74qJit = json_decode(trim(preg_replace('/^.*?(\{"hash")/s', '$1', $r74qJitOut) ?? ''), true);
assert_true(is_array($r74qPlain) && strlen((string)$r74qPlain['hash']) === 32,
    'R74 QR: the codes render without the JIT (' . substr(trim($r74qPlainOut . ' ' . $r74qPlainErr), 0, 300) . ')');
assert_true(is_array($r74qJit) && is_array($r74qPlain) && $r74qJit['hash'] === $r74qPlain['hash'],
    'R74 QR: with the JIT on (' . (!is_array($r74qJit) ? 'no answer' : ($r74qJit['jit'] ? 'active' : 'not available here'))
    . ') the same codes render, the first one included, within the time limit (was: PHP 8.4/8.5 spun in the finder-pattern'
    . ' loop until "Maximum execution time", PHP 8.1–8.3 gave the first code wrong check bytes): '
    . substr(trim(preg_replace('/\s+/', ' ', $r74qJitOut . ' ' . $r74qJitErr) ?? ''), 0, 300));

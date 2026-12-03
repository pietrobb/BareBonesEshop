<?php

// R71 (review round 30, medium 10): live's cli/staging-erasures.php runs on a copy's recorded config, so it logged into the
// copy's private directory, which the staging account owns. R70 checked the directory and the file around each open, but
// every check named them by path again: swapping logs/ for a link to live's log directory (renameat2 RENAME_EXCHANGE in a
// loop) put 10k of 156k lines into live's log, and the rotation renamed live's application.jsonl.* away. Now live writes
// nothing there: the line goes to stderr (live's maintenance reads it into its own error).
echo "\n--- R71 medium 10: live's erasures on a staging copy write and rotate nothing in the copy's private directory ---\n";
$r71lBase = test_fixture_path('r71-log');
$r71lPriv = $r71lBase . '/copy-private';
$r71lLogs = $r71lPriv . '/logs';
$r71lRemove = static function (string $path) use (&$r71lRemove): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    foreach (scandir($path) ?: [] as $entry) if ($entry !== '.' && $entry !== '..') $r71lRemove($path . '/' . $entry);
    @rmdir($path);
};
try {
    if (!function_exists('proc_open')) throw new RuntimeException('proc_open is not available');
    mkdir($r71lLogs, 0700, true);
    // The copy's log already over the rotation size, and an older rotated file: neither may be touched.
    file_put_contents($r71lLogs . '/application.jsonl', str_repeat('x', 100));
    file_put_contents($r71lLogs . '/application.jsonl.1', 'older');
    $r71lConfig = $r71lBase . '/copy.config.php';
    file_put_contents($r71lConfig, '<?php return ' . var_export(['private_runtime_dir' => $r71lPriv, 'structured_log_max_bytes' => 10, 'structured_log_max_files' => 2], true) . ';');
    $r71lBefore = [];
    foreach (scandir($r71lLogs) ?: [] as $r71lName) if ($r71lName !== '.' && $r71lName !== '..') $r71lBefore[$r71lName] = (string)file_get_contents($r71lLogs . '/' . $r71lName);
    ksort($r71lBefore);

    // As cli/staging-erasures.php --config= runs it: BBE_STAGING_CONFIG_FILE defined before the autoloader.
    $r71lScript = <<<'PHP'
[, $root, $config] = $argv;
define('BBE_STAGING_CONFIG_FILE', $config);
require $root . '/src/autoload.php';
$written = 0;
for ($i = 0; $i < 3; $i++) $written += Logger::write('error', 'staging.erasures_failed', ['n' => $i]) ? 1 : 0;
Logger::exception('staging.erasures_failed', new RuntimeException('r71l-failure'));
echo json_encode(['written' => $written]);
PHP;
    $r71lProc = proc_open([PHP_BINARY, '-d', 'error_log=', '-d', 'log_errors=1', '-r', $r71lScript, '--', dirname(TEST_CLI_DIR), $r71lConfig],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r71lPipes);
    if (!is_resource($r71lProc)) throw new RuntimeException('cannot start the erasure process');
    $r71lOut = (string)stream_get_contents($r71lPipes[1]);
    $r71lErr = (string)stream_get_contents($r71lPipes[2]);
    fclose($r71lPipes[1]);
    fclose($r71lPipes[2]);
    proc_close($r71lProc);

    clearstatcache();
    $r71lAfter = [];
    foreach (scandir($r71lLogs) ?: [] as $r71lName) if ($r71lName !== '.' && $r71lName !== '..') $r71lAfter[$r71lName] = (string)file_get_contents($r71lLogs . '/' . $r71lName);
    ksort($r71lAfter);
    assert_equals([['written' => 0], $r71lBefore, [], 4],
        [json_decode(trim($r71lOut), true), $r71lAfter, array_values(array_diff(scandir($r71lPriv) ?: [], ['.', '..', 'logs'])), substr_count($r71lErr, 'staging.erasures_failed')],
        "R71 medium 10: live's erasures on a copy's config write, create and rotate nothing in the copy's private directory; the lines go to stderr (was: appended and rotated there; stdout "
        . trim($r71lOut) . ')');
} catch (Throwable $e) {
    assert_true(false, 'R71 log staging (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if (is_dir($r71lBase)) $r71lRemove($r71lBase);
}

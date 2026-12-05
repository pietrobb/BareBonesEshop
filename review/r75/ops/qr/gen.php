<?php
// php gen.php <tree> <seed> <count> <out.jsonl>: random payment QR payloads (SPAYD, PAY by square, EPC), TOTP URIs and raw
// byte/alnum strings, encoded by the tree's PaymentQr/PayBySquare/QrCode in ONE process (the first code included), written
// as JSON lines {i, kind, payload, rows}. Run with and without the JIT and compare; decode.py verifies each symbol.
[, $root, $seed, $count, $out] = $argv;
spl_autoload_register(static function (string $c) use ($root): void { if (is_file($f = "$root/src/$c.php")) require $f; });
mt_srand((int)$seed);
$fh = fopen($out, 'w');
$ibansCz = ['CZ6508000000192000145399', 'CZ9455000000001011038930', 'CZ2806000000000168540115'];
$ibansSk = ['SK3112000000198742637541', 'SK8975000000000012345671', 'SK0809000000000123123123'];
$ibansDe = ['DE89370400440532013000', 'AT611904300234573201', 'FR1420041010050500013M02606'];
$names = ['Woodle s.r.o.', 'Žltý Kôň a.s.', 'Müller & Söhne GmbH', 'ACME', 'Škoda Ťažba, ľúbezná čučoriedka', ''];
$t0 = microtime(true);
for ($i = 0; $i < (int)$count; $i++) {
    $k = $i % 6;
    $pay = ['amount' => mt_rand(1, 1) === 1 ? mt_rand(1, 99999999) : 1, 'variable_symbol' => (string)mt_rand(1, 9999999999),
        'due_date' => sprintf('2027%02d%02d', mt_rand(1, 12), mt_rand(1, 28)), 'note' => 'ORD-' . mt_rand(1000, 999999) . str_repeat('x', mt_rand(0, 40)),
        'beneficiary' => $names[mt_rand(0, count($names) - 1)], 'bic' => mt_rand(0, 1) ? 'GIBASKBX' : ''];
    switch ($k) {
        case 0: $r = PaymentQr::for($pay + ['iban' => $ibansCz[mt_rand(0, 2)], 'currency' => 'czk'], 'CZ'); break;
        case 1: $r = PaymentQr::for($pay + ['iban' => $ibansSk[mt_rand(0, 2)], 'currency' => 'eur'], 'SK'); break;
        case 2: $r = PaymentQr::for($pay + ['iban' => $ibansDe[mt_rand(0, 2)], 'currency' => 'eur'], 'DE'); break;
        case 3: $r = ['format' => 'totp', 'payload' => Totp::provisioningUri(substr(str_repeat('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', 4), mt_rand(0, 31), 32), 'admin' . mt_rand(1, 999))]; break;
        case 4: $len = mt_rand(1, 600); $s = ''; for ($j = 0; $j < $len; $j++) $s .= chr(mt_rand(0, 255)); $r = ['format' => 'bytes', 'payload' => $s]; break;
        default: $len = mt_rand(1, 900); $a = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:'; $s = ''; for ($j = 0; $j < $len; $j++) $s .= $a[mt_rand(0, 44)]; $r = ['format' => 'alnum', 'payload' => $s];
    }
    if ($r['payload'] === '') continue;
    $m = QrCode::matrix($r['payload']);
    $rows = array_map(static fn(array $row): string => implode('', array_map(static fn($b) => $b ? '1' : '0', $row)), $m);
    fwrite($fh, json_encode(['i' => $i, 'kind' => $r['format'], 'payload' => base64_encode($r['payload']), 'rows' => $rows]) . "\n");
}
$st = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
fwrite(STDERR, sprintf("%s jit=%s items=%d %.1fs\n", PHP_VERSION, is_array($st) && !empty($st['jit']['on']) ? 'on' : 'off', $count, microtime(true) - $t0));

<?php

// R71 (review round 30): the R63 lows still open on 8362b95 — a, c in AuditRound63RefundShipDnsRegression; here d (domains
// of a server without DNS are probed again), f (log masking of whole words only, the HTML checkout's correlation id) and
// g (the DNS reason and the GDPR erasure messages translated, without the server's paths).
echo "\n--- R71 R63 lows: no_dns re-probe, log masking, checkout reference, translated DNS/GDPR messages ---\n";

$r71gRoot = dirname(TEST_CLI_DIR);
$r71gLocale = I18n::locale();

// d. A domain a server without DNS could not test is probed again by the next save (was: dropped from domains_untested).
assert_equals(['a.example', 'b.example', 'c.example', 'd.example'],
    !method_exists(StoreSettings::class, 'probeAgain') ? null : StoreSettings::probeAgain(['untested' => ['a.example'], 'unreachable' => ['b.example'], 'private' => ['c.example'], 'no_dns' => ['d.example'], 'no_dns_reason' => 'x']),
    'R71 R63 d: a domain the server could not look up is tested again by the next save (was: never again)');

// f1. The log masks what the shopper typed as whole words and numbers, not inside other words.
$r71gMask = new ReflectionMethod(CheckoutService::class, 'logSafeMessage');
$r71gMasked = $r71gMask->invoke(null, 'SQLSTATE[23000]: Integrity constraint violation for order 1015 at Str 5 in 101, Ján',
    ['street' => 'Str 5', 'zip' => '101', 'name' => 'Ján Novák']);
assert_equals('SQLSTATE[23000]: Integrity constraint violation for order 1015 at [input] in [input], [input]', $r71gMasked,
    'R71 R63 f: the log masks the typed street, zip and name, not "str" inside "constraint" or "101" inside "1015" (was: "con[input]aint")');

// f2. A failed HTML checkout shows the reference the PHP log names the cause under (the API had it; the form dropped it).
$r71gDir = test_fixture_path('r71-r63-checkout');
@mkdir($r71gDir, 0700, true);
file_put_contents($r71gDir . '/html.php', <<<'PHP'
<?php
[, $root] = $argv;
require $root . '/src/autoload.php';
$db = new PDO('sqlite::memory:'); // no tables: the order cannot be placed (an unexpected fault, not a refusal)
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
Db::init($db, 'sqlite');
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
ConsentService::setDefinitionsForTesting([]);
I18n::setLocale('en');
require $root . '/src/Entrypoints/Storefront/CheckoutPages.php';
$t = static fn(string $key): string => $key;
$_SESSION = ['cart' => ['p_1' => ['product_id' => 1, 'variant_id' => null, 'qty' => 1]], 'csrf_token' => 'r71g-html'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.7.1';
$_POST = ['checkout' => '1', 'csrf_token' => 'r71g-html', 'name' => 'R71 G', 'email' => 'r71g@example.com', 'phone' => '',
    'street' => 'Form 4', 'city' => 'Bratislava', 'zip' => '81101', 'country' => 'SK', 'payment' => 'cod'];
echo 'R71GRESULT' . json_encode(['result' => processCheckout(), 'correlation' => Logger::correlationId()]);
PHP);
$r71gProcess = proc_open([PHP_BINARY, $r71gDir . '/html.php', $r71gRoot], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r71gPipes);
fclose($r71gPipes[0]);
$r71gOut = (string)stream_get_contents($r71gPipes[1]); // stdout only: the PHP log line goes to stderr
$r71gLog = (string)stream_get_contents($r71gPipes[2]);
fclose($r71gPipes[1]);
fclose($r71gPipes[2]);
proc_close($r71gProcess);
@unlink($r71gDir . '/html.php');
@rmdir($r71gDir);
$r71gAt = strrpos($r71gOut, 'R71GRESULT');
$r71gHtml = $r71gAt === false ? [] : (array)json_decode(substr($r71gOut, $r71gAt + 10), true);
$r71gId = (string)($r71gHtml['correlation'] ?? '');
assert_true($r71gId !== '' && ($r71gHtml['result']['error_code'] ?? '') === 'checkout.failed'
    && str_contains((string)($r71gHtml['result']['error'] ?? ''), str_replace('{id}', $r71gId, I18n::tIn('checkout.error_reference', 'en'))),
    'R71 R63 f: the failed HTML checkout names the reference of the PHP log entry (was: dropped) (' . substr(trim($r71gOut . ' ' . $r71gLog), -400) . ')');
assert_true($r71gId !== '' && str_contains($r71gLog, 'Checkout failed [' . $r71gId . ']'), 'R71 R63 f: the PHP log names the cause under that reference');

// g1. The reason a server cannot look names up is in the admin's language.
if (PHP_OS_FAMILY !== 'Windows') {
    $r71gCode = "require '{$r71gRoot}/src/autoload.php'; I18n::setLocale('sk'); echo json_encode([BoundedDns::unavailable(), BoundedDns::unavailableLocalized()]);";
    $r71gWhy = [];
    exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=stream_socket_client -r ' . escapeshellarg($r71gCode) . ' 2>&1', $r71gWhy);
    $r71gWhy = json_decode(implode('', $r71gWhy), true);
    assert_equals(['disable_functions turns off stream_socket_client', str_replace('{detail}', 'stream_socket_client', I18n::tIn('dns.unavailable.disabled', 'sk'))], $r71gWhy,
        'R71 R63 g: the DNS reason is English for the log and Slovak in the Slovak admin (was: English inside the Slovak message)');
}
$r71gMissing = [];
foreach (glob($r71gRoot . '/lang/*.php') ?: [] as $r71gFile) {
    $r71gStrings = require $r71gFile;
    foreach (['dns.unavailable.disabled', 'dns.unavailable.open_basedir', 'dns.unavailable.unreadable'] as $r71gKey) {
        if (!str_contains((string)($r71gStrings[$r71gKey] ?? ''), '{detail}')) $r71gMissing[] = basename($r71gFile, '.php') . ':' . $r71gKey;
    }
    foreach (['admin.gdpr.anonymized_failed', 'admin.gdpr.salt_pending', 'account.gdpr_erase_failed', 'account.gdpr_erase_pending', 'checkout.error_reference'] as $r71gKey) {
        if (!str_contains((string)($r71gStrings[$r71gKey] ?? ''), '{id}')) $r71gMissing[] = basename($r71gFile, '.php') . ':' . $r71gKey;
    }
}
assert_equals([], $r71gMissing, 'R71 R63 g: the DNS reasons, the erasure failures and the checkout reference exist in every language with their placeholder');

// g2. A failed erasure tells the admin and the customer what happened in their language, the server's paths only in the log.
$r71gAdmin = (string)file_get_contents($r71gRoot . '/src/Entrypoints/Admin/Customers.php');
$r71gAccount = (string)file_get_contents($r71gRoot . '/src/Entrypoints/Storefront/Account.php');
assert_true(!str_contains($r71gAdmin, "I18n::t('admin.gdpr.anonymized_failed') . ': ' . \$e->getMessage()")
    && str_contains($r71gAdmin, "\$e instanceof GdprSaltPending ? 'admin.gdpr.salt_pending' : 'admin.gdpr.anonymized_failed'")
    && str_contains($r71gAccount, "\$ex instanceof GdprSaltPending ? 'account.gdpr_erase_pending' : 'account.gdpr_erase_failed'"),
    'R71 R63 g: a failed erasure shows a translated reason with a log reference, and says when a restore holds the salt aside (was: the English exception with absolute paths / "Erasure failed (id)")');
I18n::setLocale($r71gLocale);

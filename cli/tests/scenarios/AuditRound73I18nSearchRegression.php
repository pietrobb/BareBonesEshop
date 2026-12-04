<?php

// R73 (review round 31, lows 19, 20, 24 and remainders of R72 #15, R72 #16, R63g):
// - 19: every failed backup action showed the raw key "admin.backups.reason_detail" (in no catalog). The i18n gate now
//   fails on a literal key the code asks for that no catalog has.
// - 20: the maintenance page read maintenance.title/message, in no catalog, so it was English in every language.
// - 24: the admin product list, the warehouse stock list, the product CSV export and the storefront's LIKE fallback did
//   not find "Čierna" for "čierna" on SQLite (LOWER/LIKE fold ASCII only); now Db::lower as the order and customer lists.
// - R72 #15: the product form's extra-category picker showed slug paths ("oblecenie/tricka"), not the parents' names.
// - R72 #16: the installer's health check showed the doctor's English text open under the translated title.
// - R63g: the GDPR page title stayed "GDPR compliance" in Slovak and Czech.
echo "\n--- R73 lows 19/20/24: missing keys, maintenance page, Č/Š/Ž searches, category names, installer detail, GDPR title ---\n";
$pdo ??= test_commerce_fixture();
$r73iRoot = dirname(TEST_CLI_DIR);
$r73iLocale = I18n::locale();
$r73iFail = static fn(string $case, Throwable $e) => assert_true(false, 'R73 i18n/search ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r73iLangs = ['en', 'sk', 'cs', 'de', 'es', 'hu', 'pl'];

// 19. The i18n gate checks the keys src/ asks for, and passes.
$r73iGate = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r73iRoot . '/cli/i18n-parity.php') . ' 2>&1', $r73iGate, $r73iGateRc);
$r73iGateOut = implode("\n", $r73iGate);
assert_equals([0, false], [$r73iGateRc, str_contains($r73iGateOut, 'in no catalog')],
    'R73 low 19: cli/i18n-parity.php passes with no key used in src/ missing from the catalogs (' . substr($r73iGateOut, -300) . ')');
assert_true(str_contains((string)file_get_contents($r73iRoot . '/cli/i18n-parity.php'), 'but in no catalog'),
    'R73 low 19: the i18n gate fails on a literal key src/ asks for that no catalog defines (was: parity between catalogs only)');
foreach ($r73iLangs as $r73iLang) {
    $r73iCatalog = require $r73iRoot . "/lang/{$r73iLang}.php";
    assert_true(($r73iCatalog['admin.backups.reason_detail'] ?? '') !== '', "R73 low 19: admin.backups.reason_detail exists in {$r73iLang} (was: the raw key under every failed backup)");
}

// 20. The maintenance page in the visitor's language.
foreach (['sk' => 'sk-SK,sk;q=0.9', 'cs' => 'cs', 'de' => 'de-DE', 'hu' => 'hu', 'pl' => 'pl', 'es' => 'es'] as $r73iLang => $r73iAccept) {
    $r73iCatalog = require $r73iRoot . "/lang/{$r73iLang}.php";
    $r73iPage = MaintenanceMode::page($r73iAccept, true);
    $r73iText = MaintenanceMode::page($r73iAccept, false);
    assert_true(isset($r73iCatalog['maintenance.title'], $r73iCatalog['maintenance.message'])
        && str_contains($r73iPage, '<html lang="' . $r73iLang . '"') && !str_contains($r73iPage, 'We will be back shortly') && !str_contains($r73iText, 'Please try again in a minute'),
        "R73 low 20: the maintenance page for {$r73iAccept} is in {$r73iLang} (was: English): " . trim($r73iText));
}

// 24. Č/Š/Ž: warehouse stock, product CSV export and the storefront's LIKE fallback, on a fresh SQLite database and, with
// TEST_MYSQL_DSN, on MySQL/MariaDB (the same child as R72 low 14).
try {
    $r73iDir = test_fixture_path('r73i-search');
    @mkdir($r73iDir, 0700, true);
    file_put_contents($r73iDir . '/child.php', <<<'PHP'
<?php
[, $root, $driver, $target, $dir] = $argv;
require $root . '/src/autoload.php';
$db = $driver === 'mysql'
    ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
    : new PDO('sqlite:' . $target);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($driver === 'mysql') {
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'");
    $db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
    $db->exec("USE `{$target}`");
}
$out = [];
try {
    Db::init($db, $driver);
    (new Migrator($db, $root . '/migrations', $dir . '/migrate-' . $driver . '.lock'))->apply();
    Bootstrap::initStoreContext('/', '', 'default');
    $db->exec("INSERT INTO categories (store_id, slug, name, parent_id, path, depth) VALUES ('default', 'r73i', 'R73I', NULL, 'r73i', 0)");
    $db->prepare("INSERT INTO products (store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
        VALUES ('default', ?, 'Čierna Šálka Žltá', 'r73i-salka', 'R73I-SALKA', 'simple', 1000, 'eur', 'active', 3, 'deny')")->execute([(int)$db->lastInsertId()]);
    $db->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r73i-wh', 'R73I', 1, 0)");
    $wh = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, reserved) VALUES ('default', ?, 'R73I-SALKA', 3, 0)")->execute([$wh]);
    $run = new ReflectionMethod(Search::class, 'runQuery');
    foreach (['čierna šálka', 'ŽLTÁ', 'r73i-salka'] as $q) {
        $csv = fopen('php://memory', 'w+');
        ProductExport::writeCsv($csv, $q);
        rewind($csv);
        $out[$q] = [str_contains((string)stream_get_contents($csv), 'R73I-SALKA'),
            in_array('R73I-SALKA', array_column(Warehouse::stockPage($wh, $q, 1)['rows'], 'sku'), true),
            in_array('R73I-SALKA', array_column($run->invoke(null, explode(' ', $q)[0], 1, 20, [], true)['products'], 'sku'), true)];
    }
} catch (Throwable $e) {
    $out = get_class($e) . ': ' . substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
} finally {
    if ($driver === 'mysql') $db->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo 'R73IRESULT' . json_encode($out) . "\n";
PHP);
    $r73iDrivers = ['sqlite' => $r73iDir . '/data.sqlite'];
    if (getenv('TEST_MYSQL_DSN')) $r73iDrivers['mysql'] = 'bbe_r73i_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
    else print "  [SKIP] R73 low 24 on native MySQL/MariaDB (set TEST_MYSQL_DSN)\n";
    foreach ($r73iDrivers as $r73iDriver => $r73iTarget) {
        $r73iOut = [];
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $r73iDir . '/child.php', $r73iRoot, $r73iDriver, $r73iTarget, $r73iDir])) . ' 2>&1', $r73iOut);
        $r73iRaw = implode("\n", $r73iOut);
        $r73iAt = strrpos($r73iRaw, 'R73IRESULT');
        $r73iFound = $r73iAt === false ? substr($r73iRaw, 0, 600) : json_decode(substr($r73iRaw, $r73iAt + 10), true);
        assert_equals(['čierna šálka' => [true, true, true], 'ŽLTÁ' => [true, true, true], 'r73i-salka' => [true, true, true]], $r73iFound,
            "R73 low 24 {$r73iDriver}: \"čierna šálka\", \"ŽLTÁ\" and the SKU find \"Čierna Šálka Žltá\" in the product export, warehouse stock and the search LIKE fallback (was on SQLite: not found)");
    }
    $r73iCatalogSrc = (string)file_get_contents($r73iRoot . '/src/Entrypoints/Admin/Catalog.php');
    assert_true(str_contains($r73iCatalogSrc, "Db::lower('name') . \" LIKE :q") && str_contains($r73iCatalogSrc, 'Db::likeLiteral(mb_strtolower($search))'),
        'R73 low 24: the admin product list folds the name with Db::lower and the term with mb_strtolower');
} catch (Throwable $e) {
    $r73iFail('search', $e);
}

// R72 #15: the extra-category picker names the parents, not the slug path.
try {
    require_once $r73iRoot . '/src/Entrypoints/Admin/CatalogEditor.php';
    $pdo->exec("INSERT INTO categories (id, store_id, name, slug, path) VALUES (97311, 'default', 'Oblečenie R73I', 'oblecenie-r73i', 'oblecenie-r73i'),
        (97312, 'default', 'Tričká R73I', 'tricka-r73i', 'oblecenie-r73i/tricka-r73i')");
    $r73iExtras = productEditorExtrasHtml(CatalogScope::categoryLabels(), null);
    assert_equals([true, false], [str_contains($r73iExtras, 'Oblečenie R73I › Tričká R73I'), str_contains($r73iExtras, 'oblecenie-r73i/tricka-r73i')],
        'R73 (R72 #15): the product form\'s extra categories read "Oblečenie › Tričká" (was: "Tričká (oblecenie/tricka)")');
    $r74cMain = array_column(BbfOptions::forAction('bbf_categories') ?? [], 'label', 'value');
    assert_equals(['Oblečenie R73I › Tričká R73I', false], [$r74cMain['97312'] ?? null, in_array('oblecenie-r73i/tricka-r73i', $r74cMain, true)],
        'R74 low 14: the product form\'s main category picker reads "Oblečenie › Tričká" too (was: the slug path "oblecenie/tricka")');
} catch (Throwable $e) {
    $r73iFail('category picker', $e);
}

// R72 #16: the installer's health check keeps the doctor's English text folded under the translated title.
try {
    I18n::setLocale('sk');
    $r73iReady = WebInstaller::readyHtml(['admin' => ['username' => 'owner', 'uri' => 'otpauth://totp/R73I?secret=JBSWY3DPEHPK3PXP', 'secret' => 'JBSWY3DPEHPK3PXP', 'recovery_codes' => []],
        'doctor' => ['checks' => [['status' => 'warn', 'name' => 'config.app_url', 'message' => 'R73I English finding', 'action' => 'R73I English remedy']], 'counts' => ['pass' => 1, 'warn' => 1, 'fail' => 0]],
        'starter' => null, 'leftover' => null], $r73iRoot);
    $r73iOpen = (string)preg_replace('#<details>.*?</details>#s', '', $r73iReady);
    assert_equals([true, true, false], [str_contains($r73iReady, 'R73I English finding'), str_contains($r73iOpen, (string)SetupChecklist::title('config.app_url')), str_contains($r73iOpen, 'R73I English')],
        'R73 (R72 #16): the Slovak installer shows the translated check, the English doctor text only as the folded technical detail (was: open under it)');
} catch (Throwable $e) {
    $r73iFail('installer', $e);
}

// R63g: the GDPR page title in Slovak and Czech.
foreach (['sk', 'cs'] as $r73iLang) {
    $r73iTitle = (string)((require $r73iRoot . "/lang/{$r73iLang}.php")['admin.title.gdpr'] ?? '');
    assert_true($r73iTitle !== '' && stripos($r73iTitle, 'compliance') === false, "R73 (R63g): the GDPR page title in {$r73iLang} is translated ({$r73iTitle}; was: GDPR compliance)");
}
I18n::setLocale($r73iLocale);

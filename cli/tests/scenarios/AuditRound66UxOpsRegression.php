<?php

// Review round 26 (R66, M10): UX and operations.
echo "\n--- R66 UX/ops: VIES warning in the JS checkout ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
VatService::reset();
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
if (!function_exists('apiShippingRates')) require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
$r66uCart = $_SESSION['cart'] ?? null;
$r66uGet = $_GET;

// 1) A domestic IČ DPH VIES calls invalid keeps the domestic scenario, so the JavaScript checkout (which re-rendered
//    only on another scenario) never showed the R65 warning. The quote APIs now return the VAT ID's warning and the
//    script re-renders the page when it differs from the one shown.
try {
    $pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
        VALUES (99661, 'default', 1, 'R66U chair', 'r66u-chair', 'R66U-CHAIR', 'simple', 2000, 'eur', 'active', 10, 'continue')");
    $pdo->exec("DELETE FROM vat_id_cache WHERE vat_id = 'SK2066990001'");
    $pdo->prepare("INSERT INTO vat_id_cache (vat_id, country, status, trader_name, checked_at, ttl_seconds) VALUES ('SK2066990001', 'SK', 'invalid', NULL, ?, 86400)")
        ->execute([gmdate('Y-m-d H:i:s')]);
    $_SESSION['cart'] = ['p_99661' => ['product_id' => 99661, 'variant_id' => null, 'qty' => 1]];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $r66uWarn = I18n::t('checkout.vat_reason.vat_id_invalid_domestic');
    $r66uQuote = static function (string $vatId, string $action = 'shipping'): array {
        $_GET = ['country' => 'SK', 'subtotal' => '2000', 'amount' => '2000', 'currency' => 'eur', 'vat_id' => $vatId, 'company' => 'R66U s.r.o.'];
        $result = $action === 'shipping' ? apiShippingRates() : apiPaymentMethods();
        return [(string)($result['vat_scenario'] ?? ''), $result['vat_id_notice'] ?? null];
    };
    assert_equals([[VatService::SCENARIO_DOMESTIC, $r66uWarn], [VatService::SCENARIO_DOMESTIC, $r66uWarn], [VatService::SCENARIO_DOMESTIC, '']],
        [$r66uQuote('SK2066990001'), $r66uQuote('SK2066990001', 'payment'), $r66uQuote('')],
        'R66 VIES: the shipping and payment quotes return the warning for a domestic IČ DPH VIES calls invalid, in the same domestic scenario');
    $r66uJs = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/assets/storefront.js');
    $r66uTpl = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/checkout.html');
    assert_equals([2, true, true],
        [substr_count($r66uJs, 'result.vat_id_notice)) return;'), str_contains($r66uJs, 'vatIdNotice !== renderedNotice'),
            str_contains($r66uTpl, 'data-vat-id-notice="{{vat_id_notice}}"')],
        'R66 VIES: the checkout carries the warning it shows and the script re-renders when a quote brings another one');
    $r66uShown = ['context' => ['seller_country' => 'SK'], 'scenario' => ['scenario' => VatService::SCENARIO_DOMESTIC]];
    $r66uView = CheckoutService::residenceView($r66uShown, CheckoutService::vatContext('SK', 'SK2066990001', ''), ['SK' => 'Slovensko'], '');
    assert_equals([$r66uWarn, true], [$r66uView['vat_id_notice'] ?? null, str_ends_with($r66uView['vat_reason'], $r66uWarn)],
        'R66 VIES: the page renders the same warning the quotes return, inside its VAT reason');
} catch (Throwable $e) {
    assert_true(false, 'R66 VIES (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    $pdo->exec("DELETE FROM vat_id_cache WHERE vat_id = 'SK2066990001'");
    $_SESSION['cart'] = $r66uCart;
    $_GET = $r66uGet;
}

// 2) A variant row of the products export imported back updates its variant (was, R65: skipped without a word, so an
//    edited price or stock was lost); a variant the product does not have is refused, not created.
echo "\n--- R66 UX/ops: CSV import of variant rows ---\n";
$r66uFile = test_fixture_path('r66-variants') . '.csv';
try {
    $pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
        VALUES (99662, 'default', 1, 'R66U shirt', 'r66u-shirt', 'R66U-SHIRT', 'simple', 1500, 'eur', 'active', 0, 'deny')");
    $pdo->exec("INSERT INTO variants (product_id, sku, name, price_delta, stock, sort_order) VALUES (99662, 'R66U-SHIRT-M', 'M', 200, 4, 1)");
    $r66uStock = static fn(string $sku): int => Warehouse::ledgered($sku) ? Warehouse::totalAvailable($sku)
        : (int)$pdo->query("SELECT stock FROM variants WHERE sku = " . $pdo->quote($sku))->fetchColumn();
    file_put_contents($r66uFile, "sku,name,price,stock,status,variant,variant_of\n"
        . "R66U-SHIRT-M,R66U shirt,19.90,9,active,Medium,R66U-SHIRT\n"
        . "R66U-SHIRT-XL,R66U shirt,21.00,3,active,XL,R66U-SHIRT\n");
    $r66uImport = Import::csv($r66uFile);
    $r66uVariant = $pdo->query("SELECT name, price_absolute FROM variants WHERE sku = 'R66U-SHIRT-M'")->fetch(PDO::FETCH_ASSOC);
    assert_equals([1, 'Medium', 1990, 9, 0, 0], [$r66uImport['imported'], $r66uVariant['name'], (int)$r66uVariant['price_absolute'], $r66uStock('R66U-SHIRT-M'),
        (int)$pdo->query("SELECT COUNT(*) FROM variants WHERE sku = 'R66U-SHIRT-XL'")->fetchColumn(),
        (int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku IN ('R66U-SHIRT-M', 'R66U-SHIRT-XL')")->fetchColumn()],
        'R66 CSV: a variant row updates its variant\'s name, price and stock; neither row becomes a product');
    assert_true(count($r66uImport['errors']) === 1 && str_contains((string)$r66uImport['errors'][0], "has no variant 'R66U-SHIRT-XL'"),
        'R66 CSV: a variant the product does not have is reported, not created (' . json_encode($r66uImport['errors']) . ')');
    // The same file again changes nothing: an unchanged price stays the inherited one, no stock movement is booked.
    $r66uMoves = (int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE sku = 'R66U-SHIRT-M'")->fetchColumn();
    file_put_contents($r66uFile, "sku,name,price,stock,status,variant,variant_of\nR66U-SHIRT-M,R66U shirt,19.90,9,active,Medium,R66U-SHIRT\n");
    Import::csv($r66uFile);
    assert_equals([$r66uMoves, 1990], [(int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE sku = 'R66U-SHIRT-M'")->fetchColumn(),
        (int)$pdo->query("SELECT price_absolute FROM variants WHERE sku = 'R66U-SHIRT-M'")->fetchColumn()],
        'R66 CSV: re-importing an unchanged variant row books nothing');
} catch (Throwable $e) {
    assert_true(false, 'R66 CSV variants (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    @unlink($r66uFile);
}

// 4) The post-upgrade browser scenarios on a shop with only offline payments: the checkout-to-gateway scenario is
//    skipped (was: failed on the missing online method, so every upgrade raised a critical deploy.scenarios_failed).
$r66uLive = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/tests/live/shop.spec.js');
$r66uGateway = (string)strstr((string)strstr($r66uLive, "test('checkout reaches the payment gateway"), "\ntest(", true);
$r66uSkipAt = strpos($r66uGateway, "test.skip(!process.env.LIVE_PAYMENT && await payment.count() === 0");
$r66uSummary = LiveScenarioReport::summarize(['suites' => [['specs' => [['title' => 'checkout reaches the payment gateway (synthetic order)',
    'tests' => [['projectName' => 'chromium-desktop', 'results' => [['status' => 'skipped']]]]]]]]]);
assert_true($r66uSkipAt !== false && $r66uSkipAt < strpos($r66uGateway, "toBeAttached({ timeout: 15_000 });\n  await payment.first().check")
    && $r66uSummary['failed'] === [] && $r66uSummary['skipped'] === 1,
    'R66 live: without an online payment the gateway scenario is skipped before it would fail, and a skip is no failure (' . json_encode($r66uSummary) . ')');

// 3) The admin exports are ";"-separated after the UTF-8 BOM, so Excel in SK/CZ opens them in columns (was "," and
//    each row landed in one cell); a cell holding a comma stays one cell and the export imports back.
echo "\n--- R66 UX/ops: CSV exports for SK/CZ Excel ---\n";
try {
    $r66uExport = static function (callable $write): string {
        $out = fopen('php://memory', 'w+b');
        $write($out);
        rewind($out);
        $raw = (string)stream_get_contents($out);
        fclose($out);
        return $raw;
    };
    $pdo->exec("UPDATE products SET summary = 'Soft, cotton' WHERE sku = 'R66U-SHIRT'");
    $r66uProducts = $r66uExport(static fn($out) => ProductExport::writeCsv($out, 'R66U-SHIRT'));
    $r66uOrders = $r66uExport(static fn($out) => OrderExport::writeCsv($out, ['period' => 'all']));
    $r66uHead = static fn(string $raw): string => (string)strtok(substr($raw, 3), "\n");
    $r66uLines = array_values(array_filter(preg_split('/\r?\n/', substr($r66uProducts, 3)), 'strlen'));
    $r66uRow = array_combine(str_getcsv($r66uLines[0], ';', '"', ''), str_getcsv($r66uLines[1] ?? '', ';', '"', ''));
    assert_equals([true, true, implode(';', ProductExport::COLUMNS), implode(';', OrderExport::COLUMNS), 'Soft, cotton'],
        [str_starts_with($r66uProducts, "\xEF\xBB\xBF"), str_starts_with($r66uOrders, "\xEF\xBB\xBF"), $r66uHead($r66uProducts), $r66uHead($r66uOrders),
            $r66uRow['summary'] ?? null],
        'R66 CSV: the products and orders exports are ";"-separated after the BOM; a comma stays inside its cell');
    file_put_contents($r66uFile, str_replace('Soft, cotton', 'Soft, organic cotton', $r66uProducts));
    $r66uBack = Import::csv($r66uFile);
    assert_equals([[], 'Soft, organic cotton'], [$r66uBack['errors'], (string)$pdo->query("SELECT summary FROM products WHERE sku = 'R66U-SHIRT'")->fetchColumn()],
        'R66 CSV: the ";" export imports back');
} catch (Throwable $e) {
    assert_true(false, 'R66 CSV exports (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    @unlink($r66uFile);
}
// 5) What a merchant without a command line could not set (Admin → Alerts & integrations, OperationsSettings): the
//    notification addresses, the Telegram chat for alerts, the Packeta API key (pick-up points then refreshed by the
//    worker) and the staging copy (queued from the admin, made by the worker, maintained daily by the cleanup job).
echo "\n--- R66 UX/ops: alerts & integrations without a command line ---\n";
$r66uData = test_fixture_path('r66u-ops-data');
@mkdir($r66uData, 0750, true);
@unlink($r66uData . '/' . OperationsSettings::FILE);
$r66uKeyEnv = getenv('BBE_ADMIN_IDENTITY_KEY');
$r66uPacketaEnv = [$_ENV['SHIP_PACKETA_API_KEY'] ?? null, getenv('SHIP_PACKETA_API_KEY')];
unset($_ENV['SHIP_PACKETA_API_KEY']);
putenv('SHIP_PACKETA_API_KEY');
putenv('BBE_ADMIN_IDENTITY_KEY=' . bin2hex(random_bytes(32)));
DataOverrides::setDirForTesting($r66uData);
$r66uCfg = ['merchant_notifications' => ['recipients' => ['config@r66u.test']], 'admin_email' => 'admin@r66u.test'];
$r66uToken = '123456789:' . str_repeat('A', 35);
$r66uPacketa = Adapters::provider('shipping', 'packeta');
$r66uPointsDir = rtrim((string)(new ReflectionProperty($r66uPacketa, 'pointsDir'))->getValue($r66uPacketa), '/\\');
$r66uHuFeed = $r66uPointsDir . '/branch-HU.json';
// The refresh downloads every country a Packeta method is priced for in the shared database: other scenarios' feeds stay theirs.
$r66uFeeds = [];
foreach (glob($r66uPointsDir . '/branch-*.json') ?: [] as $r66uFeedFile) $r66uFeeds[$r66uFeedFile] = (string)file_get_contents($r66uFeedFile);
$r66uJobs = [];
try {
    assert_equals([['recipient', 'recipients_count'], ['telegram_chat', 'telegram_token'], ['packeta_key']], [
        OperationsSettings::validate('notifications', ['recipients' => 'a@r66u.test, not-an-address, b@r66u.test, c@r66u.test, d@r66u.test, e@r66u.test'])[1],
        OperationsSettings::validate('telegram', ['telegram_chat_id' => 'chat 42', 'telegram_bot_token' => 'nope'])[1],
        OperationsSettings::validate('packeta', ['packeta_api_key' => 'short'])[1],
    ], 'R66 integrations: invalid addresses, too many of them, a bad chat ID, bot token or Packeta key are refused');
    $r66uBefore = MerchantNotifier::recipients($r66uCfg);
    foreach ([['notifications', ['recipients' => "Owner@R66u.test\nshop@r66u.test", 'alerts_enabled' => '1']],
              ['telegram', ['telegram_chat_id' => '-100123', 'telegram_bot_token' => $r66uToken]],
              ['packeta', ['packeta_api_key' => 'R66Ukey12345']]] as [$r66uSection, $r66uInput]) {
        [$r66uValues, $r66uErrors] = OperationsSettings::validate($r66uSection, $r66uInput);
        assert_equals([[], null], [$r66uErrors, OperationsSettings::save($r66uValues, null, 'admin:r66u')], "R66 integrations: the {$r66uSection} section is saved");
    }
    $r66uFileText = (string)file_get_contents($r66uData . '/' . OperationsSettings::FILE);
    $r66uAlerts = OperationsSettings::incidentAlerts();
    assert_equals([['config@r66u.test'], ['owner@r66u.test', 'shop@r66u.test'], true, ['owner@r66u.test', 'shop@r66u.test'],
            ['bot_token' => $r66uToken, 'chat_id' => '-100123'], 'R66Ukey12345', false, false],
        [$r66uBefore, MerchantNotifier::recipients($r66uCfg), $r66uAlerts['enabled'] ?? null, $r66uAlerts['recipients'] ?? null, $r66uAlerts['telegram'] ?? null,
            OperationsSettings::packetaApiKey(), str_contains($r66uFileText, $r66uToken), str_contains($r66uFileText, 'R66Ukey12345')],
        'R66 integrations: the saved addresses get the notifications and alerts (was: only config.php), alerts switched on with the Telegram chat; the token and Packeta key are stored encrypted');
    if (DIRECTORY_SEPARATOR === '/') assert_equals('600', substr(sprintf('%o', fileperms($r66uData . '/' . OperationsSettings::FILE)), -3), 'R66 integrations: operations.json is readable by the owner only');
    OperationsSettings::save(OperationsSettings::validate('telegram', ['telegram_chat_id' => '-100123', 'telegram_bot_token' => ''])[0]);
    $r66uKept = OperationsSettings::incidentAlerts()['telegram']['bot_token'] ?? null;
    $r66uKeyNow = getenv('BBE_ADMIN_IDENTITY_KEY');
    putenv('BBE_ADMIN_IDENTITY_KEY=' . bin2hex(random_bytes(32)));
    $r66uUnreadable = [OperationsSettings::secretUnreadable('telegram_bot_token'), isset(OperationsSettings::incidentAlerts()['telegram'])];
    putenv('BBE_ADMIN_IDENTITY_KEY=' . $r66uKeyNow);
    assert_equals([$r66uToken, [true, false]], [$r66uKept, $r66uUnreadable],
        'R66 integrations: an empty token field keeps the saved token; another admin_identity_key cannot open it (and no broken chat is used)');

    // The admin page renders for the owner and never prints a secret.
    if (!function_exists('pageIntegrations')) {
        require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
        require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Integrations.php';
    }
    ob_start();
    pageIntegrations();
    $r66uPage = (string)ob_get_clean();
    $r66uNav = require dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Navigation.php';
    $r66uPerm = require dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Permissions.php';
    assert_true(str_contains($r66uPage, 'data-integrations="staging"') && str_contains($r66uPage, 'data-integrations-secret="telegram"')
        && str_contains($r66uPage, 'owner@r66u.test') && !str_contains($r66uPage, $r66uToken) && !str_contains($r66uPage, 'R66Ukey12345')
        && ($r66uPerm['integrations'] ?? '') === 'mail.manage' && in_array(['integrations', 'mail.manage', 'admin.nav.integrations', [], 'admin.nav.group.settings'], $r66uNav, true),
        'R66 integrations: Admin → Alerts & integrations (owner only) shows the addresses, the saved-secret notes and the staging form, never a secret');

    // Packeta: the worker refreshes the points with the saved key, at most every 6 h; the admin's button at once.
    $pdo->exec("INSERT INTO shipping_methods (store_id, code, carrier, name, service_type, supports_pickup, active) VALUES ('default', 'r66u-packeta', 'packeta', 'R66U Packeta', 'pickup', 1, 1)");
    $pdo->exec("INSERT INTO shipping_rates (store_id, method_code, carrier, country, zone_code, weight_from_g, weight_to_g, price, cod_surcharge, delivery_days, sort_order) VALUES ('default', 'r66u-packeta', 'packeta', 'HU', 'r66u', 0, 999999, 299, 0, '1-2', 1)");
    $r66uFeedUrls = [];
    JsonHttpClient::setFixtureTransport(static function (string $method, string $url) use (&$r66uFeedUrls): array {
        $r66uFeedUrls[] = $url;
        preg_match('/country=([a-z]{2})/', $url, $m);
        return ['status' => 200, 'body' => [['id' => '660001', 'name' => 'R66U point', 'country' => strtoupper($m[1] ?? ''), 'status' => ['statusId' => '1'], 'displayFrontend' => '1']]];
    });
    $r66uNow = time();
    $r66uFirst = OperationsTasks::refreshPickupPoints(false, $r66uNow);
    $r66uSoon = OperationsTasks::refreshPickupPoints(false, $r66uNow + 600);
    $r66uForced = OperationsTasks::refreshPickupPoints(true, $r66uNow + 600);
    assert_equals([1, null, 1, true, true], [$r66uFirst['HU'] ?? null, $r66uSoon, $r66uForced['HU'] ?? null, $r66uPacketa->pickupPointsListed('HU'),
            in_array('https://pickup-point.api.packeta.com/v5/R66Ukey12345/branch/json?country=hu&lang=sk', $r66uFeedUrls, true)],
        'R66 Packeta: with the key saved in the admin the worker stores the pick-up points of each priced country (was: only cli/packeta-pickup-points.php from cron), not again within 6 h unless asked');
    OperationsSettings::save(['packeta_api_key' => '', 'clear_packeta_api_key' => true]);
    assert_equals(null, OperationsTasks::refreshPickupPoints(true, $r66uNow + 99999), 'R66 Packeta: without a key nothing is downloaded');
    @unlink($r66uHuFeed);
    assert_true(str_contains((string)(Setup::pickupFeedCheck($pdo)['action'] ?? ''), 'Save the Packeta API key in Admin → Alerts & integrations'),
        'R66 Packeta: the doctor points to the admin setting, not only to a cron line');

    // Staging: queued from the admin with the password's hash only, made by the worker, its outcome shown.
    $r66uBase = test_fixture_path('r66u-staging');
    $r66uRoot = $r66uBase . '/www/shop';
    $r66uLivePrivate = $r66uBase . '/shop-private';
    foreach (['index.php' => '<?php // shop', 'src/Shop.php' => '<?php', 'config.php' => '<?php return [];'] as $r66uName => $r66uContent) {
        @mkdir(dirname($r66uRoot . '/' . $r66uName), 0777, true);
        file_put_contents($r66uRoot . '/' . $r66uName, $r66uContent);
    }
    copy(dirname(TEST_CLI_DIR) . '/config.example.php', $r66uRoot . '/config.example.php');
    @mkdir($r66uLivePrivate . '/db', 0777, true);
    $r66uLiveDb = new PDO('sqlite:' . $r66uLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r66uLiveDb->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY, order_number TEXT)');
    $r66uLiveDb->exec("INSERT INTO orders (order_number) VALUES ('R66U-LIVE-1')");
    $r66uLiveDb = null;
    $r66uLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r66uLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r66uLivePrivate,
        'app_url' => 'https://r66u.example', 'jobs_dir' => $r66uLivePrivate . '/jobs', 'admin_identity_key' => 'KEY'];
    $r66uForm = ['staging_target' => $r66uRoot . '/test', 'staging_url' => 'https://r66u.example/test', 'staging_password' => 'r66u-staging-pass', 'staging_retention_days' => '7'];
    $r66uRefusals = [OperationsTasks::queueStaging(['staging_password' => 'short'] + $r66uForm, $r66uLiveCfg, $r66uRoot),
        OperationsTasks::queueStaging(['staging_target' => $r66uRoot . '/src/x'] + $r66uForm, $r66uLiveCfg, $r66uRoot),
        OperationsTasks::queueStaging($r66uForm, ['staging' => ['enabled' => true]] + $r66uLiveCfg, $r66uRoot)];
    $r66uPendingBefore = JobQueue::pendingFileNames() ?? [];
    $r66uQueued = OperationsTasks::queueStaging($r66uForm, $r66uLiveCfg, $r66uRoot);
    $r66uJobs = array_values(array_diff(JobQueue::pendingFileNames() ?? [], $r66uPendingBefore));
    $r66uJob = array_column(JobQueue::fileJobs(static fn(array $job): bool => ($job['type'] ?? '') === OperationsTasks::STAGING_JOB
        && ($job['payload']['target'] ?? '') === $r66uRoot . '/test'), 'job')[0] ?? [];
    $r66uPayload = (array)($r66uJob['payload'] ?? []);
    // R68 (review round 27, low L6): the hash waits in live's private staging-copies/, not in the job.
    assert_true(count(array_filter($r66uRefusals, 'is_string')) === 3 && $r66uQueued === null && $r66uPayload !== []
        && password_verify('r66u-staging-pass', StagingRegistry::stashedPasswordHash($r66uLivePrivate, (string)($r66uPayload['target'] ?? '')))
        && !str_contains((string)json_encode($r66uJob), 'r66u-staging-pass') && !isset($r66uPayload['password_hash'])
        && (OperationsSettings::raw()['staging']['status'] ?? '') === 'queued',
        'R66 staging: the admin request is checked like the command line (short password, target inside the code, a staging copy itself refused) and queued with the password hash only ('
        . json_encode([$r66uRefusals, $r66uQueued]) . ')');
    OperationsTasks::handleStagingJob($r66uPayload, [], $r66uLiveCfg, $r66uRoot);
    $r66uState = (array)(OperationsSettings::raw()['staging'] ?? []);
    $r66uCopyCfg = is_file($r66uRoot . '/test/config.php') ? (static fn(string $f): mixed => require $f)($r66uRoot . '/test/config.php') : [];
    assert_true(($r66uState['status'] ?? '') === 'done' && StagingClone::marker($r66uRoot . '/test') !== null
        && password_verify('r66u-staging-pass', (string)($r66uCopyCfg['staging']['password_hash'] ?? '')) && is_file($r66uLivePrivate . '-staging/db/shop.sqlite')
        && strtotime((string)$r66uState['expires_at']) <= time() + 7 * 86400 + 60 && ($r66uState['log'] ?? []) !== [],
        'R66 staging: the worker makes the copy (its own database, the password from the hash, 7 days) and records the outcome for the admin page (' . json_encode($r66uState) . ')');
    // A second request refreshes the copy (was: the command line's --refresh only); a failure is shown, not retried.
    assert_equals(null, OperationsTasks::queueStaging(['staging_password' => ''] + $r66uForm, $r66uLiveCfg, $r66uRoot), 'R66 staging: a refresh keeps the copy\'s password');
    $r66uJobs = array_values(array_diff(JobQueue::pendingFileNames() ?? [], $r66uPendingBefore));
    OperationsTasks::handleStagingJob(['url' => 'https://r66u.example'] + $r66uPayload, [], $r66uLiveCfg, $r66uRoot);
    assert_equals('failed', OperationsSettings::raw()['staging']['status'] ?? '', 'R66 staging: a failed clone is recorded as failed with its reason');
} catch (Throwable $e) {
    assert_true(false, 'R66 integrations (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    JsonHttpClient::setFixtureTransport(null);
    JobQueue::discardPending($r66uJobs);
    $pdo->exec("DELETE FROM shipping_rates WHERE method_code = 'r66u-packeta'");
    $pdo->exec("DELETE FROM shipping_methods WHERE code = 'r66u-packeta'");
    foreach (glob($r66uPointsDir . '/branch-*.json') ?: [] as $r66uFeedFile) if (!isset($r66uFeeds[$r66uFeedFile])) @unlink($r66uFeedFile);
    foreach ($r66uFeeds as $r66uFeedFile => $r66uFeedText) file_put_contents($r66uFeedFile, $r66uFeedText);
    DataOverrides::setDirForTesting(null);
    putenv($r66uKeyEnv === false ? 'BBE_ADMIN_IDENTITY_KEY' : 'BBE_ADMIN_IDENTITY_KEY=' . $r66uKeyEnv);
    if ($r66uPacketaEnv[0] !== null) $_ENV['SHIP_PACKETA_API_KEY'] = $r66uPacketaEnv[0];
    if ($r66uPacketaEnv[1] !== false) putenv('SHIP_PACKETA_API_KEY=' . $r66uPacketaEnv[1]);
}

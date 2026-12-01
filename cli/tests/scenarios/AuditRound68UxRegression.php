<?php

// Review round 27 (R68, lows): checkout and admin UX, CSV import/export and the SQLite writer's pause.
echo "\n--- R68 UX: checkout, alerts, CSV, SQLite ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
VatService::reset();
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
if (!function_exists('apiShippingRates')) require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
$r68uApp = dirname(TEST_CLI_DIR);
$r68uFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R68 UX {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

// 1. L1: a foreign VAT ID VIES calls invalid (a Czech company in the Slovak shop) is charged VAT: the checkout says so,
//    also the JavaScript one (the quotes carry the notice it re-renders on), and the VAT ID stays on the order and invoice
//    marked "not verified in VIES", as a domestic one (was: dropped without a word).
$r68uCart = $_SESSION['cart'] ?? null;
$r68uGet = $_GET;
try {
    $pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
        VALUES (99681, 'default', 1, 'R68U desk', 'r68u-desk', 'R68U-DESK', 'simple', 2000, 'eur', 'active', 10, 'continue')");
    $pdo->exec("DELETE FROM vat_id_cache WHERE vat_id = 'CZ20680001'");
    $pdo->prepare("INSERT INTO vat_id_cache (vat_id, country, status, trader_name, checked_at, ttl_seconds) VALUES ('CZ20680001', 'CZ', 'invalid', NULL, ?, 86400)")
        ->execute([gmdate('Y-m-d H:i:s')]);
    $_SESSION['cart'] = ['p_99681' => ['product_id' => 99681, 'variant_id' => null, 'qty' => 1]];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $r68uNotice = I18n::t('checkout.vat_reason.vat_id_invalid');
    $r68uQuote = static function (string $action) {
        $_GET = ['country' => 'SK', 'subtotal' => '2000', 'amount' => '2000', 'currency' => 'eur', 'vat_id' => 'CZ20680001', 'company' => 'R68U s.r.o.'];
        return ($action === 'shipping' ? apiShippingRates() : apiPaymentMethods())['vat_id_notice'] ?? null;
    };
    $r68uVat = CheckoutService::vatContext('SK', 'CZ20680001', '');
    $r68uView = CheckoutService::residenceView(['context' => ['seller_country' => 'SK'], 'scenario' => ['scenario' => VatService::SCENARIO_DOMESTIC]], $r68uVat, ['SK' => 'Slovensko'], '');
    assert_true($r68uNotice !== 'checkout.vat_reason.vat_id_invalid' && $r68uQuote('shipping') === $r68uNotice && $r68uQuote('payment') === $r68uNotice
        && str_ends_with($r68uView['vat_reason'], $r68uNotice) && ($r68uVat['vat_id_valid'] ?? true) === false,
        'R68 VIES: the quotes and the page tell a foreign buyer their VAT ID is invalid and VAT is charged (' . json_encode([$r68uQuote('shipping'), $r68uView['vat_reason']]) . ')');
    $r68uKept = CheckoutService::withoutInvalidVatId(['company' => 'R68U s.r.o.', 'ic_dph' => 'CZ20680001'], 'invalid', 'SK');
    assert_equals(['company' => 'R68U s.r.o.', 'ic_dph' => 'CZ20680001', 'ic_dph_unverified' => '1'], $r68uKept,
        'R68 VIES: the foreign VAT ID stays on the order address, marked not verified in VIES (the invoice prints the mark)');
    $r68uMissing = [];
    foreach (I18n::shippedLocales() as $r68uLocale) if (I18n::tIn('checkout.vat_reason.vat_id_invalid', $r68uLocale) === 'checkout.vat_reason.vat_id_invalid') $r68uMissing[] = $r68uLocale;
    assert_equals([], $r68uMissing, 'R68 VIES: the notice is translated in every shop language');
} catch (Throwable $e) {
    $r68uFail('VIES', $e);
} finally {
    $pdo->exec("DELETE FROM vat_id_cache WHERE vat_id = 'CZ20680001'");
    $pdo->exec('DELETE FROM products WHERE id = 99681');
    $_SESSION['cart'] = $r68uCart;
    $_GET = $r68uGet;
}

// 2. L4: the Czech checkout labelled two fields "DIČ" (the tax number and the VAT ID).
$r68uDic = I18n::tIn('checkout_dic', 'cs');
$r68uVatId = I18n::tIn('checkout_vat_id', 'cs');
assert_true($r68uDic !== 'DIČ' && str_starts_with($r68uDic, 'DIČ') && str_contains($r68uVatId, 'DPH') && str_contains($r68uVatId, 'VIES')
    && I18n::tIn('account.addr_vat', 'cs') === $r68uVatId,
    "R68 labels: the Czech checkout tells the tax number ({$r68uDic}) from the VAT ID ({$r68uVatId})");

// 3. L5: "Send test alert" in Admin → Alerts & integrations: on every configured channel at once, saying which delivered.
//    The Telegram request goes to the fixture transport, never to api.telegram.org.
$r68uMonitorConfig = new ReflectionProperty(IncidentMonitor::class, 'config');
$r68uMailOverride = new ReflectionProperty(MailService::class, 'adapterOverride');
[$r68uOldMonitor, $r68uOldMail] = [$r68uMonitorConfig->getValue(), $r68uMailOverride->getValue()];
$r68uOldFrom = getenv('MAIL_FROM');
try {
    $r68uToken = '123456789:' . str_repeat('B', 35);
    $r68uMonitorConfig->setValue(null, ['app_url' => 'https://r68u.example.test', 'admin_email' => 'owner@r68u.test',
        'incident_alerts' => ['enabled' => false, 'recipients' => ['alerts@r68u.test'], 'telegram' => ['bot_token' => $r68uToken, 'chat_id' => '-100681']]]);
    putenv('MAIL_FROM=noreply@r68u.test');
    $r68uMail = new class implements MailAdapter {
        public array $messages = [];
        public function adapterId(): string { return 'smtp-fixture'; }
        public function send(array $msg): array { $this->messages[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => 'fixture']; }
    };
    MailService::useAdapter($r68uMail);
    $r68uTelegram = ['fail' => false, 'urls' => []];
    JsonHttpClient::setFixtureTransport(static function (string $method, string $url, string $body) use (&$r68uTelegram): array {
        $r68uTelegram['urls'][] = $url;
        return $r68uTelegram['fail'] ? ['status' => 502, 'body' => '{"ok":false}'] : ['status' => 200, 'body' => '{"ok":true,"result":{"message_id":1}}'];
    });
    $r68uSent = IncidentMonitor::sendTest();
    $r68uTelegram['fail'] = true;
    $r68uFailed = IncidentMonitor::sendTest();
    assert_equals([['alerts@r68u.test' => 'sent'], 'accepted', 'failed', 2, 2, 'https://api.telegram.org/bot' . $r68uToken . '/sendMessage'],
        [$r68uSent['mail'], $r68uSent['telegram'], $r68uFailed['telegram'], count($r68uMail->messages), count($r68uTelegram['urls']), $r68uTelegram['urls'][0] ?? null],
        'R68 test alert: sent by e-mail and to the Telegram chat (alerts switched off or not), and a Telegram that refuses it is reported');
    $r68uIntegrations = (string)file_get_contents($r68uApp . '/src/Entrypoints/Admin/Integrations.php');
    $r68uRequest = (string)file_get_contents($r68uApp . '/src/Entrypoints/Admin/Request.php');
    assert_true(str_contains($r68uIntegrations, 'action=test_alert') && str_contains($r68uIntegrations, "Security::rateLimit('admin_alert_test', 5, 3600)")
        && str_contains($r68uRequest, "'integrations:test_alert' => handleIntegrationsTestAlert()"),
        'R68 test alert: a POST action of the Alerts & integrations page (its CSRF check and permission), rate-limited');
} catch (Throwable $e) {
    $r68uFail('test alert', $e);
} finally {
    JsonHttpClient::setFixtureTransport(null);
    $r68uMonitorConfig->setValue(null, $r68uOldMonitor);
    $r68uMailOverride->setValue(null, $r68uOldMail);
    putenv($r68uOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r68uOldFrom);
}

// 4. CSV: a variant-only import refreshes the public feeds; the exports use a decimal comma with ";" and keep ZIPs,
//    phone numbers and leading-zero SKUs as text, and the products export (with its variants) imports back unchanged.
$r68uFile = test_fixture_path('r68-csv') . '.csv';
$r68uExport = static function (callable $write): string {
    $out = fopen('php://memory', 'w+b');
    $write($out);
    rewind($out);
    $raw = (string)stream_get_contents($out);
    fclose($out);
    return $raw;
};
$r68uRows = static function (string $raw): array {
    $lines = array_values(array_filter(preg_split('/\r?\n/', substr($raw, 3)), 'strlen'));
    $head = str_getcsv($lines[0], ';', '"', '');
    return array_map(static fn(string $line): array => array_combine($head, str_getcsv($line, ';', '"', '')), array_slice($lines, 1));
};
try {
    $pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy, updated_at)
        VALUES (99682, 'default', 1, 'R68U shirt', 'r68u-shirt', 'R68U-SHIRT', 'simple', 1990, 'eur', 'active', 0, 'deny', '2026-01-01 00:00:00')");
    $pdo->exec("INSERT INTO variants (product_id, sku, name, price_delta, stock, sort_order) VALUES (99682, 'R68U-SHIRT-M', 'M', 100, 4, 1)");
    $pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
        VALUES (99683, 'default', 1, 'R68U zero', 'r68u-zero', '0068301', 'simple', 1250, 'eur', 'active', 3, 'deny')");
    $r68uVersion = Cache::catalogVersion();
    file_put_contents($r68uFile, "sku;name;price;variant;variant_of\nR68U-SHIRT-M;R68U shirt;24,50;M;R68U-SHIRT\n");
    $r68uImport = Import::csv($r68uFile);
    assert_true($r68uImport['errors'] === [] && Cache::catalogVersion() !== $r68uVersion
        && (string)$pdo->query('SELECT updated_at FROM products WHERE id = 99682')->fetchColumn() > '2026-01-01 00:00:00',
        'R68 CSV: a variant row that changed a price stamps its product and refreshes the public feeds (was: variants only, the feeds kept the old price)');

    $r68uProducts = $r68uExport(static fn($out) => ProductExport::writeCsv($out, 'R68U'));
    $r68uZero = $r68uExport(static fn($out) => ProductExport::writeCsv($out, '0068301'));
    $r68uBySku = array_column([...$r68uRows($r68uProducts), ...$r68uRows($r68uZero)], null, 'sku');
    $pdo->exec("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, total, currency, status, payment_status, payment_method, store_id, created_at)
        VALUES ('R68U-ORDER-1', 'R68U Buyer', 'buyer@r68u.test', '+421900123456', '{\"street\":\"Hlavná 1\",\"zip\":\"01001\",\"city\":\"Žilina\",\"country\":\"SK\"}',
            1990, 2490, 'eur', 'pending', 'pending', 'bank_transfer', 'default', '2026-11-30 10:00:00')");
    $r68uOrder = $r68uRows($r68uExport(static fn($out) => OrderExport::writeCsv($out, ['q' => 'R68U-ORDER-1', 'period' => 'all'])))[0] ?? [];
    assert_equals(['19,90', '24,50', "'0068301", '12,50', "'01001", "'+421900123456", '24,90'],
        [$r68uBySku['R68U-SHIRT']['price'] ?? null, $r68uBySku['R68U-SHIRT-M']['price'] ?? null, array_keys($r68uBySku)[2] ?? null, $r68uBySku["'0068301"]['price'] ?? null,
            $r68uOrder['zip'] ?? null, $r68uOrder['customer_phone'] ?? null, $r68uOrder['total'] ?? null],
        'R68 CSV: amounts with a decimal comma (SK/CZ Excel read "19.90" as text or a date), a ZIP, a phone number and a leading-zero SKU kept as text');
    file_put_contents($r68uFile, $r68uProducts);
    $r68uBack = Import::csv($r68uFile);
    file_put_contents($r68uFile, $r68uZero);
    $r68uZeroBack = Import::csv($r68uFile);
    assert_equals([[], [], 1990, 2450, 1250, 0],
        [$r68uBack['errors'], $r68uZeroBack['errors'], (int)$pdo->query('SELECT price FROM products WHERE id = 99682')->fetchColumn(),
            (int)$pdo->query("SELECT price_absolute FROM variants WHERE sku = 'R68U-SHIRT-M'")->fetchColumn(),
            (int)$pdo->query("SELECT price FROM products WHERE sku = '0068301'")->fetchColumn(), (int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku = '''0068301'")->fetchColumn()],
        'R68 CSV: the export (its variant rows too) imports back unchanged: the decimal comma is read, the text mark removed');

    // L8: the variant rows' errors in the admin's language (was: English).
    I18n::setLocale('sk');
    $r68uError = ImportErrorLabels::text("Line 3 (SKU: R68U-SHIRT-XL): Product 'R68U-SHIRT' has no variant 'R68U-SHIRT-XL': add new variants in the product editor");
    I18n::setLocale('en');
    assert_true(str_contains($r68uError, 'R68U-SHIRT-XL') && !str_contains($r68uError, 'add new variants'),
        "R68 CSV: an unknown variant is reported in the admin's language ({$r68uError})");
} catch (Throwable $e) {
    $r68uFail('CSV', $e);
} finally {
    I18n::setLocale('en');
    @unlink($r68uFile);
    $pdo->exec("DELETE FROM orders WHERE order_number = 'R68U-ORDER-1'");
    $pdo->exec('DELETE FROM variants WHERE product_id = 99682');
    $pdo->exec('DELETE FROM products WHERE id IN (99682, 99683)');
}

// 5. L8: the Packeta hint names the admin page as its menu does ("Alerts & integrations"; was "Integrations").
$r68uWrong = [];
foreach (I18n::shippedLocales() as $r68uLocale) {
    if (!str_contains(I18n::tIn('admin.packeta.home_hint_no_list', $r68uLocale), I18n::tIn('admin.nav.integrations', $r68uLocale) . ' → ' . I18n::tIn('admin.integrations.packeta_refresh', $r68uLocale))) $r68uWrong[] = $r68uLocale;
}
assert_equals([], $r68uWrong, 'R68 Packeta: the home-delivery hint names the menu item and the button the admin sees');

// 6. SQLite: a long writer pauses between batches only when another writer waits (or once a slice), not 120 ms after
//    every batch (a 30 000-item feed took 52 s instead of 31 s); a waiting writer still gets the lock.
$r68uYieldPath = test_fixture_path('r68-yield') . '.sqlite';
$r68uPreviousDb = Db::get();
$r68uPreviousDriver = Db::driver();
try {
    $r68uWriter = new ShopPDO('sqlite:' . $r68uYieldPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r68uWriter->exec('PRAGMA journal_mode = WAL');
    $r68uWriter->exec('PRAGMA busy_timeout = 5000');
    $r68uWriter->exec('CREATE TABLE r68u (n INTEGER)');
    Db::init($r68uWriter, 'sqlite');
    Db::yieldWriteLock();
    $r68uStart = microtime(true);
    for ($r68uI = 0; $r68uI < 8; $r68uI++) Db::yieldWriteLock();
    $r68uQuiet = microtime(true) - $r68uStart;
    $r68uOther = new PDO('sqlite:' . $r68uYieldPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r68uOther->exec('BEGIN IMMEDIATE');
    $r68uStart = microtime(true);
    Db::yieldWriteLock();
    $r68uContended = microtime(true) - $r68uStart;
    $r68uOther->exec('ROLLBACK');
    usleep(550_000); // Db::WRITE_YIELD_SLICE (0.5 s) has passed
    $r68uStart = microtime(true);
    Db::yieldWriteLock();
    $r68uSlice = microtime(true) - $r68uStart;
    assert_true($r68uQuiet < 0.4 && $r68uContended >= 0.1 && $r68uSlice >= 0.1,
        'R68 SQLite: no pause while nobody waits, the full pause when a writer holds the lock or a slice has passed (' . json_encode([round($r68uQuiet, 3), round($r68uContended, 3), round($r68uSlice, 3)]) . ' s)');
    $r68uOther = null;
} catch (Throwable $e) {
    $r68uFail('SQLite yield', $e);
} finally {
    Db::init($r68uPreviousDb, $r68uPreviousDriver);
    $r68uWriter = null;
    foreach (['', '-wal', '-shm'] as $r68uSuffix) @unlink($r68uYieldPath . $r68uSuffix);
}

<?php

// Review round 28 (R63), findings 4–7 (goal #668):
//  4: the "refunded in full" row of returns paid back by hand showed only the last refund (176,76 € + 290,38 € → 290,38 €);
//  5: on a shop from the web installer (Standard/Express written switched off) the shipping-import the doctor names
//     always asked for --force;
//  6: delivery days in a unit it cannot read ("1 month") were replaced by shipping.json's, and the warning said
//     "imported as 1-2"; "2 workdays", "1-2 Tg." and "1-2 tyg." were not read;
//  7: a server that cannot look names up (open_basedir, disable_functions) said "no time left, save again" on every save.
echo "\n--- Audit round 63: refunds paid by hand, shipping-import after the installer, delivery-day units, no DNS ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r63rRepo = dirname(TEST_CLI_DIR);

// 4. Two returns refunded by hand: the row that moves the payment to refunded names both.
try {
    $r63rCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r63rWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    foreach (['R63R-A' => 96301, 'R63R-B' => 96302] as $r63rSku => $r63rPid) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 1000, 'eur', 900, 'active', 'deny', 'standard')")->execute([$r63rPid, $r63rCategory, $r63rSku, strtolower($r63rSku), $r63rSku]);
        Warehouse::setStock($r63rWarehouse, $r63rSku, 900, 'count', 'test', 'r63r-opening-' . $r63rSku);
    }
    $r63rLines = [['product_id' => 96301, 'variant_id' => null, 'sku' => 'R63R-A', 'name' => 'A', 'qty' => 1, 'price' => 17676, 'attrs' => []],
        ['product_id' => 96302, 'variant_id' => null, 'sku' => 'R63R-B', 'name' => 'B', 'qty' => 1, 'price' => 29038, 'attrs' => []]];
    $r63rSnap = [['product_id' => 96301, 'sku' => 'R63R-A', 'qty' => 1, 'price' => 17676, 'product_type' => 'simple', 'vat_class' => 'standard'],
        ['product_id' => 96302, 'sku' => 'R63R-B', 'qty' => 1, 'price' => 29038, 'product_type' => 'simple', 'vat_class' => 'standard']];
    $r63rId = Orders::create($r63rLines, ['name' => 'R63R Buyer', 'email' => 'r63r@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
        'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $pdo->prepare("UPDATE orders SET status = 'delivered', payment_status = 'paid', payment_id = '', vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
        ->execute([json_encode(VatService::buildSnapshot($r63rSnap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur', 'shipping' => 0])), $r63rId]);
    $r63rSource = (int)InvoiceService::issue($r63rId)['id'];
    $r63rPaid = [];
    foreach (Orders::items($r63rId) as $r63rIndex => $r63rItem) {
        [, $r63rRma] = Rma::create($r63rId, null, 'R63R return ' . $r63rIndex, [(int)$r63rItem['id'] => (int)$r63rItem['quantity']]);
        Rma::setStatus((int)$r63rRma, 'approved');
        $r63rDecisions = [];
        foreach (Rma::items((int)$r63rRma) as $r63rRmaItem) $r63rDecisions[(int)$r63rRmaItem['id']] = ['quantity' => (int)$r63rRmaItem['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$r63rRma, $r63rDecisions, 'r63r-receipt-' . $r63rIndex);
        $r63rCredit = InvoiceService::credit($r63rSource, (int)$r63rRma, InvoiceService::creditableQuantities((int)$r63rRma), 'r63r-credit-' . $r63rIndex, false, true);
        if (Rma::completeRefund((int)$r63rCredit['refund_id'], 'manual-admin')) {
            $r63rPaid[] = (int)(Rma::refundById((int)$r63rCredit['refund_id'])['amount'] ?? 0);
            PaymentService::settleManualItemRefund($r63rId, 'r63-merchant');
        }
    }
    $r63rRow = $pdo->query("SELECT raw_response FROM payment_transactions WHERE idempotency_key = 'manual_item_refunded_{$r63rId}'")->fetchColumn();
    $r63rRaw = json_decode((string)$r63rRow, true) ?: [];
    sort($r63rPaid);
    assert_equals([[17676, 29038], 'refunded', 46714],
        [$r63rPaid, (string)Orders::byId($r63rId)['payment_status'], (int)($r63rRaw['refunded_by_hand'] ?? 0)],
        'R63 timeline: two returns paid back by hand (176,76 € and 290,38 €) show 466,94 € on the "refunded in full" row (was: the last one only)');
} catch (Throwable $e) {
    assert_true(false, 'R63 refunds by hand (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

// 5. shipping-import on a shop the web installer set up: its "switched off" is replaced without --force; a setting the
// merchant saved still needs it.
$r63rConfig = (array)(require AppConfig::path($r63rRepo));
$r63rEdited = test_fixture_path('r63-shipping') . '/shipping.json.edited';
@mkdir(dirname($r63rEdited), 0700, true);
$r63rShipped = (array)json_decode((string)file_get_contents($r63rRepo . '/shipping.json'), true);
$r63rCopy = $r63rShipped;
$r63rCopy['methods']['standard']['rates']['domestic'] = ['base' => 299, 'per_kg' => 0];
file_put_contents($r63rEdited, (string)json_encode($r63rCopy));
$r63rImport = static function (array $extra = []) use ($r63rRepo, $r63rEdited): array {
    $process = proc_open([PHP_BINARY, TEST_CLI_DIR . '/setup.php', 'shipping-import', '--from=' . $r63rEdited, ...$extra], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $r63rRepo);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
try {
    DataOverrides::saveShippingMethods(['standard' => ['active' => false], 'express' => ['active' => false]], $r63rConfig);
    [$r63rCode, $r63rOut] = $r63rImport();
    $r63rSaved = DataOverrides::shippingMethods($r63rConfig)['methods']['standard'] ?? [];
    assert_true($r63rCode === 0 && ($r63rSaved['rates']['domestic']['base'] ?? null) === 299,
        'R63 shipping-import: the web installer\'s switched-off Standard/Express are replaced without --force (was: "add --force") (' . trim($r63rOut) . ')');
    $r63rAll = DataOverrides::shippingMethods($r63rConfig)['methods'] ?? [];
    assert_equals([false, false, true], [$r63rAll['standard']['active'] ?? null, $r63rAll['express']['active'] ?? null, str_contains($r63rOut, 'stays switched off')],
        'R71 R63 c: the methods the installer switched off stay off after shipping-import, which says so (was: both switched on again)');
    // R71 R63 a: an emptied delivery time stays empty (was: shipping.json's "5-7" / "1-2" in checkout).
    $r63rEmptied = Shipping::withSettings(Shipping::fileConfig(), ['methods' => ['express' => ['delivery_days' => ''], 'standard' => ['delivery_days' => ' 2-3 ']]]);
    assert_equals(['', '2-3'], [$r63rEmptied['methods']['express']['delivery_days'] ?? null, $r63rEmptied['methods']['standard']['delivery_days'] ?? null],
        'R71 R63 a: an emptied delivery time leaves checkout without one (was: shipping.json\'s "1-2")');
    [$r63rCode, $r63rOut] = $r63rImport();
    assert_true($r63rCode === 1 && str_contains($r63rOut, '--force'), 'R63 shipping-import: settings saved since still need --force');
} catch (Throwable $e) {
    assert_true(false, 'R63 shipping-import (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    @unlink((string)DataOverrides::dir($r63rConfig) . '/' . DataOverrides::SHIPPING_METHODS);
    Shipping::forget();
}

// 6. Delivery-day units.
$r63rDays = [];
foreach (['2 workdays', '1-2 Tg.', '1-2 tyg.', '1 month', '2 Werktage'] as $r63rText) $r63rDays[$r63rText] = Shipping::normalizeDeliveryDays($r63rText);
assert_equals(['2 workdays' => '2', '1-2 Tg.' => '1-2', '1-2 tyg.' => '7-14', '1 month' => null, '2 Werktage' => '2'], $r63rDays,
    'R63 shipping-import: "2 workdays", "1-2 Tg." and "1-2 tyg." (weeks) are read; months are not (was: null, null, null)');
$r63rMonth = $r63rShipped;
$r63rMonth['methods']['standard']['delivery_days'] = '1 month';
$r63rMonthImport = Shipping::importSettings($r63rMonth, $r63rShipped);
$r63rWarnings = implode(' | ', $r63rMonthImport['warnings']);
assert_true(str_contains($r63rWarnings, '"1 month" NOT imported') && str_contains($r63rWarnings, 'no delivery time') && !str_contains($r63rWarnings, 'imported as'),
    'R63 shipping-import: a unit it cannot read is reported as not imported (was: "imported as 1-2") (' . $r63rWarnings . ')');
assert_true(($r63rMonthImport['methods']['standard']['delivery_days'] ?? null) === '',
    'R63 shipping-import: checkout promises no days for "1 month" (was: shipping.json\'s "' . (string)($r63rShipped['methods']['standard']['delivery_days'] ?? '') . '")');

// 7. No DNS on this server: the reason, not "save again".
if (PHP_OS_FAMILY !== 'Windows') {
    $r63rSrc = $r63rRepo . '/src';
    $r63rCode = "require '{$r63rSrc}/BoundedDns.php'; echo json_encode(BoundedDns::unavailable());";
    $r63rWhy = [];
    foreach (['disable_functions=stream_socket_client', "open_basedir={$r63rSrc}", 'memory_limit=64M'] as $r63rIni) {
        $r63rOut = [];
        exec(escapeshellarg(PHP_BINARY) . ' -n -d ' . escapeshellarg($r63rIni) . ' -r ' . escapeshellarg($r63rCode) . ' 2>&1', $r63rOut);
        $r63rWhy[explode('=', $r63rIni)[0]] = json_decode(implode('', $r63rOut), true);
    }
    assert_equals(['disable_functions' => 'disable_functions turns off stream_socket_client', 'open_basedir' => 'open_basedir hides /etc/resolv.conf', 'memory_limit' => null],
        $r63rWhy, 'R63 DNS: why the server cannot look names up is known (disable_functions, open_basedir), and nothing on a server that can');
}
$r63rStoreSettings = (string)file_get_contents($r63rRepo . '/src/StoreSettings.php');
$r63rLangs = [];
foreach (glob($r63rRepo . '/lang/*.php') ?: [] as $r63rFile) {
    $r63rStrings = require $r63rFile;
    $r63rLangs[basename($r63rFile, '.php')] = str_contains((string)($r63rStrings['admin.stores.domains_no_dns'] ?? ''), '{reason}');
}
assert_true(str_contains($r63rStoreSettings, "'no_dns' => \$domains") && !in_array(false, $r63rLangs, true),
    'R63 stores: such a server reports the domains as not testable here with the reason, in every language (was: "no time left, save again")');

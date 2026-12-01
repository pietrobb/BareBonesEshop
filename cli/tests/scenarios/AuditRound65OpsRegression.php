<?php
$pdo ??= test_commerce_fixture();

// Review round 25 (R65), medium 9 — operations:
//  - Packeta took an order without a pick-up point when its point feed was never stored (no SHIP_PACKETA_API_KEY, no
//    cli/packeta-pickup-points.php cron): the point rate had no list to require a point from;
//  - an IČ DPH of the seller's own state VIES answered is invalid was dropped from a domestic order without a word;
//  - the seeded COD payment method charged a fee on top of the carrier's COD surcharge;
//  - the products CSV had no BOM, category or variants; the orders CSV had UTC times, no invoice number, no VAT breakdown;
//  - the admin could neither see nor move stock per warehouse.
echo "\n--- R65 ops: Packeta point feed, domestic IČ DPH, COD fee, CSV exports, stock per warehouse ---\n";

$r65oFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R65 ops {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
Bootstrap::initStoreContext('/', '', 'default');
$r65oCategory = (int)$pdo->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status, weight_g) VALUES ('default', ?, 'R65O-BOOK', 'r65o-book', 'R65 Ops Book', 1500, 50, 'active', 400)")
    ->execute([$r65oCategory ?: null]);
$r65oWarehouse = (int)$pdo->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
if ($r65oWarehouse > 0) $pdo->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) VALUES (?, 'R65O-BOOK', 50, 0)")->execute([$r65oWarehouse]);
$r65oN = 0;
$r65oManual = static function (array $buyer) use (&$r65oN): array {
    $r65oN++;
    $_SESSION['cart'] = [];
    return ManualOrder::create(ManualOrder::parseLines('R65O-BOOK 1')['lines'], $buyer + ['name' => 'R65 Ops Buyer', 'email' => "r65o-{$r65oN}@example.test",
        'country' => 'SK', 'street' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'bank_transfer', 'locale' => 'sk'], false);
};

// 1. Packeta without the country's point feed: a point rate and the parcel rate are both refused ("no pick-up points").
$r65oPacketa = Adapters::provider('shipping', 'packeta');
$r65oFeed = rtrim((string)(new ReflectionProperty($r65oPacketa, 'pointsDir'))->getValue($r65oPacketa), '/\\') . '/branch-SK.json';
$r65oHad = is_file($r65oFeed);
try {
    if ($r65oHad) rename($r65oFeed, $r65oFeed . '.r65');
    $r65oPoint = ['carrier' => 'packeta', 'service_type' => 'pickup', 'supports_pickup' => 1];
    $r65oParcel = ['carrier' => 'packeta', 'service_type' => 'parcel', 'supports_pickup' => 1];
    $r65oOrder = $r65oManual(['shipping_method' => 'packeta']);
    $r65oDoctor = method_exists(Setup::class, 'pickupFeedCheck') ? Setup::pickupFeedCheck($pdo) : null;
    $r65oCarriers = array_column(ShippingService::calculateRates('SK', 400, 1500, true), 'carrier');
    assert_equals([false, false, true], [in_array('packeta', $r65oCarriers, true), $r65oPacketa->pickupPointsListed('SK'), $r65oCarriers !== []],
        'R65 Packeta: without its stored point feed checkout does not offer Packeta, the other carriers stay (was: the fresh bookshop offered it first and every order ended in "no pick-up points")');
    // A manual order cannot pick the Packeta method that is no longer offered.
    assert_equals([false, 'pickup_point_unavailable', 'pickup_point_unavailable', false, 'checkout.error.shipping_unavailable', 'warn', true], [
        $r65oPacketa->pickupPointsListed('SK'),
        ShippingService::choosePickupPoint($r65oPoint, 'SK', '81101', '')['error'],
        ShippingService::choosePickupPoint($r65oParcel, 'SK', '81101', '')['error'],
        $r65oOrder['ok'], $r65oOrder['error'],
        $r65oDoctor['status'] ?? null, str_contains((string)($r65oDoctor['message'] ?? ''), 'SK'),
    ], 'R65 Packeta: without its stored point feed an order is refused as "no pick-up points" and the doctor warns (was: taken without a point)');
} catch (Throwable $e) { $r65oFail('packeta without feed', $e); } finally {
    if ($r65oHad && is_file($r65oFeed . '.r65')) rename($r65oFeed . '.r65', $r65oFeed);
}
// With the feed stored the rule is the same: Packeta only delivers to its points, so a missing point is still refused
// (was: the parcel rate took the order to the address) — also for a Packeta method without supports_pickup.
try {
    if (!$r65oHad) $r65oPacketa->storePickupPoints('SK', [['id' => '650001', 'name' => 'R65O Bratislava', 'street' => 'Hlavná 2', 'city' => 'Bratislava',
        'zip' => '811 01', 'country' => 'sk', 'status' => ['statusId' => '1'], 'displayFrontend' => '1']]);
    $r65oPointId = (string)(ShippingService::pickupOptions(['carrier' => 'packeta', 'service_type' => 'parcel', 'supports_pickup' => 1], 'SK', '81101')['points'][0]['id'] ?? '');
    $r65oNoPoint = $r65oManual(['shipping_method' => 'packeta']);
    $r65oWithPoint = $r65oManual(['shipping_method' => 'packeta', 'pickup_point' => $r65oPointId]);
    $r65oSnap = json_decode((string)(Orders::byId((int)($r65oWithPoint['order_id'] ?? 0))['shipping_rate_snapshot'] ?? ''), true);
    $r65oDoctor = method_exists(Setup::class, 'pickupFeedCheck') ? Setup::pickupFeedCheck($pdo) : null;
    assert_equals([true, true, true, 'pickup_point_required', 'pickup_point_required', false, 'pickup_point_required', true, $r65oPointId, false], [
        is_file($r65oFeed), $r65oPointId !== '', in_array('packeta', array_column(ShippingService::calculateRates('SK', 400, 1500, true), 'carrier'), true),
        ShippingService::choosePickupPoint(['carrier' => 'packeta', 'service_type' => 'parcel', 'supports_pickup' => 1], 'SK', '81101', '')['error'],
        ShippingService::choosePickupPoint(['carrier' => 'packeta', 'service_type' => 'parcel', 'supports_pickup' => 0], 'SK', '81101', '')['error'],
        $r65oNoPoint['ok'], $r65oNoPoint['error'],
        $r65oWithPoint['ok'], (string)($r65oSnap['pickup_point']['id'] ?? ''),
        str_contains((string)($r65oDoctor['message'] ?? ''), 'no pick-up points for SK'),
    ], 'R65 Packeta: with the feed stored an order without a point is refused as "choose a point" and one with a point is taken (was: taken without a point)');
} catch (Throwable $e) { $r65oFail('packeta with feed', $e); } finally {
    if (!$r65oHad) @unlink($r65oFeed);
}

// 2. VIES answers "invalid": a Slovak IČ DPH on the Slovak shop's order stays, marked unverified and explained; R68: a foreign
//    one too (was: left out, R33).
$pdo->exec("DELETE FROM vat_id_cache WHERE vat_id IN ('SK2065650001', 'DE206565001')");
try {
    $r65oCache = $pdo->prepare("INSERT INTO vat_id_cache (vat_id, country, status, trader_name, checked_at, ttl_seconds) VALUES (?, ?, 'invalid', NULL, ?, 86400)");
    foreach (['SK2065650001' => 'SK', 'DE206565001' => 'DE'] as $r65oId => $r65oCountry) $r65oCache->execute([$r65oId, $r65oCountry, gmdate('Y-m-d H:i:s')]);
    $r65oVat = CheckoutService::vatContext('SK', 'SK2065650001', 'packeta');
    assert_equals(['SK', 'invalid', true], [$r65oVat['seller_country'], $r65oVat['vat_id_status'], $r65oVat['vat_id_of_seller'] ?? null],
        'R65 VIES: the Slovak shop sees VIES call a Slovak IČ DPH invalid, one of its own state');
    $r65oDomestic = $r65oManual(['company' => 'R65 Ops s.r.o.', 'ico' => '20656500', 'vat_id' => 'SK2065650001']);
    $r65oOrderRow = Orders::byId((int)($r65oDomestic['order_id'] ?? 0)) ?? [];
    $r65oBilling = OrderAddress::billing($r65oOrderRow);
    $r65oSnapshot = (new ReflectionMethod(InvoiceService::class, 'customerSnapshot'))->invoke(null, $r65oOrderRow);
    assert_equals([true, 'SK2065650001', '1', true], [$r65oDomestic['ok'], $r65oBilling['ic_dph'] ?? null, $r65oBilling['ic_dph_unverified'] ?? null, $r65oSnapshot['ic_dph_unverified'] ?? null],
        'R65 VIES: a domestic order keeps the buyer\'s IČ DPH VIES calls invalid, printed as not verified in VIES (was: dropped without a word; ' . ($r65oDomestic['error'] ?? 'ok') . ')');
    $r65oForeign = $r65oManual(['company' => 'R65 Ops GmbH', 'vat_id' => 'DE206565001']);
    $r65oForeignBilling = OrderAddress::billing(Orders::byId((int)($r65oForeign['order_id'] ?? 0)) ?? []);
    // R68 (review round 27, low L1): kept as the domestic one, marked not verified in VIES (was: left out without a word, R33).
    assert_equals([true, 'DE206565001', '1'], [$r65oForeign['ok'], $r65oForeignBilling['ic_dph'] ?? null, $r65oForeignBilling['ic_dph_unverified'] ?? null],
        'R65 VIES: a foreign VAT ID VIES calls invalid stays on the invoice address too, marked unverified (R68)');
    $r65oShown = ['context' => ['seller_country' => 'SK'], 'scenario' => ['scenario' => VatService::SCENARIO_DOMESTIC]];
    $r65oWarn = I18n::t('checkout.vat_reason.vat_id_invalid_domestic');
    assert_equals([true, false], [
        str_contains(CheckoutService::residenceView($r65oShown, $r65oVat, ['SK' => 'Slovensko'], '')['vat_reason'], $r65oWarn),
        str_contains(CheckoutService::residenceView($r65oShown, ['vat_id_status' => 'invalid', 'vat_id_of_seller' => false], ['SK' => 'Slovensko'], '')['vat_reason'], $r65oWarn),
    ], 'R65 VIES: the checkout tells the buyer their IČ DPH stays on the order as not verified');
    $r65oMissing = [];
    foreach (['sk', 'cs', 'pl', 'hu', 'de', 'es', 'en'] as $r65oLocale) {
        if (I18n::tIn('checkout.vat_reason.vat_id_invalid_domestic', $r65oLocale) === 'checkout.vat_reason.vat_id_invalid_domestic') $r65oMissing[] = $r65oLocale;
    }
    assert_equals([], $r65oMissing, 'R65 VIES: the warning is translated in every shop language');
} catch (Throwable $e) { $r65oFail('VIES invalid', $e); } finally {
    $pdo->exec("DELETE FROM vat_id_cache WHERE vat_id IN ('SK2065650001', 'DE206565001')");
    $_SESSION['cart'] = [];
}

// 3. The seeded price lists charge cash on delivery once: the carrier's COD surcharge, no second fee of the COD payment
//    method (was 1.20 € + 1.50 € on GLS, 39 + 35 Kč in the Czech store). A fee the merchant saved is kept.
try {
    $r65oDb = new PDO('sqlite:' . test_fixture_path('r65-cod-fee') . '.sqlite');
    $r65oDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    [$r65oActive, $r65oDriver] = [Db::get(), Db::driver()];
    Db::init($r65oDb, 'sqlite');
    try {
        (new Migrator($r65oDb, dirname(TEST_CLI_DIR) . '/migrations', test_fixture_path('r65-cod-fee-lock')))->apply();
        $r65oFees = static fn(): array => $r65oDb->query("SELECT store_id, fixed_fee FROM payment_methods WHERE code = 'cod' ORDER BY store_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $r65oGls = $r65oDb->query("SELECT store_id, MAX(cod_surcharge) FROM shipping_rates WHERE method_code = 'gls' GROUP BY store_id ORDER BY store_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $r65oFresh = $r65oFees();
        $r65oDb->exec("UPDATE payment_methods SET fixed_fee = 120 WHERE store_id = 'default' AND code = 'cod'");
        $r65oDb->exec("UPDATE payment_methods SET fixed_fee = 3900, updated_at = '2026-01-01 10:00:00' WHERE store_id = 'cz' AND code = 'cod'");
        (require dirname(TEST_CLI_DIR) . '/migrations/20261129130000_cod_fee_once.php')->up($r65oDb, true);
        assert_equals([['cz' => 0, 'default' => 0, 'hu' => 0, 'pl' => 0], ['cz' => 3500, 'default' => 150, 'hu' => 59000, 'pl' => 600], ['cz' => 3900, 'default' => 0, 'hu' => 0, 'pl' => 0]],
            [array_map('intval', $r65oFresh), array_map('intval', $r65oGls), array_map('intval', $r65oFees())],
            'R65 COD: a fresh install charges cash on delivery once (the carrier surcharge, no 1.20 € / 39 Kč method fee on top); a fee saved in the admin is kept');
    } finally {
        Db::init($r65oActive, $r65oDriver);
    }
} catch (Throwable $e) { $r65oFail('COD fee', $e); }

// 4. Products CSV: a UTF-8 BOM, the category path and each variant as a row after its product; importing the file back
//    updates the product, does not turn the variant row into a product and keeps the category.
$r65oCsv = static function (callable $write): array {
    $out = fopen('php://memory', 'w+b');
    $write($out);
    rewind($out);
    $raw = (string)stream_get_contents($out);
    fclose($out);
    // R66: ";"-separated (CsvExport::DELIMITER, AuditRound66UxOpsRegression).
    $rows = array_map(static fn(string $line): array => str_getcsv($line, ';', '"', ''), array_values(array_filter(preg_split('/\r?\n/', substr($raw, 3)), 'strlen')));
    return [str_starts_with($raw, "\xEF\xBB\xBF"), $rows ? array_map(static fn(array $row): array => array_combine($rows[0], $row), array_slice($rows, 1)) : [], $raw];
};
try {
    $r65oProduct = (int)$pdo->query("SELECT id FROM products WHERE sku = 'R65O-BOOK'")->fetchColumn();
    $r65oPath = (string)$pdo->query('SELECT path FROM categories WHERE id = ' . (int)$r65oCategory)->fetchColumn();
    $pdo->prepare("INSERT INTO variants (product_id, sku, name, price_delta, stock, sort_order) VALUES (?, 'R65O-BOOK-HB', 'Hardback', 500, 7, 1)")->execute([$r65oProduct]);
    [$r65oBom, $r65oRows, $r65oRaw] = $r65oCsv(static fn($out) => ProductExport::writeCsv($out, 'R65O-BOOK'));
    assert_equals([true, 2, ['R65O-BOOK', $r65oPath, '', ''], ['R65O-BOOK-HB', '20.00', '7', $r65oPath, 'Hardback', 'R65O-BOOK']], [
        $r65oBom, count($r65oRows),
        array_values(array_intersect_key($r65oRows[0] ?? [], array_flip(['sku', 'category', 'variant', 'variant_of']))),
        array_values(array_intersect_key($r65oRows[1] ?? [], array_flip(['sku', 'category', 'variant', 'variant_of', 'price', 'stock']))),
    ], 'R65 CSV: the products export starts with a BOM and lists the category and the variants (was: no BOM, no category, no variants)');
    $r65oFile = test_fixture_path('r65-products') . '.csv';
    file_put_contents($r65oFile, str_replace('R65 Ops Book', 'R65 Ops Book 2', $r65oRaw));
    $r65oImport = Import::csv($r65oFile);
    @unlink($r65oFile);
    $r65oAfter = $pdo->query("SELECT name, category_id FROM products WHERE sku = 'R65O-BOOK'")->fetch(PDO::FETCH_ASSOC);
    // R66: the variant row now updates its variant (AuditRound66UxOpsRegression), so both rows count as imported.
    assert_equals([2, [], 'R65 Ops Book 2', $r65oCategory, 0], [$r65oImport['imported'], $r65oImport['errors'], $r65oAfter['name'], (int)$r65oAfter['category_id'],
        (int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku = 'R65O-BOOK-HB'")->fetchColumn()],
        'R65 CSV: the export imports back: the product is updated, its category kept, the variant row is no new product');
} catch (Throwable $e) { $r65oFail('products CSV', $e); }

// 5. Orders CSV: a BOM, the time in the store's time zone, the invoice number and the VAT by rate.
try {
    $r65oOrderId = (int)($r65oDomestic['order_id'] ?? 0);
    $r65oCreated = (string)$pdo->query('SELECT created_at FROM orders WHERE id = ' . $r65oOrderId)->fetchColumn();
    $pdo->prepare("UPDATE orders SET created_at = '2026-07-01 22:30:00' WHERE id = ?")->execute([$r65oOrderId]);
    $pdo->prepare("INSERT INTO invoices (order_id, store_id, number, issued_at, pdf_path, download_token, type, vat_breakdown) VALUES (?, 'default', 'R65O-2026001', '2026-07-02', 'x.pdf', 'r65o-token', 'invoice', ?)")
        ->execute([$r65oOrderId, json_encode(['23' => ['net' => 1220, 'vat' => 280, 'gross' => 1500]])]);
    $r65oNumber = (string)(Orders::byId($r65oOrderId)['order_number'] ?? '');
    [$r65oBom, $r65oRows] = $r65oCsv(static fn($out) => OrderExport::writeCsv($out, ['q' => $r65oNumber, 'period' => 'all']));
    $r65oLocal = (new DateTimeImmutable('2026-07-01 22:30:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(StoreContext::current()->timezone()))->format('Y-m-d H:i:s');
    // R68 (review round 27, low): amounts with a decimal comma in the ";" export.
    assert_equals([true, $r65oLocal, 'R65O-2026001', '23%: net 12,20 / VAT 2,80'], [$r65oBom, $r65oRows[0]['created_at'] ?? null, $r65oRows[0]['invoice_number'] ?? null, $r65oRows[0]['vat_breakdown'] ?? null],
        'R65 CSV: the orders export has a BOM, the store\'s local time, the invoice number and the VAT breakdown (was: UTC, neither)');
    $pdo->prepare('DELETE FROM invoices WHERE order_id = ?')->execute([$r65oOrderId]);
    [, $r65oRows] = $r65oCsv(static fn($out) => OrderExport::writeCsv($out, ['q' => $r65oNumber, 'period' => 'all']));
    assert_true(($r65oRows[0]['invoice_number'] ?? null) === '' && str_contains((string)($r65oRows[0]['vat_breakdown'] ?? ''), '%: net '),
        'R65 CSV: an order not invoiced yet shows its own VAT breakdown');
} catch (Throwable $e) { $r65oFail('orders CSV', $e); } finally {
    // An old pending order would be expired by later scenarios' sweeps (R7).
    if (isset($r65oCreated)) $pdo->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([$r65oCreated, $r65oOrderId]);
}

// 6. Stock per warehouse: the warehouse page lists its rows; free units move to another warehouse, reserved ones stay.
try {
    $pdo->exec("DELETE FROM warehouses WHERE code = 'r65o-second'");
    $r65oSecond = Warehouse::save(['code' => 'r65o-second', 'name' => 'R65 Second', 'priority' => 0, 'is_dropship' => 0, 'is_default' => 0, 'contact' => '', 'notes' => '']);
    // Its own SKU: 5 units held for an order, so the reservations of the R65O-BOOK orders above stay untouched.
    $pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, 'R65O-MOVE', 'r65o-move', 'R65 Ops Move', 900, 45, 'active')")
        ->execute([$r65oCategory ?: null]);
    $pdo->prepare("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, reserved) VALUES ('default', ?, 'R65O-MOVE', 50, 5)")->execute([$r65oWarehouse]);
    $r65oBefore = Warehouse::totalAvailable('R65O-MOVE');
    Warehouse::transfer($r65oWarehouse, $r65oSecond, 'R65O-MOVE', 30);
    $r65oRefused = null;
    try { Warehouse::transfer($r65oWarehouse, $r65oSecond, 'R65O-MOVE', 16); } catch (RuntimeException $e) { $r65oRefused = $e->getMessage(); }
    $r65oBy = array_column(Warehouse::stockBySku('R65O-MOVE'), null, 'code');
    $r65oMoves = $pdo->query("SELECT movement_type, quantity_delta FROM stock_movements WHERE sku = 'R65O-MOVE' AND reference_type = 'warehouse_transfer' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    assert_equals([[20, 5], [30, 0], $r65oBefore, true, [['transfer_out', '-30'], ['transfer_in', '30']]], [
        [(int)($r65oBy[(string)Warehouse::byId($r65oWarehouse)['code']]['qty'] ?? -1), (int)($r65oBy[(string)Warehouse::byId($r65oWarehouse)['code']]['reserved'] ?? -1)],
        [(int)($r65oBy['r65o-second']['qty'] ?? -1), (int)($r65oBy['r65o-second']['reserved'] ?? -1)],
        Warehouse::totalAvailable('R65O-MOVE'), $r65oRefused !== null,
        array_map(static fn(array $m): array => [$m[0], (string)$m[1]], $r65oMoves),
    ], 'R65 warehouses: free units move between warehouses with a ledger entry each way, never the reserved ones (was: no transfer)');
    $r65oPage = Warehouse::stockPage($r65oSecond, 'R65O', 1);
    assert_equals([1, 'R65O-MOVE', 'R65 Ops Move', 30], [$r65oPage['total'], $r65oPage['rows'][0]['sku'] ?? null, $r65oPage['rows'][0]['name'] ?? null, (int)($r65oPage['rows'][0]['qty'] ?? 0)],
        'R65 warehouses: a warehouse lists its own stock rows with the product name');
} catch (Throwable $e) { $r65oFail('warehouse transfer', $e); } finally {
    $pdo->exec("UPDATE warehouse_stock SET reserved = 0 WHERE sku = 'R65O-MOVE'");
    if (!empty($r65oSecond)) Warehouse::delete($r65oSecond);
}

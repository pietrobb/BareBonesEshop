<?php
$pdo ??= test_commerce_fixture();

// R76 (review round 34, lows 8-13).
echo "\n--- Audit round 76: lows ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r76lFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R76 low {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r76lCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r76l-wh', 'R76L', -76, 0)");
$r76lWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r76l-wh'")->fetchColumn();

try {
    // --- Low 8: HUF cash on delivery, A 333,33 Ft x3 shipped one unit per parcel. Each parcel's goods rounded alone to whole
    // forints collected 333 Ft x3 = 999 Ft while the documents charge the line's 999,99 Ft rounded: 1 000 Ft. Rounded
    // cumulatively (cod_i = round(cum_i) - round(cum_i-1)) the parcels collect 333 + 334 + 333 = 1 000 Ft.
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (97681, 'default', {$r76lCategory}, 'R76L-H', 'r76l-h', 'simple', 'R76L H', 33333, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r76lWh, 'R76L-H', 100, 'count', 'test', 'r76l-opening-h');
    $r76lHuf = Orders::create([['product_id' => 97681, 'variant_id' => null, 'sku' => 'R76L-H', 'name' => 'R76L-H', 'qty' => 3, 'price' => 33333, 'attrs' => []]],
        ['name' => 'R76L', 'email' => 'r76l-huf@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $r76lContext = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
    $r76lVat = Cart::applyVat(['items' => [['product_id' => 97681, 'variant_id' => null, 'sku' => 'R76L-H', 'price' => 33333, 'qty' => 3, 'total' => 99999, 'available' => true,
        'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'huf', 'price_formatted' => '', 'total_formatted' => '']],
        'subtotal' => 99999, 'currency' => 'huf'], $r76lContext)['items'];
    $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = 'cod', payment_method_snapshot = ?, vat_scenario = 'domestic', financial_snapshot = ?, total = ?, currency = 'huf' WHERE id = ?")
        ->execute([json_encode(['code' => 'cod', 'service_type' => 'cod']),
            json_encode(VatService::buildSnapshot($r76lVat, $r76lContext, ['currency' => 'huf', 'effective_date' => ShopTime::date('Y-m-d')])), 100000, $r76lHuf]);
    $r76lCods = [];
    for ($r76lN = 1; $r76lN <= 3; $r76lN++) {
        $r76lItem = Orders::items($r76lHuf)[0];
        $r76lParcel = Fulfillment::createShipment($r76lHuf, $r76lWh, [['order_item_id' => (int)$r76lItem['id'], 'sku' => 'R76L-H', 'quantity' => 1]], 'r76l-huf-' . $r76lN);
        Fulfillment::ship($r76lParcel, 'gls', 'R76LH' . $r76lParcel);
        $r76lCods[] = ShippingService::parcelCodAmount(Orders::byId($r76lHuf), $r76lParcel);
        $pdo->prepare('UPDATE shipments SET cod_amount = ? WHERE id = ?')->execute([end($r76lCods), $r76lParcel]);
    }
    assert_equals([33300, 33400, 33300], $r76lCods,
        'R76 low 8: HUF parcels collect their goods rounded cumulatively, 333 + 334 + 333 = 1 000 Ft like the documents (was: 333 Ft each, 999 Ft)');
} catch (Throwable $e) {
    $r76lFail('8', $e);
}

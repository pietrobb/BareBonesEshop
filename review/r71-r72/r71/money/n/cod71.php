<?php
// R71: COD fee/surcharge at checkout: below/above free-shipping threshold, coupon SHIPFREE; quote (paymentPreview) vs charged.
require __DIR__ . '/lib50.php';
$driver = $argv[1] ?? 'sqlite';
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/cod71.db' : 'bbe_r71_money_' . basename(__DIR__) . '_cod', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]); $BK = r50_product($db, 'default', 'BK', 1590, 'eur', [$wh => 1000], 'simple', 'deny', 'books');
foreach ([[[$A, 1]], [[$A, 3]], [[$BK, 1]]] as $lines) foreach (['gls'] as $m) foreach ([null, 'SHIPFREE'] as $cp) {
    $_SESSION = []; foreach ($lines as $l) Cart::add($l[0], null, $l[1]); $cart = Cart::enriched();
    $in = ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => $m] + ($cp ? ['coupon_code' => $cp] : []);
    $rates = ShippingService::calculateRates('SK', 400 * array_sum(array_column($lines, 1)), (int)$cart['subtotal'], true);
    $gl = array_values(array_filter($rates, fn($r) => ($r['method_code'] ?? '') === $m))[0] ?? null;
    $r = r36_checkout($lines, $in); $o = !empty($r['order_id']) ? Orders::byId((int)$r['order_id']) : null;
    $s = $o ? json_decode((string)$o['financial_snapshot'], true) : [];
    echo json_encode(array_map(fn($l) => $l[1], $lines)), " $m ", $cp ?? '-', " rate(cod)=", json_encode($gl ? array_intersect_key($gl, ['price'=>1,'base_price'=>1,'cod_surcharge'=>1]) : null),
        " -> ", $o ? "total={$o['total']} ship={$o['shipping_cost']} fee={$o['payment_fee']} comps=" . implode(' ', array_map(fn($c) => $c['type'] . ':' . $c['gross'] . '@' . $c['rate_basis_points'], $s['components'] ?? [])) : json_encode($r), "\n";
}

<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/oss_est.db', true);
r36_store('default');
foreach (['SK', 'HU', 'CZ', 'AT', 'PL'] as $c) foreach (['standard', 'books', 'medicines', 'food'] as $cl) foreach ([false, true] as $dig) {
    $gross = 10000;
    $net = OssThreshold::saleNet([['gross' => $gross, 'vat_class' => $cl, 'digital' => $dig]], true, true, $c);
    $rate = VatService::rate($c, $dig ? VatService::digitalCategory($cl) : $cl);
    $items = [['product_id' => 1, 'sku' => 'X', 'qty' => 1, 'price' => $gross, 'total' => $gross, 'product_type' => $dig ? 'digital' : 'simple', 'vat_class' => $cl, 'currency' => 'eur', 'available' => true]];
    $ctx = ['seller_country' => $c, 'customer_country' => $c];
    try { $items2 = Cart::applyVat(['items' => $items, 'subtotal' => $gross, 'currency' => 'eur'], $ctx)['items'];
    $snap = VatService::buildSnapshot($items2, $ctx, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
    $snet = $snap['totals']['net']; $sr = $snap['components'][0]['rate_basis_points'] / 100; } catch (Throwable $e) { $snet = 'E:' . $e->getMessage(); $sr = '?'; }
    printf("%s %-9s %-5s saleNet=%5d (rate %s) snapshot net=%s (rate %s) %s\n", $c, $cl, $dig ? 'dig' : 'phys', $net, $rate, $snet, $sr, $net == $snet ? 'OK' : '<<<');
}

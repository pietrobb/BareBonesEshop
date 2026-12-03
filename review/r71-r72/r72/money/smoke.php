<?php
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, true);
r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'A1', 1999, 'eur', [$wh => 100]);
r36_payment($db, 'default', 'r36pay', ['SK','AT','DE','CZ']);
$r = r36_checkout([[$p, 3]], ['country' => 'SK', 'coupon_code' => 'PCT15', 'shipping_method' => 'gls', 'payment_method' => 'card']);
print_r($r);
$o = Orders::byId($r['order_id']);
print_r(array_intersect_key($o, array_flip(['subtotal','discount_amount','shipping_cost','total','vat_total','net_total','payment_fee','status','payment_status'])));

<?php
require __DIR__ . '/pv.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, true);
r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'A1', 1999, 'eur', [$wh => 100]);
$_SESSION = [];
Cart::add($p, null, 3);
$post = ['name' => 'X Y', 'email' => 'x@example.test', 'phone' => '+421900000000', 'street' => 'S 1', 'city' => 'C', 'zip' => '81101', 'country' => 'SK', 'shipping_method' => 'gls', 'payment' => 'card', 'coupon_code' => 'PCT15'];
[$q, $html] = r72_preview($post);
var_dump($q);
if ($q === null) echo substr(strip_tags($html), 0, 2000);

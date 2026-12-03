<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/q71b.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]);
foreach (['gls', 'packeta', 'pickup', 'packeta_home'] as $m) foreach (['card', 'cod', 'bank_transfer'] as $p) { $r = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => $p, 'shipping_method' => $m]); echo "$m/$p: ", empty($r['order_id']) ? ($r['error_code'] ?? json_encode($r)) : 'ok', "\n"; }
foreach (ShippingService::calculateRates('SK', 400, 2990, false) as $r) echo $r['method_code'], ' ', $r['price'], "\n";

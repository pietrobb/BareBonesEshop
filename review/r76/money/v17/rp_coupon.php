<?php
// R72: a one-use coupon comes back when the rest of a part-shipped order is cancelled (the shipped goods keep its discount).
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
r36_store('default'); r50_set_pricing(); // ONCE: 7.00 EUR off, max_uses 1
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$r = r36_checkout([[$A, 1], [$B, 1]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'pickup', 'coupon_code' => 'ONCE', 'email' => 'one@example.test']);
$oid = (int)$r['order_id'];
$o = Orders::byId($oid);
echo "order #1 total={$o['total']} discount={$o['discount_amount']} coupon uses=" . $db->query("SELECT COUNT(*) FROM coupon_uses")->fetchColumn() . "\n";
PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'transfer', 'admin'); r50_drain($log);
$items = Orders::items($oid);
$sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$items[0]['id'], 'sku' => 'A', 'quantity' => 1]], 'shp-' . $oid);
Fulfillment::ship($sid, 'gls', 'T1');
OrderWorkflow::transition($oid, 'cancelled', 'B out of stock'); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo "after part-shipment + cancel: status={$o['status']} payment={$o['payment_status']} coupon uses=" . $db->query("SELECT COUNT(*) FROM coupon_uses")->fetchColumn()
  . " counter=" . json_encode($db->query("SELECT subject, uses FROM coupon_usage_counters WHERE coupon_code='ONCE'")->fetchAll()) . "\n";
foreach ($db->query("SELECT status, amount FROM payment_transactions WHERE order_id=$oid ORDER BY id")->fetchAll() as $t) echo "  tx " . json_encode($t) . "\n";
foreach ($db->query("SELECT type, total_gross, vat_breakdown FROM invoices WHERE order_id=$oid ORDER BY id")->fetchAll() as $d) echo "  doc " . json_encode($d) . "\n";
$r2 = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'pickup', 'coupon_code' => 'ONCE', 'email' => 'other@example.test']);
echo "second order with ONCE (max_uses 1): " . json_encode(array_intersect_key($r2, array_flip(['success', 'total', 'error_code']))) . "\n";
foreach ($log as $l) echo "LOG $l\n";

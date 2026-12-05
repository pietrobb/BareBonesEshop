<?php
// R73: part shipped, rest (backordered) cancelled — stock, reservations, backorders, UNCHARGED and credit note.
require __DIR__ . '/lib73.php';
require __DIR__ . '/check50.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db); $log = [];
$A = r50_product($db, 'default', 'BO', 1990, 'eur', [$wh => 1], 'simple', 'backorder');
$c = r73_company($db, 'bo');
$r = r73_order_as($c, [[$A, 3]], 'invoice'); $oid = (int)$r['order_id'];
echo "order: " . json_encode(array_intersect_key($r, array_flip(['success', 'total', 'error_code']))) . " item=" . json_encode($db->query("SELECT quantity, reserved_qty, backordered_qty FROM order_items WHERE order_id=$oid")->fetch()) . "\n";
OrderWorkflow::transition($oid, 'processing', 'a'); r50_drain($log, 200, true);
r73_ship($oid, $wh, [0 => 1]);
$r2 = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup']); // waits for the same stock
OrderWorkflow::transition($oid, 'cancelled', 'rest not coming'); r50_drain($log, 200, true);
Warehouse::adjustStock($wh, 'BO', 5, 'receipt', 'r73', 'rcpt-1'); r50_drain($log, 200, true);
echo r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n stock: " . json_encode($db->query("SELECT qty, reserved FROM warehouse_stock WHERE sku='BO'")->fetch()) . " other order item=" . json_encode($db->query("SELECT reserved_qty, backordered_qty FROM order_items WHERE order_id=" . (int)($r2['order_id'] ?? 0))->fetch()) . "\n";
echo "exposure=" . Customers::companyOpenTotal((int)Customers::commerceProfile($c)['company_id']) . "\n";
echo "r50_check: " . json_encode(array_values(array_filter(r50_check($db), fn($x) => !str_starts_with($x, 'COUPON')))) . "\n";
foreach ($log as $l) echo "LOG $l\n";

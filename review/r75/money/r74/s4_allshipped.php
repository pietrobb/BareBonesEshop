<?php
// R73: every parcel of an unpaid order (invoice purchase / COD) left, the order is still 'processing' and gets cancelled.
// What is owed, credited and counted afterwards? php s4_allshipped.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$c = r73_company($db, 'all');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
r73_ship($oid, $wh, [0 => 2]); r73_ship($oid, $wh, [1 => 2]);
$o = Orders::byId($oid);
echo "both parcels shipped: status={$o['status']} allowed=" . json_encode(OrderWorkflow::allowedFor($o)) . " adminRejection(cancel)=" . json_encode(OrderWorkflow::adminRejection($o, 'cancelled', true, false)) . " unshippedGross=" . json_encode(Fulfillment::unshippedGross($oid)) . "\n";
try { OrderWorkflow::transition($oid, 'cancelled', 'cancel after all shipped'); r50_drain($log, 200, true); echo "cancelled\n"; } catch (Throwable $e) { echo "cancel EXC " . $e->getMessage() . "\n"; }
echo r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n exposure=" . Customers::companyOpenTotal((int)Customers::commerceProfile($c)['company_id']) . "\n";
$o = Orders::byId($oid);
echo "shortfall if company pays 14000: " . PaymentService::adminPaymentShortfall($o, 'paid', 14000) . "\n";
$flag = PaymentService::recordAdminPayment($o, 'paid', 14000, 'bank', 'admin'); r50_drain($log, 200, true);
echo "recordAdminPayment(14000) flagged-refund=" . json_encode($flag) . " " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n";
SalesDaily::refreshAll();
echo "revenue: " . json_encode(SalesReport::totals('default', SalesReport::sinceUtc(7))) . "\n";
foreach ($log as $l) echo "LOG $l\n";

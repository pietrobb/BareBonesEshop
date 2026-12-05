<?php
// R76 R1: cash on delivery, line C x3 in two parcels (1 + 1) and the rest (1) cancelled, registered customer.
// Parcel 2 is refused at the door; the customer opens a return of that refused C from the account (the only way a
// refused parcel's goods get credited in the product: the admin cannot open a return). Parcel 1 (the other C) is
// delivered and paid at the door BEFORE the refused parcel is back and credited. At the credit,
// ManualRefundPayout::unpaidQuantities() takes "the customer's return = goods received = delivered first", decided
// from the parcels delivered NOW, so the refused C is paid out to the customer (8.99 EUR never paid), the order still
// owes the refused C, and the carrier's remittance of the 8.99 EUR collected at the door is refused (shortfall).
// Found by prop76 (seed 3, CLASSIFY). php r1_chrono.php sqlite|mysql <target> [late]
//   "late": the return is opened after parcel 1 was delivered (customer refuses the C of parcel 2 and keeps the other)
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$late = ($argv[3] ?? '') === 'late';
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$C = r50_product($db, 'default', 'C', 1000, 'eur', [$wh => 100]);
$log = [];
$db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id) VALUES ('r1@example.test', 'x', 'Reg', 'active', '2026-01-01 00:00:00', 'default')")->execute();
$cust = (int)$db->lastInsertId();
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$oid = (int)r73_order_as($cust, [[$C, 3]], 'cod', ['shipping_method' => 'gls'])['order_id'];
$it = Orders::items($oid);
$ship = function (string $tag) use ($oid, $wh, $it, &$log) {
    $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'C', 'quantity' => 1]], $tag . '-' . $oid);
    Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
    return $sid;
};
$trackTo = function (int $sid, string $st) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], $st, $st . '-' . $sid)); };
$s1 = $ship('P1'); $s2 = $ship('P2');
OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
echo "parcels COD: " . json_encode($db->query("SELECT id, cod_amount FROM shipments WHERE order_id=$oid")->fetchAll()) . "\n";
echo "parcel 2 refused: " . $trackTo($s2, 'failed') . "\n";
$open = function () use ($oid, $cust, $it) {
    $o = Orders::byId($oid);
    [$ok, $rma, $err] = Rma::create($oid, $cust, 'refused parcel', [(int)$it[0]['id'] => 1], ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : '');
    echo "customer opens the return of the refused C: " . json_encode([$ok, $err]) . "\n";
    return (int)$rma;
};
if (!$late) $rma = $open();
echo "parcel 1 delivered (paid at the door): " . $trackTo($s1, 'delivered') . "\n"; r50_drain($log, 200, true);
if ($late) $rma = $open();
Rma::setStatus($rma, 'approved'); Rma::receive($rma, [(int)Rma::items($rma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'rc' . $rma); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo "credit: unpaidQuantities=" . json_encode(ManualRefundPayout::unpaidQuantities($o, InvoiceService::creditableQuantities($rma))) . "\n";
$cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], $rma, InvoiceService::creditableQuantities($rma), 'admin-credit-' . $rma . '-0', false, false); r50_drain($log, 200, true);
echo "refused C credited " . (-(int)$cn['total_gross']) . "; message: " . ManualRefundPayout::rmaCreditMessage(Orders::byId($oid), $rma, $cn) . "\n";
echo "order_refunds " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
$o = Orders::byId($oid);
$door = (int)$db->query("SELECT SUM(cod_amount) FROM shipments WHERE order_id=$oid AND tracking_status='delivered'")->fetchColumn();
echo "now: " . r73_state($db, $oid) . " debt=" . PaymentService::debt($o) . " door_cash=$door\n";
echo "carrier remits the $door collected at the door: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', $door);
try { echo " flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', $door, 'COD remittance', 'admin')); } catch (Throwable $e) { echo " REFUSED: " . $e->getMessage(); }
r50_drain($log, 200, true);
$row = $db->query("SELECT id FROM order_refunds WHERE order_id=$oid AND status='pending' LIMIT 1")->fetch();
if ($row) { ManualRefundPayout::setIbanByAdmin($oid, $rma, 'SK6807200002891987426353', 'admin'); echo "\nadmin confirms the payout: " . json_encode(ManualRefundPayout::confirm($oid, (int)$row['id'], 'admin', 'sent')); r50_drain($log, 200, true); }
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$paid = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
$out = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
echo "\nend: " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n";
echo " => customer paid $door at the door and kept the C of parcel 1; the shop paid back $out; ledger received $paid; documents "
    . $sum("SELECT SUM(total_gross) FROM invoices WHERE order_id=$oid AND status='issued'") . "\n";
foreach ($log as $l) if (str_starts_with($l, 'JOBFAIL')) echo "LOG " . substr($l, 0, 300) . "\n";

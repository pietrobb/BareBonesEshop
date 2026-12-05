<?php
// R75 N1: cash on delivery in two parcels, parcel 1 (A x2, 80 EUR) delivered and paid at the door, parcel 2 (B x1, 30 EUR)
// shipped, the rest (B x1) cancelled; the customer REFUSES parcel 2 at the door (never paid), it comes back and the admin
// receives it through a return and credits it. Since 15de824/92d5736 creditLowersDebt() is false as soon as any parcel's COD
// was collected, so the 30 EUR of goods never paid for await a PAYOUT to the customer, the order still "owes" those 30 EUR, and
// the carrier's 80 EUR remittance cannot be recorded (shortfall 30). Baseline: the credit lowered the debt, 80 booked.
// php n1_cod_refused.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
$it = Orders::items($oid);
$ship = function (array $lines, string $tag) use ($oid, $wh, &$log) {
    $sid = Fulfillment::createShipment($oid, $wh, $lines, $tag . '-' . $oid);
    Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
    return $sid;
};
$trackTo = function (int $sid, string $st) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], $st, $st . '-' . $sid)); };
$s1 = $ship([['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'P1');
$s2 = $ship([['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 1]], 'P2');
echo "parcels COD: " . json_encode($db->query("SELECT id, cod_amount FROM shipments WHERE order_id=$oid")->fetchAll()) . "\n";
echo "parcel 1 delivered (80 paid at the door): " . $trackTo($s1, 'delivered') . "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
echo "parcel 2 refused at the door: " . $trackTo($s2, 'failed') . "\n";
$o = Orders::byId($oid);
echo "after cancel: " . r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n";
$pays = ManualRefundPayout::paysOutMoney($o);
echo "return of the refused B x1: paysOutMoney=" . json_encode($pays) . " creditLowersDebt=" . json_encode(ManualRefundPayout::creditLowersDebt($o)) . "\n";
[$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$it[1]['id'] => 1], $pays ? 'SK6807200002891987426353' : '');
echo "rma ok=" . json_encode($ok) . " $err\n";
Rma::setStatus((int)$rma, 'approved'); Rma::receive((int)$rma, [(int)Rma::items((int)$rma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'rc' . $rma); r50_drain($log, 200, true);
$cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'cr-' . $rma, false, false); r50_drain($log, 200, true);
echo "refused B credited " . (-(int)$cn['total_gross']) . "; order_refunds " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
$o = Orders::byId($oid);
echo "now: " . r73_state($db, $oid) . (method_exists('PaymentService', 'debt') ? ' debt=' . PaymentService::debt($o) : '') . "\n";
echo "carrier remits 80 (all it collected); admin records 8000: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', 8000);
try { echo " flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 8000, 'COD remittance parcel 1', 'admin')); } catch (Throwable $e) { echo " REFUSED: " . $e->getMessage(); }
r50_drain($log, 200, true);
echo "\nend: " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
echo " => money in 8000; documents " . (int)$db->query("SELECT SUM(total_gross) FROM invoices WHERE order_id=$oid AND status='issued'")->fetchColumn() . "; payout owed to customer " . (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchColumn() . "\n";
$row = $db->query("SELECT id, rma_id FROM order_refunds WHERE order_id=$oid AND status='pending' LIMIT 1")->fetch();
if ($row) { echo "admin confirms the payout of the pending refund " . json_encode(ManualRefundPayout::confirm($oid, (int)$row['id'], 'admin', 'sent by transfer')) . "\n"; r50_drain($log, 200, true);
    echo " final refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . " tx: " . r73_tx($db, $oid) . "\n"; }
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

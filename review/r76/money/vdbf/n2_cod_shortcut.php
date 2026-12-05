<?php
// R75 N2: COD two parcels, rest cancelled; parcel 2 refused and credited BEFORE parcel 1 is delivered (credit set against
// the debt), then parcel 1 delivered: debt() = 0 with 80 EUR at the door. adminPaymentShortfall() returns 0 for a cancelled
// order owing 0 (meant for an order cancelled whole), so the carrier's remittance of 79 EUR (fee deducted) is accepted, but
// recordAdminPayment() books max(79, 0 + 80) = 80 EUR: the ledger records money the admin did not enter.
// php n2_cod_shortcut.php sqlite|mysql <target>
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
echo "parcel 1 delivered (80 paid at the door): " . $trackTo($s1, 'delivered') . "\n";
$o = Orders::byId($oid);
echo "now: " . r73_state($db, $oid) . (method_exists('PaymentService', 'debt') ? ' debt=' . PaymentService::debt($o) : '') . "\n";
echo "carrier remits 79 (80 collected less its 1 EUR fee); admin records 7900: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', 7900);
try { echo " flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 7900, 'COD remittance parcel 1 less fee', 'admin')); } catch (Throwable $e) { echo " REFUSED: " . $e->getMessage(); }
r50_drain($log, 200, true);
echo "\nend: " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
echo " => money in 8000; documents " . (int)$db->query("SELECT SUM(total_gross) FROM invoices WHERE order_id=$oid AND status='issued'")->fetchColumn() . "; payout owed to customer " . (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchColumn() . "\n";
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

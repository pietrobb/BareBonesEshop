<?php
// R74: cash on delivery, parcel 1 (A x2) shipped and DELIVERED (carrier collected its COD) before the merchant cancels the
// rest: the collected money is never recorded (collectCodAfterCancel() runs only on a delivery event after the
// cancellation), the customer's return is set against a "debt" already paid at the door (no IBAN asked), and the carrier's
// remittance recorded afterwards is flagged as money on a cancelled order. Contrast: delivery after the cancellation.
// php c1_cod_before.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
foreach (['delivered BEFORE cancel' => true, 'delivered AFTER cancel' => false] as $label => $before) {
    echo "== COD, A x2 shipped, $label\n";
    $r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
    $it = Orders::items($oid);
    $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'c1-' . $oid);
    Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', 'C1T' . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
    $deliver = function () use ($db, $sid, $track, $oid) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'c1-' . $oid)); };
    if ($before) echo "  carrier: parcel delivered, COD " . $db->query("SELECT cod_amount FROM shipments WHERE id=$sid")->fetchColumn() . " collected -> " . $deliver() . "\n";
    OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
    if (!$before) echo "  carrier: parcel delivered -> " . $deliver() . "\n";
    r50_drain($log, 200, true);
    $o = Orders::byId($oid);
    echo "  " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n";
    echo "  customer's return of A x2: paysOutMoney (IBAN asked)=" . json_encode(ManualRefundPayout::paysOutMoney($o)) . " creditLowersDebt=" . json_encode(ManualRefundPayout::creditLowersDebt($o)) . "\n";
    [$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$it[0]['id'] => 2], ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : '');
    Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => 2, 'disposition' => 'restock'];
    Rma::receive((int)$rma, $dec, 'rc' . $rma); r50_drain($log, 200, true);
    $cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'c1-cr-' . $rma, false, false); r50_drain($log, 200, true);
    echo "  credited " . (-(int)$cn['total_gross']) . "; order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
    $o = Orders::byId($oid);
    if ($before) {
        echo "  the carrier remits the 8000 it collected; admin records it: flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 8000, 'COD remittance', 'admin')) . "\n";
        r50_drain($log, 200, true);
    }
    echo "  end: " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  incidents: " . json_encode($db->query("SELECT code FROM operational_incidents ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)) . "\n";
    $db->exec("DELETE FROM operational_incidents");
}
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

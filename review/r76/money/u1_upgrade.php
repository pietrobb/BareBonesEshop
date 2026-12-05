<?php
// R75 U1: orders in flight at the upgrade dbf58e8 -> 17a8ce6. Phase "old" runs with the baseline tree (bl/), phase "new"
// with the fixed tree, on the same database. At dbf58e8 the cash a delivered COD parcel collected before the rest was
// cancelled stayed unbooked and a return of those goods was set against the "debt" (order_refunds 'unpaid-invoice', no
// payout). After the upgrade debt() takes the door cash off as well, so that credit is counted twice: the remittance
// recorded by hand / the last parcel's delivery books the full door cash and the customer's return is never paid back.
// (cd bl && php u1_upgrade.php old sqlite /abs/db) ; php u1_upgrade.php new sqlite /abs/db     (or mysql <db>)
require __DIR__ . '/lib73.php';
[, $phase, $driver, $target] = $argv;
$db = r73_boot($driver, $target, [], $phase === 'old');
$ids = $target . '.u1.json';
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$deliver = function (int $sid) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'u1d-' . $sid)); };
$state = function (int $oid) use ($db, $sum) {
    $o = Orders::byId($oid);
    $paid = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $door = $sum("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped' AND tracking_status='delivered'");
    $out = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
    $docs = $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
    return "status={$o['status']}/{$o['payment_status']} ledger_paid=$paid door_cash=$door payouts=$out docs=$docs refundable=" . PaymentService::refundableBalance($oid)
        . " owedAfterCancel=" . PaymentService::owedAfterCancel($o) . "\n    tx: " . r73_tx($db, $oid) . "\n    refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll());
};
if ($phase === 'old') {
    $wh = r73_wh($db);
    $A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
    $B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
    $ship = function (int $oid, array $lines, string $tag) use ($wh, &$log) {
        $sid = Fulfillment::createShipment($oid, $wh, $lines, $tag . '-' . $oid);
        Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
        return $sid;
    };
    $return = function (int $oid, int $itemId, int $q) use (&$log) {
        $o = Orders::byId($oid);
        [$ok, $rma, $err] = Rma::create($oid, null, 'return', [$itemId => $q], ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : '');
        Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rma, $dec, 'rc' . $rma); r50_drain($log, 200, true);
        $cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'cr-' . $rma, false, false); r50_drain($log, 200, true);
        return -(int)$cn['total_gross'];
    };
    $out = [];
    // U1: one parcel (A x2) delivered and paid at the door, then the rest cancelled; the customer returns A x2.
    $oid = (int)r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls'])['order_id'];
    $it = Orders::items($oid);
    $s = $ship($oid, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'U1');
    $deliver($s); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    echo "U1 (old code) A x2 returned, credited " . $return($oid, (int)$it[0]['id'], 2) . "\n  " . $state($oid) . "\n";
    $out['u1'] = $oid;
    // U2: two parcels, the first (A x2) delivered, the second (B x1) on its way, rest cancelled; one A returned.
    $oid = (int)r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls'])['order_id'];
    $it = Orders::items($oid);
    $s1 = $ship($oid, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'U2a');
    $s2 = $ship($oid, [['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 1]], 'U2b');
    $deliver($s1); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    echo "U2 (old code) one A returned, credited " . $return($oid, (int)$it[0]['id'], 1) . "\n  " . $state($oid) . "\n";
    $out['u2'] = $oid; $out['u2s2'] = $s2;
    file_put_contents($ids, json_encode($out));
} else {
    $set = json_decode((string)file_get_contents($ids), true);
    $oid = $set['u1']; $o = Orders::byId($oid);
    echo "U1 (new code) before: " . $state($oid) . "\n";
    echo "  the carrier remits the 8000 collected at the door; admin records it: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', 8000);
    try { echo " flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 8000, 'COD remittance', 'admin')); } catch (Throwable $e) { echo ' REFUSED ' . $e->getMessage(); }
    r50_drain($log, 200, true);
    echo "\n  after: " . $state($oid) . "\n";
    $oid = $set['u2'];
    echo "U2 (new code) before: " . $state($oid) . "\n";
    echo "  parcel 2 delivered: " . $deliver($set['u2s2']) . "\n"; r50_drain($log, 200, true);
    echo "  after: " . $state($oid) . "\n";
    echo "  (held = ledger_paid - payouts must equal docs; the customer paid door_cash and returned goods worth the credit)\n";
}
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

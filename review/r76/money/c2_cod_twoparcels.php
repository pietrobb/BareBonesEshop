<?php
// R74: cash on delivery in two parcels: parcel 1 (A x2) delivered and paid at the door, parcel 2 (B x1) on its way; the
// rest (B x1) cancelled; the customer returns one A (credited against the "debt"); parcel 2 is delivered: the carrier
// collected both parcels' COD, collectCodAfterCancel() records only owedAfterCancel() (net of the credit).
// php c2_cod_twoparcels.php sqlite|mysql <target>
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
$deliver = function (int $sid) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'd-' . $sid)); };
$s1 = $ship([['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'P1');
$s2 = $ship([['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 1]], 'P2');
echo "parcels COD: " . json_encode($db->query("SELECT id, cod_amount FROM shipments WHERE order_id=$oid")->fetchAll()) . "\n";
echo "parcel 1 delivered (cash paid at the door): " . $deliver($s1) . "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
echo "after cancel: " . r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n";
$o = Orders::byId($oid); echo 'paysOut=' . json_encode(ManualRefundPayout::paysOutMoney($o)) . ' debt=' . PaymentService::debt($o) . "\n"; [$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$it[0]['id'] => 1], ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : ''); echo "rma $err\n";
Rma::setStatus((int)$rma, 'approved'); Rma::receive((int)$rma, [(int)Rma::items((int)$rma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'rc' . $rma); r50_drain($log, 200, true);
$cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'cr-' . $rma, false, false); r50_drain($log, 200, true);
echo "one A returned: credited " . (-(int)$cn['total_gross']) . " refunds " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
echo "parcel 2 delivered: " . $deliver($s2) . "\n";
echo "end: " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n carrier remits " . $db->query("SELECT SUM(cod_amount) FROM shipments WHERE order_id=$oid AND status='shipped'")->fetchColumn() . "\n";
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

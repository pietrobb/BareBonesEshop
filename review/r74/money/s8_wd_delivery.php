<?php
// R73 (for decision, R71 #14 neighbour): the consumer withdraws from every delivered unit of a part-shipped order whose rest the
// shop cancelled. Is the delivery cost credited (art. 13(1))? Compared with the same order fully delivered and fully withdrawn.
// php s8_wd_delivery.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db); $log = [];
$A = r50_product($db, 'default', 'A', 1000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 800, 'eur', [$wh => 100]);
$run = function (bool $cancelRest) use ($db, $wh, $A, $B, &$log) {
    $r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'gls']);
    $oid = (int)$r['order_id']; $o = Orders::byId($oid); $GLOBALS['captured'][$oid] = (int)$o['total'];
    r73_pay_webhook($oid, (int)$o['total']); r50_drain($log, 200, true);
    if ($cancelRest) { $sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid); OrderWorkflow::transition($oid, 'cancelled', 'B out of stock'); }
    else { OrderWorkflow::transition($oid, 'shipped', 's'); $db->exec("UPDATE shipments SET tracking_status='delivered', delivered_at=" . Db::now() . " WHERE order_id=$oid"); OrderWorkflow::transition($oid, 'delivered', 'd'); }
    r50_drain($log, 200, true);
    $o = Orders::byId($oid); $items = Orders::items($oid);
    $lines = $cancelRest ? [(int)$items[0]['id'] => 2] : [(int)$items[0]['id'] => 2, (int)$items[1]['id'] => 2];
    $w = Withdrawal::submit($o, 'Jana', array_keys($lines), '', null, $lines);
    [$ok, $rma, $err] = Rma::create($oid, null, 'withdrawal', $lines);
    Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$rma, $dec, 'rc' . $rma); r50_drain($log, 200, true);
    $src = InvoiceService::byOrderId($oid); $cn = InvoiceService::credit((int)$src['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'wd-' . $rma); r50_drain($log, 200, true);
    $shipLine = (int)$db->query("SELECT COALESCE(SUM(gross),0) FROM credit_note_items WHERE order_item_id = -$oid")->fetchColumn();
    $o = Orders::byId($oid);
    echo ($cancelRest ? "part shipped, rest cancelled" : "all delivered") . ": statement=" . json_encode($w['ok']) . " order total={$o['total']} shipping={$o['shipping_cost']} status={$o['status']} credit=" . (-(int)$cn['total_gross'])
        . " delivery credited=$shipLine; money kept=" . ((int)$o['total'] - PaymentService::refundedAmount($oid) - PaymentService::requestedRefundInFlight($o)) . "\n   docs: " . r73_docs($db, $oid) . "\n";
};
$run(false);
$run(true);
foreach ($log as $l) echo "LOG $l\n";

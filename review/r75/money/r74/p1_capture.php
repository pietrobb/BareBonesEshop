<?php
// R74: a gateway capture (payment link / card session) arriving for a part-shipped order whose rest was cancelled before
// payment: what is refunded, what is credited, and whether excessReceived() takes a goods refund for an overpayment.
// php p1_capture.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
foreach ([14000, 8000] as $k => $amount) {
    $c = r73_company($db, "p$k", 10000000);
    $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
    OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
    $sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
    OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    $GLOBALS['captured'][$oid] = $amount;
    echo "== capture of $amount by the gateway after the rest was cancelled (owes " . PaymentService::owedAfterCancel(Orders::byId($oid)) . ")\n";
    try { echo "  webhook -> " . json_encode(r73_pay_webhook($oid, $amount)) . "\n"; } catch (Throwable $e) { echo "  webhook EXC " . $e->getMessage() . "\n"; }
    r50_drain($log, 200, true);
    echo "  " . r73_state($db, $oid) . " excessReceived=" . PaymentService::excessReceived(Orders::byId($oid)) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n  provider refunded " . (R50Gateway::$refunded['o' . $oid] ?? 0) . "\n";
}
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

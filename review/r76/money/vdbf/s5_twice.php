<?php
// R73: two admins (stale order page) record the owed payment of a part-shipped, rest-cancelled on-account order.
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$c = r73_company($db, 'tw');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
r73_ship($oid, $wh, [0 => 2]);
OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
$stale = Orders::byId($oid);
foreach ([1, 2] as $n) {
    try { $f = PaymentService::recordAdminPayment($stale, 'paid', 8000, "admin $n", "admin$n"); echo "admin $n: flagged=" . json_encode($f) . "\n"; } catch (Throwable $e) { echo "admin $n EXC " . get_class($e) . ': ' . $e->getMessage() . "\n"; }
    r50_drain($log, 200, true); echo "  " . r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n";
    sleep(1);
}
foreach ($log as $l) echo "LOG $l\n";

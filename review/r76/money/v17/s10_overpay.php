<?php
// R73: part shipped, rest cancelled on account; the company pays the ORIGINAL invoice total (140) instead of the 80 owed.
// The admin records the 140 (60 flagged back), then pays the 60 back. Revenue, refundable balance, status.
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db); $log = [];
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$c = r73_company($db, 'ov');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'a'); r50_drain($log);
r73_ship($oid, $wh, [0 => 2]);
OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
$rev = function () { SalesDaily::refreshAll(); return 'stats=' . Orders::stats()['revenue'] . ' report=' . json_encode(SalesReport::totals('default', SalesReport::sinceUtc(7))['eur']['revenue'] ?? 0); };
$flag = PaymentService::recordAdminPayment(Orders::byId($oid), 'paid', 14000, 'company paid the original invoice', 'admin'); r50_drain($log, 200, true);
echo "recorded 14000: flagged=" . json_encode($flag) . " " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n revenue " . $rev() . " (shop holds 14000, owes 6000 back)\n";
$claim = PaymentService::claimableRefund($oid);
echo "claimableRefund=$claim\n";
PaymentService::completeManualRefund($oid, 6000, 'admin', 'excess sent back'); r50_drain($log, 200, true);
echo "after paying back 6000: " . r73_state($db, $oid) . "\n tx: " . r73_tx($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n revenue " . $rev() . " (shop keeps 8000 for the shipped goods)\n";
foreach ($log as $l) echo "LOG $l\n";

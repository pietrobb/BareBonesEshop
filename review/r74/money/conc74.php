<?php
// R74 concurrency on MySQL/MariaDB, part shipped and rest cancelled before payment (owes 8000 of 14000 / 14150 COD):
//   payrace  admin 1 records 8000, admin 2 records 14000 (the original invoice) at the same time
//   queue    two admins confirm the transfer in Awaiting payments, a third records 8000 on the order page
//   overback paid 14000 (6000 flagged as overpayment): two admins record the 6000 paid back
//   codrace  COD: the carrier's "delivered" webhook (collects the owed COD) and the admin recording the remittance
// php conc74.php setup|check <db> [n] ; php conc74.php child <db> <scenario> <start> <idx>
require __DIR__ . '/lib73.php';
[, $mode, $target] = $argv;
$db = r73_boot('mysql', $target, [], $mode === 'setup');
$ids = __DIR__ . "/tmp/conc74_$target.json";
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
if ($mode === 'setup') {
    $wh = r73_wh($db);
    $A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100000]);
    $B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100000]);
    $out = ['payrace' => [], 'queue' => [], 'overback' => [], 'codrace' => []];
    $b2b = function (string $code) use ($db, $A, $B, $wh, &$log) {
        $c = r73_company($db, $code, 10000000);
        $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
        OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
        r73_ship($oid, $wh, [0 => 2]); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        return $oid;
    };
    for ($k = 0; $k < (int)($argv[3] ?? 10); $k++) {
        $out['payrace'][] = $b2b("pr$k");
        $out['queue'][] = $b2b("qu$k");
        $oid = $b2b("ob$k"); PaymentService::recordAdminPayment(Orders::byId($oid), 'paid', 14000, 'original total', 'admin'); r50_drain($log, 200, true);
        $out['overback'][] = $oid;
        $r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
        $it = Orders::items($oid);
        $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'cr-' . $oid);
        Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', 'CR' . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs);
        OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        $out['codrace'][] = $oid;
    }
    file_put_contents($ids, json_encode($out));
    foreach (array_slice($log, 0, 5) as $l) echo "LOG $l\n";
    echo "setup " . json_encode(array_map('count', $out)) . "\n"; exit;
}
$set = json_decode((string)file_get_contents($ids), true);
if ($mode === 'check') {
    $bad = [];
    $paid = fn(int $oid) => $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $flag = fn(int $oid) => $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
    foreach ($set['payrace'] as $oid) { $p = $paid($oid); $f = $flag($oid); if ($f !== max(0, $p - 8000)) $bad[] = "payrace o$oid paid=$p flagged=$f (expected flag " . max(0, $p - 8000) . ")"; }
    foreach ($set['queue'] as $oid) { $p = $paid($oid); $f = $flag($oid); if ($p !== 8000 || $f !== 0) $bad[] = "queue o$oid paid=$p flagged=$f"; }
    foreach ($set['overback'] as $oid) {
        $over = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND idempotency_key LIKE 'overpayment_refund_%'");
        $goods = PaymentService::refundedAmount($oid);
        $cn = -$sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND type='credit_note' AND status='issued'");
        $docs = $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
        if ($over > 6000 || $docs !== 8000 - $goods) $bad[] = "overback o$oid overpayment_back=$over goods_refunded=$goods docs=$docs";
        elseif ($goods > 0) $bad[] = "overback(info) o$oid overpayment_back=$over second admin's 6000 booked as goods refund=$goods docs=$docs";
    }
    foreach ($set['codrace'] as $oid) { $p = $paid($oid); $f = $flag($oid); if ($p !== 8000 || $f !== 0) $bad[] = "codrace o$oid paid=$p flagged=$f"; }
    echo "check: " . count($bad) . "\n" . implode("\n", array_slice($bad, 0, 20)) . "\n"; exit;
}
[, , , $scenario, $start, $idx] = $argv;
$idx = (int)$idx;
while (microtime(true) < (float)$start) usleep(200);
$res = [];
foreach ($set[$scenario] as $oid) {
    try {
        usleep(mt_rand(0, 2000));
        switch ($scenario) {
            case 'payrace':
            case 'codrace':
                if ($scenario === 'codrace' && $idx === 1) {
                    $sh = $db->query("SELECT * FROM shipments WHERE order_id=$oid AND status='shipped'")->fetch();
                    $res[] = 'track ' . json_encode((new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'cr-' . $oid)['cod_collected'] ?? null); break;
                }
                $o = Orders::byId($oid); // the order page handler: read, check the transition, record
                if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused by UI check'; break; }
                usleep(mt_rand(0, 2000));
                $amount = $scenario === 'payrace' && $idx === 2 ? 14000 : 8000;
                $res[] = "rec$amount flag=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', $amount, "a$idx", "admin$idx")); break;
            case 'queue':
                if ($idx === 3) { $o = Orders::byId($oid); if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused'; break; } $res[] = 'rec ' . json_encode(PaymentService::recordAdminPayment($o, 'paid', 8000, 'page', 'admin3')); break; }
                $res[] = 'confirm ' . json_encode(OfflinePaymentQueue::confirm($oid, "admin$idx", 'statement')); break;
            case 'overback':
                if (6000 > PaymentService::claimableRefund($oid)) { $res[] = 'refused by handler check'; break; }
                PaymentService::completeManualRefund($oid, 6000, "admin$idx", 'overpayment sent back'); $res[] = 'refunded'; break;
        }
    } catch (Throwable $e) { $res[] = 'EXC ' . (Db::deadlocked($e) ? 'DEADLOCK ' : '') . get_class($e) . ' ' . substr($e->getMessage(), 0, 90); }
}
r50_drain($log, 500, true);
echo json_encode([$scenario . $idx => array_count_values($res)]) . "\n";
foreach (array_slice($log, 0, 3) as $l) echo "LOG " . substr($l, 0, 300) . "\n";

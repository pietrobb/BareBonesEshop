<?php
// R73 concurrency on MySQL/MariaDB: php conc73.php setup|child|check <db> [scenario start idx]
// scenarios: payowed (2 admins record the owed payment of a part-shipped/cancelled on-account order),
//            refund2 (2 admins refund the claimable rest of a paid part-shipped/cancelled card order + a dashboard refund webhook),
//            wdrma (public withdrawal statement vs the customer's own return of the same delivered units, bank transfer)
require __DIR__ . '/lib73.php';
[, $mode, $target] = $argv;
$db = r73_boot('mysql', $target, [], $mode === 'setup');
$ids = __DIR__ . "/tmp/conc73_$target.json";
$log = [];
if ($mode === 'setup') {
    $wh = r73_wh($db);
    $A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 1000]);
    $B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 1000]);
    $out = ['payowed' => [], 'refund2' => [], 'wdrma' => []];
    for ($k = 0; $k < (int)($argv[3] ?? 10); $k++) {
        $c = r73_company($db, "co$k", 10000000);
        $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
        OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
        r73_ship($oid, $wh, [0 => 2]); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        $out['payowed'][] = $oid;
        $r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup']); $oid = (int)$r['order_id'];
        $GLOBALS['captured'][$oid] = (int)Orders::byId($oid)['total']; r73_pay_webhook($oid, (int)Orders::byId($oid)['total']); r50_drain($log, 200, true);
        $sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
        OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        $out['refund2'][] = $oid;
        $r = r36_checkout([[$A, 2]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'pickup']); $oid = (int)$r['order_id'];
        PaymentService::recordAdminPayment(Orders::byId($oid), 'paid', (int)Orders::byId($oid)['total'], 't', 'admin');
        OrderWorkflow::transition($oid, 'shipped', 's'); OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log, 200, true);
        $out['wdrma'][] = $oid;
    }
    file_put_contents($ids, json_encode($out));
    foreach ($log as $l) echo "LOG $l\n";
    echo "setup " . json_encode(array_map('count', $out)) . "\n"; exit;
}
$set = json_decode((string)file_get_contents($ids), true);
if ($mode === 'check') {
    $bad = [];
    foreach ($set['payowed'] as $oid) {
        $paid = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'")->fetchColumn();
        $man = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'")->fetchColumn();
        if ($paid !== 8000 || $man > 0) $bad[] = "payowed o$oid paid=$paid manual=$man";
    }
    foreach ($set['refund2'] as $oid) {
        $paid = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'")->fetchColumn();
        $back = PaymentService::refundedAmount($oid) + (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('refund_pending')")->fetchColumn() * 0;
        $prov = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_succeeded'")->fetchColumn();
        $cn = -(int)$db->query("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND type='credit_note' AND status='issued'")->fetchColumn();
        $reqs = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status='refund_pending' AND idempotency_key LIKE 'adm%'")->fetchColumn();
        // the dashboard refund (1000, external) may overcommit with a request already made; the shop itself must request once
        if ($reqs > 1 || $cn > $back) $bad[] = "refund2 o$oid paid=$paid refunded=$back admin_requests=$reqs credit_notes=$cn";
    }
    foreach ($set['wdrma'] as $oid) {
        $units = (int)$db->query("SELECT COALESCE(SUM(ri.quantity),0) FROM rma_items ri JOIN rma_requests r ON r.id=ri.rma_id WHERE r.order_id=$oid AND r.status <> 'rejected'")->fetchColumn();
        $wd = $db->query("SELECT items, rma_id FROM withdrawal_requests WHERE order_id=$oid")->fetchAll();
        if ($units > 2) $bad[] = "wdrma o$oid returned units=$units statements=" . json_encode($wd);
    }
    echo "check: " . count($bad) . " " . json_encode(array_slice($bad, 0, 10)) . "\n"; exit;
}
[, , , $scenario, $start, $idx] = $argv;
$idx = (int)$idx;
while (microtime(true) < (float)$start) usleep(200);
$res = [];
foreach ($set[$scenario] as $oid) {
    try {
        switch ($scenario) {
            case 'payowed':
                usleep(mt_rand(0, 3000));
                $o = Orders::byId($oid); // the handler reads the order and checks the transition (adminManualPaymentTransitions) first
                if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused by UI check'; break; }
                usleep(mt_rand(0, 3000));
                $res[] = 'flag=' . json_encode(PaymentService::recordAdminPayment($o, 'paid', 8000, "a$idx", "admin$idx")); break;
            case 'refund2':
                if ($idx === 3) { // dashboard refund booked by webhook
                    $a = 1000; R50Gateway::$refunded['o' . $oid] = (R50Gateway::$refunded['o' . $oid] ?? 0) + $a;
                    $res[] = 'dash=' . json_encode(PaymentService::bookProviderRefund($oid, 'stripe', "re_d$oid", $a, 'refund.succeeded', "stripe_refund_re_d$oid", [])); break;
                }
                $bal = PaymentService::claimableRefund($oid);
                if ($bal <= 0) { $res[] = 'nothing'; break; }
                PaymentService::requestRefundAndQueue($oid, $bal, "adm$idx-$oid"); $res[] = "req"; break;
            case 'wdrma':
                $o = Orders::byId($oid); $iid = (int)Orders::items($oid)[0]['id'];
                if ($idx % 2) { $r = Withdrawal::submit($o, 'J', [$iid], '', 'SK6807200002891987426353'); $res[] = 'wd ' . ($r['ok'] ? 'ok rma=' . $r['rma_id'] : $r['error']); }
                else { [$ok, , $err] = Rma::create($oid, (int)($o['customer_id'] ?? 0) ?: null, 'return', [$iid => 2], 'SK6807200002891987426353'); $res[] = 'rma ' . ($ok ? 'ok' : $err); }
                break;
        }
    } catch (Throwable $e) { $res[] = 'EXC ' . (Db::deadlocked($e) ? 'DEADLOCK ' : '') . get_class($e) . ' ' . substr($e->getMessage(), 0, 90); }
}
if ($scenario === 'refund2') r50_drain($log, 500, true);
echo json_encode([$scenario . $idx => array_count_values($res)]) . "\n";
foreach (array_slice($log, 0, 3) as $l) echo "LOG " . substr($l, 0, 300) . "\n";

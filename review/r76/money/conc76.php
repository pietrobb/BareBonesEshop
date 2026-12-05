<?php
// R76: conc75 + zeroconfirm (R75 #8): on-account order delivered, ALL units returned; the admin credits the return (the order
// then owes nothing) WHILE another admin clicks "Transfer received" in Awaiting payments. Either the transfer is booked first
// (the credit is then paid out) or it is refused under the lock (nothing booked, payment still pending, no fulfilment).
// R75 races on MySQL/MariaDB around the one debt (17a8ce6):
//   canceldeliv   COD, parcel (A x2) shipped, rest not: the admin cancels the rest WHILE the carrier's "delivered" webhook
//                 arrives (the door cash is booked by the cancellation or by the delivery, neither under a common lock)
//   openrace      on account, not cancelled, 6000 credited on the unpaid invoice (owes 8000): Transfer received | 14000 by
//                 hand | 8000 by hand
//   creditconfirm on account delivered, B x2 return received: the credit note (set against the debt) | Transfer received
//   codopen       COD two parcels not cancelled, parcel 1 delivered: parcel 2 delivered webhook | admin records the whole total
//   codcancel2    COD two parcels, parcel 1 delivered, rest cancelled: parcel 2 webhook | admin 11000 | admin with no amount
// php conc75.php setup|check <db> [n] ; php conc75.php child <db> <scenario> <start> <idx>
require __DIR__ . '/lib73.php';
[, $mode, $target] = $argv;
$db = r73_boot('mysql', $target, [], $mode === 'setup');
$ids = __DIR__ . "/tmp/conc75_$target.json";
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$deliver = function (int $sid, string $tag) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return $track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', $tag . $sid); };
if ($mode === 'setup') {
    $wh = r73_wh($db);
    $A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100000]);
    $B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100000]);
    $out = ['canceldeliv' => [], 'openrace' => [], 'creditconfirm' => [], 'codopen' => [], 'codcancel2' => [], 'zeroconfirm' => []];
    $ship = function (int $oid, array $lines, string $tag) use ($wh, &$log) {
        $sid = Fulfillment::createShipment($oid, $wh, $lines, $tag . '-' . $oid);
        Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
        return $sid;
    };
    $b2bDelivered = function (string $code, bool $all = false) use ($db, $A, $B, &$log) {
        $c = r73_company($db, $code, 10000000);
        $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
        foreach (['processing', 'shipped', 'delivered'] as $s) { OrderWorkflow::transition($oid, $s, 'x'); r50_drain($log); }
        $it = Orders::items($oid);
        [$ok, $id] = Rma::create($oid, null, 'return', $all ? [(int)$it[0]['id'] => 2, (int)$it[1]['id'] => 2] : [(int)$it[1]['id'] => 2]);
        Rma::setStatus((int)$id, 'approved'); $dec = []; foreach (Rma::items((int)$id) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$id, $dec, 'rc' . $id); r50_drain($log, 200, true);
        return [$oid, (int)$id];
    };
    $cod = fn() => (int)r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls'])['order_id'];
    for ($k = 0; $k < (int)($argv[3] ?? 10); $k++) {
        $oid = $cod(); $it = Orders::items($oid);
        $out['canceldeliv'][] = [$oid, $ship($oid, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'CD')];
        [$oid, $rma] = $b2bDelivered("or$k");
        InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], $rma, InvoiceService::creditableQuantities($rma), 'cr-' . $rma, false, false); r50_drain($log, 200, true);
        $out['openrace'][] = [$oid];
        $out['creditconfirm'][] = $b2bDelivered("cc$k");
        $out['zeroconfirm'][] = $b2bDelivered("zc$k", true);
        $oid = $cod(); $it = Orders::items($oid);
        $s1 = $ship($oid, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'O1');
        $s2 = $ship($oid, [['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 2]], 'O2');
        $deliver($s1, 'setup');
        $out['codopen'][] = [$oid, $s2];
        $oid = $cod(); $it = Orders::items($oid);
        $s1 = $ship($oid, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2]], 'C1');
        $s2 = $ship($oid, [['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 1]], 'C2');
        $deliver($s1, 'setup'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        $out['codcancel2'][] = [$oid, $s2];
    }
    file_put_contents($ids, json_encode($out));
    foreach (array_slice($log, 0, 5) as $l) echo "LOG $l\n";
    echo "setup " . json_encode(array_map('count', $out)) . "\n"; exit;
}
$set = json_decode((string)file_get_contents($ids), true);
if ($mode === 'check') {
    $bad = [];
    $paid = fn(int $oid) => $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $nPaid = fn(int $oid) => $sum("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $flag = fn(int $oid) => $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
    $docs = fn(int $oid) => $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
    $payouts = fn(int $oid) => $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
    foreach ($set['canceldeliv'] as [$oid]) { $o = Orders::byId($oid); if ($paid($oid) !== 8000 || $nPaid($oid) !== 1) $bad[] = "canceldeliv o$oid st={$o['status']}/{$o['payment_status']} tx=" . r73_tx($db, $oid) . " door cash never booked"; }
    foreach ($set['openrace'] as [$oid]) { $p = $paid($oid); $f = $flag($oid); if ($nPaid($oid) !== 1 || $f !== max(0, $p - 8000)) $bad[] = "openrace o$oid paid=$p flagged=$f tx=" . r73_tx($db, $oid); }
    foreach ($set['creditconfirm'] as [$oid]) { $p = $paid($oid); $h = $p - $payouts($oid); if ($h !== $docs($oid) || $nPaid($oid) !== 1) $bad[] = "creditconfirm o$oid paid=$p held=$h docs=" . $docs($oid) . " tx=" . r73_tx($db, $oid) . ' refunds=' . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()); }
    foreach ($set['zeroconfirm'] ?? [] as [$oid]) { $o = Orders::byId($oid); $p = $paid($oid); $h = $p - $payouts($oid);
        if ($nPaid($oid) > 1 || ($p > 0 && $h !== $docs($oid)) || ($p === 0 && $o['payment_status'] !== 'pending') || ($p === 0 && $docs($oid) !== 0)) $bad[] = "zeroconfirm o$oid {$o['status']}/{$o['payment_status']} paid=$p held=$h docs=" . $docs($oid) . " tx=" . r73_tx($db, $oid); }
    foreach ($set['codopen'] as [$oid]) { $o = Orders::byId($oid); if ($nPaid($oid) !== 1 || $paid($oid) !== (int)$o['total'] || $flag($oid) !== 0) $bad[] = "codopen o$oid tx=" . r73_tx($db, $oid); }
    foreach ($set['codcancel2'] as [$oid]) { if ($nPaid($oid) !== 1 || $paid($oid) !== 11000 || $flag($oid) !== 0) $bad[] = "codcancel2 o$oid tx=" . r73_tx($db, $oid); }
    echo "check: " . count($bad) . "\n" . implode("\n", array_slice($bad, 0, 20)) . "\n"; exit;
}
[, , , $scenario, $start, $idx] = $argv;
$idx = (int)$idx;
while (microtime(true) < (float)$start) usleep(200);
$res = [];
foreach ($set[$scenario] as $row) {
    $oid = $row[0];
    try {
        usleep(mt_rand(0, $scenario === "canceldeliv" ? 30000 : 3000)); if ($scenario === "zeroconfirm" && $idx === 2) usleep(mt_rand(0, 120000));
        switch ($scenario) {
            case 'canceldeliv':
                if ($idx === 1) { OrderWorkflow::transition($oid, 'cancelled', 'rest'); $res[] = 'cancelled'; }
                else { $r = $deliver($row[1], 'cd'); $res[] = 'delivered cod=' . json_encode($r['cod_collected'] ?? false); }
                break;
            case 'openrace':
                if ($idx === 1) { $res[] = 'confirm ' . json_encode(OfflinePaymentQueue::confirm($oid, 'admin1', 'statement')); break; }
                $o = Orders::byId($oid); if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused by UI'; break; }
                usleep(mt_rand(0, 1500));
                $a = $idx === 2 ? 14000 : 8000; $res[] = "rec$a " . json_encode(PaymentService::recordAdminPayment($o, 'paid', $a, "a$idx", "admin$idx")); break;
            case 'zeroconfirm':
            case 'creditconfirm':
                if ($idx === 1) { $rma = $row[1]; InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], $rma, InvoiceService::creditableQuantities($rma), 'cc-' . $rma, false, false); $res[] = 'credited'; }
                else $res[] = 'confirm ' . json_encode(OfflinePaymentQueue::confirm($oid, 'admin2', 'statement'));
                break;
            case 'codopen':
                if ($idx === 1) { $r = $deliver($row[1], 'co'); $res[] = 'delivered ' . json_encode($r['transitioned'] ?? null); break; }
                $o = Orders::byId($oid); if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused by UI'; break; }
                usleep(mt_rand(0, 1500));
                $res[] = 'rec ' . json_encode(PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'whole', 'admin2')); break;
            case 'codcancel2':
                if ($idx === 1) { $r = $deliver($row[1], 'cc'); $res[] = 'delivered cod=' . json_encode($r['cod_collected'] ?? false); break; }
                $o = Orders::byId($oid); if (!in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)) { $res[] = 'refused by UI'; break; }
                usleep(mt_rand(0, 1500));
                $a = $idx === 2 ? 11000 : 0; $res[] = "rec$a " . json_encode(PaymentService::recordAdminPayment($o, 'paid', $a, "a$idx", "admin$idx")); break;
        }
    } catch (Throwable $e) { $res[] = 'EXC ' . (Db::deadlocked($e) ? 'DEADLOCK ' : '') . get_class($e) . ' ' . substr($e->getMessage(), 0, 90); }
}
r50_drain($log, 500, true);
echo json_encode([$scenario . $idx => array_count_values($res)]) . "\n";
foreach (array_slice($log, 0, 3) as $l) echo "LOG " . substr($l, 0, 300) . "\n";

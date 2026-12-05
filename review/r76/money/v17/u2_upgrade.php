<?php
// R76: upgrade migration 20261205090000_cod_door_cash_returns_paid_out on orders in flight at the old code.
// Phase "old" runs in an old tree (vdbf = dbf58e8, v17 = 17a8ce6), then mig.php applies the migration with the new tree,
// then phase "new" here (f58cebc) prints what the migration made of each order and finishes it (remittance, payout).
//   (cd vdbf && php u2_upgrade.php old sqlite /abs/db) ; php mig.php sqlite /abs/db ; php u2_upgrade.php new sqlite /abs/db
// Orders: M1 one parcel delivered, rest cancelled, all returned (shop return)  -> payout 8000
//         M2 delivered A x2 + B on its way, rest cancelled, one A returned        -> payout 4000
//         M3 delivered A x2, refused B x1, rest cancelled, refused B returned     -> stays against the debt
//         M4 like M3, one return of A x1 + refused B x1 (one credit note)         -> A 4000 should be paid out
//         M5 registered customer, B split delivered/refused, customer's return of B x1 -> payout 3000
//         M6 registered customer, B split; the refused B returned by the customer and credited BEFORE the other parcel
//            was delivered (no cash collected yet: correctly set against the debt at any code)  -> must stay
//         M7 B2B on account, part shipped, rest cancelled unpaid, return credited  -> untouched
//         M8 store cz (CZK) like M1                                               -> payout
//         M9 COD all delivered and paid, return paid out normally                -> untouched
require __DIR__ . '/lib73.php';
[, $phase, $driver, $target] = $argv;
$db = r73_boot($driver, $target, ['stores.cz.catalog_scope' => 'cz', 'stores.cz.provider_scope' => 'cz', 'stores.cz.legal.iban' => 'CZ6508000000192000145399'], $phase === 'old');
$ids = $target . '.u2.json';
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$trackTo = function (int $sid, string $st) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], $st, 'u2' . $st . '-' . $sid)); };
$state = function (int $oid) use ($db, $sum) {
    $o = Orders::byId($oid);
    $paid = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $door = $sum("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped' AND tracking_status='delivered'");
    $out = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
    $docs = $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
    return "status={$o['status']}/{$o['payment_status']} ledger_paid=$paid door_cash=$door payouts=$out docs=$docs owed=" . PaymentService::owedAfterCancel($o) . '/' . (method_exists('PaymentService', 'debt') ? PaymentService::debt($o) : '-')
        . "\n    refunds: " . json_encode($db->query("SELECT id, amount, status, payment_reference FROM order_refunds WHERE order_id=$oid ORDER BY id")->fetchAll())
        . "\n    rma: " . json_encode($db->query("SELECT r.id, r.status, ri.quantity, ri.refunded_quantity FROM rma_requests r JOIN rma_items ri ON ri.rma_id=r.id WHERE r.order_id=$oid ORDER BY ri.id")->fetchAll());
};
$sig = fn() => json_encode([$db->query("SELECT id, order_id, store_id, amount, status, payment_reference FROM order_refunds ORDER BY id")->fetchAll(),
    $db->query("SELECT id, refunded_quantity FROM rma_items ORDER BY id")->fetchAll(), $db->query("SELECT id, status FROM rma_requests ORDER BY id")->fetchAll()]);
if ($phase === 'old') {
    $wh = r73_wh($db);
    $A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
    $B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
    $C = r50_product($db, 'default', 'C', 1000, 'eur', [$wh => 100]);
    r36_store('cz');
    $whz = r73_wh($db, 'cz'); if (!$whz) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('w-cz', 'W', 10, 1, 'cz')")->execute(); $whz = (int)$db->lastInsertId(); }
    $Z = r50_product($db, 'cz', 'ZA', 99900, 'czk', [$whz => 100]);
    r36_store('default');
    $db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id) VALUES ('reg@example.test', 'x', 'Reg', 'active', '2026-01-01 00:00:00', 'default')")->execute();
    $cust = (int)$db->lastInsertId();
    $ship = function (int $oid, array $lines, string $tag, int $w) use (&$log) {
        $sid = Fulfillment::createShipment($oid, $w, $lines, $tag . '-' . $oid);
        Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
        return $sid;
    };
    $return = function (int $oid, array $units, ?int $customer = null) use (&$log) {
        $o = Orders::byId($oid);
        [$ok, $rma, $err] = Rma::create($oid, $customer, 'return', $units, ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : '');
        if (!$ok) return "rma refused $err";
        Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rma, $dec, 'rc' . $rma); r50_drain($log, 200, true);
        $cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'cr-' . $rma, false, false); r50_drain($log, 200, true);
        return -(int)$cn['total_gross'];
    };
    $cod = fn(array $lines, ?int $customer = null) => (int)($customer ? r73_order_as($customer, $lines, 'cod', ['shipping_method' => 'gls'])
        : r36_checkout($lines, ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls']))['order_id'];
    $line = fn(int $oid, int $i, string $sku, int $q) => ['order_item_id' => (int)Orders::items($oid)[$i]['id'], 'sku' => $sku, 'quantity' => $q];
    $out = [];
    // M1
    $oid = $cod([[$A, 2], [$B, 2]]); $s = $ship($oid, [$line($oid, 0, 'A', 2)], 'M1', $wh);
    $trackTo($s, 'delivered'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    echo "M1 credited " . $return($oid, [(int)Orders::items($oid)[0]['id'] => 2]) . "\n"; $out['M1'] = $oid;
    // M2
    $oid = $cod([[$A, 2], [$B, 2]]); $s1 = $ship($oid, [$line($oid, 0, 'A', 2)], 'M2a', $wh); $s2 = $ship($oid, [$line($oid, 1, 'B', 1)], 'M2b', $wh);
    $trackTo($s1, 'delivered'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    echo "M2 credited " . $return($oid, [(int)Orders::items($oid)[0]['id'] => 1]) . "\n"; $out['M2'] = $oid; $out['M2s2'] = $s2;
    // M3, M4
    foreach (['M3' => false, 'M4' => true] as $k => $mixed) {
        $oid = $cod([[$A, 2], [$B, 2]]); $s1 = $ship($oid, [$line($oid, 0, 'A', 2)], $k . 'a', $wh); $s2 = $ship($oid, [$line($oid, 1, 'B', 1)], $k . 'b', $wh);
        $trackTo($s1, 'delivered'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true); $trackTo($s2, 'failed');
        $it = Orders::items($oid);
        echo "$k credited " . $return($oid, $mixed ? [(int)$it[0]['id'] => 1, (int)$it[1]['id'] => 1] : [(int)$it[1]['id'] => 1]) . "\n"; $out[$k] = $oid;
    }
    // M5: registered customer, B x2 split: P1 = A x2 + B x1 delivered, P2 = B x1 refused, C cancelled; customer's return of B x1
    $oid = $cod([[$A, 2], [$B, 2], [$C, 1]], $cust); $s1 = $ship($oid, [$line($oid, 0, 'A', 2), $line($oid, 1, 'B', 1)], 'M5a', $wh); $s2 = $ship($oid, [$line($oid, 1, 'B', 1)], 'M5b', $wh);
    $trackTo($s1, 'delivered'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true); $trackTo($s2, 'failed');
    echo "M5 credited " . $return($oid, [(int)Orders::items($oid)[1]['id'] => 1], $cust) . "\n"; $out['M5'] = $oid;
    // M6: as M5 but P2 refused and its B returned and credited before P1 is delivered
    $oid = $cod([[$A, 2], [$B, 2], [$C, 1]], $cust); $s1 = $ship($oid, [$line($oid, 0, 'A', 2), $line($oid, 1, 'B', 1)], 'M6a', $wh); $s2 = $ship($oid, [$line($oid, 1, 'B', 1)], 'M6b', $wh);
    OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true); $trackTo($s2, 'failed');
    echo "M6 refused B credited before any delivery " . $return($oid, [(int)Orders::items($oid)[1]['id'] => 1], $cust) . "\n";
    echo "M6 P1 delivered " . $trackTo($s1, 'delivered') . "\n"; r50_drain($log, 200, true); $out['M6'] = $oid;
    // M7: bank transfer, part shipped, rest cancelled unpaid, return credited
    $comp = r73_company($db, 'u2c', 10000000);
    $oid = (int)r73_order_as($comp, [[$A, 2], [$B, 2]], 'invoice')['order_id']; OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log, 200, true);
    $ship($oid, [$line($oid, 0, 'A', 2)], 'M7', $wh); if (!InvoiceService::byOrderId($oid)) echo "M7 no invoice\n"; OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    echo "M7 credited " . $return($oid, [(int)Orders::items($oid)[0]['id'] => 1]) . "\n"; $out['M7'] = $oid;
    // M8: store cz
    r36_store('cz');
    $oid = (int)r36_checkout([[$Z, 3]], ['country' => 'CZ', 'payment_method' => 'cod', 'shipping_method' => 'gls'])['order_id'];
    if ($oid) {
        $s = $ship($oid, [$line($oid, 0, 'ZA', 1)], 'M8', $whz); $trackTo($s, 'delivered'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        echo "M8 (cz) credited " . $return($oid, [(int)Orders::items($oid)[0]['id'] => 1]) . "\n"; $out['M8'] = $oid;
    } else echo "M8 checkout refused\n";
    r36_store('default');
    // M9: COD all delivered (paid at delivery), return paid out normally
    $oid = $cod([[$A, 1]]); $s = $ship($oid, [$line($oid, 0, 'A', 1)], 'M9', $wh); echo "M9 delivered " . $trackTo($s, 'delivered') . "\n"; r50_drain($log, 200, true);
    echo "M9 credited " . $return($oid, [(int)Orders::items($oid)[0]['id'] => 1]) . "\n"; $out['M9'] = $oid;
    foreach ($out as $k => $oid) if ($k[0] === 'M' && is_int($oid) && strlen($k) === 2) { if ($k === 'M8') r36_store('cz'); echo "$k " . $state($oid) . "\n"; r36_store('default'); }
    $out['sig'] = $sig();
    file_put_contents($ids, json_encode($out));
} else {
    $set = json_decode((string)file_get_contents($ids), true);
    echo "unchanged rows overall: " . json_encode($set['sig'] === $sig()) . "\n";
    foreach (['M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8', 'M9'] as $k) {
        if (!isset($set[$k])) continue;
        $oid = (int)$set[$k]; r36_store($k === 'M8' ? 'cz' : 'default');
        echo "$k after migration: " . $state($oid) . "\n";
    }
    // Finish the COD orders: remaining parcel delivered (M2), the carrier remittance of the door cash recorded, payouts confirmed.
    r36_store('default');
    echo "M2 parcel 2 delivered " . $trackTo((int)$set['M2s2'], 'delivered') . "\n"; r50_drain($log, 200, true);
    foreach (['M1', 'M3', 'M4', 'M5', 'M6', 'M8'] as $k) {
        if (!isset($set[$k])) continue;
        $oid = (int)$set[$k]; r36_store($k === 'M8' ? 'cz' : 'default'); $o = Orders::byId($oid);
        $door = $sum("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped' AND tracking_status='delivered'");
        if (PaymentService::codCollected($o) > 0) {
            echo "$k remittance of the door cash $door: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', $door);
            try { echo ' flagged=' . json_encode(PaymentService::recordAdminPayment($o, 'paid', $door, 'COD remittance', 'admin')); } catch (Throwable $e) { echo ' REFUSED ' . $e->getMessage(); }
            echo "\n"; r50_drain($log, 200, true);
        }
    }
    foreach (['M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8', 'M9'] as $k) {
        if (!isset($set[$k])) continue;
        $oid = (int)$set[$k]; r36_store($k === 'M8' ? 'cz' : 'default');
        foreach ($db->query("SELECT id, rma_id FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchAll() as $row) {
            if ((int)$row['rma_id'] > 0) ManualRefundPayout::setIbanByAdmin($oid, (int)$row['rma_id'], 'SK6807200002891987426353', 'admin');
            echo "$k payout {$row['id']} confirmed " . json_encode(ManualRefundPayout::confirm($oid, (int)$row['id'], 'admin', 'sent')) . "\n"; r50_drain($log, 200, true);
        }
        $paid = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
        $outAll = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
        $docs = $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
        $rmaOpen = $db->query("SELECT id FROM rma_requests WHERE order_id=$oid AND status='received'")->fetchAll(PDO::FETCH_COLUMN);
        $creditable = []; foreach ($rmaOpen as $r) $creditable[$r] = InvoiceService::creditableQuantities((int)$r);
        $o = Orders::byId($oid);
        echo "$k END {$o['status']}/{$o['payment_status']} received=$paid paid_back=$outAll held=" . ($paid - $outAll) . " docs=$docs owes=" . PaymentService::debt($o)
            . (($paid - $outAll) === $docs ? ' OK' : ' MISMATCH') . " open_rma_creditable=" . json_encode($creditable) . "\n";
    }
}
foreach ($log as $l) if (str_starts_with($l, 'JOBFAIL')) echo "LOG " . substr($l, 0, 300) . "\n";

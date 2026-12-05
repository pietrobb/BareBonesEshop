<?php
// R75 property test (prop74 adapted to 17a8ce6): door cash of delivered COD parcels counted as money received (codCollected),
// debt oracle = documents - door cash + payouts on every awaited order (DEBT), payments by hand under/exact/over (pay_hand),
// a COD remittance of the door cash alone (cod_remit), bank transfers and cards left unpaid, refused parcels (track_fail).
// R74 property test (prop73 adapted to dbf58e8, extended: COD collection by tracking, Awaiting payments due, overpayments
// by hand and through Awaiting payments, held money = documents + overpayment outstanding, payouts only of money received).
// R73 property test: random lifecycles of card / bank transfer / COD / B2B on-account orders with several VAT rates and
// coupons: ship part, deliver, cancel the rest, return, credit, pay the owed part later, refund. 1 process.
// php prop73.php sqlite|mysql <target> <seed> <steps> [verbose]
// Invariants per order: issued documents (invoice + credit notes) = money position (kept for paid, owed for unpaid);
// refunds <= received; per company: exposure (companyOpenTotal) = sum of what its unpaid orders owe; stock ledger (r50_check);
// revenue (Orders::stats, all time) = sum of documents of revenue orders; best-seller quantities = units shipped and kept.
require __DIR__ . '/lib73.php';
require __DIR__ . '/check50.php';
[, $driver, $target] = $argv;
$seed = (int)($argv[3] ?? 1); $steps = (int)($argv[4] ?? 150); $verbose = !empty($argv[5]);
mt_srand($seed);
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$N = 1000000;
$P = ['A23' => r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => $N]), 'B19' => r50_product($db, 'default', 'B19', 1250, 'eur', [$wh => $N], 'simple', 'deny', 'reduced'),
    'C5' => r50_product($db, 'default', 'C5', 899, 'eur', [$wh => $N], 'simple', 'deny', 'reduced2'), 'D23' => r50_product($db, 'default', 'D23', 333, 'eur', [$wh => $N])];
$companies = []; for ($k = 0; $k < 3; $k++) $companies[] = r73_company($db, "pc$k", 100000000);
$log = []; $orders = []; $viol = []; $seen = []; $stats = []; $notes = []; $hist = [];
$GLOBALS['captured'] = [];
$drain = function () use (&$log) { r50_drain($log, 500, true); };
$sumq = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
$docsF = $docs = fn(int $oid) => $sumq("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued' AND type IN ('invoice','credit_note')");
$hasInvF = $hasInv = fn(int $oid) => $sumq("SELECT COUNT(*) FROM invoices WHERE order_id=$oid AND status='issued' AND type='invoice'") > 0;
$paidish = fn(array $o) => in_array($o['payment_status'], ['paid', 'partially_refunded', 'refunded', 'refund_pending'], true);
$door = function (array $o) use ($sumq): int { // cash delivered COD parcels collected that the ledger does not hold (payment not booked)
    if (!in_array((string)$o['payment_status'], ['pending', 'authorized', '', 'cancelled'], true) || !OrderWorkflow::isCashOnDelivery($o)) return 0;
    return $sumq("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id={$o['id']} AND status='shipped' AND tracking_status='delivered'"); };
$handOut = fn(array $o, string $st = "'succeeded','pending'") => trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id={$o['id']} AND status IN ($st) AND COALESCE(payment_reference,'') <> 'unpaid-invoice'") : 0;
/** What the order still owes: documents (or the charged total, no invoice yet) less the cash paid at the door plus what was paid back of it. */
$debtOracle = function (array $o) use ($sumq, $door, $handOut, &$hasInvF, &$docsF): ?int {
    $oid = (int)$o['id'];
    $awaited = (in_array((string)$o['payment_status'], ['pending', 'authorized', ''], true) && !in_array((string)$o['status'], ['cancelled', 'returned', 'refunded', 'failed'], true))
        || ((string)$o['status'] === 'cancelled' && (string)$o['payment_status'] === 'cancelled' && PaymentService::chargedTotal($o) < (int)$o['total']);
    if (!$awaited) return null;
    $base = $hasInvF($oid) ? $docsF($oid) : PaymentService::chargedTotal($o) - $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='succeeded' AND payment_reference='unpaid-invoice'");
    return max(0, $base - $door($o) + $handOut($o));
};
/** Money position: what the shop keeps (paid) or is owed (unpaid). */
$position = function (array $o) use ($sumq, $paidish): ?int {
    $oid = (int)$o['id'];
    if ($paidish($o)) {
        $paid = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
        $manual = 0; // a flagged manual refund is money still held until the admin completes it (completeManualRefund books it)
        $hand = trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('succeeded','pending') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'") : 0;
        return $paid - PaymentService::refundedAmount($oid) - $manual - $hand - PaymentService::excessOutstanding($o) - $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND idempotency_key LIKE 'overpayment_refund_%'");
    }
    if ($o['payment_status'] === 'cancelled') return PaymentService::owedAfterCancel($o) - $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('succeeded','pending') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'");
    if (in_array($o['payment_status'], ['pending', 'authorized'], true) && !in_array($o['status'], ['cancelled', 'returned', 'refunded'], true))
        return (int)$o['total'] - $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('succeeded','pending')");
    return null;
};
$check = function (string $label, bool $final = false) use ($db, &$orders, &$viol, &$seen, $docs, $hasInv, $position, $paidish, $companies, $sumq, $door, $handOut, $debtOracle) {
    $list = [];
    $owedBy = [];
    foreach ($orders as $oid => $meta) {
        $o = Orders::byId($oid);
        $pos = $position($o);
        $inv = $hasInv($oid);
        $d = $docs($oid);
        $unpaid = !$paidish($o);
        if ($inv && $pos !== null && !$unpaid && $d !== $pos) $list[] = "DOC_POS o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} docs=$d position=$pos";
        if (!$inv && $pos !== null && $pos > 0 && $o['status'] === 'cancelled' && Fulfillment::hasShippedPart($oid)) $list[] = "SOLD_NO_INVOICE o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} position=$pos";
        $paid = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
        $out = PaymentService::refundedAmount($oid) + (trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='succeeded' AND COALESCE(payment_reference,'') <> 'unpaid-invoice'") : 0);
        if ($out > $paid) $list[] = "REFUND_GT_RECEIVED o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} out=$out received=$paid";
        $pend = trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'") : 0;
        $dc = $door($o);
        if ($pend > 0 && $paid + $dc - $out < $pend) $list[] = "PAYOUT_GT_HELD o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} payout_pending=$pend held=" . ($paid + $dc - $out);
        if ($out > $paid + $dc) $list[] = "PAYOUT_GT_RECEIVED o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} out=$out received=" . ($paid + $dc);
        // R75: one debt: PaymentService::debt()/owedAfterCancel() = documents - door cash + paid back
        $want = $debtOracle($o);
        if ($want !== null) { $got = $o['status'] === 'cancelled' ? PaymentService::owedAfterCancel($o) : PaymentService::debt($o);
            if ($got !== $want) $list[] = "DEBT o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} debt=$got oracle=$want door=$dc inv=" . json_encode($inv) . " docs=$d"; }
        if ($meta['pay'] === 'cod' && $paid === 0) {
            $paidOut = $db->query("SELECT ci.order_item_id, SUM(ci.quantity) q FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id WHERE r.order_id=$oid AND r.status IN ('pending','succeeded') AND COALESCE(r.payment_reference,'') <> 'unpaid-invoice' GROUP BY ci.order_item_id")->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($paidOut as $item => $q) { $dl = $sumq("SELECT COALESCE(SUM(si.quantity),0) FROM shipment_items si JOIN shipments s ON s.id=si.shipment_id WHERE si.order_item_id=$item AND s.status='shipped' AND s.tracking_status='delivered'");
                if ((int)$q > $dl) $list[] = "PAYOUT_UNPAID_GOODS o$oid item$item paid_out_units=$q delivered_units=$dl (goods of parcels never paid at the door paid out)"; } }
        $nPaid = $sumq("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
        if ($nPaid > 1) $list[] = "PAID_TWICE o$oid {$meta['pay']} rows=$nPaid tx=" . r73_tx($db, $oid);
        if ($meta['pay'] === 'cod' && $o['status'] !== 'cancelled' && $sumq("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND idempotency_key='cod_collected_$oid'") > 0) {
            $cs = $sumq("SELECT COUNT(*) FROM shipments WHERE order_id=$oid AND status='shipped' AND cod_amount IS NULL") === 0 ? $sumq("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped'") : null;
            if ($cs !== null && $cs !== $paid) $list[] = "COD_BOOKED_NE_PARCELS o$oid booked=$paid parcels_cod=$cs total={$o['total']}"; }
        // R74: money held (received less everything paid back, overpayments included; returns set against a debt pay nothing)
        // = the documents + an overpayment flagged and not paid back yet; a goods refund flagged for a manual refund is still held.
        if ($inv && $paidish($o)) {
            $outAll = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('partially_refunded','refunded','refund_succeeded')")
                + (trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('succeeded','pending') AND COALESCE(payment_reference,'') <> 'unpaid-invoice'") : 0);
            $goodsFlag = PaymentService::excessReceived($o) > 0 ? 0 : max(0, $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'") - $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('partially_refunded','refunded','refund_succeeded') AND idempotency_key LIKE 'manual_refund_%'"));
            $held = $paid - $outAll;
            if ($held !== $d + PaymentService::excessOutstanding($o)) $list[] = "HELD_DOCS o$oid {$meta['pay']} st={$o['status']} ps={$o['payment_status']} held=$held docs=$d excess_out=" . PaymentService::excessOutstanding($o) . " goods_flag=$goodsFlag";
        }
        // R74: the cash on delivery of a part-shipped order cancelled unpaid: collected once its parcels are delivered, the parcels' sum.
        if ($meta['pay'] === 'cod' && $o['status'] === 'cancelled' && Fulfillment::hasShippedPart($oid)) {
            $parcels = $sumq("SELECT COUNT(*) FROM shipments WHERE order_id=$oid AND status='shipped'");
            $deliv = $sumq("SELECT COUNT(*) FROM shipments WHERE order_id=$oid AND status='shipped' AND tracking_status='delivered'");
            $codSum = $sumq("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped'");
            $collected = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
            if ($parcels > 0 && $parcels === $deliv && $o['payment_status'] === 'cancelled' && PaymentService::owedAfterCancel($o) > 0) $list[] = "COD_NOT_COLLECTED o$oid owed=" . PaymentService::owedAfterCancel($o) . " parcels_cod=$codSum delivered_before_cancel=" . json_encode(!empty($meta['delivered_before_cancel']));
            if ($collected > 0 && $sumq("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND idempotency_key='cod_collected_$oid'") > 0 && $collected !== $codSum) $list[] = "COD_MISMATCH o$oid collected=$collected parcels_cod=$codSum";
        }
        if ($meta['company'] && $unpaid && $pos !== null) $owedBy[$meta['company']] = ($owedBy[$meta['company']] ?? 0) + max(0, $inv ? $d : $pos);
    }
    foreach (OfflinePaymentQueue::awaiting() as $row) { $oid = (int)$row['id']; if (!isset($orders[$oid])) continue; $o = Orders::byId($oid);
        $owe = $debtOracle($o);
        if ($owe !== null && (int)$row['amount_due'] !== $owe) $list[] = "AWAITING_DUE o$oid {$orders[$oid]['pay']} st={$o['status']} ps={$o['payment_status']} listed=" . $row['amount_due'] . " owes=$owe"; }
    foreach ($companies as $cust) {
        $cid = (int)Customers::commerceProfile($cust)['company_id'];
        $e = Customers::companyOpenTotal($cid);
        if ($e !== ($owedBy[$cust] ?? 0)) $list[] = "EXPOSURE company$cid exposure=$e owed=" . ($owedBy[$cust] ?? 0);
    }
    // revenue (all time) vs documents of revenue orders
    $rev = Orders::stats()['revenue']; $expect = 0;
    foreach ($orders as $oid => $meta) { $o = Orders::byId($oid);
        if (!in_array($o['payment_status'], ['paid', 'refund_pending', 'partially_refunded', 'disputed'], true)) continue;
        if ($o['status'] === 'refunded' || ($o['status'] === 'cancelled' && !Fulfillment::hasShippedPart($oid))) continue;
        $expect += $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'") - PaymentService::refundedAmount($oid) - PaymentService::excessReceived($o)
            - (trim((string)$o['payment_id']) === '' ? $sumq("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='succeeded' AND COALESCE(payment_reference,'') <> 'unpaid-invoice'") : 0); }
    if ($rev !== $expect) $list[] = "REVENUE stats=$rev cash_kept=$expect";
    foreach (r50_check($db, $final) as $x) if (!(preg_match('/^(PAID_GT_TOTAL|REFUND_GT_TOTAL|PAID_BUT_REFUNDED) o(\d+)/', $x, $mm) && $sumq("SELECT COUNT(*) FROM payment_transactions WHERE order_id={$mm[2]} AND idempotency_key LIKE 'order_overpayment_%'") > 0) && !str_starts_with($x, 'COUPON_ON_CANCELLED') && !str_starts_with($x, 'CANCELLED_KEEPS_MONEY') && !str_starts_with($x, 'PSTOCK')) $list[] = 'R50 ' . $x;
    $new = 0;
    foreach ($list as $x) { $k = preg_replace('/(=|o)[-\d]+/', '$1#', $x); if (isset($seen[$k])) continue; $seen[$k] = 1; $viol[] = "[$label] $x"; $new++; }
    return $new;
};
$pick = function (callable $f) use (&$orders) { $ids = array_keys($orders); shuffle($ids); foreach ($ids as $id) { $o = Orders::byId($id); if ($o && $f($o)) return $o; } return null; };
$bag = []; foreach (['create' => 8, 'ship_one' => 10, 'deliver' => 4, 'track' => 4, 'cancel' => 7, 'return' => 7, 'credit' => 7, 'pay_owed' => 3, 'pay_queue' => 2, 'overpay' => 2, 'refund_part' => 3, 'payout' => 3, 'manual_refund' => 3, 'pay_hand' => 4, 'cod_remit' => 2, 'track_fail' => 1] as $op => $w) for ($i = 0; $i < $w; $i++) $bag[] = $op;
for ($step = 1; $step <= $steps; $step++) {
    $op = $step <= 6 ? 'create' : $bag[mt_rand(0, count($bag) - 1)];
    $note = '';
    try {
        switch ($op) {
            case 'create':
                $keys = array_keys($P); $lines = [];
                for ($i = 0, $n = mt_rand(1, 3); $i < $n; $i++) $lines[$keys[mt_rand(0, count($keys) - 1)]] = mt_rand(1, 3);
                $pay = ['card', 'bank_transfer', 'cod', 'cod', 'invoice', 'invoice', 'invoice'][mt_rand(0, 6)];
                $in = ['country' => 'SK', 'payment_method' => $pay, 'shipping_method' => $pay === 'cod' ? 'gls' : ['gls', 'pickup'][mt_rand(0, 1)]];
                if (mt_rand(0, 9) < 3) $in['coupon_code'] = ['PCT15', 'ONCE'][mt_rand(0, 1)];
                $company = 0;
                $cartLines = array_map(fn($k, $q) => [$P[$k], $q], array_keys($lines), $lines);
                if ($pay === 'invoice') { $company = $companies[mt_rand(0, count($companies) - 1)]; $r = r73_order_as($company, $cartLines, 'invoice', array_intersect_key($in, ['coupon_code' => 1, 'shipping_method' => 1])); }
                else $r = r36_checkout($cartLines, $in);
                if (empty($r['order_id'])) { $note = "checkout refused $pay " . ($r['error_code'] ?? json_encode($r)); break; }
                $oid = (int)$r['order_id']; $orders[$oid] = ['pay' => $pay, 'company' => $company];
                $o = Orders::byId($oid);
                if ($pay === 'card' && mt_rand(0, 5) > 0) { $GLOBALS['captured'][$oid] = (int)$o['total']; r73_pay_webhook($oid, (int)$o['total']); }
                if ($pay === 'bank_transfer' && mt_rand(0, 1)) PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'transfer', 'admin');
                if ($pay === 'invoice') OrderWorkflow::transition($oid, 'processing', 'accepted');
                $drain();
                if (in_array($pay, ['card', 'bank_transfer'], true) && Orders::byId($oid)['payment_status'] === 'paid' && !InvoiceService::byOrderId($oid)) InvoiceService::issue($oid);
                $o = Orders::byId($oid);
                $note = "#$oid $pay " . json_encode($lines) . ' ' . ($in['coupon_code'] ?? '') . " total={$o['total']} st={$o['status']}/{$o['payment_status']}";
                break;
            case 'ship_one':
                $o = $pick(fn($o) => Fulfillment::orderShippable($o)); if (!$o) break;
                $oid = (int)$o['id'];
                $pend = $db->query("SELECT id FROM shipments WHERE order_id = $oid AND status = 'planned'")->fetchAll(PDO::FETCH_COLUMN);
                // split a parcel: ship it as planned (planOrder makes one per warehouse); to get partial shipments ship one line only
                $items = Orders::items($oid); $it = $items[mt_rand(0, count($items) - 1)];
                $left = (int)$it['quantity'] - Fulfillment::shippedUnits($it) - $sumq("SELECT COALESCE(SUM(si.quantity),0) FROM shipment_items si JOIN shipments s ON s.id=si.shipment_id WHERE si.order_item_id={$it['id']} AND s.status='planned'");
                foreach ($pend as $sid) Fulfillment::cancel((int)$sid);
                $q = max(1, mt_rand(1, max(1, (int)$it['quantity'] - Fulfillment::shippedUnits($it))));
                if ((int)$it['quantity'] - Fulfillment::shippedUnits($it) <= 0) { $note = "#$oid line done"; break; }
                $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it['id'], 'sku' => (string)$it['sku'], 'quantity' => $q]], 'p' . $step . '-' . bin2hex(random_bytes(3)));
                Db::get()->beginTransaction();
                try { Fulfillment::ship($sid, 'gls', 'T' . $step); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); }
                catch (Throwable $e) { if (Db::get()->inTransaction()) Db::get()->rollBack(); throw $e; }
                $drain(); $note = "#$oid shipped {$it['sku']}x$q -> " . Orders::byId($oid)['status']; break;
            case 'deliver':
                $o = $pick(fn($o) => $o['status'] === 'shipped'); if (!$o) break;
                $db->exec("UPDATE shipments SET tracking_status='delivered', delivered_at=" . Db::now() . " WHERE order_id={$o['id']} AND status='shipped'");
                OrderWorkflow::transition((int)$o['id'], 'delivered', 'prop'); $drain(); $o2 = Orders::byId((int)$o['id']);
                $note = "#{$o['id']} delivered ps={$o2['payment_status']}"; break;
            case 'track':
                $row = $db->query("SELECT s.* FROM shipments s WHERE s.status='shipped' AND COALESCE(s.tracking_status,'') <> 'delivered' AND s.tracking_number IS NOT NULL ORDER BY " . (Db::isMysql() ? 'RAND()' : 'RANDOM()') . " LIMIT 1")->fetch(); if (!$row) break;
                $res = (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))->invoke(null, $row, 'gls', (string)$row['tracking_number'], 'delivered', 'prop-' . $step . '-' . $row['id']);
                $drain(); $o2 = Orders::byId((int)$row['order_id']);
                $note = "#{$row['order_id']} parcel {$row['id']} delivered by tracking " . json_encode($res) . " -> {$o2['status']}/{$o2['payment_status']} tx=" . r73_tx($db, (int)$row['order_id']); break;
            case 'pay_queue':
                $ids = array_map(fn($r) => (int)$r['id'], OfflinePaymentQueue::awaiting()); $ids = array_values(array_filter($ids, fn($i) => isset($orders[$i]))); if (!$ids) break;
                $oid = $ids[mt_rand(0, count($ids) - 1)]; $due = 0; foreach (OfflinePaymentQueue::awaiting() as $r) if ((int)$r['id'] === $oid) $due = (int)$r['amount_due'];
                $ok = OfflinePaymentQueue::confirm($oid, 'admin', 'statement'); $drain();
                $note = "#$oid {$orders[$oid]['pay']} confirmed in Awaiting payments (listed $due) -> " . json_encode($ok) . ' tx=' . r73_tx($db, $oid); break;
            case 'overpay':
                $o = $pick(fn($o) => $orders[(int)$o['id']]['pay'] === 'invoice' && (($o['payment_status'] === 'pending' && in_array($o['status'], ['processing', 'shipped', 'delivered'], true)) || PaymentService::owedAfterCancel($o) > 0)); if (!$o) break;
                $oid = (int)$o['id'];
                $flag = PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'paid the original invoice total', 'admin'); $drain();
                $note = "#$oid invoice paid original total {$o['total']} (st={$o['status']}, docs " . $docs($oid) . ") flagged=" . json_encode($flag) . ' tx=' . r73_tx($db, $oid); break;
            case 'cancel':
                $o = $pick(fn($o) => in_array('cancelled', OrderWorkflow::allowedFor($o), true)); if (!$o) break;
                if ($sumq("SELECT COUNT(*) FROM shipments WHERE order_id={$o['id']} AND tracking_status='delivered'") > 0) $orders[(int)$o['id']]['delivered_before_cancel'] = true;
                OrderWorkflow::transition((int)$o['id'], 'cancelled', 'prop'); $drain(); $o2 = Orders::byId((int)$o['id']);
                $note = "#{$o['id']} cancel (was {$o['status']}/{$o['payment_status']}) shipped_part=" . json_encode(Fulfillment::hasShippedPart((int)$o['id'])) . " -> ps={$o2['payment_status']} tx=" . r73_tx($db, (int)$o['id']); break;
            case 'return':
                $o = $pick(fn($o) => in_array($o['status'], ['delivered', 'cancelled'], true) && Fulfillment::hasShippedPart((int)$o['id'])); if (!$o) break;
                $oid = (int)$o['id']; $units = [];
                foreach (Rma::returnableItems($oid) as $it) { $can = min(Fulfillment::shippedUnits($it), (int)$it['returnable_quantity']); if ($can > 0 && mt_rand(0, 1)) $units[(int)$it['id']] = mt_rand(1, $can); }
                if (!$units) { $note = "#$oid nothing to return"; break; }
                $iban = ManualRefundPayout::paysOutMoney($o) ? 'SK6807200002891987426353' : null;
                [$ok, $rma, $err] = Rma::create($oid, null, 'return', $units, $iban);
                if (!$ok) { $note = "#$oid rma refused $err"; break; }
                Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
                Rma::receive((int)$rma, $dec, 'rc' . $rma); $drain(); $note = "#$oid returned " . json_encode($units); break;
            case 'credit':
                $rows = $db->query("SELECT id, order_id FROM rma_requests WHERE status = 'received' ORDER BY id")->fetchAll(); if (!$rows) break; $row = $rows[mt_rand(0, count($rows) - 1)];
                $src = InvoiceService::byOrderId((int)$row['order_id']); $q = InvoiceService::creditableQuantities((int)$row['id']);
                if (!$src || !$q) { $note = "#{$row['order_id']} rma {$row['id']} nothing to credit" . ($src ? '' : ' (no invoice)'); break; }
                $note = "#{$row['order_id']} rma {$row['id']} ";
                if (Rma::settleAlreadyRefunded((int)$row['id'])) { $note .= 'settled (already refunded)'; break; }
                $outside = Rma::refundedOutsideReturns((int)$row['order_id']);
                if ($outside > 0 && InvoiceService::rmaCreditOwed((int)$src['id'], (int)$row['id'], $q, $outside)[1] === 0) { $note .= 'closed w/o payout ' . json_encode(Rma::closeWithoutPayout((int)$row['id'])); break; }
                $cn = InvoiceService::credit((int)$src['id'], (int)$row['id'], $q, 'pc-' . $row['id'] . '-' . InvoiceService::creditAttempts((int)$row['id']), $outside > 0, false); $drain();
                $note .= "credited " . (-(int)$cn['total_gross']) . " (outside $outside)"; break;
            case 'pay_owed':
                $o = $pick(fn($o) => (in_array($o['payment_status'], ['pending'], true) && in_array($o['status'], ['processing', 'shipped', 'delivered'], true)) || PaymentService::owedAfterCancel($o) > 0); if (!$o) break;
                $oid = (int)$o['id'];
                $owed = ($debtOracle($o) ?? 0) + $door($o);
                if ($owed <= 0) { $note = "#$oid owes nothing"; break; }
                $flag = PaymentService::recordAdminPayment($o, 'paid', $owed, 'statement', 'admin'); $drain();
                $note = "#$oid {$orders[$oid]['pay']} paid owed $owed (st={$o['status']}) flagged=" . json_encode($flag) . ' tx=' . r73_tx($db, $oid); break;
            case 'pay_hand':
                $o = $pick(fn($o) => $debtOracle($o) !== null && in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)); if (!$o) break;
                $oid = (int)$o['id']; $all = (int)$debtOracle($o) + $door($o); $kind = mt_rand(0, 2); $a = [$all - mt_rand(1, 500), $all, $all + mt_rand(1, 3000)][$kind];
                if ($a <= 0) { $note = "#$oid nothing to pay ($all)"; break; }
                $flagBefore = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
                try { $flag = PaymentService::recordAdminPayment($o, 'paid', $a, 'by hand', 'admin'); $ok = true; } catch (InvalidArgumentException $e) { $ok = false; $flag = null; }
                $drain(); $o2 = Orders::byId($oid);
                $flagged = $sumq("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'") - $flagBefore;
                if ($kind === 0 && $ok) $viol[] = "[step $step] UNDERPAY_ACCEPTED o$oid {$orders[$oid]['pay']} amount=$a owes=$all tx=" . r73_tx($db, $oid);
                if ($kind > 0 && !$ok) $viol[] = "[step $step] PAY_REFUSED o$oid {$orders[$oid]['pay']} amount=$a owes=$all";
                if ($kind > 0 && $ok && $flagged !== max(0, $a - $all)) $viol[] = "[step $step] OVER_FLAG o$oid {$orders[$oid]['pay']} amount=$a owes=$all flagged=$flagged tx=" . r73_tx($db, $oid);
                $note = "#$oid {$orders[$oid]['pay']} by hand " . ['under', 'exact', 'over'][$kind] . " $a (owes $all, door " . $door($o) . ") -> " . ($ok ? 'ok' : 'refused') . " ps={$o2['payment_status']} tx=" . r73_tx($db, $oid); break;
            case 'cod_remit':
                $o = $pick(fn($o) => $orders[(int)$o['id']]['pay'] === 'cod' && $debtOracle($o) !== null && $door($o) > 0 && in_array('paid', PaymentService::allowedPaymentTransitions((string)$o['payment_status']), true)); if (!$o) break;
                $oid = (int)$o['id']; $dc = $door($o); $rest = (int)$debtOracle($o);
                try { PaymentService::recordAdminPayment($o, 'paid', $dc, 'COD remittance', 'admin'); $ok = true; } catch (InvalidArgumentException $e) { $ok = false; }
                $drain();
                if ($ok && $rest > 0) $viol[] = "[step $step] REMIT_PAID_REST o$oid door=$dc rest=$rest tx=" . r73_tx($db, $oid);
                if (!$ok && $rest === 0) $viol[] = "[step $step] REMIT_REFUSED o$oid door=$dc rest=0";
                $note = "#$oid COD remittance of the door cash $dc (still owes $rest) -> " . ($ok ? 'ok' : 'refused') . ' tx=' . r73_tx($db, $oid); break;
            case 'track_fail':
                $row = $db->query("SELECT s.* FROM shipments s JOIN orders o ON o.id=s.order_id WHERE s.status='shipped' AND COALESCE(s.tracking_status,'') NOT IN ('delivered','failed') AND s.tracking_number IS NOT NULL ORDER BY " . (Db::isMysql() ? 'RAND()' : 'RANDOM()') . " LIMIT 1")->fetch(); if (!$row) break;
                $res = (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))->invoke(null, $row, 'gls', (string)$row['tracking_number'], 'failed', 'propf-' . $step . '-' . $row['id']);
                $drain(); $note = "#{$row['order_id']} parcel {$row['id']} refused (failed) " . json_encode($res); break;
            case 'refund_part':
                $o = $pick(fn($o) => $orders[(int)$o['id']]['pay'] === 'card' && in_array($o['payment_status'], ['paid', 'partially_refunded'], true) && PaymentService::claimableRefund((int)$o['id']) > 0); if (!$o) break;
                $oid = (int)$o['id']; $bal = PaymentService::claimableRefund($oid); $a = max(1, (int)($bal * mt_rand(10, 60) / 100));
                PaymentService::requestRefundAndQueue($oid, $a, 'rq' . $step); $drain(); $note = "#$oid refund $a of $bal"; break;
            case 'manual_refund':
                $row = $db->query("SELECT t.order_id, t.amount FROM payment_transactions t WHERE t.status='refund_manual_required' ORDER BY " . (Db::isMysql() ? 'RAND()' : 'RANDOM()') . " LIMIT 1")->fetch(); if (!$row) break;
                $oid = (int)$row['order_id']; $c = PaymentService::claimableRefund($oid); $a = min((int)$row['amount'], $c);
                if ($a <= 0) { $note = "#$oid manual refund nothing claimable (flag {$row['amount']})"; break; }
                PaymentService::completeManualRefund($oid, $a, 'admin', 'sent by transfer'); $drain(); $note = "#$oid manual refund $a (flag {$row['amount']}, claimable $c) -> " . r73_tx($db, $oid); break;
            case 'payout':
                $row = $db->query("SELECT r.id, r.order_id FROM order_refunds r JOIN orders o ON o.id=r.order_id WHERE r.status='pending' AND (o.payment_id IS NULL OR o.payment_id='') ORDER BY r.id LIMIT 1")->fetch(); if (!$row) break;
                $rma = (int)$db->query("SELECT rma_id FROM order_refunds WHERE id={$row['id']}")->fetchColumn();
                if ($rma > 0) ManualRefundPayout::setIbanByAdmin((int)$row['order_id'], $rma, 'SK6807200002891987426353', 'admin');
                $ok = ManualRefundPayout::confirm((int)$row['order_id'], (int)$row['id'], 'admin', 'sent'); $drain(); $note = "#{$row['order_id']} payout {$row['id']} " . json_encode($ok); break;
        }
    } catch (Throwable $e) { if (str_contains($e->getMessage(), "idempotency key")) { $note .= " KEYDBG " . json_encode($db->query("SELECT id, order_id, status, idempotency_key FROM shipments ORDER BY id DESC LIMIT 3")->fetchAll()); } $note .= ' EXC ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine(); }
    $stats[$op] = ($stats[$op] ?? 0) + 1;
    if (str_contains($note, 'EXC')) $notes[] = "$step $op $note";
    if (preg_match('/#(\d+)/', $note, $mm)) $hist[(int)$mm[1]][] = "$step $op $note";
    $new = $check("step $step $op: $note");
    if ($verbose) echo "$step $op $note" . ($new ? " VIOL+$new" : '') . "\n";
}
// top products: quantities counted = units shipped and not returned of revenue orders
SalesDaily::refreshAll();
$top = SalesReport::topProducts('default', SalesReport::sinceUtc(30), 50)['eur'] ?? [];
$kept = [];
foreach ($orders as $oid => $m) { $o = Orders::byId($oid); if (!in_array($o['payment_status'], ['paid', 'refund_pending', 'partially_refunded', 'disputed'], true)) continue;
    foreach (Orders::items($oid) as $it) $kept[(int)$it['product_id']] = ($kept[(int)$it['product_id']] ?? 0) + Fulfillment::shippedUnits($it) * 0 + ($o['status'] === 'cancelled' ? Fulfillment::shippedUnits($it) : (int)$it['quantity']); }
foreach ($top as $t) if ((int)$t['quantity'] !== ($kept[(int)$t['product_id']] ?? 0)) $viol[] = "[final] TOPPRODUCTS product {$t['product_id']} quantity={$t['quantity']} sold(not cancelled)=" . ($kept[(int)$t['product_id']] ?? 0);
$byType = []; foreach ($viol as $x) { preg_match('/\] (?:R50 )?([A-Z_]+)/', $x, $mm); $byType[$mm[1] ?? '?'] = ($byType[$mm[1] ?? '?'] ?? 0) + 1; }
$jf = array_filter($log, fn($l) => str_starts_with($l, 'JOBFAIL'));
echo json_encode(['driver' => $driver, 'seed' => $seed, 'steps' => $steps, 'orders' => count($orders), 'ops' => $stats, 'violations' => count($viol), 'by_type' => $byType, 'jobfails' => count($jf)]), "\n";
foreach (array_slice($viol, 0, 30) as $x) echo "VIOL ", substr($x, 0, 500), "\n";
foreach (array_slice($jf, 0, 6) as $l) echo "  ", substr($l, 0, 300), "\n";
foreach (array_slice($notes, 0, 10) as $l) echo "  NOTE ", substr($l, 0, 300), "\n";
if (!empty($argv[6])) foreach ($hist as $oid => $h) echo "HIST o$oid: " . implode(' | ', $h) . "\n";

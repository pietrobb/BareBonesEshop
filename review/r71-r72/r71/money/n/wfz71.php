<?php
// R71 withdrawal/payout property fuzzer. php wfz71.php driver target seed n [verbose]
// Orders paid by bank transfer, cash on delivery or card, delivered; random withdrawal statements (whole/partial lines,
// partial quantities, with/without IBAN), shop returns, receipts + admin "Refunded" (deduct/keep outside money), payout
// confirm/cancel, IBAN link confirm, outside refunds (manual / provider). Invariants after every step.
require __DIR__ . '/lib50.php';
require __DIR__ . '/cn_check.php';
[, $driver, $target] = $argv;
$seed = (int)($argv[3] ?? 1); $n = (int)($argv[4] ?? 20); $verbose = !empty($argv[5]);
mt_srand($seed);
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$N = 1000000;
$P = ['A23' => r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => $N]), 'B19' => r50_product($db, 'default', 'B19', 1250, 'eur', [$wh => $N], 'simple', 'deny', 'reduced'),
      'C5' => r50_product($db, 'default', 'C5', 899, 'eur', [$wh => $N], 'simple', 'deny', 'reduced2'), 'D23' => r50_product($db, 'default', 'D23', 333, 'eur', [$wh => $N]),
      'EB' => r50_product($db, 'default', 'EB', 990, 'eur', [], 'digital', 'deny', 'books')];
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$IBAN = 'SK3112000000198742637541';
$GLOBALS['captured'] = [];
$log = [];
$drain = function () use (&$log) { r50_drain($log, 500, true);
    foreach (JobQueue::pull(200) as $job) { if (($job['type'] ?? '') !== Withdrawal::RETURN_JOB) continue; $p = JobQueue::markProcessing($job); if ($p === '') continue; JobQueue::beginWork($p);
        try { Withdrawal::openWithdrawnReturn((array)$job['payload']); JobQueue::complete($p); } catch (Throwable $e) { $log[] = 'JOBFAIL withdrawal_return ' . $e->getMessage(); JobQueue::fail($p, $job, 'x'); } finally { JobQueue::endWork(); } } };
$viol = []; $seen = []; $notes = []; $hist = [];
function wpaid(PDO $db, array $o): int {
    if (trim((string)$o['payment_id']) !== '') return (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id={$o['id']} AND status='paid'")->fetchColumn();
    return in_array($o['payment_status'], ['paid', 'partially_refunded', 'refunded', 'refund_pending', 'disputed'], true) ? (int)$o['total'] : 0;
}
$check = function (int $oid, string $label, bool $final = false) use ($db, &$viol, &$seen, &$hist) {
    $o = Orders::byId($oid); $byHand = trim((string)$o['payment_id']) === '';
    $list = cn_check($db, [$oid], $final, $byHand ? [$oid => true] : []);
    $list = array_values(array_filter($list, fn($x) => !str_starts_with($x, 'CN_NO_MONEY') && !($byHand && str_starts_with($x, 'MONEY_NE_CN'))));
    $paid = wpaid($db, $o);
    $ledger = PaymentService::refundedAmount($oid);
    $pend = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchColumn();
    $succ = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='succeeded'")->fetchColumn();
    $unbooked = PaymentService::unbookedCreditAmount($oid);
    $promised = $byHand ? $ledger + $pend + $succ : $ledger + $unbooked;
    if ($promised > $paid) $list[] = "W_PROMISED_OVER_PAID o$oid promised=$promised paid=$paid ledger=$ledger pend=$pend succ=$succ ps={$o['payment_status']}";
    $credited = 0; foreach ($db->query("SELECT total_gross FROM invoices WHERE order_id=$oid AND type='credit_note' AND status<>'cancelled'")->fetchAll(PDO::FETCH_COLUMN) as $g) $credited -= (int)$g;
    $inflight = PaymentService::requestedRefundInFlight($o);
    if ($inflight === 0) {
        $money = $byHand ? $ledger + $pend + $succ : $ledger + $unbooked;
        if ($credited !== $money) $list[] = "W_CN_NE_MONEY o$oid credited=$credited money=$money ledger=$ledger pend=$pend succ=$succ unbooked=$unbooked";
    }
    foreach ($db->query("SELECT r.id, r.amount, r.status, i.total_gross FROM order_refunds r JOIN invoices i ON i.id = r.credit_note_id WHERE r.order_id=$oid")->fetchAll() as $r)
        if ((int)$r['amount'] !== -(int)$r['total_gross']) $list[] = "W_REFUND_NE_CN o$oid refund{$r['id']} amount={$r['amount']} cn={$r['total_gross']}";
    foreach (ManualRefundPayout::awaiting($o) as $a) { $r = Rma::refundById($a['refund_id']); if ((int)$r['amount'] !== $a['amount']) $list[] = "W_PAYOUT_NE_REFUND o$oid"; }
    // delivery line: live at most once; only when every physical unit is credited
    $dl = $db->query("SELECT cni.gross, r.status FROM credit_note_items cni JOIN order_refunds r ON r.id = cni.refund_id WHERE cni.order_item_id = -$oid AND cni.rma_item_id = 0 AND r.status IN ('pending','succeeded')")->fetchAll();
    if (count($dl) > 1) $list[] = "W_DELIVERY_TWICE o$oid n=" . count($dl);
    if ($dl) { $snap = json_decode((string)$o['shipping_rate_snapshot'], true) ?: []; $std = $snap['standard_delivery'] ?? null;
        if ($std !== null && (int)$dl[0]['gross'] > (int)$std) $list[] = "W_DELIVERY_OVER_STD o$oid gross={$dl[0]['gross']} std=$std";
        if ((int)$dl[0]['gross'] > (int)$o['shipping_cost']) $list[] = "W_DELIVERY_OVER_PAID o$oid gross={$dl[0]['gross']} ship={$o['shipping_cost']}";
        foreach (Orders::items($oid) as $it) { if (Inventory::isDigitalLine($it)) continue; $cq = (int)$db->query("SELECT COALESCE(SUM(cni.quantity),0) FROM credit_note_items cni JOIN order_refunds r ON r.id=cni.refund_id WHERE cni.order_item_id={$it['id']} AND cni.rma_item_id>0 AND r.status IN ('pending','succeeded')")->fetchColumn();
            if ($cq < (int)$it['quantity']) $list[] = "W_DELIVERY_PARTIAL o$oid item{$it['id']} credited=$cq of {$it['quantity']}"; }
        if (!Withdrawal::forOrder($oid)) { $timely = 0; foreach (Rma::forOrder($oid) as $rq) $timely++; if (!$timely) $list[] = "W_DELIVERY_NO_WITHDRAWAL o$oid"; } }
    if ($final && $byHand && $pend === 0 && $paid > 0) { $back = $ledger + $succ; $want = $back >= (int)$o['total'] ? 'refunded' : ($back > 0 ? 'partially_refunded' : 'paid');
        if ($o['payment_status'] !== $want) $list[] = "W_PS o$oid ps={$o['payment_status']} want=$want back=$back total={$o['total']}"; }
    $new = 0;
    foreach ($list as $x) { $k = preg_replace('/(credited|promised|amount)=[-\d]+.*$/', '', $x); if (isset($seen[$k])) continue; $seen[$k] = 1; $viol[] = "[$label] $x"; $new++; }
    if ($new) { fwrite(STDERR, "=== o$oid $label\n" . implode("\n", $hist[$oid] ?? []) . "\n"); foreach ($db->query("SELECT id,type,status,total_gross,total_net FROM invoices WHERE order_id=$oid")->fetchAll() as $d) fwrite(STDERR, '  ' . json_encode($d) . "\n");
        foreach ($db->query("SELECT id,amount,status,rma_id,credit_note_id FROM order_refunds WHERE order_id=$oid")->fetchAll() as $d) fwrite(STDERR, '  R ' . json_encode($d) . "\n"); }
};
$adminRefunded = function (int $id): string {
    try {
        if (Rma::settleAlreadyRefunded($id)) return 'settled';
        $rma = Rma::byId($id);
        if (Rma::refundInFlight((int)$rma['order_id'])) return 'refund in flight';
        $outside = Rma::refundedOutsideReturns((int)$rma['order_id']);
        $source = InvoiceService::byOrderId((int)$rma['order_id']);
        $q = InvoiceService::creditableQuantities($id);
        if (!$q) return 'nothing to credit';
        $keep = $outside > 0 && mt_rand(0, 1) === 1;
        if ($keep && InvoiceService::rmaCreditKeepingOutside((int)$source['id'], $id, $q) === 0) $keep = false;
        if ($outside > 0 && !$keep && InvoiceService::rmaCreditOwed((int)$source['id'], $id, $q, $outside)[1] === 0) return Rma::closeWithoutPayout($id) ? "closed w/o payout (outside $outside)" : 'close refused';
        $credit = InvoiceService::credit((int)$source['id'], $id, $q, 'admin-credit-' . $id . '-' . InvoiceService::creditAttempts($id), $outside > 0 && !$keep, $keep);
        return 'credit ' . (-(int)$credit['total_gross']) . " (outside $outside" . ($keep ? ' KEPT' : '') . ")";
    } catch (Throwable $e) { return 'REFUSED: ' . get_class($e) . ': ' . $e->getMessage(); }
};
$receive = function (int $rma): string { $r = Rma::byId($rma); if (!$r) return 'no rma';
    try { if ($r['status'] === 'requested') Rma::setStatus($rma, 'approved'); $dec = [];
        foreach (Rma::items($rma) as $ri) { $left = (int)$ri['quantity'] - (int)$ri['received_quantity']; if ($left > 0) $dec[(int)$ri['id']] = ['quantity' => $left, 'disposition' => 'restock']; }
        if (!$dec) return 'nothing to receive'; Rma::receive($rma, $dec, 'rc' . $rma . '-' . mt_rand()); return 'received'; } catch (Throwable $e) { return 'recv EXC ' . $e->getMessage(); } };
for ($it = 1; $it <= $n; $it++) {
    try {
        $lines = []; foreach ((array)array_rand(['A23' => 1, 'B19' => 1, 'C5' => 1, 'D23' => 1], mt_rand(1, 3)) as $k) $lines[$k] = mt_rand(1, 3);
        if (mt_rand(0, 3) === 0) $lines['EB'] = 1;
        $pay = ['bank_transfer', 'cod', 'card'][mt_rand(0, 2)];
        $in = ['country' => 'SK', 'payment_method' => $pay, 'shipping_method' => mt_rand(0, 4) ? 'gls' : ($pay === 'cod' ? 'gls' : 'pickup')];
        if (mt_rand(0, 9) < 3) $in['coupon_code'] = ['PCT15', 'ONCE', 'SHIPFREE'][mt_rand(0, 2)];
        $r = r36_checkout(array_map(fn($k, $q) => [$P[$k], $q], array_keys($lines), $lines), $in);
        if (empty($r['order_id'])) { $notes[] = "$it checkout refused " . ($r['error_code'] ?? ''); continue; }
        $oid = (int)$r['order_id'];
        $o = Orders::byId($oid);
        $hist[$oid][] = "$it create $pay {$in['shipping_method']} " . json_encode($lines) . ' ' . ($in['coupon_code'] ?? '') . " total={$o['total']} ship={$o['shipping_cost']}";
        if ($pay === 'card') { PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe'); $GLOBALS['captured'][$oid] = (int)$o['total']; }
        if ($pay === 'bank_transfer') { PaymentService::transitionPayment($oid, 'paid', 'admin.payment_confirmed', 0, 'bank_' . $oid); OrderWorkflow::transition($oid, 'paid', 'bank'); }
        $drain();
        foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'gls', 'T' . $sid);
        $o = Orders::byId($oid); if (!in_array($o['status'], ['shipped', 'delivered'], true)) OrderWorkflow::transition($oid, 'shipped', 't');
        // sometimes withdraw while on its way
        if (mt_rand(0, 3) === 0) { $o = Orders::byId($oid); $w = Withdrawal::submit($o, 'X', array_column(Withdrawal::openItems($o), 'id'), '', mt_rand(0, 1) ? $IBAN : null); $hist[$oid][] = 'withdraw on way ' . json_encode([$w['ok'], $w['error']]); }
        OrderWorkflow::transition($oid, 'delivered', 't'); $drain();
        if (!InvoiceService::byOrderId($oid)) { try { InvoiceService::issue($oid); } catch (Throwable $e) { $hist[$oid][] = 'issue: ' . $e->getMessage(); } }
        $drain();
        $check($oid, "it$it o$oid delivered");
        for ($s = 0, $k = mt_rand(3, 9); $s < $k; $s++) {
            $o = Orders::byId($oid); $act = mt_rand(0, 9); $res = '';
            if ($act <= 2) { // withdrawal statement
                $open = Withdrawal::openItems($o); if (!$open) { $res = 'withdraw: nothing open'; }
                else { $pickN = mt_rand(1, count($open)); shuffle($open); $sel = array_slice($open, 0, $pickN); $qs = [];
                    foreach ($sel as $l) if (mt_rand(0, 1)) $qs[(int)$l['id']] = mt_rand(1, (int)$l['quantity']);
                    $w = Withdrawal::submit($o, 'X', array_column($sel, 'id'), '', mt_rand(0, 2) ? $IBAN : null, $qs);
                    $res = 'withdraw ' . json_encode(array_map(fn($l) => $l['id'], $sel)) . ' q' . json_encode($qs) . ' -> ' . json_encode([$w['ok'], $w['error'], $w['rma_id']]);
                    if ($w['ok'] && !$w['rma_id'] && trim((string)$o['payment_id']) !== '') { // card: customer opens the return of the withdrawn lines
                        $units = (array)json_decode((string)$db->query("SELECT items FROM withdrawal_requests WHERE id=" . (int)$w['id'])->fetchColumn(), true);
                        [$ok, $rma, $err] = Rma::create($oid, null, 'withdrawal', $units); $res .= " rma=$ok/$rma/$err"; } }
            } elseif ($act === 3) { // shop/customer return of random units
                $units = []; foreach (Rma::returnableItems($oid) as $ri) { if ((int)$ri['digital'] === 1 || (int)$ri['returnable_quantity'] <= 0) continue; if (mt_rand(0, 1)) $units[(int)$ri['id']] = mt_rand(1, (int)$ri['returnable_quantity']); }
                if ($units) { [$ok, $rma, $err] = Rma::create($oid, null, 'return', $units, trim((string)$o['payment_id']) === '' && mt_rand(0, 1) ? $IBAN : null); $res = "return " . json_encode($units) . " -> $ok/$rma/$err"; } else $res = 'return: none';
            } elseif ($act <= 5) { // receive + refunded an open RMA
                $open = array_values(array_filter(Rma::forOrder($oid), fn($q) => in_array($q['status'], ['requested', 'approved', 'received'], true)));
                if ($open) { $q = $open[mt_rand(0, count($open) - 1)]; $res = 'rma' . $q['id'] . ' ' . $receive((int)$q['id']) . ' ' . $adminRefunded((int)$q['id']); $drain(); } else $res = 'refund: no open rma';
            } elseif ($act <= 7) { // payout confirm / cancel
                $aw = ManualRefundPayout::awaiting($o);
                if ($aw) { $a = $aw[mt_rand(0, count($aw) - 1)];
                    if (!$a['iban_usable'] && $a['rma_id'] > 0 && mt_rand(0, 1)) { $tok = ManualRefundPayout::issueIbanToken($a['rma_id']); $res .= 'link' . ($tok !== '' ? json_encode(ManualRefundPayout::confirmIbanByToken($tok, $IBAN)['ok']) : '-') . ' '; }
                    elseif (!$a['iban_usable'] && $a['rma_id'] > 0) { ManualRefundPayout::setIbanByAdmin($oid, $a['rma_id'], $IBAN, 'adm'); $res .= 'setiban '; }
                    if (mt_rand(0, 3)) $res .= "confirm{$a['refund_id']}=" . json_encode(ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent'));
                    else $res .= "cancel{$a['refund_id']}=" . json_encode(ManualRefundPayout::cancel($oid, $a['refund_id'], 'adm', 'bounced'));
                    $drain(); } else $res = 'payout: none';
            } else { // outside refund
                $bal = PaymentService::claimableRefund($oid);
                if ($bal > 1) { $a = max(1, (int)($bal * mt_rand(3, 50) / 100));
                    try { if (trim((string)$o['payment_id']) === '') { PaymentService::completeManualRefund($oid, $a, 'adm', 'by hand'); $res = "manual $a"; }
                        else { PaymentService::requestRefundAndQueue($oid, $a, 'rq-' . bin2hex(random_bytes(4))); $res = "shop $a"; } } catch (Throwable $e) { $res = 'outside EXC ' . $e->getMessage(); }
                    $drain(); } else $res = 'outside: no balance';
            }
            $hist[$oid][] = "  $res";
            if (str_contains($res, 'EXC') || str_contains($res, 'REFUSED')) $notes[] = "$it o$oid $res";
            $check($oid, "it$it o$oid s$s");
        }
        // final: receive+refund every open return, confirm all payouts
        foreach (Rma::forOrder($oid) as $q) if (in_array($q['status'], ['requested', 'approved', 'received'], true)) { $hist[$oid][] = '  final rma' . $q['id'] . ' ' . $receive((int)$q['id']) . ' ' . $adminRefunded((int)$q['id']); $drain(); }
        foreach (ManualRefundPayout::awaiting(Orders::byId($oid)) as $a) { if (!$a['iban_usable'] && $a['rma_id'] > 0) ManualRefundPayout::setIbanByAdmin($oid, $a['rma_id'], $IBAN, 'adm'); $hist[$oid][] = "  final confirm{$a['refund_id']}=" . json_encode(ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent')); }
        $drain();
        $check($oid, "it$it o$oid FINAL", true);
        if ($verbose) echo "$it o$oid " . implode(' |', $hist[$oid]) . "\n";
    } catch (Throwable $e) { $notes[] = "$it EXC " . get_class($e) . ': ' . substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine(); }
}
echo json_encode(['driver' => $driver, 'seed' => $seed, 'orders' => $n, 'violations' => count($viol)]), "\n";
foreach (array_slice($viol, 0, 30) as $x) echo "VIOL ", substr($x, 0, 400), "\n";
foreach (array_slice($notes, 0, 20) as $l) echo "  NOTE ", substr($l, 0, 300), "\n";
foreach (array_slice($log, 0, 10) as $l) echo "  LOG ", substr($l, 0, 300), "\n";

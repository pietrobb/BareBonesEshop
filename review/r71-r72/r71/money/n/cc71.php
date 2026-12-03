<?php
// R71 MySQL races on the new money paths. php cc71.php setup db N | child db mode start idx | check db
// Set P: bank-transfer orders delivered, withdrawn, received, "Refunded": a payout awaits (IBAN set by the admin).
// Set W: bank-transfer orders delivered, nothing withdrawn. Set L: like P but the IBAN is from the withdrawal form, unconfirmed, a link token issued.
// modes: confirm | cancel | manual (completeManualRefund of the claimable rest) | refund (admin "Refunded" of a second return on P) | withdraw (W) | link (L)
require __DIR__ . '/lib50.php';
[, $role, $target] = $argv;
$db = r50_boot('mysql', $target, $role === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$IBAN = 'SK3112000000198742637541';
$state = getenv('R50_JOBDIR') . "/../cc71_$target.json";
$log = [];
if ($role === 'setup') {
    $N = (int)$argv[3];
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    $A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000000]); $B = r50_product($db, 'default', 'B19', 1250, 'eur', [$wh => 1000000], 'simple', 'deny', 'reduced');
    $mk = function () use ($A, $B, &$log) { $r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
        PaymentService::transitionPayment($oid, 'paid', 'admin.payment_confirmed', 0, 'bank_' . $oid); OrderWorkflow::transition($oid, 'paid', 'bank'); r50_drain($log, 50, true);
        foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'gls', 'T'); if (Orders::byId($oid)['status'] !== 'shipped') OrderWorkflow::transition($oid, 'shipped', 't'); OrderWorkflow::transition($oid, 'delivered', 't'); r50_drain($log, 50, true);
        if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid); return $oid; };
    $refund = function (int $rma) { Rma::setStatus($rma, 'approved'); $dec = []; foreach (Rma::items($rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
        Rma::receive($rma, $dec, 'rc' . $rma); $r = Rma::byId($rma); $src = InvoiceService::byOrderId((int)$r['order_id']);
        return InvoiceService::credit((int)$src['id'], $rma, InvoiceService::creditableQuantities($rma), 'admin-credit-' . $rma . '-' . InvoiceService::creditAttempts($rma)); };
    $st = ['P' => [], 'W' => [], 'L' => []];
    for ($i = 0; $i < $N; $i++) {
        $oid = $mk(); $items = Orders::items($oid); $o = Orders::byId($oid);
        // first line (A x2) withdrawn, the second (B x2) returned separately and left received for the "refund" racer
        $w = Withdrawal::submit($o, 'X', [(int)$items[0]['id']], '', $IBAN); $w['rma_id'] = (int)Db::get()->query("SELECT rma_id FROM withdrawal_requests WHERE id=" . (int)$w['id'])->fetchColumn(); ManualRefundPayout::setIbanByAdmin($oid, (int)$w['rma_id'], $IBAN, 'adm'); $refund((int)$w['rma_id']);
        [$ok, $rma2] = Rma::create($oid, null, 'return', [(int)$items[1]['id'] => 2], $IBAN); Rma::setStatus((int)$rma2, 'approved');
        $dec = []; foreach (Rma::items((int)$rma2) as $ri) $dec[(int)$ri['id']] = ['quantity' => 2, 'disposition' => 'restock']; Rma::receive((int)$rma2, $dec, 'rc2' . $rma2);
        $st['P'][] = ['oid' => $oid, 'refund' => ManualRefundPayout::awaiting(Orders::byId($oid))[0]['refund_id'], 'rma2' => (int)$rma2];
        $st['W'][] = ['oid' => $mk()];
        $oid = $mk(); $o = Orders::byId($oid); $w = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); $w['rma_id'] = (int)Db::get()->query("SELECT rma_id FROM withdrawal_requests WHERE id=" . (int)$w['id'])->fetchColumn(); $refund((int)$w['rma_id']);
        // R71: issueIbanToken() fails on MySQL (rp71_ibantoken.php): the token is planted as it would store it
        $tok = bin2hex(random_bytes(24)) . sprintf('%08x', time()); Db::get()->prepare('UPDATE rma_requests SET iban_token = ? WHERE id = ?')->execute([hash('sha256', $tok), (int)$w['rma_id']]);
        $st['L'][] = ['oid' => $oid, 'rma' => (int)$w['rma_id'], 'token' => $tok, 'refund' => ManualRefundPayout::awaiting(Orders::byId($oid))[0]['refund_id']];
    }
    r50_drain($log, 2000, true);
    file_put_contents($state, json_encode($st)); echo "setup ok ", json_encode(array_map('count', $st)), " ", json_encode($log), "\n"; exit;
}
$st = json_decode((string)file_get_contents($state), true);
if ($role === 'check') {
    $v = [];
    $mails = []; foreach (glob(getenv('R50_JOBDIR') . '/pending/*.json') ?: [] as $f) { $j = json_decode(file_get_contents($f), true); if (($j['type'] ?? '') === 'email_send') { $k = ($j['payload']['template'] ?? '') . ':' . (int)($j['payload']['order_id'] ?? 0); $mails[$k] = ($mails[$k] ?? 0) + 1; } }
    foreach (array_merge($st['P'], $st['W'], $st['L']) as $e) { $oid = $e['oid']; $o = Orders::byId($oid);
        $paid = (int)$o['total']; $ledger = PaymentService::refundedAmount($oid);
        $pend = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchColumn();
        $succ = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='succeeded'")->fetchColumn();
        if ($ledger + $pend + $succ > $paid) $v[] = "OVER o$oid ledger=$ledger pend=$pend succ=$succ paid=$paid";
        $cred = 0; foreach ($db->query("SELECT total_gross FROM invoices WHERE order_id=$oid AND type='credit_note' AND status<>'cancelled'")->fetchAll(PDO::FETCH_COLUMN) as $g) $cred -= (int)$g;
        if ($cred !== $ledger + $pend + $succ) $v[] = "CN_NE o$oid cred=$cred money=" . ($ledger + $pend + $succ);
        $wu = []; foreach (Withdrawal::forOrder($oid) as $w) foreach ((array)json_decode((string)$w['items'], true) as $iid => $q) $wu[$iid] = ($wu[$iid] ?? 0) + (int)$q;
        foreach (Orders::items($oid) as $it) if (($wu[$it['id']] ?? 0) > (int)$it['quantity']) $v[] = "WITHDRAWN_TWICE o$oid item{$it['id']} " . $wu[$it['id']];
        $rmas = (int)$db->query("SELECT COUNT(*) FROM rma_requests WHERE order_id=$oid")->fetchColumn();
        if (($mails["refund_issued:$oid"] ?? 0) > (int)$db->query("SELECT COUNT(*) FROM order_refunds WHERE order_id=$oid AND status='succeeded'")->fetchColumn() + (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status IN ('partially_refunded','refunded','refund_succeeded') AND amount > 0")->fetchColumn()) $v[] = "MAIL_DUP o$oid " . $mails["refund_issued:$oid"];
        if ($o['payment_status'] === 'refunded' && $ledger + $succ < $paid) $v[] = "PS_REFUNDED_EARLY o$oid";
        if ($ledger + $succ >= $paid && $pend === 0 && $o['payment_status'] !== 'refunded') $v[] = "PS_NOT_REFUNDED o$oid ps={$o['payment_status']}";
    }
    $wd = []; foreach ($st['W'] as $e) $wd[] = count(Withdrawal::forOrder($e['oid'])) . '/' . (int)$db->query("SELECT COUNT(*) FROM rma_requests WHERE order_id={$e['oid']}")->fetchColumn();
    echo "withdraw statements/rmas per W order: ", implode(' ', array_count_values($wd) ? array_map(fn($k, $c) => "$k x$c", array_keys(array_count_values($wd)), array_count_values($wd)) : []), "\n";
    $ls = []; foreach ($st['L'] as $e) { $r = Rma::byId($e['rma']); $ls[] = ($r['iban_source'] ?? '') . '/' . ($r['iban_confirmed_at'] ? 'c' : '-'); } echo "link rmas: ", json_encode(array_count_values($ls)), "\n";
    echo "violations=", count($v), " ", json_encode(array_slice($v, 0, 12)), "\n"; exit;
}
[, , , $mode, $start, $idx] = $argv;
while (microtime(true) < (float)$start) usleep(200);
$res = []; $c = function ($k) use (&$res) { $res[$k] = ($res[$k] ?? 0) + 1; };
$list = $mode === 'withdraw' ? $st['W'] : ($mode === 'link' || $mode === 'lconfirm' ? $st['L'] : $st['P']);
if ((int)$idx % 2) $list = array_reverse($list);
foreach ($list as $e) { $oid = $e['oid'];
    try {
        switch ($mode) {
            case 'confirm': $c('confirm ' . json_encode(ManualRefundPayout::confirm($oid, $e['refund'], 'adm' . $idx, 'sent'))); break;
            case 'cancel': $c('cancel ' . json_encode(ManualRefundPayout::cancel($oid, $e['refund'], 'adm' . $idx, 'bounced'))); break;
            case 'lconfirm': $c('lconfirm ' . json_encode(ManualRefundPayout::confirm($oid, $e['refund'], 'adm' . $idx, 'sent'))); break;
            case 'manual': $b = PaymentService::claimableRefund($oid); if ($b > 0) { PaymentService::completeManualRefund($oid, $b, 'adm' . $idx, 'rest'); $c('manual ok'); } else $c('manual none'); break;
            case 'refund': $r = Rma::byId($e['rma2']); $src = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities($e['rma2']); if (!$q) { $c('refund nothing'); break; }
                $out = Rma::refundedOutsideReturns($oid); if (Rma::refundInFlight($oid)) { $c('refund inflight'); break; }
                InvoiceService::credit((int)$src['id'], $e['rma2'], $q, 'admin-credit-' . $e['rma2'] . '-' . InvoiceService::creditAttempts($e['rma2']), $out > 0, false); $c('refund ok'); break;
            case 'withdraw': $o = Orders::byId($oid); $w = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); $c('withdraw ' . ($w['ok'] ? 'ok' : $w['error'])); break;
            case 'link': $r = ManualRefundPayout::confirmIbanByToken($e['token'], (int)$idx % 2 ? $IBAN : 'CZ6508000000192000145399'); $c('link ' . ($r['ok'] ? 'ok' : $r['error'])); break;
        }
    } catch (Throwable $ex) { $c('EXC ' . get_class($ex) . ': ' . substr($ex->getMessage(), 0, 120)); }
}
echo json_encode([$mode . $idx => $res]), "\n";

<?php
// R61: bank-transfer orders, returns refunded by hand through the admin handler's steps (credit, completeRefund
// manual-admin, mailManualItemRefund, settleManualItemRefund): payment refunded exactly when 100 % went back.
// Also: the "Refunded in full: {amount}" amount (Rma::owedKeepingOutside) == the credit it then issues.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite';
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/rp61_settle.db' : 'bbe_r71_money_n_settle', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]);
$C = r50_product($db, 'default', 'C5', 899, 'eur', [$wh => 1000], 'simple', 'deny', 'reduced2');
$log = [];
$mk = function () use ($A, $C, &$log) {
    $r = r36_checkout([[$A, 1], [$C, 2]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']);
    $o = (int)$r['order_id'];
    OfflinePaymentQueue::confirm($o, 'admin', 'paid'); r50_drain($log, 100, true);
    if (!InvoiceService::byOrderId($o)) InvoiceService::issue($o);
    OrderWorkflow::transition($o, 'shipped', 'x'); OrderWorkflow::transition($o, 'delivered', 'x'); r50_drain($log, 100, true);
    return $o;
};
$ret = function (int $o, array $units) { [$ok, $rma, $err] = Rma::create($o, null, 'return', $units); if (!$ok) throw new RuntimeException("rma $err"); Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma"); return (int)$rma; };
// handleRmaStatus() status=refunded, outside_refund=$choice
$handler = function (int $id, string $choice) use (&$log) {
    if (Rma::settleAlreadyRefunded($id)) return 'settled';
    $rma = Rma::byId($id); $oid = (int)$rma['order_id'];
    $outside = Rma::refundedOutsideReturns($oid);
    $keep = $outside > 0 && $choice === 'keep';
    $source = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities($id);
    $shown = $outside > 0 ? Rma::owedKeepingOutside($id, $oid) : null;
    [, $due] = Rma::owedAfterOutside($id, $oid);
    if ($outside > 0 && !$keep && InvoiceService::rmaCreditOwed((int)$source['id'], $id, $q, $outside)[1] === 0) { Rma::closeWithoutPayout($id); r50_drain($log, 100, true); return "closed w/o payout (outside $outside)"; }
    try { $credit = InvoiceService::credit((int)$source['id'], $id, $q, 'admin-credit-' . $id . '-' . InvoiceService::creditAttempts($id), $outside > 0 && !$keep, $keep); }
    catch (Throwable $e) { return 'REFUSED ' . $e->getMessage() . ($shown !== null ? " (button showed $shown)" : ''); }
    if (trim((string)(Orders::byId($oid)['payment_id'] ?? '')) === '' && Rma::completeRefund((int)$credit['refund_id'], 'manual-admin')) {
        PaymentService::mailManualItemRefund($oid, (int)(Rma::refundById((int)$credit['refund_id'])['amount'] ?? 0), (int)$credit['id']);
        PaymentService::settleManualItemRefund($oid);
    }
    r50_drain($log, 100, true);
    $g = -(int)$credit['total_gross'];
    $flag = $keep ? ($shown === $g ? ' [shown==paid]' : " [SHOWN $shown != PAID $g]") : (!$keep && $outside > 0 ? ($due === $g ? ' [due==paid]' : " [DUE $due != PAID $g]") : '');
    return "credit $g ($choice, outside $outside)$flag";
};
$state = function (int $o) use ($db) { $ord = Orders::byId($o); $back = PaymentService::refundedAmount($o) + (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$o AND status='succeeded'")->fetchColumn();
    $pct = $back * 100 / (int)$ord['total']; $ok = ($back >= (int)$ord['total']) === ($ord['payment_status'] === 'refunded') ? 'OK' : 'WRONG';
    $mv = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$o AND idempotency_key LIKE 'manual_item_refunded_%'")->fetchColumn();
    return sprintf('back %d of %d (%.1f%%) payment=%s status=%s claimable=%d %s; transition rows %d; cn_check %s', $back, $ord['total'], $pct, $ord['payment_status'], $ord['status'], PaymentService::claimableRefund($o), $ok, $mv, json_encode(cn_check($db, [$o])));
};
$items = fn(int $o) => array_column(Orders::items($o), 'id', 'sku');
$cases = [
    'A outside1500 keep+keep' => [1500, [['C5', 'keep'], ['A23', 'keep']], 0],
    'B no outside, all goods' => [0, [['C5', ''], ['A23', '']], 0],
    'C outside1500 keep C5 only' => [1500, [['C5', 'keep']], 0],
    'D outside1500 deduct+deduct' => [1500, [['C5', 'deduct'], ['A23', 'deduct']], 0],
    'E all goods then shipping by hand' => [0, [['C5', ''], ['A23', '']], -1],
    'F outside4000 keep A23' => [4000, [['A23', 'keep']], 0],
    'G outside1500 deduct C5 keep A23' => [1500, [['C5', 'deduct'], ['A23', 'keep']], 0],
    'H outside1500 keep A23 then deduct C5' => [1500, [['A23', 'keep'], ['C5', 'deduct']], 0],
    'I outside 1 keep both' => [1, [['C5', 'keep'], ['A23', 'keep']], 0],
    'J outside 5187-1 keep A23' => [5186, [['A23', 'keep']], 0],
];
foreach ($cases as $name => [$outside, $steps, $after]) {
    $o = $mk(); $it = $items($o);
    echo "== $name: order $o total ", Orders::byId($o)['total'], "\n";
    if ($outside > 0) { PaymentService::completeManualRefund($o, $outside, 'admin', 'discount'); r50_drain($log, 100, true); echo "  outside $outside: ", $state($o), "\n"; }
    foreach ($steps as [$sku, $choice]) {
        $q = $sku === 'C5' ? 2 : 1;
        echo "  return $sku x$q $choice: ", $handler($ret($o, [(int)$it[$sku] => $q]), $choice), "\n    ", $state($o), "\n";
    }
    if ($after === -1) { $left = PaymentService::claimableRefund($o); try { PaymentService::completeManualRefund($o, $left, 'admin', 'shipping'); r50_drain($log, 100, true); echo "  manual rest $left: ", $state($o), "\n"; } catch (Throwable $e) { echo "  manual rest $left REFUSED ", $e->getMessage(), "\n"; } }
    // a second settle must not move anything again
    PaymentService::settleManualItemRefund($o); r50_drain($log, 100, true);
    echo "  after 2nd settle: ", $state($o), "\n";
}
$mails = array_filter($log, fn($l) => str_contains($l, 'refund'));
echo "mail-ish jobs: ", count($mails), "\n";

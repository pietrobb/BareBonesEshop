<?php
// R76: R75 #9 money side. On-account order (A 41.98 kept + B returned and credited on the unpaid invoice), then the
// company pays the ORIGINAL invoice total: the admin's "Record manual refund" field is pre-filled (Orders.php:348 expression)
// and submitted as is. Expect: only the overpayment paid back, no credit note, money held = documents.
// Also a COD order cancelled whole with money recorded (flagged): the prefill and its submission.
// php n9_prefill.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db); $log = [];
$A = r50_product($db, 'default', 'A', 4198, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 15376, 'eur', [$wh => 100]);
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$prefill = function (array $o): int { $bal = PaymentService::refundableBalance((int)$o['id']); $ex = PaymentService::excessOutstanding($o); return $ex > 0 ? min($ex, $bal) : $bal; };
$report = function (int $oid, string $t) use ($db, $sum) {
    $o = Orders::byId($oid);
    $paid = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $out = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('partially_refunded','refunded','refund_succeeded')");
    $docs = $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
    echo "$t: {$o['status']}/{$o['payment_status']} paid=$paid out=$out held=" . ($paid - $out) . " docs=$docs excess_out=" . PaymentService::excessOutstanding($o) . " refundable=" . PaymentService::refundableBalance($oid) . "\n   docs: " . r73_docs($db, $oid) . "\n";
};
$c = r73_company($db, 'n9', 1000000);
$oid = (int)r73_order_as($c, [[$A, 1], [$B, 1]], 'invoice')['order_id'];
foreach (['processing', 'shipped', 'delivered'] as $s) { OrderWorkflow::transition($oid, $s, 'x'); r50_drain($log); }
$it = Orders::items($oid);
[$ok, $id] = Rma::create($oid, null, 'return', [(int)$it[1]['id'] => 1]);
Rma::setStatus((int)$id, 'approved'); Rma::receive((int)$id, [(int)Rma::items((int)$id)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'rc' . $id); r50_drain($log, 200, true);
InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$id, InvoiceService::creditableQuantities((int)$id), 'cr-' . $id, false, false); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo "company pays the original total " . $o['total'] . " (owes " . PaymentService::debt($o) . "): flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'statement', 'admin')) . "\n"; r50_drain($log, 200, true);
$o = Orders::byId($oid); $report($oid, 'before');
$v = $prefill($o); echo "prefill=$v (old prefill = refundable balance " . PaymentService::refundableBalance($oid) . ")\n";
PaymentService::completeManualRefund($oid, $v, 'admin', 'overpayment back'); r50_drain($log, 200, true);
$o = Orders::byId($oid); $report($oid, 'after'); echo "prefill now=" . $prefill($o) . "\n";
foreach ($log as $l) if (str_starts_with($l, 'JOBFAIL')) echo "LOG $l\n";

<?php
// R74: sibling of R73 #2/#14 the fixes did not cover - an on-account order NOT cancelled whose return was credited against
// the unpaid invoice (140 EUR invoice, 60 EUR credited, owes 80): Awaiting payments lists 140 and its confirmation records
// 140 received; the company paying the original 140 by hand is not flagged; paying back the 60 then issues a second credit
// note (documents 20 EUR for 80 EUR kept). php o2_overpay_rma.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$order = function (string $code) use ($db, $A, $B, &$log) {
    $c = r73_company($db, $code);
    $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
    foreach (['processing', 'shipped', 'delivered'] as $s) { OrderWorkflow::transition($oid, $s, 'x'); r50_drain($log); }
    $it = Orders::items($oid);
    [$ok, $id] = Rma::create($oid, null, 'return', [(int)$it[1]['id'] => 2]);
    Rma::setStatus((int)$id, 'approved'); Rma::receive((int)$id, [(int)Rma::items((int)$id)[0]['id'] => ['quantity' => 2, 'disposition' => 'restock']], 'rc' . $id); r50_drain($log, 200, true);
    InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$id, InvoiceService::creditableQuantities((int)$id), 'cr-' . $id, false, false); r50_drain($log, 200, true);
    return $oid;
};
$rev = fn() => Orders::stats()['revenue'];
$show = fn(string $t, int $oid) => print("  $t: " . r73_state($db, $oid) . " claimable=" . PaymentService::claimableRefund($oid) . "\n    tx: " . r73_tx($db, $oid) . "\n    docs: " . r73_docs($db, $oid) . "\n    revenue(all orders)=" . $rev() . "\n");

echo "== O1 Awaiting payments (B returned and credited 6000 on the unpaid invoice; owes 8000)\n";
$oid = $order('o1');
foreach (OfflinePaymentQueue::awaiting() as $row) if ((int)$row['id'] === $oid) echo "  listed amount_due=" . $row['amount_due'] . " (documents: " . $sum("SELECT SUM(total_gross) FROM invoices WHERE order_id=$oid AND status='issued'") . ")\n";
echo "  confirm (company transferred 8000) -> " . json_encode(OfflinePaymentQueue::confirm($oid, 'admin', 'bank statement 80 EUR')) . "\n"; r50_drain($log, 200, true);
$show('after confirm', $oid);
$db->exec("UPDATE orders SET status='cancelled', payment_status='refunded' WHERE id=$oid"); // out of the revenue for O2

echo "== O2 the company pays the original invoice total 14000; recorded by hand, then the 6000 overpayment paid back\n";
$oid = $order('o2');
$o = Orders::byId($oid);
echo "  shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', 14000) . " excess warning=" . PaymentService::adminPaymentExcess($o, 'paid', 14000) . " flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 14000, 'statement 140', 'admin')) . "\n"; r50_drain($log, 200, true);
$show('after payment', $oid);
PaymentService::completeManualRefund($oid, 6000, 'admin', 'overpayment sent back'); r50_drain($log, 200, true);
$show('after paying back 6000', $oid);
echo "  (shop keeps 8000 for A x2: documents should total 8000, VAT on 8000)\n";
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

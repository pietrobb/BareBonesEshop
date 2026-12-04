<?php
// R73: B2B credit exposure (companyOpenTotal) and owed amount vs documents after part shipping/cancel/returns on account.
// Usage: php s2_credit.php sqlite|mysql <file|db>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$exp = fn(int $cust) => Customers::companyOpenTotal((int)Customers::commerceProfile($cust)['company_id']);
$docSum = fn(int $oid) => (int)$db->query("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'")->fetchColumn();
$rma = function (int $oid, array $units) use (&$log) {
    [$ok, $id, $err] = Rma::create($oid, null, 'return', $units); if (!$ok) return "rma refused $err";
    Rma::setStatus((int)$id, 'approved'); $dec = []; foreach (Rma::items((int)$id) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$id, $dec, 'rc' . $id); r50_drain($log, 200, true);
    $src = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$id);
    try { $cn = InvoiceService::credit((int)$src['id'], (int)$id, $q, 'admin-credit-' . $id, false, false); r50_drain($log, 200, true); return 'credited ' . (-(int)$cn['total_gross']); }
    catch (Throwable $e) { return 'credit EXC ' . $e->getMessage(); }
};
$line = fn(string $t, int $oid, int $cust) => print("$t: " . r73_state($db, $oid) . "\n   docs=" . $docSum($oid) . " exposure=" . $exp($cust) . " tx: " . r73_tx($db, $oid) . "\n");

echo "== C1: on account, delivered, 1 of 2 lines returned and credited while unpaid\n";
$c = r73_company($db, 'c1');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
OrderWorkflow::transition($oid, 'shipped', 'shipped'); r50_drain($log);
OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log);
$it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[1]['id'] => 2]) . "\n";
$line('after return of B', $oid, $c);
echo "  admin payment shortfall for 8000: " . PaymentService::adminPaymentShortfall(Orders::byId($oid), 'paid', 8000) . "\n";

echo "  order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
echo "== C5: on account, delivered, every line returned through RMA and credited while unpaid\n";
$c = r73_company($db, 'c5');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
OrderWorkflow::transition($oid, 'shipped', 'shipped'); r50_drain($log);
OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log);
$it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[0]['id'] => 2, (int)$it[1]['id'] => 2]) . "\n";
$line('after full RMA return', $oid, $c);
echo "  order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
$r = r73_order_as($c, [[$A, 3]], 'invoice');
echo "  next 120 EUR order on invoice (limit 150, nothing owed): " . json_encode(array_intersect_key($r, array_flip(['success', 'total', 'error_code']))) . "\n";
if (!empty($r['order_id'])) { OrderWorkflow::transition((int)$r['order_id'], 'cancelled', 'cleanup'); r50_drain($log, 200, true); }
echo "== C2: on account, A shipped, rest cancelled, then A returned and credited (unpaid)\n";
$c = r73_company($db, 'c2');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
$sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled'); r50_drain($log, 200, true);
$line('after cancel', $oid, $c);
$it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[0]['id'] => 2]) . "\n";
$line('after return of A', $oid, $c);
$o = Orders::byId($oid);
echo "  order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
echo "  owedAfterCancel=" . PaymentService::owedAfterCancel($o) . " (nothing is owed: goods back, invoice fully credited)\n";
$r = r73_order_as($c, [[$A, 3]], 'invoice');
echo "  next 120 EUR order on invoice (limit 150, nothing owed): " . json_encode(array_intersect_key($r, array_flip(['success', 'total', 'error_code']))) . "\n";
if (!empty($r['order_id'])) { OrderWorkflow::transition((int)$r['order_id'], 'cancelled', 'cleanup'); r50_drain($log, 200, true); }

echo "== C3: on account, A shipped, rest cancelled, then the transfer arrives and admin confirms it in Awaiting payments\n";
$c = r73_company($db, 'c3');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
$sid = r73_ship($oid, $wh, [0 => 2]);
$listed = array_column(OfflinePaymentQueue::awaiting(), 'id');
echo "  listed in Awaiting payments before cancel: " . json_encode(in_array($oid, array_map('intval', $listed), true)) . "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled'); r50_drain($log, 200, true);
$listed = array_column(OfflinePaymentQueue::awaiting(), 'id');
echo "  listed after cancel (owes 8000): " . json_encode(in_array($oid, array_map('intval', $listed), true)) . "\n";
try { $rec = OfflinePaymentQueue::confirm($oid, 'admin', 'bank statement 80 EUR'); r50_drain($log, 200, true); echo "  confirm -> " . json_encode($rec) . "\n"; } catch (Throwable $e) { echo "  confirm EXC " . get_class($e) . ': ' . $e->getMessage() . "\n"; }
$line('after confirm', $oid, $c);
echo "  incidents: " . json_encode($db->query("SELECT code, severity FROM operational_incidents ORDER BY occurred_at DESC LIMIT 3")->fetchAll()) . "\n";

echo "== C4: on account, A shipped, rest cancelled; company pays 8000; then A returned -> credit/refund\n";
$c = r73_company($db, 'c4');
$oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
$sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled'); r50_drain($log, 200, true);
PaymentService::recordAdminPayment(Orders::byId($oid), 'paid', 8000, 'bank', 'admin'); r50_drain($log, 200, true);
$line('after payment', $oid, $c);
$it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[0]['id'] => 1]) . "\n";
$line('after return of 1 A', $oid, $c);
$rq = $db->query("SELECT id, amount, status FROM order_refunds WHERE order_id=$oid")->fetchAll();
echo "  order_refunds: " . json_encode($rq) . "  claimable=" . PaymentService::claimableRefund($oid) . "\n";
foreach ($log as $l) echo "LOG $l\n";

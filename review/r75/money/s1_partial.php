<?php
// R73: part shipped, rest cancelled - money paths after the R72 #4/#5/#12 fix. Usage: php s1_partial.php sqlite|mysql <file|db>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$guest = fn(string $pay, array $x = []) => r36_checkout([[$A, 2], [$B, 2]], $x + ['country' => 'SK', 'payment_method' => $pay, 'shipping_method' => $pay === 'cod' ? 'gls' : 'pickup']);

echo "== A: cash on delivery, parcel 1 (A x2) shipped, rest cancelled, parcel 1 delivered and its COD collected\n";
$r = $guest('cod'); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
echo "order total={$o['total']} pay={$o['payment_status']} status={$o['status']}\n";
$sid = r73_ship($oid, $wh, [0 => 2]); r50_drain($log, 200, true);
echo "parcel cod_amount=" . $db->query("SELECT cod_amount FROM shipments WHERE id=$sid")->fetchColumn() . " docs: " . r73_docs($db, $oid) . "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
echo "after cancel: " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n";
$tn = $db->query("SELECT tracking_number FROM shipments WHERE id=$sid")->fetchColumn();
r73_deliver_parcel($db, $sid);
echo "parcel delivered (COD collected by carrier): " . r73_state($db, $oid) . "\n  canIssue=" . json_encode(InvoiceService::canIssue(Orders::byId($oid))) . "\n";
try { $inv = InvoiceService::issue($oid); echo "  InvoiceService::issue -> " . json_encode(array_intersect_key((array)$inv, array_flip(['number','total_gross','status']))) . "\n"; } catch (Throwable $e) { echo "  InvoiceService::issue EXC " . get_class($e) . ': ' . $e->getMessage() . "\n"; }
$o = Orders::byId($oid);
$owed = PaymentService::owedAfterCancel($o);
$cod = (int)$db->query("SELECT cod_amount FROM shipments WHERE id=$sid")->fetchColumn();
echo "  the carrier remits the parcel's COD $cod; admin records it: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', $cod) . " (refused: 'A payment below the order total does not pay the order')\n";
PaymentService::recordAdminPayment($o, 'paid', $owed, 'COD remittance', 'admin'); r50_drain($log, 200, true);
echo "admin records the COD remittance of $owed: " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n";
try { $inv = InvoiceService::issue($oid); echo "  InvoiceService::issue -> " . json_encode(array_intersect_key((array)$inv, array_flip(['number','total_gross','status']))) . "\n"; } catch (Throwable $e) { echo "  InvoiceService::issue EXC " . get_class($e) . ': ' . $e->getMessage() . "\n"; }
echo "  docs now: " . r73_docs($db, $oid) . "\n";

echo "== B: card paid, part shipped, rest cancelled (refund 6000), then shipped part returned through RMA and refunded\n";
$r = $guest('card'); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
$GLOBALS['captured'][$oid] = (int)$o['total'];
r73_pay_webhook($oid, (int)$o['total']); r50_drain($log, 200, true);
$sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); r50_drain($log, 200, true);
echo "after cancel: " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n";
$items = Orders::items($oid);
[$ok, $rmaId, $err] = Rma::create($oid, null, 'return', [(int)$items[0]['id'] => 2]);
echo "rma create: " . json_encode([$ok, $rmaId, $err]) . "\n";
if ($ok) {
    Rma::setStatus((int)$rmaId, 'approved'); $dec = []; foreach (Rma::items((int)$rmaId) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$rmaId, $dec, 'rc' . $rmaId); r50_drain($log, 200, true);
    $src = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$rmaId);
    try { $cn = InvoiceService::credit((int)$src['id'], (int)$rmaId, $q, 'admin-credit-' . $rmaId, false, false); echo "credit: " . (-(int)$cn['total_gross']) . "\n"; } catch (Throwable $e) { echo "credit EXC " . $e->getMessage() . "\n"; }
    r50_drain($log, 200, true);
}
echo "after return: " . r73_state($db, $oid) . "\n  tx: " . r73_tx($db, $oid) . "\n  docs: " . r73_docs($db, $oid) . "\n  provider refunded: " . (R50Gateway::$refunded['o' . $oid] ?? 0) . "\n";
foreach ($log as $l) echo "LOG $l\n";

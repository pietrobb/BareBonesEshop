<?php
// R61 (cn_prop61 seed 51, order 17): B19x3 + BK (PCT15, packeta, card). Shop refund 387; B19 shipped, BK cancelled
// (unshipped rest refunded); shop refund 1921; B19x3 returned, "Refunded" (deduct); rest refunded.
// R61's poolsAfterUnshippedSpill() moves the outside money's 5 % pool to 19 % but outsideLines()/linesLess() still take
// the net off per outsideCredited() (the outside notes' own 19 % net): the 19 % line keeps its net, VAT 49 on 879.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite'; $r1 = (int)($argv[2] ?? 387); $r2 = (int)($argv[3] ?? 1921);
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/rp61_offrate.db' : 'bbe_r71_money_b_offrate', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$B = r50_product($db, 'default', 'B19', 1250, 'eur', [$wMain => 100], 'simple', 'deny', 'reduced');
$BK = r50_product($db, 'default', 'BK', 1590, 'eur', [$wAux => 100], 'simple', 'deny', 'books');
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$log = [];
$r = r36_checkout([[$B, 3], [$BK, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'packeta', 'coupon_code' => 'PCT15']);
$o = (int)$r['order_id']; $t = (int)Orders::byId($o)['total']; $GLOBALS['captured'][$o] = $t;
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$o", 'data' => ['order_id' => $o, 'amount' => $t, 'currency' => 'eur', 'payment_intent' => 'pi_' . $o]], 'stripe'); r50_drain($log, 100, true);
$inv = InvoiceService::issue($o);
echo "order $t invoice {$inv['vat_breakdown']}\n";
PaymentService::requestRefundAndQueue($o, $r1, 'rq1'); r50_drain($log, 100, true);
foreach (Fulfillment::planOrder($o) as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=$sid")->fetchColumn() === $wMain) Fulfillment::ship((int)$sid);
OrderWorkflow::transition($o, 'cancelled', 'BK not available'); r50_drain($log, 100, true);
echo "after cancel refunded ", PaymentService::refundedAmount($o), "\n";
PaymentService::requestRefundAndQueue($o, $r2, 'rq2'); r50_drain($log, 100, true);
$by = array_column(Orders::items($o), 'id', 'sku');
[$ok, $rma, $err] = Rma::create($o, null, 'return', [(int)$by['B19'] => 3]); if (!$ok) die("rma refused $err\n"); Rma::setStatus((int)$rma, 'approved');
$dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma");
$src = InvoiceService::byOrderId($o); $q = InvoiceService::creditableQuantities((int)$rma); $outside = Rma::refundedOutsideReturns($o);
[$full, $owed, $ded] = InvoiceService::rmaCreditOwed((int)$src['id'], (int)$rma, $q, $outside);
echo "return B19x3: outside $outside full $full owed $owed deduction ", json_encode($ded), "\n";
$c = InvoiceService::credit((int)$src['id'], (int)$rma, $q, "admin-credit-$rma-0", true, false); r50_drain($log, 100, true);
echo "  credit ", -(int)$c['total_gross'], "; cn_check now ", json_encode(cn_check($db, [$o])), "\n";
$left = PaymentService::claimableRefund($o); PaymentService::requestRefundAndQueue($o, $left, 'rest'); r50_drain($log, 100, true);
echo "rest refunded $left; refunded ", PaymentService::refundedAmount($o), " of $t\n";
foreach ($db->query("SELECT id, number, total_gross, vat_breakdown FROM invoices WHERE order_id=$o ORDER BY id")->fetchAll() as $x) {
    echo "   {$x['number']} {$x['total_gross']} {$x['vat_breakdown']}\n";
    foreach ($db->query("SELECT rma_item_id, gross, net, vat, rate_basis_points FROM credit_note_items WHERE credit_note_id={$x['id']}")->fetchAll() as $li) echo "      ", json_encode($li), "\n";
}
echo "  cn_check (final): ", json_encode(cn_check($db, [$o], true)), "\n";

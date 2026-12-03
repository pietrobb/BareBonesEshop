<?php
// R61 (cn_prop61 seed 23, order 16): card order D23x2 + C5x2 + A23 (packeta), shipped; dashboard refund 4254; return of
// D23x2 + C5x2 refunded "in full" (the outside money kept). The credit note's spill line (legacySpill) takes the 23 %
// rate's whole gross rest with a proportionally rounded net: 23 % VAT credited 685 of 684 invoiced.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite'; $dash = (int)($argv[2] ?? 4254);
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/rp61_spillvat.db' : 'bbe_r71_money_b_spillvat', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wMain => 100]);
$C = r50_product($db, 'default', 'C5', 899, 'eur', [$wAux => 100], 'simple', 'deny', 'reduced2');
$D = r50_product($db, 'default', 'D23', 333, 'eur', [$wAux => 100], 'simple', 'deny', 'standard');
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$log = [];
$r = r36_checkout([[$D, 2], [$C, 2], [$A, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'packeta']);
$o = (int)$r['order_id']; $t = (int)Orders::byId($o)['total']; $GLOBALS['captured'][$o] = $t;
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$o", 'data' => ['order_id' => $o, 'amount' => $t, 'currency' => 'eur', 'payment_intent' => 'pi_' . $o]], 'stripe'); r50_drain($log, 100, true);
$inv = InvoiceService::issue($o);
foreach (Fulfillment::planOrder($o) as $sid) Fulfillment::ship((int)$sid);
OrderWorkflow::transition($o, 'shipped', 'x'); OrderWorkflow::transition($o, 'delivered', 'x'); r50_drain($log, 100, true);
echo "order $t invoice {$inv['vat_breakdown']}\n";
PaymentService::bookProviderRefund($o, 'stripe', 're_d1', $dash, 'refund.succeeded', 'stripe_refund_re_d1', []); r50_drain($log, 100, true);
$by = array_column(Orders::items($o), 'id', 'sku');
[$ok, $rma] = Rma::create($o, null, 'return', [(int)$by['D23'] => 2, (int)$by['C5'] => 2]); Rma::setStatus((int)$rma, 'approved');
$dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma");
$src = InvoiceService::byOrderId($o);
$shown = Rma::owedKeepingOutside((int)$rma, $o);
$c = InvoiceService::credit((int)$src['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), "admin-credit-$rma-0", false, true); r50_drain($log, 100, true);
echo "keep credit ", -(int)$c['total_gross'], " (button showed $shown)\n";
foreach ($db->query("SELECT id, number, total_gross, total_net, total_vat, vat_breakdown FROM invoices WHERE order_id=$o ORDER BY id")->fetchAll() as $x) {
    echo "   ", json_encode(array_diff_key($x, ['id' => 1])), "\n";
    foreach ($db->query("SELECT rma_item_id, gross, net, vat, rate_basis_points FROM credit_note_items WHERE credit_note_id={$x['id']}")->fetchAll() as $li) echo "      ", json_encode($li), "\n";
}
echo "  cn_check: ", json_encode(cn_check($db, [$o])), "\n";

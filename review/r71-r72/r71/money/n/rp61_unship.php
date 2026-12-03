<?php
// R61 (cn_prop61 seed 36, order 24): SET + B19x2 + D23x3 + BK x3 (packeta, card). Shop refund 3606, main warehouse shipped
// (lamp, B19), the unshipped rest cancelled (refund), B19x2 returned, dashboard refund 1453, "Refunded" (deduct): the
// return closes without payout. Is every rate of goods that came back credited in full?
// php rp61_unship.php driver [shopRefund] [dash]
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite'; $r1 = (int)($argv[2] ?? 3606); $dash = (int)($argv[3] ?? 1453);
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/rp61_unship.db' : 'bbe_r71_money_n_unship', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$B = r50_product($db, 'default', 'B19', 1250, 'eur', [$wMain => 100], 'simple', 'deny', 'reduced');
$D = r50_product($db, 'default', 'D23', 333, 'eur', [$wAux => 100], 'simple', 'deny', 'standard');
$BK = r50_product($db, 'default', 'BK', 1590, 'eur', [$wAux => 100], 'simple', 'deny', 'books');
$lamp = r50_product($db, 'default', 'LAMP', 2900, 'eur', [$wMain => 100]);
$bulb = r50_product($db, 'default', 'BULB', 10, 'eur', [$wAux => 1000], 'simple', 'deny', 'reduced2');
$SET = r50_product($db, 'default', 'SET', 3000, 'eur', []); $db->exec("UPDATE products SET stock = 100, product_type = 'bundle' WHERE id = $SET");
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 10, 1)")->execute([$SET, $lamp, $SET, $bulb]);
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$log = [];
$r = r36_checkout([[$SET, 1], [$B, 2], [$D, 3], [$BK, 3]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'packeta']);
$o = (int)$r['order_id']; $t = (int)Orders::byId($o)['total']; $GLOBALS['captured'][$o] = $t;
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$o", 'data' => ['order_id' => $o, 'amount' => $t, 'currency' => 'eur', 'payment_intent' => 'pi_' . $o]], 'stripe'); r50_drain($log, 100, true);
$inv = InvoiceService::issue($o);
echo "order $t invoice {$inv['vat_breakdown']}\n";
PaymentService::requestRefundAndQueue($o, $r1, 'rq1'); r50_drain($log, 100, true);
$which = getenv('SHIP') ?: 'main';
foreach (Fulfillment::planOrder($o) as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=$sid")->fetchColumn() === ($which === 'main' ? $wMain : $wAux)) Fulfillment::ship((int)$sid);
OrderWorkflow::transition($o, 'cancelled', 'rest not available'); r50_drain($log, 100, true);
echo "after cancel refunded ", PaymentService::refundedAmount($o), "\n";
$by = array_column(Orders::items($o), 'id', 'sku');
$retSku = $which === 'main' ? 'B19' : 'D23'; $retQ = $which === 'main' ? 2 : 3;
[$ok, $rma, $err] = Rma::create($o, null, 'return', [(int)$by[$retSku] => $retQ]); if (!$ok) die("rma refused $err\n"); Rma::setStatus((int)$rma, 'approved');
$dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma");
if ($dash > 0) { PaymentService::bookProviderRefund($o, 'stripe', 're_d1', $dash, 'refund.succeeded', 'stripe_refund_re_d1', []); r50_drain($log, 100, true); }
$src = InvoiceService::byOrderId($o); $q = InvoiceService::creditableQuantities((int)$rma); $outside = Rma::refundedOutsideReturns($o);
$mode = getenv('MODE') ?: 'deduct';
[$full, $owed, $ded] = InvoiceService::rmaCreditOwed((int)$src['id'], (int)$rma, $q, $outside);
echo "return $retSku x$retQ: outside $outside full $full owed $owed deduction ", json_encode($ded), "\n";
if ($mode === 'deduct' && $owed === 0) echo "  closed w/o payout: ", var_export(Rma::closeWithoutPayout((int)$rma), true), "\n";
else { $c = InvoiceService::credit((int)$src['id'], (int)$rma, $q, "admin-credit-$rma-0", $mode === 'deduct', $mode === 'keep'); echo "  credit ", -(int)$c['total_gross'], "\n"; }
r50_drain($log, 100, true);
foreach ($db->query("SELECT id, number, total_gross, vat_breakdown, credit_snapshot FROM invoices WHERE order_id=$o ORDER BY id")->fetchAll() as $x) echo "   {$x['number']} {$x['total_gross']} {$x['vat_breakdown']} split=", ((json_decode((string)$x['credit_snapshot'], true) ?: [])['split'] ?? ''), "\n";
echo "  cn_check: ", json_encode(cn_check($db, [$o])), "\n";

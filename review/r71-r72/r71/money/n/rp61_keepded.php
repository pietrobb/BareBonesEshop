<?php
// R61 (cn_prop61 seed 9, order 1): card order EB + D23x3 + BK x2 (packeta). Shop refund 878, all shipped; return D23x3
// "Refunded in full" (keep); return BK x2 "Refunded" (deduct). Is the 23 % rate credited for the returned D23 (999)?
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite'; $r1 = (int)($argv[2] ?? 878);
$db = r50_boot($driver, $driver === 'sqlite' ? __DIR__ . '/tmp/rp61_keepded.db' : 'bbe_r71_money_n_keepded', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$D = r50_product($db, 'default', 'D23', 333, 'eur', [$wAux => 100], 'simple', 'deny', 'standard');
$BK = r50_product($db, 'default', 'BK', 1590, 'eur', [$wAux => 100], 'simple', 'deny', 'books');
$EB = r50_product($db, 'default', 'EB', 990, 'eur', [], 'digital', 'deny', 'books');
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$log = [];
$r = r36_checkout([[$EB, 1], [$D, 3], [$BK, 2]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'packeta']);
$o = (int)$r['order_id']; $t = (int)Orders::byId($o)['total']; $GLOBALS['captured'][$o] = $t;
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$o", 'data' => ['order_id' => $o, 'amount' => $t, 'currency' => 'eur', 'payment_intent' => 'pi_' . $o]], 'stripe'); r50_drain($log, 100, true);
$inv = InvoiceService::issue($o);
echo "order $t invoice {$inv['vat_breakdown']}\n";
PaymentService::requestRefundAndQueue($o, $r1, 'rq1'); r50_drain($log, 100, true);
foreach (Fulfillment::planOrder($o) as $sid) Fulfillment::ship((int)$sid);
OrderWorkflow::transition($o, 'shipped', 'x'); OrderWorkflow::transition($o, 'delivered', 'x'); r50_drain($log, 100, true);
$by = array_column(Orders::items($o), 'id', 'sku');
$ret = function (array $units) use ($o) { [$ok, $rma, $err] = Rma::create($o, null, 'return', $units); if (!$ok) die("rma $err\n"); Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma"); return (int)$rma; };
$src = InvoiceService::byOrderId($o);
$admin = function (int $rma, string $mode) use ($o, $src, &$log) { $q = InvoiceService::creditableQuantities($rma); $outside = Rma::refundedOutsideReturns($o);
    if ($mode === 'deduct' && $outside > 0 && InvoiceService::rmaCreditOwed((int)$src['id'], $rma, $q, $outside)[1] === 0) { Rma::closeWithoutPayout($rma); r50_drain($log, 100, true); return "closed w/o payout (outside $outside)"; }
    $c = InvoiceService::credit((int)$src['id'], $rma, $q, "admin-credit-$rma-0", $outside > 0 && $mode === 'deduct', $outside > 0 && $mode === 'keep'); r50_drain($log, 100, true); return 'credit ' . -(int)$c['total_gross'] . " ($mode, outside $outside)"; };
[$m1, $m2] = explode(',', getenv('MODES') ?: 'keep,deduct');
echo "return D23x3 $m1: ", $admin($ret([(int)$by['D23'] => 3]), $m1), "\n  cn_check ", json_encode(cn_check($db, [$o])), "\n";
$rb = $ret([(int)$by["BK"] => 2]); echo "  BK rmaCreditOwed ", json_encode(InvoiceService::rmaCreditOwed((int)$src["id"], $rb, InvoiceService::creditableQuantities($rb), Rma::refundedOutsideReturns($o))), " outsideCounted ", json_encode(Rma::outsideCounted($o)), " refundedOutsideReturns ", Rma::refundedOutsideReturns($o), "\n";
echo "return BK x2 $m2: ", $admin($rb, $m2), "\n";
foreach ($db->query("SELECT id, number, total_gross, vat_breakdown FROM invoices WHERE order_id=$o ORDER BY id")->fetchAll() as $x) echo "   {$x['number']} {$x['total_gross']} {$x['vat_breakdown']}\n";
echo "  cn_check: ", json_encode(cn_check($db, [$o])), "\n";

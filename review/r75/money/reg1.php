<?php
// R74: ordinary (not cancelled) orders after owedAfterCancel()/creditLowersDebt()/debtCreditsSql(), plus siblings.
// php reg1.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target, ['stores.cz.legal.iban' => 'CZ6508000000192000145399', 'stores.cz.catalog_scope' => 'cz', 'stores.cz.provider_scope' => 'cz']);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$docs = fn(int $oid) => $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
$exp = fn(int $cust) => Customers::companyOpenTotal((int)Customers::commerceProfile($cust)['company_id']);
$rma = function (int $oid, array $units, ?string $iban = null) use (&$log) {
    [$ok, $id, $err] = Rma::create($oid, null, 'return', $units, $iban); if (!$ok) return "rma refused $err";
    Rma::setStatus((int)$id, 'approved'); $dec = []; foreach (Rma::items((int)$id) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$id, $dec, 'rc' . $id); r50_drain($log, 200, true);
    $src = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$id);
    try { $cn = InvoiceService::credit((int)$src['id'], (int)$id, $q, 'admin-credit-' . $id, false, false); r50_drain($log, 200, true); return 'credited ' . (-(int)$cn['total_gross']); }
    catch (Throwable $e) { return 'credit EXC ' . $e->getMessage(); }
};
$show = function (string $t, int $oid) use ($db, $docs) {
    echo "  $t: " . r73_state($db, $oid) . " claimable=" . PaymentService::claimableRefund($oid) . "\n    docs=" . $docs($oid) . " tx: " . r73_tx($db, $oid)
        . "\n    order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
};
$b2b = function (string $code) use ($db, $A, $B, &$log) {
    $c = r73_company($db, $code);
    $oid = (int)r73_order_as($c, [[$A, 2], [$B, 2]], 'invoice')['order_id'];
    OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
    OrderWorkflow::transition($oid, 'shipped', 'shipped'); r50_drain($log);
    OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log);
    return [$c, $oid];
};

echo "== N1 on account delivered, B returned+credited 6000 while unpaid; Awaiting payments lists and confirms the transfer\n";
[$c, $oid] = $b2b('n1'); $it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[1]['id'] => 2]) . "\n";
foreach (OfflinePaymentQueue::awaiting() as $row) if ((int)$row['id'] === $oid) echo "  Awaiting payments row: amount_due=" . ($row['amount_due'] ?? '?') . " (owes " . ($docs($oid)) . ")\n";
echo "  exposure before=" . $exp($c) . "\n";
echo "  confirm -> " . json_encode(OfflinePaymentQueue::confirm($oid, 'admin', 'statement')) . "\n"; r50_drain($log, 200, true);
$show('after confirm', $oid);

echo "== N2 on account delivered, B returned+credited 6000; the company pays the original invoice total 14000, recorded by hand\n";
[$c, $oid] = $b2b('n2'); $it = Orders::items($oid);
echo "  " . $rma($oid, [(int)$it[1]['id'] => 2]) . "\n";
$o = Orders::byId($oid);
echo "  shortfall(14000)=" . PaymentService::adminPaymentShortfall($o, 'paid', 14000) . " excess(14000)=" . PaymentService::adminPaymentExcess($o, 'paid', 14000) . "\n";
echo "  flagged=" . json_encode(PaymentService::recordAdminPayment($o, 'paid', 14000, 'statement', 'admin')) . "\n"; r50_drain($log, 200, true);
$show('after payment 14000', $oid);

echo "== N3 card paid, delivered, partial refund 3000, then RMA of 1 B\n";
$r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'gls']); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
$GLOBALS['captured'][$oid] = (int)$o['total']; r73_pay_webhook($oid, (int)$o['total']); r50_drain($log, 200, true);
if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid);
OrderWorkflow::transition($oid, 'shipped', 's'); OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log, 200, true);
PaymentService::requestRefundAndQueue($oid, 3000, 'rq-n3'); r50_drain($log, 200, true);
$show('after refund 3000', $oid);
$it = Orders::items($oid); echo "  " . $rma($oid, [(int)$it[1]['id'] => 1]) . "\n";
$show('after RMA', $oid);
echo "  provider refunded " . (R50Gateway::$refunded['o' . $oid] ?? 0) . "\n";

echo "== N4 COD fully delivered through the carrier webhook (applyShipmentTracking)\n";
$r = r36_checkout([[$A, 2], [$B, 2]], ['country' => 'SK', 'payment_method' => 'cod', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
$it = Orders::items($oid); $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'A', 'quantity' => 2], ['order_item_id' => (int)$it[1]['id'], 'sku' => 'B', 'quantity' => 2]], 'n4-' . $oid);
Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', 'N4T' . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
$sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch();
$m = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
echo "  parcel cod=" . $sh['cod_amount'] . " order=" . Orders::byId($oid)['status'] . "\n";
echo "  tracking -> " . json_encode($m->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'n4-' . $oid)) . "\n"; r50_drain($log, 200, true);
$show('after delivery', $oid);
echo "  docs: " . r73_docs($db, $oid) . "\n";

echo "== N5 on account paid in full (exposure), then RMA of 1 A (IBAN, payout)\n";
[$c, $oid] = $b2b('n5'); $o = Orders::byId($oid);
PaymentService::recordAdminPayment($o, 'paid', 14000, 'statement', 'admin'); r50_drain($log, 200, true);
echo "  exposure=" . $exp($c) . " paysOutMoney=" . json_encode(ManualRefundPayout::paysOutMoney(Orders::byId($oid))) . " creditLowersDebt=" . json_encode(ManualRefundPayout::creditLowersDebt(Orders::byId($oid))) . "\n";
$it = Orders::items($oid); echo "  no IBAN: " . json_encode(Rma::create($oid, null, 'return', [(int)$it[0]['id'] => 1], '')) . "\n";
echo "  " . $rma($oid, [(int)$it[0]['id'] => 1], 'SK6807200002891987426353') . "\n";
$show('after RMA', $oid);

echo "== N6 CZK card + 15 % coupon + paid shipping: 2 of 3 shipped, rest cancelled (refund), shipped part returned\n";
r36_store('cz'); Adapters::set('payment.stripe', new R50Gateway());
$whc = r73_wh($db, 'cz'); if (!$whc) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('w-cz', 'W', 10, 1, 'cz')")->execute(); $whc = (int)$db->lastInsertId(); }
$CA = r50_product($db, 'cz', 'CA', 49900, 'czk', [$whc => 100]); $CB = r50_product($db, 'cz', 'CB', 12900, 'czk', [$whc => 100], 'simple', 'deny', 'reduced');
$r = r36_checkout([[$CA, 3], [$CB, 2]], ['country' => 'CZ', 'payment_method' => 'card', 'shipping_method' => 'gls', 'coupon_code' => 'PCT15']);
if (empty($r['order_id'])) { $r = r36_checkout([[$CA, 3], [$CB, 2]], ['country' => 'CZ', 'payment_method' => 'card', 'shipping_method' => 'pickup', 'coupon_code' => 'PCT15']); echo "  (gls refused, pickup)\n"; }
$oid = (int)($r['order_id'] ?? 0);
if ($oid) {
    $o = Orders::byId($oid); $GLOBALS['captured'][$oid] = (int)$o['total']; r73_pay_webhook($oid, (int)$o['total']); r50_drain($log, 200, true);
    if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid);
    r73_ship($oid, $whc, [0 => 2]); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    $show('after cancel', $oid);
    $it = Orders::items($oid); echo "  " . $rma($oid, [(int)$it[0]['id'] => 2]) . "\n";
    $show('after return', $oid);
    echo "  provider refunded " . (R50Gateway::$refunded['o' . $oid] ?? 0) . " calls " . json_encode(array_map(fn($c) => $c[1], array_filter(R50Gateway::$calls, fn($c) => R50Gateway::orderOf($c[0]) === $oid))) . "\n";
} else echo "  checkout refused " . json_encode($r) . "\n";
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

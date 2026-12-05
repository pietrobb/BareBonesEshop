<?php
// R75: whole-unit rest (R74 low 12) with the shipped part returned in several RMAs, card and COD (HUF, 15 % coupon).
// H1 on account unpaid + RMA return of the shipped part; H2 card paid + RMA; H3 bank transfer paid + RMA payout; H4 COD.
// php h1_huf_paths.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target, ['stores.hu.catalog_scope' => 'hu', 'stores.hu.provider_scope' => 'hu', 'stores.hu.legal.iban' => 'HU42117730161111101800000000']);
r36_store('hu'); Adapters::set('payment.stripe', new R50Gateway()); $log = [];
$wh = r73_wh($db, 'hu'); if (!$wh) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('w-hu', 'W', 10, 1, 'hu')")->execute(); $wh = (int)$db->lastInsertId(); }
$A = r50_product($db, 'hu', 'HA', 499900, 'huf', [$wh => 100]);
$B = r50_product($db, 'hu', 'HB', 129900, 'huf', [$wh => 100], 'simple', 'deny', 'reduced2');
$db->prepare("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order) VALUES ('hu', 'invoice', 'manual', 'Invoice', '', 'invoice', 0, 0, 0, 0, 0, 1, 25)")->execute();
$db->prepare("INSERT INTO payment_method_countries (store_id, method_code, country) VALUES ('hu', 'invoice', 'HU')")->execute();
$db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('hu', 'hu1', 'Kft', '12345678', 'approved', 999999999, 14, 1, 1)")->execute();
$coid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES ('hu1@example.test', 'x', 'Buyer', 'active', '2026-01-01 00:00:00', 'hu', ?)")->execute([$coid]);
$cust = (int)$db->lastInsertId();
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$docs = fn(int $oid) => $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
$rma = function (int $oid, array $units, ?string $iban = null) use (&$log) {
    [$ok, $id, $err] = Rma::create($oid, null, 'return', $units, $iban); if (!$ok) return "rma refused $err";
    Rma::setStatus((int)$id, 'approved'); $dec = []; foreach (Rma::items((int)$id) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$id, $dec, 'rc' . $id); r50_drain($log, 200, true);
    $src = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$id);
    try { $cn = InvoiceService::credit((int)$src['id'], (int)$id, $q, 'admin-credit-' . $id, false, false); r50_drain($log, 200, true); return 'credited ' . (-(int)$cn['total_gross']); }
    catch (Throwable $e) { return 'credit EXC ' . $e->getMessage(); }
};
$show = function (string $t, int $oid) use ($db, $docs, $sum) {
    $o = Orders::byId($oid);
    echo "  $t: " . r73_state($db, $oid) . "\n    docs=" . $docs($oid) . " [" . r73_docs($db, $oid) . "]\n    tx: " . r73_tx($db, $oid)
        . "\n    order_refunds: " . json_encode($db->query("SELECT amount, status, payment_reference FROM order_refunds WHERE order_id=$oid")->fetchAll()) . "\n";
};
$guest = fn(string $pay, string $ship = "pickup") => r36_checkout([[$A, 3], [$B, 2]], ['country' => 'HU', 'zip' => '1011', 'payment_method' => $pay, 'coupon_code' => 'PCT15', "shipping_method" => $ship]);
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$mode = $argv[3] ?? 'split';
foreach ([['card', [0 => 2]], ['card', [0 => 2, 1 => 1]], ['card', [0 => 1, 1 => 1]], ['bank_transfer', [0 => 2, 1 => 1]], ['cod', [0 => 2, 1 => 1]], ['cod', [0 => 1, 1 => 1]]] as [$pay, $shipIdx]) {
    echo "== $pay: ship " . json_encode($shipIdx) . " of A x3 + B x2, rest cancelled, shipped units returned one RMA per unit\n";
    $r = $guest($pay, $pay === 'cod' ? 'gls' : 'pickup'); $oid = (int)$r['order_id']; if (!$oid) { echo "  refused " . json_encode($r) . "\n"; continue; }
    $o = Orders::byId($oid);
    if ($pay === 'card') { $GLOBALS['captured'][$oid] = (int)$o['total']; r73_pay_webhook($oid, (int)$o['total']); }
    if ($pay === 'bank_transfer') PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'transfer', 'admin');
    r50_drain($log, 200, true); if (!InvoiceService::byOrderId($oid) && $pay !== 'cod') InvoiceService::issue($oid);
    $sid = r73_ship($oid, $wh, $shipIdx); r50_drain($log, 200, true);
    if ($pay === 'cod') { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); $track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'd' . $sid); }
    OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    $flag = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
    if ($flag > 0) { PaymentService::completeManualRefund($oid, $flag, 'admin', 'sent'); r50_drain($log, 200, true); }
    $show('after cancel', $oid);
    $it = Orders::items($oid); $credits = [];
    if ($mode === 'one') { $u = []; foreach ($shipIdx as $i => $q) $u[(int)$it[$i]['id']] = $q; $credits[] = $rma($oid, $u, ManualRefundPayout::paysOutMoney(Orders::byId($oid)) ? 'HU42117730161111101800000000' : null); }
    else foreach ($shipIdx as $i => $q) for ($k = 0; $k < $q; $k++) $credits[] = $rma($oid, [(int)$it[$i]['id'] => 1], ManualRefundPayout::paysOutMoney(Orders::byId($oid)) ? 'HU42117730161111101800000000' : null);
    echo "  " . implode(', ', $credits) . "\n";
    $show('after all returns', $oid);
    $o = Orders::byId($oid);
    $in = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $outGw = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('refund_succeeded','partially_refunded','refunded')");
    $outHand = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice' AND (SELECT COALESCE(payment_id,'') FROM orders WHERE id=$oid) = ''");
    $kept = $in - $outGw - $outHand;
    echo "  CHECK received=$in paid back=" . ($outGw + $outHand) . " kept=$kept docs=" . $docs($oid) . ($kept === $docs($oid) ? ' OK' : ' MISMATCH') . "\n";
}
foreach ($log as $l) echo "LOG " . substr($l, 0, 300) . "\n";

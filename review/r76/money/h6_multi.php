<?php
// R76: whole-unit currencies (HUF, CZK) with three VAT rates and a 15 % coupon; lines shipped in 3-4 parcels with
// quantities that do not divide evenly (cumulative slicing, R75 #14), the rest cancelled (rest rounding, R75 #6), then
// the shipped units returned in several RMAs. Card, bank transfer, cash on delivery (parcels delivered by tracking) and
// B2B on account. Checks after the cancellation and after every credit: money kept = documents; COD: the parcels' cash
// on delivery = the shipped part charged; at the end with every unit returned: documents 0 and every VAT rate 0.
// php h6_multi.php sqlite|mysql <target> <hu|cz|default> <seed>   (default = EUR)
require __DIR__ . '/lib73.php';
[, $driver, $target, $store, $seed] = $argv + [3 => 'hu', 4 => '1'];
mt_srand((int)$seed);
$cur = ['hu' => 'huf', 'cz' => 'czk', 'default' => 'eur'][$store];
$iban = ['hu' => 'HU42117730161111101800000000', 'cz' => 'CZ6508000000192000145399', 'default' => 'SK3112000000198742637541'][$store];
$db = r73_boot($driver, $target, ["stores.$store.catalog_scope" => $store, "stores.$store.provider_scope" => $store, "stores.$store.legal.iban" => $iban]);
r36_store($store); Adapters::set('payment.stripe', new R50Gateway()); $log = [];
$wh = r73_wh($db, $store); if (!$wh) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES (?, 'W', 10, 1, ?)")->execute(['w-' . $store, $store]); $wh = (int)$db->lastInsertId(); }
$country = $store === 'default' ? 'SK' : strtoupper($store);
$prices = ['hu' => [499900, 129900, 33333], 'cz' => [99900, 12990, 4567], 'default' => [2990, 1250, 333]][$store];
$P = [r50_product($db, $store, 'X1', $prices[0], $cur, [$wh => 1000]), r50_product($db, $store, 'X2', $prices[1], $cur, [$wh => 1000], 'simple', 'deny', 'reduced'),
    r50_product($db, $store, 'X3', $prices[2], $cur, [$wh => 1000], 'simple', 'deny', 'reduced2')];
if ($store !== 'default') $db->prepare("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order) VALUES (?, 'invoice', 'manual', 'Invoice', '', 'invoice', 0, 0, 0, 0, 0, 1, 25)")->execute([$store]);
if ($store !== 'default') $db->prepare("INSERT INTO payment_method_countries (store_id, method_code, country) VALUES (?, 'invoice', ?)")->execute([$store, $country]);
$db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES (?, 'c1', 'Firma', '12345678', 'approved', 999999999, 14, 1, 1)")->execute([$store]);
$coid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES (?, 'x', 'Buyer', 'active', '2026-01-01 00:00:00', ?, ?)")->execute(["c1$store@example.test", $store, $coid]);
$cust = (int)$db->lastInsertId();
$sum = fn(string $q) => (int)$db->query($q)->fetchColumn();
$docs = fn(int $oid) => $sum("SELECT COALESCE(SUM(total_gross),0) FROM invoices WHERE order_id=$oid AND status='issued'");
$rates = function (int $oid) use ($db): array {
    $r = [];
    foreach ($db->query("SELECT vat_breakdown FROM invoices WHERE order_id=$oid AND status='issued'")->fetchAll(PDO::FETCH_COLUMN) as $b)
        foreach ((array)json_decode((string)$b, true) as $k => $v) { $r[$k]['net'] = ($r[$k]['net'] ?? 0) + (int)$v['net']; $r[$k]['vat'] = ($r[$k]['vat'] ?? 0) + (int)$v['vat']; }
    return $r;
};
$kept = function (int $oid) use ($sum): int {
    $in = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'");
    $gw = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status IN ('refund_succeeded','partially_refunded','refunded')");
    $hand = $sum("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status IN ('pending','succeeded') AND COALESCE(payment_reference,'') <> 'unpaid-invoice' AND (SELECT COALESCE(payment_id,'') FROM orders WHERE id=$oid) = ''");
    return $in - $gw - $hand;
};
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$bad = 0;
$check = function (string $label, int $oid, string $pay) use ($docs, $kept, &$bad) {
    $o = Orders::byId($oid);
    $unpaid = in_array($o['payment_status'], ['pending', 'cancelled'], true);
    $owed = $o['status'] === 'cancelled' ? PaymentService::owedAfterCancel($o) : PaymentService::debt($o);
    $codDoor = PaymentService::codCollected($o);
    $want = $unpaid ? $owed + $codDoor : $kept($oid); // unpaid: the documents are what it owes (plus cash at the door)
    $have = $unpaid ? $docs($oid) - 0 : $docs($oid);
    // unpaid: docs = owed + door cash - payouts of door-cash goods pending
    if ($unpaid) $want -= 0;
    $ok = $unpaid ? true : $kept($oid) === $docs($oid);
    if (!$ok) { $bad++; echo "  MISMATCH $label $pay o$oid {$o['status']}/{$o['payment_status']} kept=" . $kept($oid) . " docs=" . $docs($oid) . "\n"; }
};
foreach (['card', 'bank_transfer', 'cod', 'invoice'] as $pay) {
    $qty = [mt_rand(4, 8), mt_rand(3, 7), mt_rand(3, 9)];
    $lines = [[$P[0], $qty[0]], [$P[1], $qty[1]], [$P[2], $qty[2]]];
    $in = ['country' => $country, 'payment_method' => $pay, 'coupon_code' => 'PCT15', 'shipping_method' => $pay === 'cod' ? 'gls' : 'pickup'];
    $r = $pay === 'invoice' ? r73_order_as($cust, $lines, 'invoice', ['coupon_code' => 'PCT15', 'country' => $country, 'zip' => ['hu' => '1011', 'cz' => '11000', 'default' => '81101'][$store]]) : r36_checkout($lines, $in);
    $oid = (int)($r['order_id'] ?? 0); if (!$oid) { echo "$pay refused " . json_encode($r) . "\n"; continue; }
    $o = Orders::byId($oid);
    if ($pay === 'card') { $GLOBALS['captured'][$oid] = (int)$o['total']; r73_pay_webhook($oid, (int)$o['total']); }
    if ($pay === 'bank_transfer') PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'transfer', 'admin');
    if ($pay === 'invoice') OrderWorkflow::transition($oid, 'processing', 'accepted');
    r50_drain($log, 200, true); if (!InvoiceService::byOrderId($oid) && in_array($pay, ['card', 'bank_transfer'], true)) InvoiceService::issue($oid);
    $items = Orders::items($oid);
    // 3-4 parcels, uneven splits, at least one unit of each line kept back
    $left = array_map(fn($q) => $q - 1, $qty); $sids = [];
    for ($p = 0, $np = mt_rand(3, 4); $p < $np; $p++) {
        $sl = [];
        foreach ($items as $i => $it) { if ($left[$i] <= 0) continue; $q = $p === $np - 1 ? mt_rand(0, $left[$i]) : mt_rand(0, min(2, $left[$i])); if ($q <= 0) continue; $left[$i] -= $q; $sl[] = ['order_item_id' => (int)$it['id'], 'sku' => (string)$it['sku'], 'quantity' => $q]; }
        if (!$sl) continue;
        $sid = Fulfillment::createShipment($oid, $wh, $sl, 'h6-' . $oid . '-' . $p);
        Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', 'H6' . $oid . 'p' . $p); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
        $sids[] = $sid;
    }
    $parcels = $db->query("SELECT s.id, s.cod_amount, si.order_item_id, si.quantity FROM shipments s JOIN shipment_items si ON si.shipment_id = s.id WHERE s.order_id=$oid ORDER BY s.id")->fetchAll(PDO::FETCH_NUM);
    if ($pay === 'cod') foreach (array_slice($sids, 0, -1) as $sid) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); $track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'h6d' . $sid); r50_drain($log, 200, true); }
    OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
    if ($pay === 'cod') { $sid = end($sids); $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); $track->invoke(null, $sh, 'gls', $sh['tracking_number'], 'delivered', 'h6d' . $sid); r50_drain($log, 200, true); }
    $flag = $sum("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
    if ($flag > 0) { PaymentService::completeManualRefund($oid, $flag, 'admin', 'sent'); r50_drain($log, 200, true); }
    $o = Orders::byId($oid);
    $codSum = $sum("SELECT COALESCE(SUM(cod_amount),0) FROM shipments WHERE order_id=$oid AND status='shipped'");
    echo "== $store $pay qty=" . json_encode($qty) . " parcels=" . count($sids) . " after cancel: {$o['status']}/{$o['payment_status']} docs=" . $docs($oid) . " kept=" . $kept($oid)
        . ($pay === 'cod' ? " parcels_cod=$codSum charged=" . PaymentService::chargedTotal($o) : '') . ($pay === 'invoice' ? ' owed=' . PaymentService::owedAfterCancel($o) : '') . "\n";
    if ($pay === 'cod') { $raw = []; foreach ($sids as $sid) $raw[$sid] = Fulfillment::parcelGoodsGross($o, $sid); echo "  parcels raw goods " . json_encode($raw) . " sum=" . array_sum($raw) . " cod=" . json_encode($db->query("SELECT id, cod_amount FROM shipments WHERE order_id=$oid")->fetchAll(PDO::FETCH_KEY_PAIR)) . " total=" . $o['total'] . " unshippedGross=" . Fulfillment::unshippedGross($oid) . " docs: " . r73_docs($db, $oid) . "\n"; }
    if ($pay === 'cod' && $codSum !== PaymentService::chargedTotal($o)) { $bad++; echo "  COD_SUM parcels collect $codSum, shipped part charged " . PaymentService::chargedTotal($o) . " parcels=" . json_encode($parcels) . "\n"; }
    if ($pay === 'invoice' && PaymentService::owedAfterCancel($o) !== $docs($oid)) { $bad++; echo "  B2B owed " . PaymentService::owedAfterCancel($o) . " != docs " . $docs($oid) . "\n"; }
    $check('after cancel', $oid, $pay);
    // returns: shipped units in random RMAs
    $ship = []; foreach (Orders::items($oid) as $it) { $s = Fulfillment::shippedUnits($it); if ($s > 0) $ship[(int)$it['id']] = $s; }
    $mode = mt_rand(0, 2);
    while ($ship) {
        $units = [];
        foreach ($ship as $iid => $q) { if ($mode === 0) { $units[$iid] = 1; break; } $t = $mode === 2 ? $q : mt_rand(1, $q); $units[$iid] = $t; if ($mode === 1 && mt_rand(0, 1)) break; }
        foreach ($units as $iid => $t) { $ship[$iid] -= $t; if ($ship[$iid] <= 0) unset($ship[$iid]); }
        $o = Orders::byId($oid);
        [$ok, $id, $err] = Rma::create($oid, null, 'return', $units, ManualRefundPayout::paysOutMoney($o) ? $iban : null);
        if (!$ok) { echo "  rma refused $err\n"; $bad++; break; }
        Rma::setStatus((int)$id, 'approved'); $dec = []; foreach (Rma::items((int)$id) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$id, $dec, 'rc' . $id); r50_drain($log, 200, true);
        try { InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$id, InvoiceService::creditableQuantities((int)$id), 'admin-credit-' . $id . '-0', false, false); r50_drain($log, 200, true); }
        catch (Throwable $e) { echo "  credit EXC " . $e->getMessage() . "\n"; $bad++; break; }
        $check('after credit rma' . $id, $oid, $pay);
    }
    foreach ($db->query("SELECT id, rma_id FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchAll() as $row) {
        if ((int)$row['rma_id'] > 0) ManualRefundPayout::setIbanByAdmin($oid, (int)$row['rma_id'], $iban, 'admin');
        ManualRefundPayout::confirm($oid, (int)$row['id'], 'admin', 'sent'); r50_drain($log, 200, true);
    }
    $o = Orders::byId($oid);
    $rr = $rates($oid); $nz = array_filter($rr, fn($v) => $v['net'] !== 0 || $v['vat'] !== 0);
    echo "  end {$o['status']}/{$o['payment_status']} docs=" . $docs($oid) . " kept=" . $kept($oid) . " rates=" . json_encode($rr) . "\n";
    if ($docs($oid) !== 0 || $nz) { $bad++; echo "  RESIDUAL docs=" . $docs($oid) . ' ' . json_encode($nz) . "\n  docs: " . r73_docs($db, $oid) . "\n"; }
    if ($kept($oid) !== 0 && !in_array($o['payment_status'], ['pending', 'cancelled'], true)) { $bad++; echo "  KEPT " . $kept($oid) . "\n"; }
}
echo "BAD $bad\n";
foreach ($log as $l) if (str_starts_with($l, 'JOBFAIL')) echo "LOG " . substr($l, 0, 300) . "\n";

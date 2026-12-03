<?php
// R62 fz62: targeted unshipped-spill fuzzer (outside refunds, partial shipment, cancel, returns keep/deduct). php fz62.php driver target seed n [verbose]
// R60 variant: the admin picks 'keep' (money refunded outside stays with the customer) or 'deduct' at random; refunds <= paid checked.
// R59 credit-note property test. php cn_prop.php driver target seed steps [verbose]
// Random SK orders (23/19/5 %, books, a set of 23 % lamp + 5 % bulbs, an e-book, shipping, card fee, coupons) paid by
// card and invoiced; random partial/full shop refunds, dashboard refunds, pending/declined refunds, partial shipments,
// cancellations of unshipped rests, returns of some units (admin "Refunded" with deduct), then a final sweep that returns
// and refunds everything. Invariants: cn_check.php after every step.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
[, $driver, $target] = $argv;
$seed = (int)($argv[3] ?? 1); $steps = (int)($argv[4] ?? 200); $verbose = !empty($argv[5]);
mt_srand($seed);
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$N = 1000000;
$P = [
    'A23' => r50_product($db, 'default', 'A23', 2990, 'eur', [$wMain => $N], 'simple', 'deny', 'standard'),
    'B19' => r50_product($db, 'default', 'B19', 1250, 'eur', [$wMain => $N], 'simple', 'deny', 'reduced'),
    'C5' => r50_product($db, 'default', 'C5', 899, 'eur', [$wAux => $N], 'simple', 'deny', 'reduced2'),
    'BK' => r50_product($db, 'default', 'BK', 1590, 'eur', [$wAux => $N], 'simple', 'deny', 'books'),
    'D23' => r50_product($db, 'default', 'D23', 333, 'eur', [$wAux => $N], 'simple', 'deny', 'standard'),
    'EB' => r50_product($db, 'default', 'EB', 990, 'eur', [], 'digital', 'deny', 'books'),
];
$lamp = r50_product($db, 'default', 'LAMP', 2900, 'eur', [$wMain => $N]);
$bulb = r50_product($db, 'default', 'BULB', 10, 'eur', [$wAux => $N], 'simple', 'deny', 'reduced2');
$P['SET'] = r50_product($db, 'default', 'SET', 3000, 'eur', []);
$db->exec("UPDATE products SET stock = $N, product_type = 'bundle' WHERE id = {$P['SET']}");
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 10, 1)")->execute([$P['SET'], $lamp, $P['SET'], $bulb]);
$db->exec("UPDATE payment_methods SET fixed_fee = 99 WHERE code = 'card' AND store_id = 'default'");
$hist = []; $dumped = [];
function cn_dump(PDO $db, array $viol, array $hist): void { static $done = [];
    foreach ($viol as $x) { if (!preg_match('/(RATE_OVER|RATE_SHORT|RATE_NEG|CNI_|FINAL_RATE|RATE_FULL|CN_SUMS|REFUND_OVER|MONEY_NE|CN_OVER|RATE_VAT_OFF|UNIT)\S* o(\d+)/', $x, $m)) continue; $oid = (int)$m[2]; if (isset($done[$oid])) continue; $done[$oid] = 1;
        fwrite(STDERR, "=== DUMP o$oid: $x\n" . implode("\n", $hist[$oid] ?? []) . "\n");
        foreach ($db->query("SELECT id, number, type, total_gross, total_net, total_vat, vat_breakdown, credit_snapshot FROM invoices WHERE order_id=$oid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $d) { fwrite(STDERR, "  DOC " . json_encode(array_diff_key($d, ['credit_snapshot' => 1])) . " split=" . ((json_decode((string)$d['credit_snapshot'], true) ?: [])['split'] ?? '') . "\n");
            foreach ($db->query("SELECT order_item_id, rma_item_id, quantity, gross, net, vat, rate_basis_points FROM credit_note_items WHERE credit_note_id={$d['id']}")->fetchAll(PDO::FETCH_ASSOC) as $li) fwrite(STDERR, "     " . json_encode($li) . "\n"); }
        foreach ($db->query("SELECT id, amount, status, idempotency_key FROM payment_transactions WHERE order_id=$oid ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) fwrite(STDERR, "  TX " . json_encode($t) . "\n");
    } }
$log = []; $orders = []; $viol = []; $seen = []; $stats = []; $notes = [];
$GLOBALS['captured'] = [];
$drain = function () use (&$log) { r50_drain($log, 500, true); };
$pay = function (int $oid) {
    $o = Orders::byId($oid);
    PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
    $GLOBALS['captured'][$oid] = (int)$o['total'];
};
$pick = function (callable $f) use (&$orders) { $ids = array_keys($orders); shuffle($ids); foreach ($ids as $id) { $o = Orders::byId($id); if ($o && $f($o)) return $o; } return null; };
$paidish = fn(array $o) => in_array($o['payment_status'], ['paid', 'partially_refunded'], true);
$pendingRefunds = []; // R50 pending refund ids
$adminRefunded = function (int $id): string {
    try {
        if (Rma::settleAlreadyRefunded($id)) return 'settled';
        $rma = Rma::byId($id);
        if (Rma::refundInFlight((int)$rma['order_id'])) return 'REFUSED: refund in flight';
        $outside = Rma::refundedOutsideReturns((int)$rma['order_id']);
        $source = InvoiceService::byOrderId((int)$rma['order_id']);
        $q = InvoiceService::creditableQuantities($id);
        if (!$q) return 'nothing to credit';
        $keep = $outside > 0 && mt_rand(0, 1) === 1;
        if ($outside > 0 && !$keep && InvoiceService::rmaCreditOwed((int)$source['id'], $id, $q, $outside)[1] === 0) return Rma::closeWithoutPayout($id) ? "closed w/o payout (outside $outside)" : 'close refused';
        $credit = InvoiceService::credit((int)$source['id'], $id, $q, 'admin-credit-' . $id . '-' . InvoiceService::creditAttempts($id), $outside > 0 && !$keep, $keep);
        return 'credit ' . (-(int)$credit['total_gross']) . " (outside $outside" . ($keep ? ' KEPT' : '') . ")";
    } catch (Throwable $e) { return 'REFUSED: ' . get_class($e) . ': ' . $e->getMessage(); }
};
$returnUnits = function (array $o, bool $all) use ($db) {
    $oid = (int)$o['id'];
    $units = [];
    foreach (Rma::returnableItems($oid) as $it) {
        if ((int)$it['digital'] === 1) continue;
        $shipped = Fulfillment::shippedUnits($it);
        $claimed = (int)$it['quantity'] - (int)$it['returnable_quantity'];
        $can = $shipped - $claimed; if ($can <= 0) continue;
        if ($all || mt_rand(0, 1)) $units[(int)$it['id']] = $all ? $can : mt_rand(1, $can);
    }
    if (!$units) return [null, 'nothing returnable'];
    [$ok, $rma, $err] = Rma::create($oid, null, 'return', $units);
    if (!$ok) return [null, "rma refused $err " . json_encode($units)];
    Rma::setStatus((int)$rma, 'approved');
    $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$rma, $dec, 'rc' . $rma);
    return [(int)$rma, 'returned ' . json_encode($units)];
};
$check = function (string $label, bool $final = false) use ($db, &$orders, &$viol, &$seen, &$pendingRefunds) {
    $skip = []; foreach ($pendingRefunds as [$oid]) $skip[$oid] = true;
    $list = cn_check($db, array_keys($orders), $final, $skip);
    foreach (array_keys($orders) as $oid) { $o = Orders::byId($oid); $paid = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM payment_transactions WHERE order_id=$oid AND status='paid'")->fetchColumn();
        $back = PaymentService::refundedAmount($oid) + (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$oid AND status='pending'")->fetchColumn();
        if ($back > max($paid, 0) && $paid > 0) $list[] = "REFUND_OVER_PAID o$oid back=$back paid=$paid"; }
    foreach (r50_check($db, $final) as $x) if (!str_starts_with($x, 'RESERVED') && !str_starts_with($x, 'LEDGER') && !str_starts_with($x, 'PSTOCK')) $list[] = 'R50 ' . $x;
    $new = 0;
    foreach ($list as $x) { $k = preg_replace('/credited=[-\d]+.*$/', '', $x); if (isset($seen[$k])) continue; $seen[$k] = 1; $viol[] = "[$label] $x"; $new++; }
    return $new;
};

$n = $steps; $hit = 0;
$mainP = ['A23', 'B19', 'SET']; $auxP = ['C5', 'BK', 'D23', 'SET'];
$outside = function (int $oid) use ($drain, &$pendingRefunds): string {
    if (mt_rand(0, 1)) {
        $bal = PaymentService::claimableRefund($oid); if ($bal <= 1) return 'no balance';
        $a = max(1, (int)($bal * mt_rand(3, 60) / 100));
        PaymentService::requestRefundAndQueue($oid, $a, 'rq-' . bin2hex(random_bytes(4))); $drain(); return "shop $a";
    }
    $bal = PaymentService::refundableBalance($oid);
    $left = ($GLOBALS['captured'][$oid] ?? 0) - (R50Gateway::$refunded['o' . $oid] ?? 0);
    $a = min($left, max(1, (int)($bal * mt_rand(3, 60) / 100))); if ($a <= 0) return 'no balance';
    $rid = 're_d' . bin2hex(random_bytes(4)); R50Gateway::$refunded['o' . $oid] = (R50Gateway::$refunded['o' . $oid] ?? 0) + $a;
    PaymentService::bookProviderRefund($oid, 'stripe', $rid, $a, 'refund.succeeded', 'stripe_refund_' . $rid, []); $drain(); return "dash $a";
};
for ($it = 1; $it <= $n; $it++) {
    $hist0 = [];
    try {
        $lines = [];
        foreach ([$mainP, $auxP] as $set) for ($i = 0, $k = mt_rand(1, 2); $i < $k; $i++) $lines[$set[mt_rand(0, count($set) - 1)]] = mt_rand(1, 3);
        if (mt_rand(0, 2) === 0) $lines['EB'] = 1;
        $in = ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => ['gls', 'packeta', 'pickup'][mt_rand(0, 2)]];
        if (mt_rand(0, 9) < 4) $in['coupon_code'] = ['PCT15', 'ONCE', 'SHIPFREE'][mt_rand(0, 2)];
        $r = r36_checkout(array_map(fn($k, $q) => [$P[$k], $q], array_keys($lines), $lines), $in);
        if (empty($r['order_id'])) { $notes[] = "$it checkout refused"; continue; }
        $oid = (int)$r['order_id']; $orders = [$oid => true];
        $pay($oid); $drain(); if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid);
        $hist[$oid][] = "$it create " . json_encode($lines) . ' ' . ($in['coupon_code'] ?? '') . ' total=' . Orders::byId($oid)['total'];
        $chk = function (string $l) use ($check, $db, &$viol, $hist, $oid, $it) { if ($check("it $it o$oid $l")) cn_dump($db, $viol, $hist); };
        for ($i = 0, $k = mt_rand(1, 2); $i < $k; $i++) { $hist[$oid][] = 'outside ' . $outside($oid); $chk('outside'); }
        $ships = Fulfillment::planOrder($oid);
        foreach ($ships as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=" . (int)$sid)->fetchColumn() === $wMain) Fulfillment::ship((int)$sid);
        $hist[$oid][] = 'shipped main'; $chk('ship');
        OrderWorkflow::transition($oid, 'cancelled', 'fz'); $drain(); $hist[$oid][] = 'cancel refunded=' . PaymentService::refundedAmount($oid); $chk('cancel');
        if (mt_rand(0, 2) === 0) { $hist[$oid][] = 'outside after cancel ' . $outside($oid); $chk('outside2'); }
        for ($rr = 0, $k = mt_rand(1, 2); $rr < $k; $rr++) {
            [$rma, $nt] = $returnUnits(Orders::byId($oid), $rr === $k - 1 && mt_rand(0, 1)); $hist[$oid][] = "return $nt";
            if ($rma) { $res = $adminRefunded($rma); $drain(); $hist[$oid][] = "refund_return $res"; if (str_contains($res, 'REFUSED')) $notes[] = "$it o$oid $res"; $chk('refund_return'); }
        }
        $left = PaymentService::claimableRefund($oid);
        if ($left > 0) { PaymentService::requestRefundAndQueue($oid, $left, 'rest-' . $oid); $drain(); $hist[$oid][] = "rest $left"; }
        $chk('final rest');
        // return everything still returnable, then the final check
        [$rma, $nt] = $returnUnits(Orders::byId($oid), true); if ($rma) { $res = $adminRefunded($rma); $drain(); $hist[$oid][] = "final return $nt $res"; }
        $left = PaymentService::claimableRefund($oid); if ($left > 0) { PaymentService::requestRefundAndQueue($oid, $left, 'rest2-' . $oid); $drain(); }
        if ($check("it $it o$oid FINAL", true)) cn_dump($db, $viol, $hist);
        if ($verbose) echo "$it o$oid " . implode(' | ', $hist[$oid]) . "\n";
    } catch (Throwable $e) { $notes[] = "$it EXC " . get_class($e) . ': ' . substr($e->getMessage(), 0, 200) . ' @' . basename($e->getFile()) . ':' . $e->getLine(); }
}
echo json_encode(['driver' => $driver, 'seed' => $seed, 'orders' => $n, 'violations' => count($viol)]), "\n";
foreach (array_slice($viol, 0, 25) as $x) echo "VIOL ", substr($x, 0, 700), "\n";
foreach (array_slice($notes, 0, 15) as $l) echo "  NOTE ", substr($l, 0, 300), "\n";

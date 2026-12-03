<?php
// php conc50.php setup|child|check driver target [scenario start idx]
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $mode, $driver, $target] = $argv;
$scenario = $argv[4] ?? '';
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
$boot = static function (bool $setup) use ($driver, $target, $stores) {
    $db = r50_boot($driver, $target, $setup);
    (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
    InvoiceService::setStoresConfigForTesting($stores);
    r36_store('default');
    r50_set_pricing();
    return $db;
};
if ($mode === 'setup') {
    $db = $boot(true);
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    r50_product($db, 'default', 'LAST', 1990, 'eur', [$wh => 1]);
    r50_product($db, 'default', 'MANY', 1000, 'eur', [$wh => 100000]);
    r50_product($db, 'default', 'EB', 1490, 'eur', [], 'digital');
    r50_product($db, 'default', 'DA', 500, 'eur', [$wh => 100000]);
    r50_product($db, 'default', 'DB', 700, 'eur', [$wh => 100000]);
    r50_product($db, 'default', 'DC', 900, 'eur', [$wh => 100000]);
    echo "ok\n"; exit;
}
$db = $boot(false);
$pid = static fn(string $sku) => (int)$db->query("SELECT id FROM products WHERE sku='$sku'")->fetchColumn();
if ($mode === 'reset') {
    // fresh stock/coupon state for a round
    $db->exec("UPDATE orders SET status='cancelled' WHERE status='pending'");
    echo "ok\n"; exit;
}
if ($mode === 'prep_orders') {
    // N paid orders (not invoiced) for invoice race
    $n = (int)$argv[5]; $ids = [];
    for ($k = 0; $k < $n; $k++) {
        $r = r36_checkout([[$pid('MANY'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'email' => "p$k@example.test"]);
        if (empty($r['order_id'])) { echo json_encode($r), "\n"; continue; }
        $db->prepare("UPDATE orders SET status='paid', payment_status='paid' WHERE id=?")->execute([$r['order_id']]);
        $ids[] = $r['order_id'];
    }
    echo implode(',', $ids), "\n"; exit;
}
if ($mode === 'prep_card') {
    $n = (int)$argv[5]; $ids = [];
    for ($k = 0; $k < $n; $k++) {
        $r = r36_checkout([[$pid('MANY'), 1], [$pid('EB'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card', 'email' => "k$k@example.test"]);
        if (empty($r['order_id'])) { fwrite(STDERR, json_encode($r) . "\n"); continue; }
        $ids[] = $r['order_id'];
    }
    echo implode(',', $ids), "\n"; exit;
}
if ($mode === 'prep_rev') {
    $n = (int)$argv[5]; $ids = [];
    for ($k = 0; $k < $n; $k++) {
        $r = r36_checkout([[$pid('DC'), 1], [$pid('DB'), 1], [$pid('DA'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'email' => "rv$k@example.test"]);
        if (!empty($r['order_id'])) $ids[] = $r['order_id'];
    }
    echo implode(',', $ids), "\n"; exit;
}
if ($mode === 'pay') {
    foreach (array_map('intval', explode(',', $argv[5])) as $oid) {
        $o = Orders::byId($oid);
        PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'pp:' . $oid, 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
    }
    echo "ok\n"; exit;
}
if ($mode === 'state') {
    foreach (array_map('intval', explode(',', $argv[5])) as $oid) {
        $o = $db->query("SELECT id, status, payment_status, total, stock_restored FROM orders WHERE id=$oid")->fetch();
        $tx = $db->query("SELECT status, amount FROM payment_transactions WHERE order_id=$oid ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        echo json_encode([$o, array_map(fn($t) => $t[0] . ':' . $t[1], $tx)]), "\n";
    }
    exit;
}
if ($mode === 'check') {
    $v = r50_check($db);
    echo json_encode(['violations' => $v]), "\n"; exit;
}
// child
$start = (float)$argv[5];
$idx = (int)($argv[6] ?? 0);
$arg = $argv[7] ?? '';
if (getenv("R50_NOW")) ShopTime::setNowForTesting((int)getenv("R50_NOW"));
while (microtime(true) < $start) usleep(200);
$t = microtime(true);
try {
    switch ($scenario) {
        case 'last':
            $r = r36_checkout([[$pid('LAST'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'email' => "l$idx@example.test"]);
            $res = $r['error_code'] ?? ($r['success'] ? 'ok' : '?');
            break;
        case 'coupon':
            $r = r36_checkout([[$pid('MANY'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'coupon_code' => 'ONCE', 'email' => "c$idx@example.test"]);
            $res = $r['error_code'] ?? ($r['success'] ? 'ok' : '?');
            break;
        case 'invoice':
            $ids = array_map('intval', explode(',', $arg));
            // each child issues all orders in a different order
            if ($idx % 2) $ids = array_reverse($ids);
            $nums = [];
            foreach ($ids as $oid) { $inv = InvoiceService::issue($oid); $nums[] = $inv['number']; }
            $res = 'ok';
            break;
        case 'paycancel':
            // arg = order id; even idx: paid webhook, odd: admin cancel
            $oid = (int)$arg;
            $o = Orders::byId($oid);
            if ($idx % 2 === 0) {
                PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'pc:' . $oid, 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
                $res = 'paid';
            } else {
                OrderWorkflow::transition($oid, 'cancelled', 'race');
                $res = 'cancelled';
            }
            break;
        case 'refundrace':
            $oid = (int)$arg;
            $bal = PaymentService::claimableRefund($oid);
            PaymentService::requestRefundAndQueue($oid, $bal, 'race-' . $idx);
            $res = "requested:$bal";
            break;
        case 'deadlock':
            $skus = ['DA', 'DB', 'DC']; if ($idx % 2) $skus = array_reverse($skus);
            $res = [];
            for ($k = 0; $k < 8; $k++) {
                $r = r36_checkout(array_map(fn($s) => [$pid($s), 1], $skus), ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'email' => "d{$idx}_$k@example.test"]);
                $res[] = $r['error_code'] ?? ($r['success'] ? 'ok' : '?');
            }
            $res = json_encode(array_count_values($res));
            break;
        case 'cancelmix':
            // odd idx: cancel pre-made orders whose lines are DC,DB,DA; even idx: checkouts DA,DB,DC
            $res = [];
            if ($idx % 2) {
                $ids = array_map('intval', explode(',', $arg)); $mine = array_values(array_filter($ids, fn($x, $j) => $j % 4 === intdiv($idx, 2) % 4, ARRAY_FILTER_USE_BOTH));
                foreach ($mine as $oid) { try { OrderWorkflow::transition($oid, 'cancelled', 'mix'); $res[] = 'cancelled'; } catch (Throwable $e) { $res[] = 'EXC ' . substr($e->getMessage(), 0, 90); } }
            } else {
                for ($k = 0; $k < 8; $k++) { $r = r36_checkout([[$pid('DA'), 1], [$pid('DB'), 1], [$pid('DC'), 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'email' => "m{$idx}_$k@example.test"]); $res[] = $r['error_code'] ?? ($r['success'] ? 'ok' : '?'); }
            }
            $res = json_encode(array_count_values($res));
            break;
        case 'expirepay':
            $oid = (int)$arg; $o = Orders::byId($oid);
            if ($idx % 2 === 0) {
                PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'ep:' . $oid, 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
                $res = 'paid';
            } else { $res = 'expired:' . Orders::expirePending(3600, 100, static fn() => 'expired'); }
            break;
        case 'creditrefund':
            // idx odd: full refund request; idx even: manual RMA-less credit of half via creditRefund? use refund request of half
            $oid = (int)$arg;
            $bal = PaymentService::claimableRefund($oid);
            PaymentService::requestRefundAndQueue($oid, $idx % 2 ? $bal : max(1, intdiv($bal, 2)), 'cr-' . $idx);
            $res = 'requested';
            break;
        default: $res = 'unknown';
    }
} catch (Throwable $e) {
    $res = 'EXC ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 160);
}
echo json_encode(['idx' => $idx, 'ms' => (int)((microtime(true) - $t) * 1000), 'result' => $res]), "\n";

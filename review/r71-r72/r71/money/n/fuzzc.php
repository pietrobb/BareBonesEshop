<?php
// usage: php fuzz50.php driver target seed ops [verbose]
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $driver, $target, $seed, $ops, $role] = $argv + [3 => '1', 4 => '300', 5 => 'setup'];
$verbose = false;
$verbose = !empty($argv[5]);
mt_srand((int)$seed);
$db = r50_boot($driver, $target, $role === 'setup');
$stores = r36_stores([
    'stores.default.legal.iban' => 'SK3112000000198742637541',
    'stores.cz.legal.iban' => 'CZ6508000000192000145399',
    'stores.cz.catalog_scope' => 'cz',
]);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
InvoiceService::setStoresConfigForTesting($stores);
r36_store('default');
r50_set_pricing();
$cat = [];
if ($role === 'setup') {

// default store: two warehouses
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute();
$wAux = (int)$db->lastInsertId();
$cat['default'] = [
    'G1' => r50_product($db, 'default', 'G1', 1990, 'eur', [$wMain => 6]),
    'G2' => r50_product($db, 'default', 'G2', 4590, 'eur', [$wMain => 2, $wAux => 3], 'simple', 'deny', 'reduced'),
    'G3' => r50_product($db, 'default', 'G3', 333, 'eur', [$wMain => 9]),
    'BO' => r50_product($db, 'default', 'BO', 990, 'eur', [$wMain => 1], 'simple', 'backorder'),
    'E1' => r50_product($db, 'default', 'E1', 1490, 'eur', [], 'digital'),
];
$cat['default']['BUN'] = r50_product($db, 'default', 'BUN', 2500, 'eur', []);
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 2, 1)")
    ->execute([$cat['default']['BUN'], $cat['default']['G1'], $cat['default']['BUN'], $cat['default']['G3']]);
// variant product with ledgered variant SKUs
$cat['default']['VP'] = r50_product($db, 'default', 'VP', 1200, 'eur', []);
$db->prepare("INSERT INTO variants (product_id, sku, name, stock, sort_order) VALUES (?, 'VP-S', 'S', 0, 0), (?, 'VP-M', 'M', 0, 1)")->execute([$cat['default']['VP'], $cat['default']['VP']]);
$variants = array_map('intval', $db->query("SELECT id FROM variants ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
Warehouse::setStock($wMain, 'VP-S', 3, 'count', 'r50', 'open-vps'); Warehouse::setStock($wMain, 'VP-M', 2, 'count', 'r50', 'open-vpm');
Warehouse::syncProductStock(['VP-S', 'VP-M']);
// cz store
r36_store('cz');
$wCz = (int)$db->query("SELECT id FROM warehouses WHERE store_id='cz' ORDER BY id LIMIT 1")->fetchColumn();
if (!$wCz) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('czmain','CZ',10,1,'cz')")->execute(); $wCz = (int)$db->lastInsertId(); }
$cat['cz'] = [
    'C1' => r50_product($db, 'cz', 'C1', 49900, 'czk', [$wCz => 4]),
    'CE' => r50_product($db, 'cz', 'CE', 29900, 'czk', [], 'digital'),
];
r36_store('default');

    echo "setup ok\n"; exit;
}
$byS = static fn(string $st, string $sku) => (int)$db->query("SELECT id FROM products WHERE store_id='$st' AND sku='$sku'")->fetchColumn();
foreach (['G1','G2','G3','BO','E1','BUN','VP'] as $k) $cat['default'][$k] = $byS('default', $k);
foreach (['C1','CE'] as $k) $cat['cz'][$k] = $byS('cz', $k);
$variants = array_map('intval', $db->query("SELECT id FROM variants ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$wAux = (int)$db->query("SELECT id FROM warehouses WHERE code='aux'")->fetchColumn();
$wCz = (int)$db->query("SELECT id FROM warehouses WHERE store_id='cz' ORDER BY id LIMIT 1")->fetchColumn();
$whs = ['default' => [$wMain, $wAux], 'cz' => [$wCz]];

$log = [];
$violations = [];
$seen = [];
$stats = [];
$orders = []; // [id, store]
$captured = []; $wrong = [];
$evt = 0;
$hist = [];
$check = static function (string $label, bool $final = false) use ($db, &$violations, &$seen, &$hist) {
    foreach (r50_check($db, $final) as $x) {
        $key = preg_replace('/=\-?\d+|\d+/', '#', $x);
        if (isset($seen[$x])) continue;
        $seen[$x] = 1;
        $violations[] = "$label :: $x";
    }
};
$pick = static fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$countries = ['default' => ['SK', 'SK', 'CZ', 'AT', 'DE'], 'cz' => ['CZ', 'CZ', 'SK']];

for ($i = 0; $i < (int)$ops; $i++) {
    $roll = mt_rand(1, 100);
    $op = '?';
    try {
        if ($roll <= 22 || count($orders = $db->query('SELECT id FROM orders')->fetchAll()) < 3) {
            $s = mt_rand(0, 4) === 0 ? 'cz' : 'default';
            $op = 'pre:checkout';
            r36_store($s);
            $lines = [];
            $n = mt_rand(1, 3);
            for ($k = 0; $k < $n; $k++) {
                $sku = $pick(array_keys($cat[$s]));
                if ($sku === 'VP') { $_SESSION['_r50v'] = 1; $lines[] = ['VP', $pick($variants), mt_rand(1, 2)]; }
                else $lines[] = [$sku, null, mt_rand(1, 3)];
            }
            $_SESSION = [];
            Security::setRateDbForTesting(new PDO('sqlite::memory:'));
            foreach ($lines as [$sku, $vid, $q]) Cart::add($cat[$s][$sku], $vid, $q);
            $pm = $pick(['card', 'card', 'card', 'bank_transfer', 'cod']);
            $in = ['country' => $pick($countries[$s]), 'shipping_method' => 'gls', 'payment_method' => $pm,
                'name' => 'B', 'email' => 'b' . mt_rand(1, 6) . '@example.test', 'phone' => '+421900000000', 'street' => 'S 1', 'city' => 'C', 'zip' => '81101']; $in['zip'] = ['AT' => '1010', 'DE' => '10115', 'CZ' => '11000'][$in['country']] ?? '81101';
            if (mt_rand(0, 3) === 0) $in['coupon_code'] = $pick(['ONCE', 'PCT15', 'SHIPFREE', 'BIG']);
            $cart = Cart::enriched();
            $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions((string)$in['country'], $cart['items'] ?? []), 'key'), true);
            VatService::reset();
            $r = checkoutExecute($in, require R36_ROOT . '/config.php');
            $op = "checkout:$pm:" . (!empty($r['success']) ? 'ok' . (isset($r['payment_error_code']) ? '_payerr' : '') : ($r['error_code'] ?? '?'));
            if (!empty($r['success'])) $orders[] = [(int)$r['order_id'], $s];
            $hist[] = "$i $op " . json_encode($lines) . " " . json_encode(['oid' => $r['order_id'] ?? null, 'cc' => $in['coupon_code'] ?? null, 'country' => $in['country']]);
        } else {
            $orders = array_map(fn($r) => [(int)$r['id'], $r['store_id']], $db->query('SELECT id, store_id FROM orders ORDER BY id')->fetchAll()); [$oid, $s] = mt_rand(0, 2) ? $orders[max(0, count($orders) - mt_rand(1, 6))] : $pick($orders);
            r36_store($s);
            $o = Orders::byId($oid);
            $ps = (string)$o['payment_status']; $st = (string)$o['status'];
            $snap = json_decode((string)$o['payment_method_snapshot'], true) ?: [];
            $type = (string)($snap['service_type'] ?? '');
            $sub = mt_rand(1, 100);
            if (mt_rand(1, 100) <= 75) {
                // state-directed choice: map to the roll ranges below
                $ranges = ['webhook' => 40, 'cancel' => 49, 'expire' => 55, 'gw' => 60, 'adminpaid' => 65, 'ship' => 72, 'rma' => 78, 'refund' => 84, 'edit' => 88, 'stock' => 90, 'invoice' => 96];
                $choices = match (true) {
                    $st === 'pending' && $type === 'online_card' => ['webhook', 'webhook', 'webhook', 'cancel', 'expire', 'gw', 'edit'],
                    $st === 'pending' && $type === 'bank_transfer' => ['adminpaid', 'adminpaid', 'expire', 'cancel', 'edit'],
                    $st === 'pending' => ['ship', 'ship', 'ship', 'cancel', 'edit'],
                    in_array($st, ['paid', 'processing'], true) => ['ship', 'ship', 'ship', 'cancel', 'refund', 'webhook', 'invoice', 'stock'],
                    $st === 'shipped' => ['ship', 'ship', 'refund', 'webhook'],
                    $st === 'delivered' => ['rma', 'rma', 'ship', 'refund', 'webhook'],
                    $st === 'cancelled' => ['webhook', 'rma', 'refund', 'adminpaid'],
                    default => ['webhook', 'refund', 'rma'],
                };
                $c = $pick($choices);
                $roll = $ranges[$c];
                if ($c === 'ship') $sub = $st === 'shipped' ? 90 : ($st === 'delivered' ? 90 : mt_rand(1, 75));
            }
            $op = 'pre:' . $roll . ':' . $st . '/' . $ps;
            if ($roll <= 45) {
                // webhook family
                $pid = (string)$o['payment_id'];
                $evt++;
                $kind = $pick(['paid', 'paid', 'paid', 'paid', 'paid', 'failed', 'paid_wrong', 'refund_ext', 'disputed']);
                $evId = $kind === 'paid' ? 'paid:' . $oid : ($kind === 'failed' ? 'failed:' . $oid : 'evt_' . getmypid() . '_' . $evt);
                if ($type !== 'online_card') { $op = 'webhook:skip_offline'; }
                else {
                    $data = ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => $o['currency'], 'id' => $pid, 'payment_intent' => 'pi_' . $oid];
                    $etype = ['paid' => 'payment.paid', 'failed' => 'payment.failed', 'paid_wrong' => 'payment.paid', 'refund_ext' => 'refund.succeeded', 'disputed' => 'payment.disputed'][$kind];
                    if ($kind === 'paid_wrong') $data['amount'] = (int)$o['total'] + 1;
                    $pi = 'pi_' . $oid;
                    if ($kind === 'refund_ext') {
                        $left = ($captured[$oid] ?? 0) - (R50Gateway::$refunded['o' . $oid] ?? 0) - array_sum(array_map(fn($p) => $p[2] === $oid ? $p[1] : 0, R50Gateway::$pending));
                        if ($left <= 0) { $op = 'webhook:refund_ext:none'; goto done; }
                        $data['amount'] = mt_rand(1, $left); $data['refund_id'] = 're_ext_' . getmypid() . '_' . $evt;
                        R50Gateway::$refunded['o' . $oid] = (R50Gateway::$refunded['o' . $oid] ?? 0) + $data['amount'];
                    }
                    if ($kind === 'paid' && !isset($captured[$oid])) $captured[$oid] = (int)$o['total'];
                    if ($kind === 'paid_wrong' && !isset($captured[$oid])) { $captured[$oid] = (int)$o['total'] + 1; $wrong[$oid] = 1; }
                    if ($kind === 'disputed' && !isset($captured[$oid])) { $op = 'webhook:disputed:none'; goto done; }
                    $res = PaymentService::applyProviderStatusEvent(['event_type' => $etype, 'event_id' => $evId, 'data' => $data], 'stripe');
                    $op = "webhook:$kind:" . ($res['duplicate'] ?? false ? 'dup' : ($res['handled'] ? 'h' : 'nh')) . ":$st/$ps";
                }
                done:
            } elseif ($roll <= 50) {
                // admin cancel
                $rej = OrderWorkflow::adminRejection($o, 'cancelled', true);
                if ($rej === null) { OrderWorkflow::transition($oid, 'cancelled', 'r50 cancel'); $op = "cancel:$st/$ps"; } else $op = "cancel:rej:$rej";
            } elseif ($roll <= 57) {
                // expire
                if ($st === 'pending') {
                    $db->prepare("UPDATE orders SET created_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', time() - 86400 * 20), $oid]);
                    $n = Orders::expirePending(3600, 100, static fn(array $ord) => R50Gateway::$status[$ord['payment_id']] ?? 'expired', ['bank_transfer' => 3600]);
                    $op = "expire:$n:$type/$ps";
                } else $op = 'expire:skip';
            } elseif ($roll <= 62) {
                // provider-side status for expiry resolver
                if (($pid = (string)$o['payment_id']) !== '') { R50Gateway::$status[$pid] = $pick(['expired', 'open', 'paid']); $op = 'gwstatus'; } else $op = 'gwstatus:skip';
            } elseif ($roll <= 67) {
                // admin records offline payment
                if (in_array($ps, ['pending', 'failed', 'cancelled'], true)) {
                    $amt = (int)$o['total'];
                    PaymentService::recordAdminPayment($o, 'paid', $amt, 'r50', 'admin');
                    $op = "adminpaid:$st/$ps";
                    sleep(0);
                } else $op = 'adminpaid:skip';
            } elseif ($roll <= 74) {
                // fulfilment: partial shipment or full ship / deliver
                if ($sub <= 40) {
                    $groups = Fulfillment::shippable($oid);
                    $g = $groups ? $pick($groups) : null;
                    $linesSh = [];
                    foreach ($g['lines'] ?? [] as $l) if ($l['remaining'] > 0 && mt_rand(0, 1)) $linesSh[] = ['order_item_id' => $l['order_item_id'], 'sku' => $l['sku'], 'quantity' => mt_rand(1, $l['remaining'])];
                    if ($linesSh && Fulfillment::orderShippable($o)) {
                        // as handleOrderShipmentCreate(): under the order lock, shippable re-checked
                        $db->beginTransaction();
                        try {
                            Orders::lockWithin($oid);
                            if (!Fulfillment::orderShippable(Orders::byId($oid))) throw new DomainException('not_shippable');
                            $sid = Fulfillment::createShipment($oid, $g['warehouse_id'], $linesSh, 'r50-' . getmypid() . '-' . $i);
                            $shipped = Fulfillment::ship($sid);
                            $jobs = $shipped ? Fulfillment::shippedJobsWithin($oid, $sid) : [];
                            $db->commit();
                            OrderWorkflow::pushDeferredJobs($jobs);
                        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
                        $op = "partialship:" . ($shipped ? 'shipped' : 'planned') . ":$st";
                    } else $op = 'partialship:skip';
                } elseif ($sub <= 75) {
                    $rej = OrderWorkflow::adminRejection($o, 'shipped', true, true);
                    if ($rej === null) { OrderWorkflow::transition($oid, 'shipped', 'r50'); $op = "ship:$st"; } else $op = "ship:rej:$rej";
                } else {
                    $to = $st === 'shipped' ? (mt_rand(0, 4) ? 'delivered' : 'returned') : ($st === 'pending' ? 'processing' : 'returned');
                    $rej = OrderWorkflow::adminRejection($o, $to, true, true);
                    if ($rej === null) { OrderWorkflow::transition($oid, $to, 'r50'); $op = "to_$to:$st"; } else $op = "to_$to:rej:$rej";
                }
            } elseif ($roll <= 80) {
                // RMA flow
                [$ok, $rma, $err] = Rma::create($oid, null, 'r50', array_column(array_map(fn($it) => ['id' => $it['id'], 'q' => mt_rand(1, (int)$it['quantity'])], Orders::items($oid)), 'q', 'id'));
                if ($ok) {
                    Rma::setStatus((int)$rma, 'approved');
                    $dec = [];
                    foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => $pick(['restock', 'restock', 'discard'])];
                    Rma::receive((int)$rma, $dec, 'rc-' . $rma);
                    $inv = InvoiceService::byOrderId($oid);
                    $op = 'rma:received';
                    if ($inv && $inv['type'] === 'invoice' && $inv['status'] === 'issued') {
                        $q = InvoiceService::creditableQuantities((int)$rma);
                        if ($q) {
                            $cnote = InvoiceService::credit((int)$inv['id'], (int)$rma, $q, 'ic-' . $rma, true);
                            $op = 'rma:credited';
                            if (trim((string)$o['payment_id']) === '' && !empty($cnote['refund_id'])) { Rma::completeRefund((int)$cnote['refund_id'], 'manual-admin'); $op .= ':manual'; }
                        }
                    }
                } else $op = "rma:$err";
            } elseif ($roll <= 86) {
                // refund request / manual refund
                $bal = PaymentService::claimableRefund($oid);
                if ($bal > 0) {
                    $amt = mt_rand(0, 1) ? $bal : mt_rand(1, $bal);
                    if (PaymentService::refundsByHand($o)) { PaymentService::completeManualRefund($oid, $amt, 'admin', 'r50'); $op = 'refund:manual'; }
                    else { PaymentService::requestRefundAndQueue($oid, $amt, 'rr-' . getmypid() . '-' . $i . '-' . $oid); $op = 'refund:request'; }
                } else $op = 'refund:none';
            } elseif ($roll <= 89) {
                // admin edits lines of a pending order
                $items = Orders::items($oid);
                $newLines = [];
                foreach ($items as $it) if (mt_rand(0, 3)) $newLines[] = ['product_id' => (int)$it['product_id'], 'variant_id' => $it['variant_id'] === null ? null : (int)$it['variant_id'], 'qty' => max(1, (int)$it['quantity'] + mt_rand(-1, 1)), 'sku' => $it['sku']];
                if (!$newLines) { $sku = $pick(array_keys($cat[$s])); if ($sku !== 'VP') $newLines[] = ['product_id' => $cat[$s][$sku], 'variant_id' => null, 'qty' => 1, 'sku' => $sku]; }
                $r = ManualOrder::editItems($oid, $newLines);
                $op = 'edit:' . ($r['ok'] ? 'ok' : $r['error']);
            } elseif ($roll <= 91) {
                // stock change
                $sku = $pick(['G1', 'G2', 'G3', 'BO', 'VP-S']);
                r36_store('default');
                $avail = Warehouse::totalAvailable($sku);
                $new = max(0, $avail + mt_rand(-1, 6));
                Warehouse::setAvailable($sku, $new, 'manual_adjustment', 'admin_stock', $avail);
                $op = 'stock';
            } elseif ($roll <= 93 && R50Gateway::$pending && mt_rand(0, 1)) {
                $rid = $pick(array_keys(R50Gateway::$pending)); [$ppid, $pamt, $poid] = R50Gateway::$pending[$rid];
                unset(R50Gateway::$pending[$rid]);
                $ok = mt_rand(0, 4) > 0;
                if ($ok) R50Gateway::$refunded['o' . $poid] = (R50Gateway::$refunded['o' . $poid] ?? 0) + $pamt;
                $pst = null; foreach ($orders as [$xo, $xs]) if ($xo === $poid) $pst = $xs; r36_store($pst ?? 'default');
                $po = Orders::byId($poid);
                applyStripeRefundUpdated(['id' => $rid, 'amount' => $pamt, 'status' => $ok ? 'succeeded' : 'failed', 'payment_intent' => $ppid], 'evt_rf_' . $rid, $poid);
                $op = 'refundwebhook:' . ($ok ? 'ok' : 'failed');
            } elseif ($roll <= 93) {
                R50Gateway::$refundMode = $pick(getenv('R50_DECLINE') ? ['succeeded', 'succeeded', 'pending', 'error', 'declined'] : ['succeeded', 'succeeded', 'succeeded', 'pending', 'error']);
                $op = 'refundmode:' . R50Gateway::$refundMode;
            } elseif ($roll <= 94) {
                // price change
                $sku = $pick(['G1', 'G2', 'G3', 'E1']);
                $db->prepare("UPDATE products SET price = ? WHERE sku = ? AND store_id='default'")->execute([mt_rand(100, 5000), $sku]);
                $op = 'price';
            } elseif ($roll <= 97) {
                // explicit invoice issue / cancel credit note
                if (InvoiceService::canIssue($o)) { InvoiceService::issue($oid); $op = 'invoice'; } else $op = 'invoice:skip';
            } else {
                $op = 'drain';
            }
        }
    } catch (Throwable $e) {
        if (Db::get()->inTransaction()) { Db::get()->rollBack(); $log[] = "$i TX LEFT OPEN after $op"; }
        $op .= ' EXC:' . get_class($e) . ':' . substr(preg_replace('/\d+/', '#', $e->getMessage()), 0, 90);
        if ($e instanceof PDOException) { $tr = array_slice(array_map(fn($f) => basename($f['file'] ?? '?') . ':' . ($f['line'] ?? '?') . ' ' . ($f['class'] ?? '') . '::' . ($f['function'] ?? ''), $e->getTrace()), 0, 8); $log[] = "$i PDO " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ' | ' . implode(' < ', $tr); }
    }
    r36_store('default');
    $jl = [];
    r50_drain($jl);
    foreach ($jl as $l) { $log[] = "$i $l"; $stats['JOBFAIL ' . substr(preg_replace('/\{.*\}/', '', preg_replace('/\d+/', '#', $l)), 0, 140)] = ($stats['JOBFAIL ' . substr(preg_replace('/\{.*\}/', '', preg_replace('/\d+/', '#', $l)), 0, 140)] ?? 0) + 1; }
    $stats[preg_replace('/#\d+/', '#', $op)] = ($stats[preg_replace('/#\d+/', '#', $op)] ?? 0) + 1;
    if ($verbose || preg_match('/EXC/', $op)) $hist[] = "$i $op";
    $before = count($violations);
    if (count($violations) > $before) $hist[] = "$i $op  ==> VIOLATION";
}
R50Gateway::$refundMode = 'succeeded';
for ($k = 0; $k < 4; $k++) { $jl = []; r50_drain($jl, 500, true); foreach ($jl as $l) $log[] = "final $l"; }
foreach (R50Gateway::$pending as $rid => [$ppid, $pamt, $poid]) {
    $pst = 'default'; foreach ($orders as [$xo, $xs]) if ($xo === $poid) $pst = $xs; r36_store($pst);
    R50Gateway::$refunded['o' . $poid] = (R50Gateway::$refunded['o' . $poid] ?? 0) + $pamt;
    try { applyStripeRefundUpdated(['id' => $rid, 'amount' => $pamt, 'status' => 'succeeded', 'payment_intent' => $ppid], 'evt_rf_' . $rid, $poid); } catch (Throwable $e) { $log[] = "final refundwebhook $rid " . $e->getMessage(); }
}
r36_store('default');
for ($k = 0; $k < 2; $k++) { $jl = []; r50_drain($jl, 500, true); foreach ($jl as $l) $log[] = "final $l"; }
$check('final', true);
ksort($stats);
echo "== stats\n"; foreach ($stats as $k => $n) echo sprintf("%5d %s\n", $n, $k);
echo "== violations (" . count($violations) . ")\n"; foreach (array_slice($violations, 0, 60) as $x) echo "$x\n";
echo "== overask " . json_encode(R50Gateway::$overAsk) . "\n";
echo "== log\n"; foreach (array_slice($log, 0, 40) as $x) echo "$x\n";
file_put_contents(__DIR__ . "/tmp/hist-$seed.txt", implode("\n", $hist));

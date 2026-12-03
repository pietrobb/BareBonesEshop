<?php
// php conc_sd.php setup|refunder|reporter|rawtx|shoptx|check  mysqlDb  [start seconds idx]
// Concurrency of sales_daily on MySQL: two workers book refunds/cancels on orders of the same (built) days while a
// reporter refreshes and reads the reports; rawtx inserts ledger rows by SQL in long transactions (id watcher);
// shoptx books a provider refund inside a long open transaction (242da11: the row logs its change in its own txn).
require __DIR__ . '/lib50.php';
[, $mode, $target] = $argv;
$start = (float)($argv[3] ?? 0); $dur = (float)($argv[4] ?? 20); $idx = (int)($argv[5] ?? 0);
$db = r50_boot('mysql', $target, $mode === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$log = [];
$tz = new DateTimeZone('Europe/Bratislava');
if ($mode === 'setup') {
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    $pa = r50_product($db, 'default', 'SA', 1990, 'eur', [$wh => 1000000]); $pb = r50_product($db, 'default', 'SB', 4990, 'eur', [$wh => 1000000]);
    $n = (int)($argv[3] ?? 150);
    for ($i = 0; $i < $n; $i++) {
        $r = r36_checkout([[$i % 2 ? $pa : $pb, 1 + $i % 3]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
        $oid = (int)$r['order_id']; $o = Orders::byId($oid);
        PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
        // yesterday and the 3 days before, spread over the day
        $t = (new DateTimeImmutable('today', $tz))->modify('-' . (1 + $i % 4) . ' days')->modify('+' . (($i * 997) % 86400) . ' seconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $db->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([$t, $oid]);
    }
    r50_drain($log, 1000, true);
    SalesDaily::refreshAll();
    echo "setup $n orders, jobs: ", count($log), "\n"; exit;
}
$ids = array_map('intval', $db->query("SELECT id FROM orders WHERE store_id='default' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
while (microtime(true) < $start) usleep(500);
$end = $start + $dur;
$res = [];
$count = function (string $k) use (&$res) { $res[$k] = ($res[$k] ?? 0) + 1; };
$err = function (Throwable $e) use ($count) { $count('EXC ' . get_class($e) . ' ' . (Db::deadlocked($e) ? 'DEADLOCK ' : '') . substr(preg_replace('/\d+/', '#', $e->getMessage()), 0, 110)); };
while (microtime(true) < $end) {
    try {
        switch ($mode) {
            case 'refunder':
                $oid = $ids[array_rand($ids)]; $o = Orders::byId($oid);
                if (!in_array($o['payment_status'], ['paid', 'partially_refunded'], true) || in_array($o['status'], ['cancelled', 'refunded'], true)) { $count('skip'); break; }
                $k = mt_rand(0, 9);
                if ($k < 5) { $bal = PaymentService::refundableBalance($oid); if ($bal > 0) { $rid = 're_c' . $idx . bin2hex(random_bytes(3)); PaymentService::bookProviderRefund($oid, 'stripe', $rid, max(1, intdiv($bal, 4)), 'refund.succeeded', 'stripe_refund_' . $rid, []); $count('dashboard'); } }
                elseif ($k < 8) { $bal = PaymentService::claimableRefund($oid); if ($bal > 0) { PaymentService::requestRefundAndQueue($oid, max(1, intdiv($bal, 3)), 'rq' . $idx . bin2hex(random_bytes(3))); r50_drain($log, 20, true); $count('request'); } }
                else { OrderWorkflow::transition($oid, 'cancelled', 'conc'); r50_drain($log, 20, true); $count('cancel'); }
                break;
            case 'reporter':
                foreach ([1, 7, 30] as $p) { SalesReport::totals('default', SalesReport::sinceUtc($p)); SalesReport::trend('default', $p); SalesReport::topProducts('default', SalesReport::sinceUtc($p)); }
                $count('report'); break;
            case 'rawtx':   // raw ledger row in a transaction held open past a higher id (documented: may be missed)
                $oid = $ids[array_rand($ids)];
                $db->beginTransaction();
                $db->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, currency, idempotency_key, store_id, created_at, updated_at) VALUES (?, 'stripe', 'refund_succeeded', 1, 'eur', ?, 'default', NOW(), NOW())")->execute([$oid, 'raw' . bin2hex(random_bytes(4))]);
                usleep(mt_rand(100000, 600000));
                $db->commit(); $count('rawtx'); break;
            case 'shoptx':  // a shop booking inside a long transaction
                $oid = $ids[array_rand($ids)]; $o = Orders::byId($oid);
                if (!in_array($o['payment_status'], ['paid', 'partially_refunded'], true) || in_array($o['status'], ['cancelled', 'refunded'], true)) { $count('skip'); break; }
                $db->beginTransaction();
                $rid = 're_t' . bin2hex(random_bytes(3));
                PaymentService::bookProviderRefund($oid, 'stripe', $rid, 1, 'refund.succeeded', 'stripe_refund_' . $rid, []);
                usleep(mt_rand(100000, 600000));
                if ($db->inTransaction()) $db->commit();
                $count('shoptx'); break;
        }
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err($e); }
}
r50_drain($log, 500, true);
foreach ($log as $l) $count(substr(preg_replace('/\d+/', '#', $l), 0, 150));
ksort($res);
echo json_encode([$mode . $idx => $res]), "\n";
if ($mode === 'check') {}

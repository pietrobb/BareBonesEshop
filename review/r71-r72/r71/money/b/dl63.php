<?php
// MySQL deadlock stress. php dl59.php setup db | php dl59.php child db mode start dur idx | php dl59.php check db
// modes: rev (variant carts of two products in reverse order), diff (checkouts of different simple products),
//        stock (admin stock set of the checkout SKUs), edit (admin edit of pending orders), cancel (cancel pending orders)
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $role, $target] = $argv;
$db = r50_boot('mysql', $target, $role === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
if ($role === 'setup') {
    $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $aux = (int)$db->lastInsertId();
    foreach (['VA', 'VB'] as $p) {
        $pid = r50_product($db, 'default', $p, 1500, 'eur', []);
        foreach (['RED', 'BLUE'] as $i => $c) { $db->prepare("INSERT INTO variants (product_id, sku, name, stock, sort_order) VALUES (?, ?, ?, 0, ?)")->execute([$pid, "$p-$c", $c, $i]); Warehouse::setStock($wh, "$p-$c", 1000000, 'count', 'dl', "o-$p-$c"); Warehouse::syncProductStock(["$p-$c"]); }
    }
    for ($k = 1; $k <= 8; $k++) r50_product($db, 'default', "S$k", 990 + $k, 'eur', [$wh => 1000000, $aux => 1000]);
    $cl = ApiAuth::issueClient("dl", "default", ["orders:write", "orders:read", "refunds:write", "products:write", "inventory:write"]); file_put_contents(getenv("R50_JOBDIR") . "/../dl_token_$target", $cl["token"]);
    echo "setup ok\n"; exit;
}
if ($role === 'check') {
    // R62: count the jobs pushed per cancelled order before draining
    $jobs = [];
    foreach (glob(getenv('R50_JOBDIR') . '/pending/*.json') ?: [] as $f) { $j = json_decode(file_get_contents($f), true); $t = $j['type'] ?? '?'; $pl = $j['payload'] ?? []; $oid = (int)($pl['order_id'] ?? 0);
        $k = $t . ($t === 'email_send' ? ':' . ($pl['template'] ?? '') : ''); $jobs[$oid][$k] = ($jobs[$oid][$k] ?? 0) + 1; }
    $cbad = [];
    foreach ($db->query("SELECT id, payment_status FROM orders WHERE status='cancelled'")->fetchAll() as $o) { $oid = (int)$o['id'];
        $a = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE entity='order_status' AND entity_id=$oid AND new_value='cancelled'")->fetchColumn();
        $ev = (int)$db->query("SELECT COUNT(*) FROM event_outbox WHERE event_type='" . DomainEvents::ORDER_STATUS_CHANGED . "' AND aggregate_id='$oid' AND payload LIKE '%\"to\":\"cancelled\"%'")->fetchColumn();
        $sc = (int)$db->query("SELECT COUNT(*) FROM event_outbox WHERE event_type='" . DomainEvents::STOCK_CHANGED . "' AND aggregate_id='$oid' AND payload LIKE '%order.cancelled%'")->fetchColumn();
        $mv = (int)$db->query("SELECT COUNT(*) FROM stock_movements WHERE reference_id='$oid' AND reserved_delta < 0")->fetchColumn();
        $mail = $jobs[$oid]['email_send:order_cancelled'] ?? 0; $ccn = $jobs[$oid]['closure_credit_note'] ?? 0; $pr = $jobs[$oid]['payment_refund'] ?? 0;
        $rq = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND idempotency_key LIKE 'order_refund_request_%'")->fetchColumn();
        if ($a !== 1 || $ev !== 1 || $sc !== 1 || $mail !== 1 || $ccn !== 1 || $pr > 1 || $rq > 1) $cbad[] = compact('oid', 'a', 'ev', 'sc', 'mail', 'ccn', 'pr', 'rq', 'mv') + ['ps' => $o['payment_status']];
    }
    echo "cancelled=", $db->query("SELECT COUNT(*) FROM orders WHERE status='cancelled'")->fetchColumn(), " paid-cancelled=", $db->query("SELECT COUNT(*) FROM orders WHERE status='cancelled' AND payment_status<>'cancelled'")->fetchColumn(), " cancel side-effect anomalies=", count($cbad), " ", json_encode(array_slice($cbad, 0, 6)), "\n";
    echo "dup status audit rows=", $db->query("SELECT COUNT(*) FROM (SELECT entity_id, new_value FROM audit_log WHERE entity='order_status' GROUP BY entity_id, new_value HAVING COUNT(*) > 1) t")->fetchColumn(), " dup outbox status=", $db->query("SELECT COUNT(*) FROM (SELECT aggregate_id, payload FROM event_outbox WHERE event_type='" . DomainEvents::ORDER_STATUS_CHANGED . "' GROUP BY aggregate_id, payload HAVING COUNT(*) > 1) t")->fetchColumn(), " api keys pending=", $db->query("SELECT COUNT(*) FROM api_idempotency WHERE response_status=0")->fetchColumn(), " api keys=", $db->query("SELECT COUNT(*) FROM api_idempotency")->fetchColumn(), "\n";
    $proc = $db->query("SELECT COUNT(*) FROM orders WHERE status='processing'")->fetchColumn(); echo "processing=$proc\n";
    $log = []; r50_drain($log, 4000, true);
    $v = array_filter(r50_check($db, false), fn($x) => !str_starts_with($x, 'ENTITLEMENT'));
    $bad = Db::get()->query("SELECT o.id, o.total, (SELECT SUM(amount) FROM payment_transactions t WHERE t.order_id=o.id AND t.status='paid') paid FROM orders o WHERE o.payment_status='paid'")->fetchAll();
    $bad = array_filter($bad, fn($r) => (int)$r['paid'] !== (int)$r['total']);
    echo "paid at another total: ", count($bad), " ", json_encode(array_slice(array_values($bad), 0, 5)), "\n";
    echo "audit edits=", $db->query("SELECT COUNT(*) FROM audit_log WHERE note='Order items edited by admin'")->fetchColumn(), " outbox stock_reserved=", $db->query("SELECT COUNT(*) FROM event_outbox WHERE event_type='" . DomainEvents::STOCK_RESERVED . "'")->fetchColumn(), " order_items=", $db->query('SELECT COUNT(*) FROM order_items')->fetchColumn(), " dup item rows=", $db->query('SELECT COUNT(*) FROM (SELECT order_id, sku FROM order_items GROUP BY order_id, sku HAVING COUNT(*) > 1) t')->fetchColumn(), "\n";
    $bad2 = $db->query("SELECT o.id, o.total, o.subtotal, (SELECT SUM(total) FROM order_items i WHERE i.order_id=o.id) s FROM orders o")->fetchAll(); $bad2 = array_filter($bad2, fn($r) => (int)$r['s'] !== (int)$r['subtotal']); echo "subtotal != items: ", count($bad2), " ", json_encode(array_slice(array_values($bad2), 0, 3)), "\n";
    echo "orders=", $db->query('SELECT COUNT(*) FROM orders')->fetchColumn(), " violations=", count($v), " ", json_encode(array_slice(array_values($v), 0, 8)), "\n"; exit;
}
[, , , $mode, $start, $dur, $idx] = $argv;
$var = []; foreach ($db->query("SELECT v.id, v.sku, v.product_id FROM variants v")->fetchAll() as $r) $var[$r['sku']] = [(int)$r['product_id'], (int)$r['id']];
$simple = []; foreach ($db->query("SELECT id, sku FROM products WHERE sku LIKE 'S%'")->fetchAll() as $r) $simple[$r['sku']] = (int)$r['id'];
while (microtime(true) < (float)$start) usleep(300);
$end = (float)$start + (float)$dur; $res = []; $c = function ($k) use (&$res) { $res[$k] = ($res[$k] ?? 0) + 1; };
$lat = []; $checkout = function (array $lines) use ($c, &$lat) {
    $t0 = microtime(true); $r = r36_checkout($lines, ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']);
    $lat[] = microtime(true) - $t0; if (!empty($r['order_id'])) { $c('order'); return (int)$r['order_id']; }
    $c('refused ' . ($r['error_code'] ?? json_encode($r))); return 0;
};
while (microtime(true) < $end) {
    try {
        switch ($mode) {
            case 'rev':
                $lines = $idx % 2 ? [$var['VA-RED'], $var['VB-RED']] : [$var['VB-BLUE'], $var['VA-BLUE']];
                $checkout(array_map(fn($x) => [$x[0], 1, $x[1]], $lines)); break;
            case 'diff':
                $keys = array_keys($simple); $k = $keys[($idx * 3 + mt_rand(0, 1)) % count($keys)];
                $checkout([[$simple[$k], 1, null]]); break;
            case 'mix':  // carts of several simple products in random order
                $keys = array_keys($simple); shuffle($keys); $checkout(array_map(fn($k) => [$simple[$k], 1, null], array_slice($keys, 0, mt_rand(2, 4)))); break;
            case 'stock':
                $keys = array_merge(array_keys($simple), array_keys($var)); $sku = $keys[mt_rand(0, count($keys) - 1)];
                $avail = Warehouse::totalAvailable($sku); Warehouse::setAvailable($sku, max(0, $avail + mt_rand(-3, 5)), 'manual_adjustment', 'admin_stock', $avail); $c('stock'); break;
            case 'edit':
                $oid = (int)Db::get()->query("SELECT id FROM orders WHERE status='pending' AND payment_status='pending' ORDER BY RAND() LIMIT 1")->fetchColumn(); if (!$oid) { usleep(20000); break; }
                $keys = array_keys($simple); shuffle($keys); $lines = [];
                foreach (array_slice($keys, 0, mt_rand(1, 3)) as $k) $lines[] = ['product_id' => $simple[$k], 'variant_id' => null, 'qty' => mt_rand(1, 2), 'sku' => $k];
                $r = ManualOrder::editItems($oid, $lines); $c('edit ' . ($r['ok'] ? 'ok' : $r['error'])); break;
            case 'editlc':  // admin edit with the SKUs typed in lower case (ManualOrder::parseLines keeps the typed SKU)
                $oid = (int)Db::get()->query("SELECT id FROM orders WHERE status='pending' AND payment_status='pending' ORDER BY RAND() LIMIT 1")->fetchColumn(); if (!$oid) { usleep(20000); break; }
                $keys = array_keys($simple); shuffle($keys);
                $parsed = ManualOrder::parseLines(implode("\n", array_map(fn($k) => strtolower($k) . ' ' . mt_rand(1, 2), array_slice($keys, 0, mt_rand(1, 3)))));
                if ($parsed['errors']) { $c('parse error ' . json_encode($parsed['errors'])); break; }
                $r = ManualOrder::editItems($oid, $parsed['lines']); $c('edit ' . ($r['ok'] ? 'ok' : $r['error'])); break;
            case 'hook':  // provider capture of a pending order at the total read before (raced with edits)
                $row = Db::get()->query("SELECT id, total FROM orders WHERE status='pending' AND payment_status='pending' ORDER BY RAND() LIMIT 1")->fetch(); if (!$row) { usleep(20000); break; }
                usleep(mt_rand(0, 3000));
                try { PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'h' . $row['id'] . '-' . mt_rand(), 'data' => ['order_id' => (int)$row['id'], 'amount' => (int)$row['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $row['id']]], 'stripe'); $c('hook ok'); }
                catch (RuntimeException $e) { if (str_contains($e->getMessage(), 'does not match')) $c('hook mismatch'); else throw $e; }
                break;
            case 'feed':  // feed sync (bulkSetStock) of a random subset of SKUs in random order
            case 'feedrev':  // feed of every SKU in reverse SKU order
                $keys = array_merge(array_keys($simple), array_keys($var));
                if ($mode === 'feed') { shuffle($keys); $keys = array_slice($keys, 0, mt_rand(3, count($keys))); } else rsort($keys);
                $map = []; $q = Db::get()->prepare('SELECT qty FROM warehouse_stock WHERE warehouse_id = ? AND sku = ?');
                foreach ($keys as $k) { $q->execute([$wh, $k]); $map[$k] = (int)$q->fetchColumn() + mt_rand(0, 5); }
                $t0 = microtime(true); Warehouse::bulkSetStock($wh, $map); $lat[] = microtime(true) - $t0; $c('feed'); break;
            case 'api':  // API v1 status change: cancel / processing of a pending or paid order; sometimes a duplicate key replay
                static $client = null; $client ??= ApiAuth::authenticate('Bearer ' . trim(file_get_contents(getenv('R50_JOBDIR') . "/../dl_token_$target")));
                $row = Db::get()->query("SELECT id, status, payment_status FROM orders WHERE status IN ('pending','paid') ORDER BY RAND() LIMIT 1")->fetch(); if (!$row) { usleep(20000); break; }
                $to = $row['status'] === 'paid' && mt_rand(0, 1) ? 'processing' : 'cancelled';
                $key = 'dlkey-' . $row['id'] . '-' . $to;   // same key per (order, target): concurrent api workers replay
                $t0 = microtime(true);
                try { $r = ApiV1::dispatch('POST', "/orders/{$row['id']}/status", [], ['status' => $to], ['Idempotency-Key' => $key], $client); }
                catch (Throwable $e) { $r = ApiV1::errorResponse($e); }
                $lat[] = microtime(true) - $t0;
                $c('api ' . $r['status'] . ' ' . ($r['body']['error']['code'] ?? '') . (!empty($r['body']['meta']['idempotent_replay']) ? ' replay' : '')); break;
            case 'cancelany':  // cancel a pending or paid order
                $oid = (int)Db::get()->query("SELECT id FROM orders WHERE status IN ('pending','paid') ORDER BY RAND() LIMIT 1")->fetchColumn(); if (!$oid) { usleep(20000); break; }
                try { OrderWorkflow::transition($oid, 'cancelled', 'dl'); $c('cancel'); } catch (LogicException $e) { $c('cancel lost race'); } break;
            case 'cancel':
                $oid = (int)Db::get()->query("SELECT id FROM orders WHERE status='pending' ORDER BY RAND() LIMIT 1")->fetchColumn(); if (!$oid) { usleep(20000); break; }
                OrderWorkflow::transition($oid, 'cancelled', 'dl'); $c('cancel'); break;
        }
    } catch (Throwable $e) {
        if (Db::get()->inTransaction()) Db::get()->rollBack();
        $c('EXC ' . (Db::deadlocked($e) ? 'DEADLOCK ' : '') . get_class($e) . ' ' . substr(preg_replace('/\d+/', '#', $e->getMessage()), 0, 80) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    }
}
ksort($res); if ($lat) { sort($lat); $n = count($lat); $res["lat_p50"] = round($lat[(int)($n*0.5)], 3); $res["lat_p95"] = round($lat[(int)($n*0.95)], 3); $res["lat_max"] = round($lat[$n-1], 3); } echo json_encode(["$mode$idx" => $res]), "\n";

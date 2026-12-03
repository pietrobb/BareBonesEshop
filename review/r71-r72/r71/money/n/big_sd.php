<?php
// php big_sd.php driver target norders : bulk orders over 2 years, then time the sales_daily build paths.
require __DIR__ . '/lib50.php';
[, $driver, $target, $n] = $argv; $n = (int)$n;
$db = r50_boot($driver, $target, true);
r36_store('default');
$t = microtime(true);
$cat = (int)$db->query("SELECT id FROM categories LIMIT 1")->fetchColumn() ?: 0;
if (!$cat) { $db->exec("INSERT INTO categories (store_id, slug, name, path, depth) VALUES ('default', 'b', 'B', 'b', 0)"); $cat = (int)$db->lastInsertId(); }
for ($p = 1; $p <= 300; $p++) $db->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, ?, ?, ?, 1000, 0, 'active')")->execute([$cat, "BP$p", "bp$p", "BP $p"]);
$pmin = (int)$db->query("SELECT MIN(id) FROM products WHERE sku LIKE 'BP%'")->fetchColumn();
mt_srand(7);
$now = time();
$db->beginTransaction();
$batch = 1000; $oid0 = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM orders')->fetchColumn();
$statuses = [['delivered', 'paid'], ['paid', 'paid'], ['pending', 'pending'], ['cancelled', 'cancelled'], ['delivered', 'partially_refunded'], ['delivered', 'paid']];
for ($i = 0; $i < $n; $i += $batch) {
    $ov = []; $iv = []; $rv = [];
    for ($k = 0; $k < $batch && $i + $k < $n; $k++) {
        $id = $oid0 + $i + $k + 1; [$st, $ps] = $statuses[mt_rand(0, 5)];
        $created = gmdate('Y-m-d H:i:s', $now - mt_rand(3600, 730 * 86400)); $total = mt_rand(500, 50000);
        array_push($ov, $id, "BIG-$id", $st, $ps, $total, $total, $created);
        $lines = mt_rand(1, 2); $left = $total;
        for ($l = 0; $l < $lines; $l++) { $lt = $l === $lines - 1 ? $left : intdiv($total, 2); $left -= $lt; array_push($iv, $id, $pmin + mt_rand(0, 299), 'BP', 'BP', mt_rand(1, 3), $lt, $lt); }
        if ($ps === 'partially_refunded') array_push($rv, $id, mt_rand(1, $total), "big-$id");
    }
    $c = intdiv(count($ov), 7);
    $db->prepare("INSERT INTO orders (id, order_number, status, payment_status, customer_name, customer_email, shipping_addr, payment_method, subtotal, total, currency, store_id, locale, is_synthetic, created_at) VALUES "
        . implode(',', array_fill(0, $c, "(?, ?, ?, ?, 'B', 'b@example.test', '{}', 'card', ?, ?, 'EUR', 'default', 'sk', 0, ?)")))->execute($ov);
    $c = intdiv(count($iv), 7);
    $db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES " . implode(',', array_fill(0, $c, '(?, ?, ?, ?, ?, ?, ?)')))->execute($iv);
    if ($rv) { $c = intdiv(count($rv), 3); $db->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, currency, idempotency_key, store_id, created_at, updated_at) VALUES " . implode(',', array_fill(0, $c, "(?, 'stripe', 'refund_succeeded', ?, 'eur', ?, 'default', '2026-01-01 00:00:00', '2026-01-01 00:00:00')")))->execute($rv); }
    if (($i / $batch) % 20 === 19) { $db->commit(); $db->beginTransaction(); }
}
$db->commit();
if ($driver === 'mysql') foreach (['orders', 'order_items', 'payment_transactions'] as $tb) $db->query("ANALYZE TABLE $tb")->fetchAll();
printf("inserted %d orders in %.1f s\n", $n, microtime(true) - $t);
$time = function (string $label, callable $f) { $t = microtime(true); $r = $f(); printf("%-62s %8.2f s %s\n", $label, microtime(true) - $t, is_string($r) ? $r : ''); return $r; };
// 1. what the migration does on an existing database: drop the R52 tables, run its up()
foreach (['sales_daily', 'sales_daily_products', 'sales_daily_changes', 'sales_daily_state'] as $tb) $db->exec("DROP TABLE IF EXISTS $tb");
Db::forgetSchema($db);
$time('report without the tables (365 d totals, raw path)', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
$mig = require R36_ROOT . '/migrations/20261121120000_sales_daily.php';
$time('migration 20261121120000_sales_daily up() (build all days)', fn() => $mig->up($db, $driver === 'sqlite'));
echo "  days built: ", $db->query('SELECT COUNT(*) FROM sales_daily')->fetchColumn(), ", product rows: ", $db->query('SELECT COUNT(*) FROM sales_daily_products')->fetchColumn(), "\n";
$time('report 365 d totals (built)', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
$time('report 365 d trend+top (built)', function () { SalesReport::trend('default', 365); SalesReport::topProducts('default', SalesReport::sinceUtc(365)); return ''; });
// 2. the "older Db class" path: tables exist, nothing built: first report builds everything in the request
$db->exec("DELETE FROM sales_daily_state WHERE state_key <> 'lock'"); $db->exec('DELETE FROM sales_daily'); $db->exec('DELETE FROM sales_daily_products');
$time('first report after a migration that left the build (365 d)', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
// 3. timezone change of the store: the next report rebuilds all in the request
date_default_timezone_set('Europe/London');
$time('report right after a timezone change (rebuild in request)', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
date_default_timezone_set('Europe/Bratislava');
$time('report back in the original timezone (rebuild again)', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
// 4. a backdated change of 2000 old orders through touchOrders (as payments/refunds would): next report
$ids = $db->query('SELECT id FROM orders ORDER BY id LIMIT 2000')->fetchAll(PDO::FETCH_COLUMN);
SalesDaily::touchOrders($ids);
$time('report after 2000 old orders on ~all days were touched', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(365))['eur']));
// 5. stale table (rows changed under it, no change log): report keeps the stale number until --rebuild
$db->exec("UPDATE sales_daily SET revenue = revenue + 100000 WHERE day = (SELECT MAX(day) FROM (SELECT day FROM sales_daily) x)");
$raw = SalesReport::revenueRows('default', SalesReport::sinceUtc(365), '9999-12-31 00:00:00')['eur'];
$rep = SalesReport::totals('default', SalesReport::sinceUtc(365))['eur'];
echo "stale row: report revenue ", $rep['revenue'], " vs live ", $raw['revenue'], " (diff ", $rep['revenue'] - $raw['revenue'], ")\n";
$time('cli --rebuild (refreshAll(true))', fn() => SalesDaily::refreshAll(true) ? '' : 'false');
$rep = SalesReport::totals('default', SalesReport::sinceUtc(365))['eur'];
echo "after rebuild: diff ", $rep['revenue'] - $raw['revenue'], "\n";
// 6. a missing table among the four
$db->exec('DROP TABLE sales_daily_products'); Db::forgetSchema($db);
try { $time('report with sales_daily_products dropped', fn() => json_encode(SalesReport::topProducts('default', SalesReport::sinceUtc(30), 3))); } catch (Throwable $e) { echo "report with sales_daily_products dropped: EXC ", get_class($e), ' ', substr($e->getMessage(), 0, 160), "\n"; }
try { $time('totals with sales_daily_products dropped', fn() => json_encode(SalesReport::totals('default', SalesReport::sinceUtc(30)))); } catch (Throwable $e) { echo "totals with sales_daily_products dropped: EXC ", get_class($e), ' ', substr($e->getMessage(), 0, 160), "\n"; }
try { $time('a payment (touchOrders) with sales_daily_products dropped', function () use ($ids) { SalesDaily::touchOrders([$ids[0]]); return 'ok'; }); } catch (Throwable $e) { echo "touch: EXC ", $e->getMessage(), "\n"; }

<?php
// php feedalerts.php <tree> <n>: feed-style stock sync of n SKUs (Warehouse::bulkSetStock) with queue.backend=database
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $n = (int)$argv[2];
echo 'queue: ', JobQueue::backendName(), ' driver: ', Db::driver(), "\n";
$before = (int)$db->query("SELECT COUNT(*) FROM queue_jobs WHERE type = 'stock_alert'")->fetchColumn();
$wh = Warehouse::defaultWarehouse();
$map = [];
foreach ($db->query("SELECT sku, stock FROM products ORDER BY id DESC LIMIT $n") as $r) $map[$r['sku']] = ((int)$r["stock"] % 50) + 2; // many cross the low threshold
$t = microtime(true);
echo 'bulkSetStock: ', Warehouse::bulkSetStock((int)$wh['id'], $map), sprintf(" in %.1fs\n", microtime(true) - $t);
echo 'stock_alert flush queued: ', StockAlerts::flush(), "\n";
$after = (int)$db->query("SELECT COUNT(*) FROM queue_jobs WHERE type = 'stock_alert'")->fetchColumn();
echo "stock_alert jobs in queue_jobs: $before -> $after\n";

<?php
// php importstock.php <tree> <csv> : run Import::csv in CLI, then report queue_jobs + log lines for stock_alert
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
echo 'queue backend: ', JobQueue::backendName(), "\n";
$t = microtime(true);
$r = Import::csv($argv[2]);
printf("import: %s in %.1fs\n", json_encode(array_intersect_key($r, array_flip(['imported','updated','created','errors','skipped']))), microtime(true) - $t);
$n = StockAlerts::flush(); BackInStock::flush();
echo "stock_alert flush queued: $n\n";
foreach (Db::get()->query("SELECT type, state, LENGTH(payload) AS len FROM queue_jobs ORDER BY created_at DESC LIMIT 5") as $row) echo json_encode($row), "\n";

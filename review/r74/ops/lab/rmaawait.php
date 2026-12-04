<?php
// php rmaawait.php <tree>: time ManualRefundPayout::awaitingForRma() for 50 returns (the admin return list calls it 2x per row) + plan
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$ids = $db->query("SELECT rma_id FROM order_refunds ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN);
$t = microtime(true); $sum = 0;
foreach ($ids as $id) { $sum += ManualRefundPayout::awaitingForRma((int)$id); $sum += ManualRefundPayout::awaitingForRma((int)$id); }
printf("%s: 100 awaitingForRma calls %.3fs (sum %d)\n", Db::driver(), microtime(true) - $t, $sum);
$sql = "SELECT COALESCE(SUM(r.amount), 0) FROM order_refunds r JOIN orders o ON o.id = r.order_id WHERE r.rma_id = 5 AND r.store_id = 'default' AND r.status = 'pending' AND (o.payment_id IS NULL OR o.payment_id = '')";
foreach ($db->query((Db::isSqlite() ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ') . $sql)->fetchAll(PDO::FETCH_ASSOC) as $r) echo '  ', json_encode(array_intersect_key($r, array_flip(['detail', 'table', 'key', 'rows', 'type']))), "\n";

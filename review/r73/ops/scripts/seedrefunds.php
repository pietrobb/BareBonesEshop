<?php
// php seedrefunds.php <tree>: item refunds (order_refunds) on every 3rd seeded order (~58k at 200k orders, ~33k at 100k): 1 in 10 pending
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get();
$t = microtime(true);
$db->exec("INSERT INTO order_refunds (store_id, order_id, rma_id, credit_note_id, amount, currency, status, idempotency_key, created_at, updated_at)
  SELECT 'default', id, id, id, 500, 'eur', CASE WHEN id % 10 = 0 THEN 'pending' ELSE 'succeeded' END, " . (Db::isSqlite() ? "'r73-' || id" : "CONCAT('r73-', id)") . ", created_at, created_at
  FROM orders WHERE order_number LIKE 'R50-%' AND id % 3 = 0");
$db->exec("UPDATE orders SET payment_id = NULL WHERE id % 6 = 0 AND order_number LIKE 'R50-%'");
printf("order_refunds: %d in %.1fs\n", $db->query('SELECT COUNT(*) FROM order_refunds')->fetchColumn(), microtime(true) - $t);

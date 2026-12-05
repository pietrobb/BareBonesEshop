<?php
// php seedwaiting.php <tree> <n>: n open orders get a waiting (preorder) line of one SKU (a preorder campaign), via the app's DB
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $n = (int)$argv[2];
$p = $db->query("SELECT id, sku, name, price FROM products ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$attrs = json_encode(['_inventory_allocations' => [['status' => 'preorder', 'qty' => 1]]]);
$ids = $db->query("SELECT id FROM orders WHERE store_id = 'default' AND status IN ('pending','paid','processing') AND order_number LIKE 'R50-%' ORDER BY id DESC LIMIT $n")->fetchAll(PDO::FETCH_COLUMN);
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total, vat_rate, attrs, reserved_qty, backordered_qty, fulfillment_status) VALUES (?, ?, ?, ?, 1, ?, ?, 20, ?, 0, 1, 'backordered')");
foreach ($ids as $id) $ins->execute([$id, $p['id'], $p['sku'], $p['name'], $p['price'], $p['price'], $attrs]);
$db->commit();
echo "waiting lines of {$p['sku']}: ", count($ids), "; total backordered lines: ", $db->query('SELECT COUNT(*) FROM order_items WHERE backordered_qty > 0')->fetchColumn(), "\n";

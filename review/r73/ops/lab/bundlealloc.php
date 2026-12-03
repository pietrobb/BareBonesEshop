<?php
// php bundlealloc.php <tree>: a restock of a bundle's component reserves the waiting bundle line (and a plain waiting line)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$wh = Warehouse::defaultWarehouse();
[$a, $b] = $db->query("SELECT sku FROM products WHERE store_id = 'default' AND status = 'active' AND COALESCE(product_type,'') NOT IN ('digital','downloadable') AND sku NOT LIKE 'FEED-%' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
foreach ([$a, $b] as $s) { $have = Warehouse::totalAvailable($s); if ($have > 0) Warehouse::adjustStock((int)$wh['id'], $s, -$have, 'adjustment'); }
$now = gmdate('Y-m-d H:i:s');
$db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, created_at, updated_at) VALUES (?, 'paid', 'paid', 'B', 'b@example.test', 'card', 1000, 1000, 'eur', 'default', ?, ?)")->execute(['R73-BO-' . bin2hex(random_bytes(3)), $now, $now]);
$oid = (int)$db->lastInsertId();
$bundle = json_encode(['_bundle_components' => [['sku' => $a, 'quantity_per_bundle' => 1, 'allocations' => [['status' => 'backorder', 'qty' => 2]]]]]);
$plain = json_encode(['_inventory_allocations' => [['status' => 'backorder', 'qty' => 1]]]);
$ins = $db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total, vat_rate, attrs, reserved_qty, backordered_qty, fulfillment_status) VALUES (?, (SELECT MIN(id) FROM products), ?, ?, ?, 500, 1000, 20, ?, 0, ?, 'backordered')");
$ins->execute([$oid, 'R73-BUNDLE', 'Bundle', 2, $bundle, 2]); $ins->execute([$oid, $b, 'Plain', 1, $plain, 1]);
Warehouse::adjustStock((int)$wh['id'], $a, 5, 'receipt');
Warehouse::adjustStock((int)$wh['id'], $b, 5, 'receipt');
foreach ($db->query("SELECT sku, reserved_qty, backordered_qty FROM order_items WHERE order_id = $oid ORDER BY id") as $r) echo Db::driver(), " {$r['sku']}: reserved {$r['reserved_qty']} waiting {$r['backordered_qty']}\n";

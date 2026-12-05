<?php
// php seedproducts.php <tree> <n>: n plain physical products FEED-SKU-xxxxx with stock 100 (feed-sync targets)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get(); $n = (int)$argv[2];
$cat = (int)$db->query('SELECT MIN(id) FROM categories')->fetchColumn();
$db->beginTransaction();
$s = $db->prepare("INSERT INTO products (store_id, sku, name, slug, price, status, currency, category_id, stock, product_type) VALUES ('default', ?, ?, ?, 1000, 'active', 'eur', ?, 100, 'physical')");
for ($i = 1; $i <= $n; $i++) $s->execute([sprintf('FEED-SKU-%05d', $i), "Feed $i", sprintf('feed-%05d', $i), $cat]);
$db->commit();
echo "products: ", $db->query('SELECT COUNT(*) FROM products')->fetchColumn(), "\n";

<?php
// php divergence.php <tree>: small SQLite-vs-MySQL divergence probes through real code paths
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
echo "driver: ", Db::driver(), "\n";
// 1) CatalogScope::attributesWithCategories() GROUP_CONCAT(c.name, ', ')
$db->exec("DELETE FROM category_attributes WHERE attribute_id IN (SELECT id FROM attribute_definitions WHERE slug = 'r72-probe')");
$db->exec("DELETE FROM attribute_definitions WHERE slug = 'r72-probe'");
$db->prepare("INSERT INTO attribute_definitions (name, slug, type) VALUES ('R72 probe', 'r72-probe', 'text')")->execute();
$aid = (int)$db->lastInsertId();
$cats = $db->query("SELECT id, name FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 3")->fetchAll();
foreach ($cats as $c) $db->prepare('INSERT INTO category_attributes (category_id, attribute_id) VALUES (?, ?)')->execute([$c['id'], $aid]);
foreach (CatalogScope::attributesWithCategories() as $row) if ((int)$row['id'] === $aid) echo "attributesWithCategories: ", json_encode($row['category_names'], JSON_UNESCAPED_UNICODE), "\n";
// 2) Customers::register with a valid 200-char address
$email = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.example';
echo "email length ", strlen($email), " valid=", var_export((bool)filter_var($email, FILTER_VALIDATE_EMAIL), true), "\n";
$r = Customers::register($email, 'Very-long-pass-123', 'Long Mail');
echo "register: ", json_encode($r), "\n";

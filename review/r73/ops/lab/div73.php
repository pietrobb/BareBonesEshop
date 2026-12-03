<?php
// php div73.php <tree>: SQLite / MySQL 8.4 / MariaDB 11.4 behaviour of the R72 low-14 fixes and their siblings, through the app code
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $drv = Db::isSqlite() ? 'sqlite' : $db->query('SELECT VERSION()')->fetchColumn();
echo "== $drv\n";
$db->exec("DELETE FROM orders WHERE order_number LIKE 'ORD-R73%'");
$db->exec("DELETE FROM products WHERE sku LIKE 'R73-%'");
$now = gmdate('Y-m-d H:i:s');
$ins = $db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, customer_phone, shipping_addr, payment_method, subtotal, shipping_cost, total, currency, locale, created_at, updated_at, shipping_method, store_id)
  VALUES (?, 'paid', 'paid', ?, ?, '+421900000000', '{}', 'card', 1000, 0, 1000, 'EUR', 'sk', ?, ?, 'gls', 'default')");
foreach ([['ORD-R73-0001', 'Šimon Ďurček', 'simon@example.test'], ['ORD-R73-0002', 'Žofia Čierna', 'zofia@example.test'], ['ORD-R73-0003', 'Ödön Groß', 'odon@example.test']] as [$n, $name, $mail]) $ins->execute([$n, $name, $mail, $now, $now]);
$search = function (string $q) use ($db): string {
    $f = OrderExport::filters(['q' => $q, 'period' => 'all']);
    $s = $db->prepare("SELECT o.order_number FROM orders o WHERE {$f['where']} AND o.order_number LIKE 'ORD-R73%' ORDER BY o.order_number"); $s->execute($f['params']);
    return implode(',', array_map(fn($n) => substr($n, -1), $s->fetchAll(PDO::FETCH_COLUMN))) ?: '-';
};
foreach (['šimon', 'ŠIMON', 'Ďurč', 'čIERNA', 'ž', 'simon', 'durcek', 'GROSS', 'groß', 'ord-r73-0002'] as $q) echo "  order search '$q' -> ", $search($q), "\n";
// customers admin list (Customers::adminList?) through the same filter
$db->exec("DELETE FROM customers WHERE email LIKE 'r73-%'");
$db->prepare("INSERT INTO customers (store_id, email, name, password_hash, status, locale) VALUES ('default', 'r73-zofia@example.test', 'Žofia Čierna', '!x', 'active', 'sk')")->execute();
$m = new ReflectionMethod(Customers::class, 'adminFilter');
foreach (['žofia', 'ŽOFIA', 'zofia'] as $q) { [$w, $p] = $m->invoke(null, $q); $s = $db->prepare("SELECT COUNT(*) FROM customers WHERE $w"); $s->execute($p); echo "  customer search '$q' -> ", $s->fetchColumn(), "\n"; }
// guest lookups: order number typed in lower case
foreach (['ord-r73-0001', 'Ord-R73-0001'] as $n) echo "  Withdrawal::findOrder('$n') -> ", Withdrawal::findOrder($n, 'simon@example.test') ? 'found' : 'NOT FOUND', "\n";
// sibling: admin product list / warehouse / product export search (unchanged: plain LIKE)
$db->prepare("INSERT INTO products (store_id, sku, name, slug, price, status, currency, category_id) VALUES ('default', 'R73-SAT', 'Šatka hodvábna', 'r73-satka', 1000, 'active', 'eur', (SELECT MIN(id) FROM categories))")->execute();
foreach (['šatka', 'ŠATKA', 'Šatka'] as $q) {
    $s = $db->prepare("SELECT COUNT(*) FROM products WHERE store_id = 'default' AND (name LIKE :q ESCAPE '!' OR sku LIKE :q2 ESCAPE '!')"); // Admin/Catalog.php:22
    $s->execute([':q' => '%' . Db::likeLiteral($q) . '%', ':q2' => '%' . Db::likeLiteral($q) . '%']);
    echo "  admin product search '$q' -> ", $s->fetchColumn(), "\n";
}
// attributes list (GROUP_CONCAT fix)
$db->exec("DELETE FROM category_attributes WHERE attribute_id IN (SELECT id FROM attribute_definitions WHERE slug = 'r73-probe')");
$db->exec("DELETE FROM attribute_definitions WHERE slug = 'r73-probe'");
$db->prepare("INSERT INTO attribute_definitions (name, slug, type) VALUES ('R73 probe', 'r73-probe', 'text')")->execute();
$aid = (int)$db->lastInsertId();
foreach ($db->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_COLUMN) as $c) $db->prepare('INSERT INTO category_attributes (category_id, attribute_id) VALUES (?, ?)')->execute([$c, $aid]);
foreach (CatalogScope::attributesWithCategories() as $row) if ((int)$row['id'] === $aid) echo "  attributesWithCategories: ", json_encode($row['category_names'], JSON_UNESCAPED_UNICODE), "\n";
// e-mail length
foreach ([191, 192, 200] as $len) { $rest = $len - 64 - 1 - 8; $labels = []; while ($rest > 0) { $l = min(63, $rest - 1); $labels[] = str_repeat('b', max(1, $l)); $rest -= $l + 1; } $e = str_repeat('a', 64) . '@' . implode('.', $labels) . '.example';
  $db->prepare('DELETE FROM customers WHERE email = ?')->execute([$e]);
  try { $r = Customers::register($e, 'Very-long-pass-123', 'Long'); echo "  register len ", strlen($e), " valid=", (int)(bool)filter_var($e, FILTER_VALIDATE_EMAIL), " -> ", json_encode([$r[0], $r[2] ?? null]), "\n"; } catch (Throwable $x) { echo "  register len ", strlen($e), " -> EXCEPTION ", substr($x->getMessage(), 0, 100), "\n"; } }

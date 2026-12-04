<?php
// php lower74.php <tree>: R73 #24 behaviour through the app's own code: product export, warehouse stock page, storefront
// search LIKE fallback and the GDPR lookup query find "Šatka Čierna" / "ŽOFIA@..." whatever the case of Č/Š/Ž.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$db->exec("DELETE FROM products WHERE sku = 'R74-SAT'");
$db->prepare("INSERT INTO products (store_id, sku, name, slug, price, status, currency, category_id) VALUES ('default', 'R74-SAT', 'Šatka Čierna Žltá', 'r74-satka', 1000, 'active', 'eur', (SELECT MIN(id) FROM categories))")->execute();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
Warehouse::setStock($wh, 'R74-SAT', 3, 'count', 'test', 'r74-sat-' . bin2hex(random_bytes(3)));
$run = new ReflectionMethod(Search::class, 'runQuery');
echo Db::driver(), "\n";
foreach (['šatka', 'ŠATKA', 'čierna žltá', 'ČIERNA', 'r74-sat'] as $q) {
    $out = fopen('php://memory', 'w+'); ProductExport::writeCsv($out, $q); rewind($out); $csv = stream_get_contents($out);
    $page = Warehouse::stockPage($wh, $q, 1);
    $rows = $page['rows'] ?? $page['items'] ?? $page;
    $found = str_contains(json_encode($rows, JSON_UNESCAPED_UNICODE), 'R74-SAT');
    $s = $run->invoke(null, $q, 1, 24, [], true);
    printf("  %-12s export=%s warehouse=%s search_like=%d\n", $q, str_contains($csv, 'R74-SAT') ? 'yes' : 'NO', $found ? 'yes' : 'NO', $s['total']);
}
$db->exec("DELETE FROM customers WHERE email = 'r74-zofia@example.test'");
$db->prepare("INSERT INTO customers (store_id, email, name, password_hash, status, locale) VALUES ('default', 'r74-zofia@example.test', 'Žofia', '!x', 'active', 'sk')")->execute();
foreach (['R74-ZOFIA', 'r74-zofia@EXAMPLE'] as $e) {
    $email = mb_strtolower(trim($e));
    $stmt = $db->prepare("SELECT COUNT(*) FROM customers WHERE store_id = :store AND " . Db::lower('email') . " LIKE :email ESCAPE '!'"); // as pageGdpr()
    $stmt->execute([':store' => 'default', ':email' => '%' . Db::likeLiteral($email) . '%']);
    echo "  gdpr lookup '$e' -> ", $stmt->fetchColumn(), "\n";
}

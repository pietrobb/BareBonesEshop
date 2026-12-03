<?php
// php mkcsv.php <tree> <out.csv> [skip-first]: every product's sku,name,stock+25 (a stock increase per row)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$f = fopen($argv[2], 'w'); fputcsv($f, ['sku', 'name', 'stock'], ',', '"', '');
$skip = isset($argv[3]) ? 1 : 0; $n = 0;
foreach (Db::get()->query("SELECT sku, name FROM products WHERE store_id = 'default' AND COALESCE(product_type,'') NOT IN ('digital','downloadable') ORDER BY id") as $i => $r) {
    if ($i < $skip) continue;
    $stock = Warehouse::ledgered($r['sku']) ? Warehouse::totalAvailable($r['sku']) : (int)Db::get()->query('SELECT stock FROM products WHERE sku = ' . Db::get()->quote($r['sku']))->fetchColumn();
    fputcsv($f, [$r['sku'], $r['name'], $stock + 25], ',', '"', ''); $n++;
}
echo "rows $n\n";

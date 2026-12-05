<?php
// php receipt1.php <tree> <n>: n receipts of +1 unit of the SKU with the most waiting lines (Warehouse::adjustStock, as the API/receipt does); time each
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$sku = $db->query("SELECT sku FROM order_items WHERE backordered_qty > 0 GROUP BY sku ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
$times = [];
for ($i = 0; $i < (int)$argv[2]; $i++) {
    $t = microtime(true);
    Warehouse::adjustStock($wh, $sku, 1, 'receipt', 'r74', 'r74-receipt-' . bin2hex(random_bytes(4)));
    $times[] = microtime(true) - $t;
}
printf("%s: %d receipts of +1, avg %.2fs max %.2fs; waiting lines left %d\n", $sku, count($times), array_sum($times) / count($times), max($times),
    $db->query("SELECT COUNT(*) FROM order_items WHERE backordered_qty > 0")->fetchColumn());

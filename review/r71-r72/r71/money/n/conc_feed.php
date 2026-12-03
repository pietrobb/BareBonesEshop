<?php
// Feed sync (bulkSetStock) vs concurrent receipts on MySQL: ledger == stock?
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $mode, $target] = $argv;
$db = r50_boot('mysql', $target, $mode === 'setup');
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$n = 1500;
if ($mode === 'setup') {
    $db->beginTransaction();
    for ($i = 0; $i < $n; $i++) Warehouse::setStock($wh, sprintf('F%05d', $i), 10, 'count', 'r50', "o$i");
    Warehouse::setStock($wh, 'TARGET', 10, 'count', 'r50', 'otarget');
    $db->commit();
    echo "ok\n"; exit;
}
if ($mode === 'feed') {
    $map = [];
    for ($i = 0; $i < $n; $i++) $map[sprintf('F%05d', $i)] = 20 + (int)($argv[3] ?? 0);
    $map['TARGET'] = 40;
    $t = microtime(true);
    Warehouse::bulkSetStock($wh, $map);
    echo "feed done in ", round(microtime(true) - $t, 2), "s\n"; exit;
}
if ($mode === 'receipts') {
    $end = microtime(true) + (float)$argv[3];
    $k = 0;
    while (microtime(true) < $end) { Warehouse::adjustStock($wh, 'TARGET', 1, 'receipt', 'r50', null); $k++; usleep(20000); }
    echo "receipts: $k\n"; exit;
}
if ($mode === 'check') {
    $r = $db->query("SELECT qty, reserved FROM warehouse_stock WHERE sku='TARGET'")->fetch();
    $l = $db->query("SELECT SUM(quantity_delta) q, SUM(reserved_delta) r FROM stock_movements WHERE sku='TARGET' AND warehouse_id IS NOT NULL")->fetch();
    echo "TARGET stock qty={$r['qty']} ledger sum={$l['q']}\n";
    echo json_encode(array_values(array_filter(r50_check($db), fn($x) => str_starts_with($x, 'LEDGER')))), "\n";
}

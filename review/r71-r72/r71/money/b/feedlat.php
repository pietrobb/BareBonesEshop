<?php
// R63: checkout wait during a long feed sync. php feedlat.php setup db N | feed db N | shop db SKU dur | check db
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $mode, $target] = $argv;
$db = r50_boot('mysql', $target, $mode === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
if ($mode === 'setup') {
    $n = (int)$argv[3];
    $st = $db->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES (?, ?, 1000, 0, 'default')");
    $db->beginTransaction(); for ($i = 0; $i < $n; $i++) $st->execute([$wh, sprintf('F%06d', $i)]); $db->commit();
    r50_product($db, 'default', 'A0000', 1000, 'eur', [$wh => 100000]);   // sorts before the feed
    r50_product($db, 'default', 'ZZZZZ', 1000, 'eur', [$wh => 100000]);   // sorts after the feed
    echo "setup ok\n"; exit;
}
if ($mode === 'feed') {
    $n = (int)$argv[3]; $map = [];
    $map['A0000'] = 100000; for ($i = 0; $i < $n; $i++) $map[sprintf('F%06d', $i)] = 1000 + mt_rand(0, 3); $map['ZZZZZ'] = 100000;
    $t = microtime(true); Warehouse::bulkSetStock($wh, $map); echo "feed of ", count($map), " SKUs in ", round(microtime(true) - $t, 2), "s\n"; exit;
}
if ($mode === 'shop') {
    if (getenv("LWT")) $db->exec("SET SESSION innodb_lock_wait_timeout = " . (int)getenv("LWT"));
    $sku = $argv[3]; $end = microtime(true) + (float)$argv[4]; $pid = (int)$db->query("SELECT id FROM products WHERE sku='$sku'")->fetchColumn();
    $lat = []; $err = [];
    while (microtime(true) < $end) {
        $t = microtime(true);
        try { $r = r36_checkout([[$pid, 1]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']); if (empty($r['order_id'])) $err[] = $r['error_code'] ?? '?'; }
        catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err[] = substr($e->getMessage(), 0, 60); }
        $lat[] = round(microtime(true) - $t, 2); usleep(100000);
    }
    sort($lat); echo "$sku: n=", count($lat), " max=", end($lat), " >5s=", count(array_filter($lat, fn($x) => $x > 5)), " errors=", json_encode(array_count_values($err)), "\n"; exit;
}

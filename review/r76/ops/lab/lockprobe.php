<?php
// php lockprobe.php <tree> <sku> <seconds>: as checkout does for a SKU it sells (Inventory::lockStockSkus): lock its stock
// rows every 2 s, report how long each lock waited (MySQL/MariaDB; innodb_lock_wait_timeout as configured)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $end = time() + (int)$argv[3]; $waits = []; $fails = 0;
while (time() < $end) {
    $t = microtime(true);
    try { $db->beginTransaction(); Inventory::lockStockSkus([$argv[2]]); $db->commit(); $waits[] = microtime(true) - $t; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $fails++; $last = $e->getMessage(); }
    usleep(2000000);
}
printf("lock probe on %s: ok=%d failed=%d max_wait=%.1fs %s\n", $argv[2], count($waits), $fails, $waits ? max($waits) : 0, isset($last) ? 'last: ' . substr($last, 0, 90) : '');

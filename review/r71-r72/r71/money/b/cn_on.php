<?php
require __DIR__ . '/lib50.php'; require __DIR__ . '/cn_check.php';
[, $driver, $target] = $argv; $db = r50_boot($driver, $target, false);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.cz.legal.iban' => 'CZ6508000000192000145399', 'stores.cz.catalog_scope' => 'cz']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
$log = []; if (getenv("DRAIN")) { for ($k = 0; $k < 5; $k++) { r36_store("default"); r50_drain($log, 1000, true); } foreach ($log as $l) echo "  drain: ", substr($l, 0, 300), "\n"; }
$out = [];
foreach (['default', 'cz'] as $s) { r36_store($s); $ids = $db->query("SELECT id FROM orders WHERE store_id='$s'")->fetchAll(PDO::FETCH_COLUMN); foreach (cn_check($db, $ids) as $v) $out[] = $v; }
$k = array_count_values(array_map(fn($x) => strtok($x, ' '), $out)); echo json_encode($k), "\n"; foreach (array_slice($out, 0, 12) as $x) echo "  $x\n";

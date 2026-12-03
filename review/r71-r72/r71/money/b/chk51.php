<?php
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, false);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.cz.legal.iban' => 'CZ6508000000192000145399', 'stores.cz.catalog_scope' => 'cz']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$log = []; for ($k = 0; $k < 4; $k++) r50_drain($log, 1000, true);
$v = r50_check($db, true);
$c = array_count_values(array_map(fn($x) => preg_replace('/\s.*/', '', $x), $v));
echo json_encode(['violations' => count($v), 'kinds' => $c]), "\n"; foreach (array_slice($v, 0, 25) as $x) echo "  $x\n";
foreach (array_slice($log, 0, 10) as $l) echo "  final-drain: ", substr($l, 0, 200), "\n";
echo "orders=", $db->query("SELECT COUNT(*) FROM orders")->fetchColumn(), " invoices=", $db->query("SELECT COUNT(*) FROM invoices")->fetchColumn(), "\n";

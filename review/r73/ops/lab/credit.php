<?php
// php credit.php <tree>: Customers::companyOpenTotal() (R72 medium 4 SQL) runs on this server, plain and locking
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$db->exec("UPDATE customers SET company_id = 1 WHERE id IN (SELECT id FROM (SELECT id FROM customers ORDER BY id LIMIT 600) x)");
$db->beginTransaction();
$t = microtime(true);
echo Db::driver(), ": open total ", Customers::companyOpenTotal(1), " locking ", Customers::companyOpenTotal(1, true), sprintf(" %.2fs\n", microtime(true) - $t);
$db->rollBack();

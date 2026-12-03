<?php
// php migtime.php <tree> <migration file>: time one migration's up() alone (in a transaction rolled back on SQLite)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get(); $m = require $argv[2];
$db->exec('DELETE FROM sales_daily_changes');
$t = microtime(true); $m->up($db, Db::isSqlite());
printf("%s on %s: %.2fs, sales_daily_changes rows %d\n", basename($argv[2]), Db::driver(), microtime(true) - $t, $db->query('SELECT COUNT(*) FROM sales_daily_changes')->fetchColumn());

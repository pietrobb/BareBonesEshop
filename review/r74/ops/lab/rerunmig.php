<?php
// php rerunmig.php <tree>: run migration 20261204090000 up() again (idempotency)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$m = require $root . '/migrations/20261204090000_order_item_waiting_skus.php';
$t = microtime(true); $m->up(Db::get(), Db::isSqlite()); printf("re-run ok %.2fs\n", microtime(true) - $t);
echo Db::get()->query('SELECT COUNT(*) FROM order_item_waiting_skus')->fetchColumn(), " rows\n";

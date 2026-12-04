<?php
// php searchperf.php <tree> <q> [period]: admin order list search (OrderExport::filters) count + first page time
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$f = OrderExport::filters(['q' => $argv[2], 'period' => $argv[3] ?? 'all']);
$t = microtime(true);
$c = $db->prepare("SELECT COUNT(*) FROM orders o WHERE {$f['where']}"); $c->execute($f['params']); $n = $c->fetchColumn();
$l = $db->prepare("SELECT o.id FROM orders o WHERE {$f['where']} ORDER BY o.created_at DESC LIMIT 25"); $l->execute($f['params']); $rows = count($l->fetchAll());
printf("%s q=%s: count %d, page %d rows, %.2fs\n", Db::driver(), $argv[2], $n, $rows, microtime(true) - $t);

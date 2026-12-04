<?php
// php q.php <tree> <sql...>: run SQL against the shop DB, print rows as JSON
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
foreach (array_slice($argv, 2) as $sql) { $s = Db::get()->query($sql); foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) echo json_encode($r), "\n"; }

<?php
$db = new PDO('sqlite:' . __DIR__ . '/../tmp/barebones-e2e-a/db/shop.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$sql = $argv[1];
$st = $db->query($sql);
if ($st->columnCount() === 0) { echo "ok ", $st->rowCount(), "\n"; exit; }
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) echo json_encode($r, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), "\n";

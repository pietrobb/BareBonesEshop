<?php
// usage: php q.php <sqlite file> "<sql>"
$db = new PDO('sqlite:' . $argv[1]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$st = $db->query($argv[2]);
if ($st->columnCount() === 0) { echo "ok ", $st->rowCount(), "\n"; exit; }
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) echo json_encode($r, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), "\n";

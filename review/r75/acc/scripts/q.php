<?php
// INST=sq|my|ma php q.php "SQL" ... — runs against the install's own DB via its config
$A = '/tmp/claude-0/-home-user-BareBonesEshop/0d748840-4251-5787-841e-a11f82aad9b2/scratchpad/r75/acc';
$cfg = require "$A/app-" . getenv('INST') . '/config.php';
if (($cfg['db_driver'] ?? 'sqlite') === 'mysql') $db = new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']};dbname={$cfg['db_name']};charset=utf8mb4", $cfg['db_user'], $cfg['db_password']);
else $db = new PDO('sqlite:' . $cfg['db_sqlite_path']);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
foreach (array_slice($argv, 1) as $q) { $st = $db->query($q); $rows = $st->columnCount() ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
  if (!$rows) { echo "(none/", $st->rowCount(), ")\n"; continue; } echo implode("\t", array_keys($rows[0])), "\n"; foreach ($rows as $r) echo implode("\t", array_map(fn($v)=>mb_strimwidth((string)$v,0,70,'…'), $r)), "\n"; }

<?php
$db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $argv[1] . ';charset=utf8mb4', 'bbe_ci', 'bbe-ci-pass'); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach ($db->query($argv[2]) as $r) echo json_encode($r, JSON_UNESCAPED_SLASHES), "\n";

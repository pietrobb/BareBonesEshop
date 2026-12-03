<?php
$db = new PDO('sqlite:' . $argv[1]); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
foreach ($db->query($argv[2]) as $r) echo json_encode($r), "\n";

<?php require __DIR__ . '/lib.php'; $db = r36_pdo($argv[1], $argv[2]); $o = (int)$argv[3];
foreach ($db->query("SELECT code, severity, context_json FROM operational_incidents")->fetchAll() as $r) if (preg_match('/"order_id":' . $o . '\b/', (string)$r['context_json'])) echo json_encode($r), "\n";
foreach ($db->query("SELECT * FROM payment_transactions WHERE order_id=$o AND status='ignored'")->fetchAll() as $r) echo substr(json_encode($r), 0, 600), "\n";

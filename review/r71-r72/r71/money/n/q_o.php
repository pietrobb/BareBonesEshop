<?php
require __DIR__ . '/lib50.php';
$db = r50_boot($argv[1], $argv[2], false); r36_store('default'); $o = (int)$argv[3];
foreach ($db->query("SELECT id, status, amount, idempotency_key, created_at FROM payment_transactions WHERE order_id=$o AND status IN ('refund_succeeded','partially_refunded','refunded') ORDER BY id") as $r) echo "REF ", json_encode($r), "\n";
foreach ($db->query("SELECT * FROM invoices WHERE order_id=$o ORDER BY id") as $r) { $s = json_decode((string)($r['credit_snapshot'] ?? ''), true); echo "DOC {$r['id']} {$r['type']} {$r['number']} {$r['total_gross']} {$r['status']} ", json_encode(array_intersect_key($s ?: [], array_flip(['refund_key', 'ledger_key', 'reason', 'outside_applied']))), " ", json_encode(array_diff_key($r, array_flip(['pdf_path','credit_snapshot','vat_breakdown','buyer_snapshot','seller_snapshot','lines_snapshot','financial_snapshot']))), "\n"; }

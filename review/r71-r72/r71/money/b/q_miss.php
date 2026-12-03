<?php
require __DIR__ . '/lib50.php';
$db = r50_boot($argv[1], $argv[2], false); r36_store('default');
$keys = [];
foreach ($db->query("SELECT credit_snapshot FROM invoices WHERE type='credit_note' AND status='issued'") as $r) { $s = json_decode((string)$r['credit_snapshot'], true); if (!empty($s['refund_key'])) $keys[$s['refund_key']] = true; }
$miss = [];
foreach ($db->query("SELECT t.order_id, t.amount, t.idempotency_key FROM payment_transactions t WHERE t.status IN ('partially_refunded','refunded','refund_succeeded') AND EXISTS (SELECT 1 FROM invoices i WHERE i.order_id=t.order_id AND i.type='invoice')") as $r) {
  if (!isset($keys[$r['idempotency_key']])) { $p = preg_replace('/[0-9a-f]{6,}.*$|\d+$/', '', $r['idempotency_key']); $miss[$p][] = "o{$r['order_id']}:{$r['amount']}"; }
}
foreach ($miss as $p => $l) echo "$p missing ", count($l), ": ", implode(' ', array_slice($l, 0, 12)), "\n";

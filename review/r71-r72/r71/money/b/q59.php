<?php
// php q59.php driver target orderId : documents of an order
require __DIR__ . '/lib.php';
$db = r36_pdo($argv[1], $argv[2]); $o = (int)$argv[3];
foreach ($db->query("SELECT id, number, type, total_gross, total_net, total_vat, vat_breakdown, credit_snapshot FROM invoices WHERE order_id=$o ORDER BY id")->fetchAll() as $i) {
    $cs = json_decode((string)$i['credit_snapshot'], true) ?: [];
    echo "{$i['number']} {$i['type']} " . ($cs['kind'] ?? '') . " g/n/v={$i['total_gross']}/{$i['total_net']}/{$i['total_vat']} bd={$i['vat_breakdown']}" . (isset($cs['outside_applied_keys']) ? ' outside_keys=' . json_encode($cs['outside_applied_keys']) : '') . (isset($cs['lines']) && ($cs['kind'] ?? '') !== '' ? ' lines=' . json_encode($cs['lines']) : '') . "\n";
    foreach ($db->query("SELECT order_item_id, rma_item_id, quantity, gross, net, vat, rate_basis_points, name FROM credit_note_items WHERE credit_note_id={$i['id']}")->fetchAll() as $l) echo "    item ", json_encode(array_values($l), JSON_UNESCAPED_UNICODE), "\n";
}
foreach ($db->query("SELECT idempotency_key, status, amount FROM payment_transactions WHERE order_id=$o ORDER BY id")->fetchAll() as $t) echo "  tx ", json_encode(array_values($t)), "\n";
foreach ($db->query("SELECT id, status, outside_refund_applied, outside_refund_keys FROM rma_requests WHERE order_id=$o")->fetchAll() as $t) echo "  rma ", json_encode(array_values($t)), "\n";
$snap = json_decode($db->query("SELECT financial_snapshot FROM orders WHERE id=$o")->fetchColumn(), true);
foreach ($snap['components'] as $c) echo "  comp ", $c['type'], " ", $c['sku'] ?? '', " q=", $c['quantity'] ?? '', " rate=", $c['rate_basis_points'], " g/n/v=", $c['gross'], "/", $c['net'], "/", $c['vat'], "\n";

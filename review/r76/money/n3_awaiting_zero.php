<?php
// R75 N3: on-account order delivered, every unit returned and credited against the unpaid invoice (debt 0): Awaiting payments
// still lists it, now with amount_due 0, and "Transfer received" books a 0 payment and marks it paid.
// php n3_awaiting_zero.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$log = [];
$c = r73_company($db, 'z1');
$oid = (int)r73_order_as($c, [[$A, 2]], 'invoice')['order_id'];
foreach (['processing', 'shipped', 'delivered'] as $s) { OrderWorkflow::transition($oid, $s, 'x'); r50_drain($log); }
$it = Orders::items($oid);
[$ok, $id] = Rma::create($oid, null, 'return', [(int)$it[0]['id'] => 2]);
Rma::setStatus((int)$id, 'approved'); Rma::receive((int)$id, [(int)Rma::items((int)$id)[0]['id'] => ['quantity' => 2, 'disposition' => 'restock']], 'rc' . $id); r50_drain($log, 200, true);
InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$id, InvoiceService::creditableQuantities((int)$id), 'cr-' . $id, false, false); r50_drain($log, 200, true);
foreach (OfflinePaymentQueue::awaiting() as $row) if ((int)$row['id'] === $oid) echo "listed in Awaiting payments: amount_due=" . $row['amount_due'] . "\n";
echo "Transfer received -> " . json_encode(OfflinePaymentQueue::confirm($oid, 'admin', 'x')) . "\n"; r50_drain($log, 200, true);
echo r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n";

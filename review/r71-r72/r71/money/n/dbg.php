<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('mysql', 'bbe_r71_money_n_cc', false); r36_store('default');
foreach ($db->query("SELECT id, order_id, status, refund_iban, iban_source FROM rma_requests")->fetchAll() as $r) echo json_encode($r), "\n";
foreach ($db->query("SELECT id, order_id, rma_id, items FROM withdrawal_requests")->fetchAll() as $r) echo json_encode($r), "\n";
foreach ($db->query("SELECT id, status, payment_status FROM orders")->fetchAll() as $r) echo json_encode($r), "\n";
try { echo Withdrawal::refundAccountMail(Orders::byId(1), 1), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), ' @', $e->getFile(), ':', $e->getLine(), "\n"; }

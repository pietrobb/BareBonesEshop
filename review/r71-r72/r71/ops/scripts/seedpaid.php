<?php
// php seedpaid.php <shopRoot>: mark R62 smoke orders paid (2.1.x code), move to paid, issue invoices; print counts
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$db = Db::get();
foreach ($db->query("SELECT id, order_number, status, payment_status FROM orders WHERE customer_email LIKE 'r62-%' AND payment_status <> 'paid'")->fetchAll(PDO::FETCH_ASSOC) as $o) {
  $db->prepare("UPDATE orders SET payment_status = 'paid' WHERE id = ?")->execute([$o['id']]);
  try { OrderWorkflow::transition((int)$o['id'], 'paid', 'r62 seed'); } catch (Throwable $e) { echo "transition {$o['id']}: ", $e->getMessage(), "\n"; }
  try { $inv = InvoiceService::issue((int)$o['id']); echo "invoice {$o['order_number']}: ", json_encode(array_intersect_key($inv, ['invoice_number' => 1, 'id' => 1, 'number' => 1])), "\n"; } catch (Throwable $e) { echo "invoice {$o['id']}: ", $e->getMessage(), "\n"; }
}
foreach (['orders', 'invoices', 'credit_notes', 'rma_requests', 'order_refunds'] as $t) { try { echo "$t=", $db->query("SELECT COUNT(*) FROM $t")->fetchColumn(), " "; } catch (Throwable $e) { echo "$t=? "; } }
echo "\n";

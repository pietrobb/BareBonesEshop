<?php
// php seedmore.php <shopRoot>: on old releases: ship+deliver a paid order, RMA approve/receive/credit; refund another paid order; print counts
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$db = Db::get();
$paid = $db->query("SELECT id, order_number, status, total FROM orders WHERE customer_email LIKE 'r62-%' AND status='paid' AND store_id='default' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$t = function($id, $to) { try { OrderWorkflow::transition((int)$id, $to, 'r71 seed'); echo "  $id -> $to ok\n"; } catch (Throwable $e) { echo "  $id -> $to: ", $e->getMessage(), "\n"; } };
if ($o = $paid[0] ?? null) {
  $t($o['id'], 'shipped'); $t($o['id'], 'delivered');
  $items = $db->query("SELECT id, quantity FROM order_items WHERE order_id=" . (int)$o['id'])->fetchAll(PDO::FETCH_ASSOC);
  $sel = []; foreach ($items as $it) $sel[(int)$it['id']] = 1;
  try { $r = Rma::create((int)$o['id'], null, 'r71 broken', $sel); echo "  rma ", json_encode($r), "\n";
    if ($r[0]) { Rma::setStatus((int)$r[1], 'approved', 'ok');
      $ri = $db->query("SELECT id, quantity FROM rma_items WHERE rma_id=" . (int)$r[1])->fetchAll(PDO::FETCH_ASSOC); $dec = [];
      foreach ($ri as $x) $dec[(int)$x['id']] = ['quantity' => (int)$x['quantity'], 'disposition' => 'restock'];
      echo "  receive ", var_export(Rma::receive((int)$r[1], $dec, 'r71-rcv-' . $r[1]), true), "\n"; }
  } catch (Throwable $e) { echo "  rma: ", get_class($e), ' ', $e->getMessage(), "\n"; }
}
if ($o = $paid[1] ?? null) {
  try { $cn = InvoiceService::creditRefund((int)$o['id'], 100, 'r71-partial-' . $o['id'], 'r71 goodwill'); echo "  creditRefund ", json_encode($cn ? array_intersect_key($cn, ['id'=>1,'number'=>1]) : $cn), "\n"; } catch (Throwable $e) { echo "  creditRefund: ", $e->getMessage(), "\n"; }
}
foreach (['orders', 'invoices', 'credit_notes', 'rma_requests', 'order_refunds', 'return_receipts', 'shipments'] as $tb) { try { echo "$tb=", $db->query("SELECT COUNT(*) FROM $tb")->fetchColumn(), " "; } catch (Throwable $e) { echo "$tb=? "; } }
echo "\n";

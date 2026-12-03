<?php
require __DIR__ . '/lib50.php';
$db = r50_boot($argv[1], $argv[2], false); r36_store('default');
$rows = $db->query("SELECT o.id, o.total, o.status, o.payment_status,
  (SELECT COALESCE(SUM(amount),0) FROM payment_transactions t WHERE t.order_id=o.id AND t.status IN ('partially_refunded','refunded','refund_succeeded')) ref,
  (SELECT COALESCE(SUM(total_gross),0) FROM invoices i WHERE i.order_id=o.id AND i.type='invoice' AND i.status='issued') inv,
  (SELECT COALESCE(SUM(-total_gross),0) FROM invoices i WHERE i.order_id=o.id AND i.type='credit_note' AND i.status='issued') cn,
  (SELECT COUNT(*) FROM invoices i WHERE i.order_id=o.id AND i.type='credit_note' AND i.status='issued') ncn
  FROM orders o")->fetchAll();
$bad = 0; $sum = ['ref_gt_cn' => 0, 'cn_gt_ref' => 0, 'cn_gt_inv' => 0, 'noinv' => 0];
foreach ($rows as $r) {
  if ((int)$r['inv'] === 0) { if ((int)$r['ref'] > 0) $sum['noinv']++; continue; }
  if ($r['cn'] > $r['inv']) { $sum['cn_gt_inv']++; echo "CN>INV ", json_encode($r), "\n"; }
  if ($r['cn'] > $r['ref']) { $sum['cn_gt_ref']++; echo "CN>REF ", json_encode($r), "\n"; }
  if ($r['ref'] > $r['cn']) { $sum['ref_gt_cn']++; if ($bad++ < 6) echo "REF>CN ", json_encode($r), "\n"; }
}
echo json_encode($sum), " orders=", count($rows), "\n";

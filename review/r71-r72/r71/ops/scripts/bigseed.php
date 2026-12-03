<?php
// php bigseed.php <shopRoot> <norders>: bulk orders/items over 2 years + refunds (bank transfer), RMAs, Packeta labels, warehouse stock
$root = $argv[1]; $n = (int)$argv[2]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$db = Db::get(); $my = Db::isMysql(); $t = microtime(true); mt_srand(71);
$prods = $db->query("SELECT id, sku, price FROM products WHERE store_id='default' AND status='active'")->fetchAll(PDO::FETCH_ASSOC);
$now = time(); $oid0 = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM orders')->fetchColumn();
$statuses = [['delivered','paid','card'],['delivered','paid','bank_transfer'],['shipped','paid','bank_transfer'],['paid','paid','card'],['pending','pending','bank_transfer'],['cancelled','cancelled','card'],['shipped','paid','cod']];
$hasShipId = Db::hasColumn('shipping_labels', 'shipment_id'); $hasLblStore = Db::hasColumn('shipping_labels', 'store_id');
$db->beginTransaction(); $batch = 1000; $refunds = 0; $labels = 0; $rmas = 0;
for ($i = 0; $i < $n; $i += $batch) {
  $ov = []; $iv = []; $rv = []; $lv = []; $mv = [];
  for ($k = 0; $k < $batch && $i + $k < $n; $k++) {
    $id = $oid0 + $i + $k + 1; [$st, $ps, $pm] = $statuses[mt_rand(0, 6)];
    $created = gmdate('Y-m-d H:i:s', $now - mt_rand(3600, 730 * 86400)); $p = $prods[mt_rand(0, count($prods) - 1)]; $q = mt_rand(1, 3); $total = (int)$p['price'] * $q + 390;
    array_push($ov, $id, "BIG-$id", $st, $ps, $pm, $total - 390, $total, $created, $created, "big$id@example.test");
    array_push($iv, $id, (int)$p['id'], $p['sku'], 'Big ' . $p['sku'], $q, (int)$p['price'], (int)$p['price'] * $q);
    if ($st === 'delivered' && $pm === 'bank_transfer' && mt_rand(0, 9) === 0) { array_push($mv, "RMA-BIG-$id", $id, 'received', 'big', $created, $created); $rmas++; }
    if ($st === 'delivered' && $pm === 'bank_transfer' && mt_rand(0, 19) === 0) { array_push($rv, $id, 100, "big-ref-$id", $created, $created); $refunds++; }
    if ($st === 'shipped' && mt_rand(0, 1) === 0) { array_push($lv, $id, 'packeta', 'Z' . str_pad((string)$id, 10, '0', STR_PAD_LEFT), mt_rand(0,3) ? 'in_transit' : 'created', $created, $created); $labels++; }
  }
  $c = intdiv(count($ov), 10);
  $db->prepare("INSERT INTO orders (id, order_number, status, payment_status, payment_method, subtotal, total, created_at, updated_at, customer_email, customer_name, shipping_addr, currency, store_id, locale, shipping_cost) VALUES "
    . implode(',', array_fill(0, $c, "(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Big Buyer', '{\"country\":\"SK\",\"city\":\"Bratislava\",\"zip\":\"81101\",\"street\":\"Big 1\"}', 'EUR', 'default', 'sk', 390)")))->execute($ov);
  $c = intdiv(count($iv), 7);
  $db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES " . implode(',', array_fill(0, $c, '(?, ?, ?, ?, ?, ?, ?)')))->execute($iv);
  if ($mv) { $c = intdiv(count($mv), 6); $db->prepare("INSERT INTO rma_requests (rma_number, order_id, status, reason, created_at, updated_at, store_id) VALUES " . implode(',', array_fill(0, $c, "(?, ?, ?, ?, ?, ?, 'default')")))->execute($mv); }
  if ($rv) { $c = intdiv(count($rv), 5); $db->prepare("INSERT INTO order_refunds (store_id, order_id, rma_id, credit_note_id, amount, currency, status, idempotency_key, created_at, updated_at) VALUES " . implode(',', array_fill(0, $c, "('default', ?, 0, 0, ?, 'EUR', 'succeeded', ?, ?, ?)")))->execute($rv); }
  if ($lv) { $c = intdiv(count($lv), 6); $db->prepare("INSERT INTO shipping_labels (order_id, carrier, awb, status, created_at, updated_at" . ($hasLblStore ? ', store_id' : '') . ") VALUES " . implode(',', array_fill(0, $c, "(?, ?, ?, ?, ?, ?" . ($hasLblStore ? ", 'default'" : '') . ")")))->execute($lv); }
  if (($i / $batch) % 20 === 19) { $db->commit(); $db->beginTransaction(); }
}
$db->commit();
if ($my) foreach (['orders', 'order_items', 'order_refunds', 'shipping_labels', 'rma_requests'] as $tb) $db->query("ANALYZE TABLE $tb")->fetchAll();
printf("inserted %d orders (%d refunds, %d rmas, %d labels) in %.1f s\n", $n, $refunds, $rmas, $labels, microtime(true) - $t);

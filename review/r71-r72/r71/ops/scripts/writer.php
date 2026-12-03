<?php
// php writer.php <shopRoot> <seconds>: clone a paid order and issue its invoice in a loop (orders coming in)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$db = Db::get(); $end = time() + (int)$argv[2]; $n = 0; $err = 0;
$tpl = $db->query("SELECT * FROM orders WHERE store_id='default' AND payment_status='paid' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$items = $db->query("SELECT * FROM order_items WHERE order_id=" . (int)$tpl['id'])->fetchAll(PDO::FETCH_ASSOC);
while (time() < $end) {
  try {
    $db->beginTransaction();
    $o = $tpl; unset($o['id']); $o['order_number'] = 'W-' . getmypid() . '-' . $n; foreach (['invoice_id','invoice_number'] as $k) if (array_key_exists($k, $o)) $o[$k] = null;
    $db->prepare('INSERT INTO orders (' . implode(',', array_keys($o)) . ') VALUES (' . implode(',', array_fill(0, count($o), '?')) . ')')->execute(array_values($o));
    $id = (int)$db->lastInsertId();
    foreach ($items as $it) { unset($it['id']); $it['order_id'] = $id; $db->prepare('INSERT INTO order_items (' . implode(',', array_keys($it)) . ') VALUES (' . implode(',', array_fill(0, count($it), '?')) . ')')->execute(array_values($it)); }
    $db->commit();
    InvoiceService::issue($id); $n++;
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err++; if ($err < 3) echo "err: ", $e->getMessage(), "\n"; }
}
echo "writer: $n orders+invoices, $err errors\n";

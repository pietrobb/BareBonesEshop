<?php
// R75 money fixtures. php mkmoney.php APPDIR mode email
//  cod-cancel : COD order P1x2 + P2x1 accepted, parcel 1 (P1x2) shipped+delivered (cash collected at the door); the rest to be cancelled in the UI
//  cod-open   : same, parcel 2 (P2x1) shipped and on its way; not cancelled
//  inv-open   : B2B purchase on invoice P1x2 + P2x2 delivered, unpaid (returns made in the UI)
//  inv-return : B2B purchase on invoice P1x2 + P2x2, invoice issued, delivered, P2x2 returned and credited on the unpaid invoice
chdir($argv[1]); require $argv[1] . '/src/autoload.php'; $config = require $argv[1] . '/config.php';
[$app, $mode, $email] = array_slice($argv, 1, 3);
Bootstrap::initStoreContext('/', '', 'default'); $pdo = Db::get();
$prods = $pdo->query("SELECT id, sku, name, price FROM products WHERE store_id = 'default' AND status = 'active' AND product_type = 'simple' AND stock > 20 AND currency = 'eur' AND price BETWEEN 1000 AND 60000 ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
[$a, $b] = $prods;
$qa = 2; $qb = getenv('QB') ? (int)getenv('QB') : ($mode === 'cod-cancel' || $mode === 'cod-open' ? 1 : 2);
$line = static fn(array $p, int $q): array => ['product_id' => (int)$p['id'], 'variant_id' => null, 'sku' => $p['sku'], 'name' => $p['name'], 'qty' => $q, 'price' => (int)$p['price'], 'attrs' => []];
$method = in_array($mode, ['inv-return', 'inv-open'], true) ? 'invoice' : 'cod';
$customer = null;
if ($method === 'invoice') {
  $pdo->prepare("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('default', ?, ?, 'approved', 10000000, 14, 1, 1)")->execute([$email, 'R75 ' . $email . ' s.r.o.']);
  $company = (int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', ?, '!test!', 'R75 Member', ?, 'active')")->execute([$email, $company]);
  $customer = (int)$pdo->lastInsertId();
}
$orderId = Orders::create([$line($a, $qa), $line($b, $qb)], ['name' => 'R75 Money', 'email' => $email, 'phone' => '+421900000001', 'address' => ['country' => 'SK', 'street' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '81101'], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], $method);
$context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
$vat = static fn(array $p, int $q): array => ['product_id' => (int)$p['id'], 'variant_id' => null, 'sku' => $p['sku'], 'price' => (int)$p['price'], 'qty' => $q, 'total' => (int)$p['price'] * $q, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur', 'price_formatted' => '', 'total_formatted' => ''];
$items = Cart::applyVat(['items' => [$vat($a, $qa), $vat($b, $qb)], 'subtotal' => (int)$a['price'] * $qa + (int)$b['price'] * $qb, 'currency' => 'eur'], $context)['items'];
$snapshot = VatService::buildSnapshot($items, $context, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
$payment = $method === 'invoice' ? ['code' => 'invoice', 'provider' => 'manual', 'service_type' => 'invoice', 'payment_terms_days' => 14] : ['code' => 'cod', 'provider' => 'manual', 'service_type' => 'cod'];
$pdo->prepare("UPDATE orders SET status = 'processing', payment_method = ?, payment_method_snapshot = ?, customer_id = ?, vat_scenario = 'domestic', shipping_method = 'gls', locale = 'sk', financial_snapshot = ? WHERE id = ?")
  ->execute([$method, json_encode($payment), $customer, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $orderId]);
InvoiceService::issue($orderId);
$wh = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
foreach ([$a, $b] as $p) Warehouse::setStock($wh, $p['sku'], 100, 'count', 'r75', 'r75-stock-' . $p['sku'] . '-' . $orderId);
$ship = static function (array $byIndex) use ($orderId, $wh, $pdo): int {
  $its = Orders::items($orderId); $lines = [];
  foreach ($byIndex as $i => $q) $lines[] = ['order_item_id' => (int)$its[$i]['id'], 'sku' => (string)$its[$i]['sku'], 'quantity' => $q];
  $parcel = Fulfillment::createShipment($orderId, $wh, $lines, 'r75-parcel-' . $orderId . '-' . implode('-', array_keys($byIndex)));
  Fulfillment::ship($parcel, 'gls', 'R75' . $orderId . 'P' . $parcel);
  $cod = $pdo->query("SELECT cod_amount FROM shipments WHERE id = {$parcel}")->fetchColumn();
  echo "parcel {$parcel} cod_amount=" . var_export($cod, true) . "\n";
  return $parcel;
};
$deliver = static function (int $parcel) use ($pdo): void {
  $s = $pdo->query("SELECT * FROM shipments WHERE id = {$parcel}")->fetch(PDO::FETCH_ASSOC);
  $r = (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))->invoke(null, $s, 'gls', (string)$s['tracking_number'], 'delivered', 'r75-delivered-' . $parcel);
  echo "delivered {$parcel}: " . json_encode($r) . "\n";
};
if ($mode === 'cod-cancel' || $mode === 'cod-open') {
  $p1 = $ship([0 => 2]); $deliver($p1);
  if ($mode === 'cod-open') $ship([1 => 1]);
}
if ($mode === 'inv-open') { OrderWorkflow::transition($orderId, 'shipped', 'r75'); OrderWorkflow::transition($orderId, 'delivered', 'r75'); }
if ($mode === 'inv-return') {
  OrderWorkflow::transition($orderId, 'shipped', 'r75'); OrderWorkflow::transition($orderId, 'delivered', 'r75');
  $its = Orders::items($orderId);
  [$ok, $rma, $err] = Rma::create($orderId, null, 'r75 return', [(int)$its[1]['id'] => 2], '');
  Rma::setStatus((int)$rma, 'approved'); $d = [];
  foreach (Rma::items((int)$rma) as $it) $d[(int)$it['id']] = ['quantity' => (int)$it['quantity'], 'disposition' => 'restock'];
  Rma::receive((int)$rma, $d, 'r75-receive-' . $rma);
  $credit = InvoiceService::credit((int)InvoiceService::byOrderId($orderId)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'r75-credit-' . $rma, false, false);
  echo "credited " . (-(int)$credit['total_gross']) . "\n";
}
$o = Orders::byId($orderId);
echo "order {$orderId} {$o['order_number']} {$o['status']} {$o['payment_status']} total {$o['total']} debt " . PaymentService::debt($o) . " codCollected " . PaymentService::codCollected($o) . "\n";

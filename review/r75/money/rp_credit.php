<?php
// R72: B2B on-account credit exposure (Customers::companyOpenTotal) after a return / a cancelled rest of a part-shipped order.
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
echo "invoice method countries: " . $db->query("SELECT COUNT(*) FROM payment_method_countries WHERE store_id='default' AND method_code='invoice'")->fetchColumn() . "\n";
$company = function (string $code) use ($db): int {
    $db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, vat_id, vat_country, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
        VALUES ('default', ?, ?, '12345678', NULL, NULL, 'approved', 15000, 14, 1, 1)")->execute([$code, 'Firma ' . $code . ' s.r.o.']);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES (?, 'x', 'Buyer', 'active', '2026-01-01 00:00:00', 'default', ?)")
        ->execute([$code . '@example.test', $cid]);
    return (int)$db->lastInsertId();
};
$order = function (int $customerId, array $lines, string $pay = 'invoice') {
    $_SESSION = ['customer_id' => $customerId];
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    foreach ($lines as [$p, $q]) Cart::add($p, null, $q);
    $c = Customers::byId($customerId);
    $in = ['name' => 'Buyer', 'email' => $c['email'], 'phone' => '+421900000072', 'street' => 'Str 1', 'city' => 'City', 'zip' => '81101', 'country' => 'SK',
        'shipping_method' => 'pickup', 'payment_method' => $pay];
    $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', Cart::enriched()['items']), 'key'), true);
    VatService::reset();
    return checkoutExecute($in, require R36_ROOT . '/config.php');
};
$log = [];
$exposure = fn(int $customerId) => Customers::companyOpenTotal((int)Customers::commerceProfile($customerId)['company_id']);

echo "== A: order on invoice shipped, then returned (goods back, invoice cancelled by credit note)\n";
$c1 = $company('ret');
$r1 = $order($c1, [[$A, 2]]); // 80 EUR of 150 EUR limit
echo "order: " . json_encode(array_intersect_key($r1, array_flip(['success', 'total', 'error_code']))) . "\n";
$o1 = (int)$r1['order_id'];
OrderWorkflow::transition($o1, 'processing', 'accepted'); r50_drain($log);
OrderWorkflow::transition($o1, 'shipped', 'shipped'); r50_drain($log);
OrderWorkflow::transition($o1, 'returned', 'parcel back'); r50_drain($log);
$o = Orders::byId($o1);
echo "order status={$o['status']} payment={$o['payment_status']} total={$o['total']}\n";
foreach ($db->query("SELECT number, type, total_gross FROM invoices WHERE order_id=$o1 ORDER BY id")->fetchAll() as $d) echo "  doc " . json_encode($d) . "\n";
echo "exposure (companyOpenTotal) = " . $exposure($c1) . " (nothing is owed)\n";
$r1b = $order($c1, [[$B, 3]]); // 90 EUR: within the 150 EUR limit when nothing is owed
echo "next 90 EUR order on invoice: " . json_encode(array_intersect_key($r1b, array_flip(['success', 'total', 'error_code']))) . "\n";
if (!empty($r1b['success'])) { OrderWorkflow::transition((int)$r1b['order_id'], 'cancelled', 'cleanup'); r50_drain($log); }
if (Orders::byId($o1)['status'] === 'returned') { OrderWorkflow::transition($o1, 'refunded', 'close'); r50_drain($log); }
echo "after 'refunded': status=" . Orders::byId($o1)['status'] . " exposure=" . $exposure($c1) . "\n";

echo "== B: order on invoice, one line shipped, rest cancelled (shipped part still owed)\n";
$c2 = $company('part');
$r2 = $order($c2, [[$A, 2], [$B, 2]]); // 140 EUR
$o2 = (int)$r2['order_id'];
echo "order total=" . $r2['total'] . "\n";
OrderWorkflow::transition($o2, 'processing', 'accepted'); r50_drain($log);
$items = Orders::items($o2);
$sid = Fulfillment::createShipment($o2, $wh, [['order_item_id' => (int)$items[0]['id'], 'sku' => (string)$items[0]['sku'], 'quantity' => 2]], 'shp-' . $o2);
Fulfillment::ship($sid, 'gls', 'T1');
OrderWorkflow::transition($o2, 'cancelled', 'rest cancelled'); r50_drain($log);
$o = Orders::byId($o2);
echo "order status={$o['status']} payment={$o['payment_status']}\n";
$sum = 0; foreach ($db->query("SELECT number, type, total_gross FROM invoices WHERE order_id=$o2 ORDER BY id")->fetchAll() as $d) { echo "  doc " . json_encode($d) . "\n"; $sum += (int)$d['total_gross']; }
echo "still owed on the invoice: $sum ; exposure (companyOpenTotal) = " . $exposure($c2) . "\n";
$r2b = $order($c2, [[$A, 3]]); // 120 EUR: with 80 owed the limit 150 would be passed
echo "next 120 EUR order on invoice: " . json_encode(array_intersect_key($r2b, array_flip(['success', 'total', 'error_code']))) . " -> owed+exposure now " . ($sum + $exposure($c2)) . " vs limit 15000\n";
echo "== C: the company pays the 80 EUR still owed on the part-shipped order\n";
$o = Orders::byId($o2);
$flag = PaymentService::recordAdminPayment($o, 'paid', $sum, 'bank statement', 'admin');
$o = Orders::byId($o2);
echo "recordAdminPayment -> flagged-as-paid-on-cancelled=" . json_encode($flag) . " payment={$o['payment_status']} status={$o['status']}\n";
foreach ($db->query("SELECT status, amount, idempotency_key FROM payment_transactions WHERE order_id=$o2 ORDER BY id")->fetchAll() as $t) echo "  tx " . json_encode($t) . "\n";

echo "refundable balance now: " . PaymentService::refundableBalance($o2) . "\n";
foreach ($log as $l) echo "LOG $l\n";

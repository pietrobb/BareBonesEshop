<?php
// Real admin edit flow (ManualOrder::editItems) of an order on invoice placed by checkout; credit limit 1000 EUR.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
$driver = $argv[1] ?? 'sqlite'; $target = $argv[2] ?? __DIR__ . '/tmp/credit_edit.db';
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
$db = r50_boot($driver, $target, true);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$b2b = r50_product($db, 'default', 'B2B', 30000, 'eur', [$wh => 100000]);
$db->exec("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('default', 'acme', 'ACME s.r.o.', 'approved', 100000, 14, 1, 1)");
$co = (int)$db->lastInsertId();
$db->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', 'm1@acme.test', '!', 'M1', ?, 'active')")->execute([$co]); $mem = (int)$db->lastInsertId();
$place = function (int $qty, string $pm) use ($b2b, $mem) {
    $_SESSION = []; Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    Cart::add($b2b, null, $qty); $_SESSION['customer_id'] = $mem;
    $in = ['name' => 'B', 'email' => 'm1@acme.test', 'phone' => '+421900000036', 'street' => 'S 1', 'city' => 'C', 'zip' => '81101', 'country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => $pm, 'company' => 'ACME', 'ico' => '12345678'];
    $cart = Cart::enriched(); $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', $cart['items'] ?? []), 'key'), true);
    VatService::reset(); $r = checkoutExecute($in, require R36_ROOT . '/config.php');
    return (int)($r['order_id'] ?? 0) ?: $r;
};
$o1 = $place(1, 'invoice'); $o2 = $place(2, 'invoice');
echo "o1=", json_encode($o1), " o2=", json_encode($o2), " open=", Customers::companyOpenTotal($co), "\n";
$edit = fn(int $o, string $lines) => ManualOrder::editItems($o, ManualOrder::parseLines($lines)['lines']);
$r = $edit($o1, 'B2B 2'); echo "edit o1 -> 2 units: ", json_encode($r), " total=", Orders::byId($o1)['total'], " open=", Customers::companyOpenTotal($co), "\n";
OrderWorkflow::transition($o2, 'cancelled', 'x');
$r = $edit($o1, 'B2B 3'); echo "after o2 cancelled, edit o1 -> 3 units: ", json_encode($r), " total=", Orders::byId($o1)['total'], " open=", Customers::companyOpenTotal($co), "\n";
// failed payment status on an invoice order: not counted; edit adds its total
$r = $edit($o1, "B2B 4"); echo "edit o1 -> 4 units (120000 > limit, nothing else open): ", json_encode($r), " open=", Customers::companyOpenTotal($co), "\n"; OrderWorkflow::transition($o1, "cancelled", "x"); $o3 = $place(1, "invoice"); $db->exec("UPDATE orders SET payment_status='failed' WHERE id=$o3");
$r = $edit($o3, 'B2B 1'); echo "o3 (payment failed) same-qty edit: ", json_encode($r), "\n";
// card order of the company member raised over limit: not on invoice, allowed
$o4 = $place(1, 'bank_transfer');
$r = $edit($o4, 'B2B 4'); echo "o4 bank_transfer edit to 4 units: ", json_encode(is_array($r) ? ($r['error'] ?? 'ok') : $r), " open=", Customers::companyOpenTotal($co), "\n";
echo "violations: ", json_encode(r50_check($db)), "\n";
// lowering: one order of 2 units (60000+), edit down to 1 unit, nothing else open
foreach ([$o1, $o3, $o4] as $x) { try { OrderWorkflow::transition($x, 'cancelled', 'x'); } catch (Throwable $e) {} }
$o5 = $place(2, 'invoice'); echo "o5=", json_encode($o5), " open=", Customers::companyOpenTotal($co), "\n";
$r = $edit($o5, 'B2B 1'); echo "o5 lowering 2 -> 1 unit: ", json_encode($r), " total=", Orders::byId($o5)['total'], "\n";
$r = $edit($o5, 'B2B 2'); echo "o5 same 2 units: ", json_encode($r), "\n";

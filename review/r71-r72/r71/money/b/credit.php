<?php
// php credit.php setup|child|check driver target [start idx kind]
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
[, $mode, $driver, $target] = $argv;
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
$db = r50_boot($driver, $target, $mode === 'setup');
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$pid = static fn(string $sku) => (int)$db->query("SELECT id FROM products WHERE sku='$sku'")->fetchColumn();
if ($mode === 'setup') {
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    r50_product($db, 'default', 'B2B', 30000, 'eur', [$wh => 100000]);
    r50_product($db, 'default', 'OTH', 1000, 'eur', [$wh => 100000]);
    $db->exec("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('default', 'acme', 'ACME s.r.o.', 'approved', 100000, 14, 1, 1)");
    $co = (int)$db->lastInsertId();
    for ($i = 1; $i <= 4; $i++) $db->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', ?, '!', ?, ?, 'active')")->execute(["m$i@acme.test", "Member $i", $co]);
    for ($i = 1; $i <= 4; $i++) $db->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', ?, '!', ?, 'active')")->execute(["g$i@x.test", "Other $i"]);
    echo "ok\n"; exit;
}
if ($mode === 'check') {
    $rows = $db->query("SELECT o.id, o.payment_method, o.total, o.payment_status, o.status, c.company_id FROM orders o LEFT JOIN customers c ON c.id=o.customer_id ORDER BY o.id")->fetchAll();
    $inv = 0; $open = 0; $cnt = [];
    foreach ($rows as $r) { if ((int)$r['company_id'] > 0) { $cnt[$r['payment_method']] = ($cnt[$r['payment_method']] ?? 0) + 1; if ($r['payment_method'] === 'invoice') $inv += $r['total']; if ($r['status'] !== 'cancelled' && in_array($r['payment_status'], ['pending','authorized'])) $open += $r['total']; } }
    echo json_encode(['company_orders' => $cnt, 'invoice_sum' => $inv, 'open_total' => $open, 'open_total_fn' => Customers::companyOpenTotal(1), 'limit' => 100000, 'violations' => r50_check($db)]), "\n"; exit;
}
[$start, $idx, $kind] = [(float)$argv[4], (int)$argv[5], $argv[6]];
while (microtime(true) < $start) usleep(200);
$res = [];
for ($k = 0; $k < 3; $k++) {
    try {
        $member = $kind === 'other' ? 5 + $idx % 4 : 1 + $idx % 4;
        $_SESSION = []; 
        $pm = $kind === 'mix' ? ['invoice', 'card', 'bank_transfer', 'cod'][($idx + $k) % 4] : ($kind === 'other' ? 'cod' : 'invoice');
        Security::setRateDbForTesting(new PDO('sqlite::memory:'));
        Cart::add($pid($kind === 'other' ? 'OTH' : 'B2B'), null, 1);
        $_SESSION['customer_id'] = $member;
        $input = ['name' => 'B', 'email' => $kind === 'other' ? "g$member@x.test" : "m$member@acme.test", 'phone' => '+421900000036', 'street' => 'S 1', 'city' => 'C', 'zip' => '81101', 'country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => $pm, 'company' => 'ACME', 'ico' => '12345678'];
        $cart = Cart::enriched();
        $input['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', $cart['items'] ?? []), 'key'), true);
        VatService::reset();
        $t = microtime(true);
        $r = checkoutExecute($input, require R36_ROOT . '/config.php');
        $res[] = $pm . ':' . ($r['error_code'] ?? $r['error'] ?? ($r['success'] ? 'ok' : json_encode($r))) . ':' . (int)((microtime(true) - $t) * 1000) . 'ms';
    } catch (Throwable $e) { $res[] = $pm . ':EXC ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 120); }
}
echo json_encode([$idx, $kind, $res]), "\n";

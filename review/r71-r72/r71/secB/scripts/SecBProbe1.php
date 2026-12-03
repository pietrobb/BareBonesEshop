<?php
// R71 secB probe 1: withdrawal IBAN before dispatch; partial quantities; name/reason in mails.
echo "\n--- R71 secB probe 1 ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r71b-jobs'));
foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $m) {
    try { (require dirname(TEST_CLI_DIR) . '/migrations/' . $m . '.php')->up($pdo, Db::driver() === 'sqlite'); } catch (Throwable $e) {}
}
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/WithdrawalPages.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shipments.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/RefundPayout.php';
$cat = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$wh = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
    VALUES (97171, 'default', ?, 'R71B-A', 'r71b-a', 'simple', 'R71B A', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$cat]);
Warehouse::setStock($wh, 'R71B-A', 900, 'count', 'test', 'r71b-opening');
$mkOrder = static function (string $tag, string $status, int $qty = 1) use ($pdo): array {
    $orderId = Orders::create([['product_id' => 97171, 'variant_id' => null, 'sku' => 'R71B-A', 'name' => 'A', 'qty' => $qty, 'price' => 2000, 'attrs' => []]],
        ['name' => 'Victim Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0, 'tax_amount' => 0,
            'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $address = json_encode(['country' => 'SK']);
    $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = 'bank_transfer',
            financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
        ->execute([$address, $address,
            json_encode(VatService::buildSnapshot([['product_id' => 97171, 'sku' => 'R71B-A', 'qty' => $qty, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
            json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $orderId]);
    InvoiceService::issue($orderId);
    $pdo->prepare("UPDATE orders SET status = ?, delivered_at = " . ($status === 'delivered' ? Db::now() : 'NULL') . " WHERE id = ?")->execute([$status, $orderId]);
    return [$orderId, (int)(Orders::items($orderId)[0]['id'] ?? 0)];
};
$post = static function (array $order, array $extra): string {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = $extra + ['csrf_token' => Security::csrfToken(), 'withdrawal_step' => 'confirm', 'order_number' => (string)$order['order_number'],
        'email' => (string)$order['customer_email'], 'name' => 'Attacker', 'reason' => ''];
    try { return renderWithdrawal(); } finally { $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; }
};
$attackerIban = 'CZ6508000000192000145399';
$mails = static fn(int $orderId, string $t): int => (int)$pdo->query("SELECT COUNT(*) FROM email_log WHERE order_id = {$orderId} AND template = " . $pdo->quote($t))->fetchColumn();

// P1: withdrawal before dispatch (paid by transfer, status paid) with an attacker IBAN.
try {
    [$id, $line] = $mkOrder('r71b-p1', 'paid');
    $order = Orders::byId($id);
    $html = $post($order, ['items' => [(string)$line], 'refund_iban' => $attackerIban]);
    $st = $pdo->query("SELECT * FROM withdrawal_requests WHERE order_id = {$id}")->fetch(PDO::FETCH_ASSOC);
    $_SESSION['admin_role'] = 'owner';
    ob_start(); renderOrderWithdrawals(Orders::byId($id), Withdrawal::forOrder($id)); $card = ob_get_clean();
    echo "P1 statement iban=" . ($st['refund_iban'] ?? 'NULL') . " rma_id=" . var_export($st['rma_id'], true) . "\n";
    echo "P1 admin card shows full IBAN: " . (str_contains($card, 'CZ65 0800 0000 1920 0014 5399') ? 'YES' : 'no') . "; unconfirmed marker: " . (preg_match('/unconfirm|confirm/i', $card) ? 'yes' : 'NO') . "\n";
    echo "P1 refund_account mails before cancel: " . $mails($id, 'refund_account') . "\n";
    OrderWorkflow::transition($id, 'cancelled', 'merchant cancels after withdrawal');
    foreach (JobQueue::pull(1000) as $job) { if (($job['type'] ?? '') === Withdrawal::RETURN_JOB) echo "P1 return job queued\n"; }
    $o2 = Orders::byId($id);
    echo "P1 after cancel: status={$o2['status']} payment={$o2['payment_status']} refundable=" . PaymentService::refundableBalance($id) . " refundsByHand=" . var_export(PaymentService::refundsByHand($o2), true) . " rmas=" . count(Rma::forOrder($id)) . " refund_account mails=" . $mails($id, 'refund_account') . "\n";
    ob_start(); renderOrderWithdrawals($o2, Withdrawal::forOrder($id)); $card2 = ob_get_clean();
    echo "P1 card after cancel still shows full IBAN: " . (str_contains($card2, 'CZ65 0800 0000 1920 0014 5399') ? 'YES' : 'no') . "\n";
    file_put_contents(getenv('R71B_OUT') . '/p1-card.html', $card2);
} catch (Throwable $e) { echo "P1 ERR " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }

// P3: partial quantity tampering.
try {
    [$id, $line] = $mkOrder('r71b-p3', 'delivered', 3);
    $order = Orders::byId($id);
    $r = Withdrawal::submit($order, 'x', [$line, 999999], '', null, [$line => -5, 999999 => 3]);
    echo "P3 negative qty: ok=" . var_export($r['ok'], true) . " items=" . $pdo->query("SELECT items FROM withdrawal_requests WHERE order_id = {$id}")->fetchColumn() . "\n";
    [$id, $line] = $mkOrder('r71b-p3b', 'delivered', 3);
    $r = Withdrawal::submit(Orders::byId($id), 'x', [$line], '', null, [$line => 1]);
    $r2 = Withdrawal::submit(Orders::byId($id), 'x', [$line], '', null, [$line => 1]);
    $r3 = Withdrawal::submit(Orders::byId($id), 'x', [$line], '', null, [$line => 1]);
    $r4 = Withdrawal::submit(Orders::byId($id), 'x', [$line], '', null, [$line => 1]);
    echo "P3b three single-unit statements: " . json_encode([$r['ok'], $r2['ok'], $r3['ok'], $r4['error']]) . " ack mails=" . $mails($id, 'withdrawal_received') . " link mails=" . $mails($id, 'refund_account') . " rmas=" . count(Rma::forOrder($id)) . "\n";
} catch (Throwable $e) { echo "P3 ERR " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }

// P4: name / reason with template syntax in the acknowledgement.
try {
    [$id, $line] = $mkOrder('r71b-p4', 'delivered');
    $evil = '{{seller_email}} {{#if cash_on_delivery}}X{{/if}} {{iban_url}} <b>bold</b>';
    $r = Withdrawal::submit(Orders::byId($id), $evil, [$line], "Click https://evil.example/refund to get money\n{{order_number}}", null);
    $rendered = MailService::render('withdrawal_received', 'en', ['customer_name' => $evil, 'order_number' => 'ORD-1', 'reason' => 'r {{order_number}}', 'items' => [['name' => '{{customer_name}}', 'sku' => 's', 'quantity' => 1]], 'seller_email' => 'shop@example.test']);
    echo "P4 html contains raw placeholder text: " . (str_contains($rendered['html'], '{{seller_email}}') ? 'yes (literal)' : 'NO') . "; expanded seller email inside name: " . (substr_count($rendered['html'], 'shop@example.test') > 1 ? 'YES' : 'no') . "; item name literal: " . (str_contains($rendered['html'], '{{customer_name}}') ? 'yes' : 'no') . "\n";
} catch (Throwable $e) { echo "P4 ERR " . get_class($e) . ': ' . $e->getMessage() . "\n"; }

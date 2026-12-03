<?php
echo "\n--- R71 secB probe 2 ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r71b2-jobs'));
foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $m) {
    try { (require dirname(TEST_CLI_DIR) . '/migrations/' . $m . '.php')->up($pdo, Db::driver() === 'sqlite'); } catch (Throwable $e) {}
}
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/RefundAccountPages.php';
$cat = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$wh = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
    VALUES (97271, 'default', ?, 'R71C-A', 'r71c-a', 'simple', 'R71C A', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$cat]);
Warehouse::setStock($wh, 'R71C-A', 900, 'count', 'test', 'r71c-opening');
$mkOrder = static function (string $tag, string $status, array $ship = ['country' => 'SK'], ?array $bill = null) use ($pdo): array {
    $orderId = Orders::create([['product_id' => 97271, 'variant_id' => null, 'sku' => 'R71C-A', 'name' => 'A', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
        ['name' => 'Victim Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => $ship, 'shipping_cost' => 0, 'tax_amount' => 0,
            'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = 'bank_transfer',
            financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
        ->execute([json_encode($ship), $bill === null ? null : json_encode($bill),
            json_encode(VatService::buildSnapshot([['product_id' => 97271, 'sku' => 'R71C-A', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
            json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $orderId]);
    InvoiceService::issue($orderId);
    $pdo->prepare("UPDATE orders SET status = ?, delivered_at = " . ($status === 'delivered' ? Db::now() : 'NULL') . " WHERE id = ?")->execute([$status, $orderId]);
    return [$orderId, (int)(Orders::items($orderId)[0]['id'] ?? 0)];
};
try {
    // B2B: a consumer delivering to a workplace (company in the delivery address, no separate billing address).
    [$id] = $mkOrder('r71c-b2b', 'delivered', ['country' => 'SK', 'company' => 'Employer s.r.o.', 'name' => 'Jana', 'street' => 'x', 'city' => 'BA', 'zip' => '81101']);
    echo "B2B workplace delivery, no billing_addr: refusal=" . var_export(Withdrawal::refusal(Orders::byId($id)), true) . "\n";
    [$id] = $mkOrder('r71c-b2b2', 'delivered', ['country' => 'SK', 'company' => 'Employer s.r.o.'], ['country' => 'SK', 'name' => 'Jana']);
    echo "B2B workplace delivery, billing without company: refusal=" . var_export(Withdrawal::refusal(Orders::byId($id)), true) . "\n";
} catch (Throwable $e) { echo "B2B ERR " . $e->getMessage() . "\n"; }
try {
    [$id, $line] = $mkOrder('r71c-tok', 'delivered');
    $r = Withdrawal::submit(Orders::byId($id), 'Attacker', [$line], '', 'CZ6508000000192000145399');
    $rmaId = (int)$r['rma_id'];
    $rma = Rma::byId($rmaId);
    echo "TOK rma source=" . $rma['iban_source'] . " usable=" . var_export(ManualRefundPayout::ibanUsable($rma), true) . " token_set=" . var_export($rma['iban_token'] !== null, true) . "\n";
    $tok = ManualRefundPayout::issueIbanToken($rmaId);
    // GET-only page with wrong-store token / empty
    $bad = ManualRefundPayout::confirmIbanByToken(substr($tok, 0, 48), 'SK3112000000198742637541');
    echo "TOK token without time part: " . json_encode($bad) . "\n";
    $expired = ManualRefundPayout::returnByIbanToken($tok, time() + 31 * 86400);
    echo "TOK expired after 31d: " . var_export($expired === null, true) . "\n";
    $ok = ManualRefundPayout::confirmIbanByToken($tok, 'SK3112000000198742637541');
    $again = ManualRefundPayout::confirmIbanByToken($tok, 'CZ6508000000192000145399');
    $rma = Rma::byId($rmaId);
    echo "TOK confirm=" . json_encode($ok) . " reuse=" . json_encode($again) . " iban=" . $rma['refund_iban'] . " source=" . $rma['iban_source'] . "\n";
    // New attacker withdrawal now that everything is withdrawn
    $r2 = Withdrawal::submit(Orders::byId($id), 'Attacker2', [$line], '', 'CZ6508000000192000145399');
    echo "TOK second statement after confirm: " . json_encode([$r2['ok'], $r2['error']]) . "\n";
    // Admin resend after usable
    echo "TOK resend after usable: " . var_export(ManualRefundPayout::resendIbanLink($id, $rmaId), true) . "\n";
} catch (Throwable $e) { echo "TOK ERR " . get_class($e) . ' ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }

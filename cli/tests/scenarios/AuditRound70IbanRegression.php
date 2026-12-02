<?php

// Review round 29 (R70), medium 3: a Czech or Slovak account typed in its domestic form became an IBAN of the ORDER's
// country with an unchecked bank code: "19-2000145399/0800" (Česká spořitelna) on a Slovak order became the valid but
// wrong SK63 0800…, was marked confirmed and paid to; the transfer came back after the 14-day period. Now the bank code
// tells the country (an unknown one is refused) and the customer forms show the IBAN for confirmation before saving it.
echo "\n--- R70 refund IBAN: the bank code decides the country, the domestic account is shown as its IBAN first ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r70i-jobs'));
$r70iFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R70 IBAN ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r70iMigration) {
        try {
            (require dirname(TEST_CLI_DIR) . '/migrations/' . $r70iMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
        } catch (Throwable $e) {
            // applied already by an earlier scenario
        }
    }
    $r70iCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r70iWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
        VALUES (97071, 'default', ?, 'R70I-A', 'r70i-a', 'simple', 'R70I A', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r70iCategory]);
    Warehouse::setStock($r70iWarehouse, 'R70I-A', 900, 'count', 'test', 'r70i-opening');
    // A delivered Slovak order of one A paid by bank transfer.
    $r70iOrder = static function (string $tag) use ($pdo): array {
        $orderId = Orders::create([['product_id' => 97071, 'variant_id' => null, 'sku' => 'R70I-A', 'name' => 'A', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
            ['name' => 'R70I Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0, 'tax_amount' => 0,
                'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $address = json_encode(['country' => 'SK']);
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = 'bank_transfer',
                financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([$address, $address,
                json_encode(VatService::buildSnapshot([['product_id' => 97071, 'sku' => 'R70I-A', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                    ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $orderId]);
        InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = 'delivered', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$orderId]);
        return [$orderId, (int)(Orders::items($orderId)[0]['id'] ?? 0)];
    };
} catch (Throwable $e) {
    $r70iFailed('setup', $e);
}

try {
    // The conversion: the bank code's country, a Slovak account too, an unknown bank code or a failing check refused.
    $r70iSk = ManualRefundPayout::ibanFromInput('2000145399/0900');
    assert_equals(['CZ6508000000192000145399', true, 'SK', '0900000000' . '2000145399', false, false, null, null],
        [ManualRefundPayout::ibanFromInput('19-2000145399/0800'), BankTransferInstructions::validIban($r70iSk), substr($r70iSk, 0, 2), substr($r70iSk, 4),
            BankTransferInstructions::validIban(ManualRefundPayout::ibanFromInput('19-2000145399/1234')), BankTransferInstructions::validIban(ManualRefundPayout::ibanFromInput('19-2000145398/0800')),
            ManualRefundPayout::domesticIban('SK3112000000198742637541'), ManualRefundPayout::bankCountry('1234')],
        'R70 medium 3: a domestic account becomes the IBAN of its bank\'s country (CZ 0800, SK 0900); an unknown bank code or a failing check is no IBAN');

    // The reviewer's repro: a Slovak order, a Czech account. Was: SK63 0800… saved (valid, wrong).
    [$r70iId, $r70iLine] = $r70iOrder('r70i-repro');
    $r70iResult = Withdrawal::submit(Orders::byId($r70iId), 'R70I', [$r70iLine], '', '19-2000145399/0800');
    [$r70iUnknownId, $r70iUnknownLine] = $r70iOrder('r70i-unknown');
    $r70iUnknown = Withdrawal::submit(Orders::byId($r70iUnknownId), 'R70I', [$r70iUnknownLine], '', '19-2000145399/1234')['error'];
    assert_equals([true, 'CZ6508000000192000145399', 'iban_invalid'],
        [$r70iResult['ok'], (string)(Rma::byId((int)$r70iResult['rma_id'])['refund_iban'] ?? ''), $r70iUnknown],
        'R70 medium 3: a Czech account given for a Slovak order is its CZ IBAN (was: SK63 0800…); an unknown bank code is refused (was: a valid SK IBAN)');
} catch (Throwable $e) {
    $r70iFailed('conversion', $e);
}

try {
    // The withdrawal page shows the IBAN of a domestic account for confirmation and records nothing; sent again with that
    // IBAN, the statement is recorded with it.
    require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/WithdrawalPages.php';
    [$r70iPageId, $r70iPageLine] = $r70iOrder('r70i-page');
    $r70iPageOrder = Orders::byId($r70iPageId);
    $r70iStatements = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM withdrawal_requests WHERE order_id = ' . $r70iPageId)->fetchColumn();
    $r70iPost = static function (string $iban) use ($r70iPageOrder, $r70iPageLine): string {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => Security::csrfToken(), 'withdrawal_step' => 'confirm', 'order_number' => (string)$r70iPageOrder['order_number'],
            'email' => (string)$r70iPageOrder['customer_email'], 'name' => 'R70I', 'reason' => '', 'items' => [(string)$r70iPageLine], 'refund_iban' => $iban];
        try {
            return renderWithdrawal();
        } finally {
            $_POST = [];
            $_SERVER['REQUEST_METHOD'] = 'GET';
        }
    };
    $r70iFirst = $r70iPost('19-2000145399/0800');
    $r70iAfterFirst = $r70iStatements();
    $r70iSecond = $r70iPost('CZ65 0800 0000 1920 0014 5399');
    // The statement hands its IBAN to the return it opens (Withdrawal::openWithdrawnReturn()).
    $r70iStored = (string)$pdo->query('SELECT r.refund_iban FROM withdrawal_requests w JOIN rma_requests r ON r.id = w.rma_id WHERE w.order_id = ' . $r70iPageId)->fetchColumn();
    assert_equals([true, true, 0, 1, 'CZ6508000000192000145399'],
        [str_contains($r70iFirst, 'value="CZ65 0800 0000 1920 0014 5399"'), str_contains($r70iFirst, 'CZ65 0800 0000 1920 0014 5399. '), $r70iAfterFirst, $r70iStatements(), $r70iStored],
        'R70 medium 3: the withdrawal form shows a domestic account as its IBAN to confirm (nothing recorded); confirmed, the statement carries it');
    $r70iPages = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/RefundAccountPages.php')
        . (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/Account.php');
    assert_true(substr_count($r70iPages, 'ManualRefundPayout::confirmationPrompt(') === 2
        && str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/refund-account.html'), 'value="{{iban_value}}"'),
        'R70 medium 3: the e-mailed IBAN link and the account return form show a domestic account as its IBAN to confirm too');
} catch (Throwable $e) {
    $r70iFailed('confirmation', $e);
}

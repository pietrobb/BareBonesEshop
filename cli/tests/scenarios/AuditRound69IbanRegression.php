<?php

// Review round 28 (R69, refund IBAN): medium 5 the withdrawal form refused a statement without an IBAN (art. 11a of
// Directive 2023/2673 lets it ask only for the name, the contract and the e-mail); lows: the masked IBAN from the public
// form was confirmed with one click, the link token never expired and could not be sent again, a Czech account could not be
// given in its domestic form ("19-2000145399/0800"), and the acknowledgement of a cash-on-delivery withdrawal promised the
// refund "the same way you paid".
echo "\n--- R69 refund IBAN: optional on the form, retyped to confirm, link expiry and resend, domestic account, COD text ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r69i-jobs'));
$r69iFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R69 ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r69iIban = 'SK3112000000198742637541';
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r69iMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r69iMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r69iCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r69iWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
        VALUES (96981, 'default', ?, 'R69I-A', 'r69i-a', 'simple', 'R69I A', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r69iCategory]);
    Warehouse::setStock($r69iWarehouse, 'R69I-A', 900, 'count', 'test', 'r69i-opening');
    // A delivered order of one A paid by bank transfer or cash on delivery, delivered to and billed in $country.
    $r69iOrder = static function (string $tag, string $pay = 'bank', string $country = 'SK') use ($pdo): array {
        $orderId = Orders::create([['product_id' => 96981, 'variant_id' => null, 'sku' => 'R69I-A', 'name' => 'A', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
            ['name' => 'R69I Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => $country], 'shipping_cost' => 0, 'tax_amount' => 0,
                'coupon_discount' => 0, 'currency' => 'eur'], $pay === 'cod' ? 'cod' : 'bank_transfer');
        $address = json_encode(['country' => $country]);
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = ?,
                financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([$address, $address, $pay === 'cod' ? 'cod' : 'bank_transfer',
                json_encode(VatService::buildSnapshot([['product_id' => 96981, 'sku' => 'R69I-A', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                    ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => $pay === 'cod' ? 'cod' : 'bank_transfer']), $orderId]);
        InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = 'delivered', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$orderId]);
        return [$orderId, (int)(Orders::items($orderId)[0]['id'] ?? 0)];
    };
    $r69iMails = static fn(int $orderId, string $template): int => (int)$pdo->query("SELECT COUNT(*) FROM email_log WHERE order_id = {$orderId} AND template = " . $pdo->quote($template))->fetchColumn();
} catch (Throwable $e) {
    $r69iFailed('setup', $e);
}

try {
    // Medium 5. A paid bank-transfer order: the statement without an IBAN is accepted, its return opens and the link to
    // give the IBAN is e-mailed (was: refused, iban_required). A mistyped one is still refused.
    [$r69iId, $r69iLine] = $r69iOrder('r69i-optional');
    $r69iResult = Withdrawal::submit(Orders::byId($r69iId), 'R69I', [$r69iLine], '', '');
    $r69iBad = Withdrawal::submit(Orders::byId($r69iOrder('r69i-bad')[0]), 'R69I', [$r69iLine], '', 'SK00 1234')['error'];
    assert_equals([true, null, true, 1, 'iban_invalid'], [$r69iResult['ok'], $r69iResult['error'], $r69iResult['rma_id'] > 0, $r69iMails($r69iId, 'refund_account'), $r69iBad],
        'R69 medium 5: a withdrawal without an IBAN is accepted and the IBAN asked for by e-mail (was: iban_required)');
    $r69iPage = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/WithdrawalPages.php');
    assert_true(!str_contains($r69iPage, 'iban_required') && !str_contains($r69iPage, 'ibanRequired'), 'R69 medium 5: the withdrawal page no longer asks for the IBAN as required');
} catch (Throwable $e) {
    $r69iFailed('medium 5', $e);
}

try {
    // Low. The IBAN typed on the public form is confirmed only by typing it again in full (was: one click on the masked
    // one confirmed it); another one replaces it. The token expires after ManualRefundPayout::IBAN_LINK_DAYS, and the
    // admin sends a new link (the old one stops working).
    [$r69iId, $r69iLine] = $r69iOrder('r69i-confirm');
    $r69iRma = (int)Withdrawal::submit(Orders::byId($r69iId), 'R69I', [$r69iLine], '', $r69iIban)['rma_id'];
    $r69iToken = ManualRefundPayout::issueIbanToken($r69iRma);
    $r69iClick = ManualRefundPayout::confirmIbanByToken($r69iToken, '')['error'];
    $r69iRetyped = ManualRefundPayout::confirmIbanByToken($r69iToken, 'sk31 1200 0000 1987 4263 7541')['ok'];
    $r69iUsable = ManualRefundPayout::ibanUsable((array)Rma::byId($r69iRma));
    assert_equals(['iban_required', true, true], [$r69iClick, $r69iRetyped, $r69iUsable],
        'R69 low: the masked IBAN is confirmed only by typing it again in full (was: one click)');

    [$r69iId, $r69iLine] = $r69iOrder('r69i-expiry');
    $r69iRma = (int)Withdrawal::submit(Orders::byId($r69iId), 'R69I', [$r69iLine], '', $r69iIban)['rma_id'];
    $r69iToken = ManualRefundPayout::issueIbanToken($r69iRma);
    $r69iDays = (int)(defined('ManualRefundPayout::IBAN_LINK_DAYS') ? ManualRefundPayout::IBAN_LINK_DAYS : 0);
    $r69iFresh = ManualRefundPayout::returnByIbanToken($r69iToken, time() + max(0, $r69iDays - 1) * 86400) !== null;
    $r69iExpired = ManualRefundPayout::returnByIbanToken($r69iToken, time() + ($r69iDays + 1) * 86400) === null;
    $r69iMailsBefore = $r69iMails($r69iId, 'refund_account');
    $r69iResent = method_exists(ManualRefundPayout::class, 'resendIbanLink') ? ManualRefundPayout::resendIbanLink($r69iId, $r69iRma) : false;
    $r69iOldDead = ManualRefundPayout::returnByIbanToken($r69iToken) === null;
    $r69iWrongOrder = method_exists(ManualRefundPayout::class, 'resendIbanLink') ? ManualRefundPayout::resendIbanLink($r69iId + 1, $r69iRma) : true;
    assert_equals([true, true, true, 'sent', $r69iMailsBefore + 1, true, 'refused'], [$r69iDays >= 7, $r69iFresh, $r69iExpired, $r69iResent, $r69iMails($r69iId, 'refund_account'), $r69iOldDead, $r69iWrongOrder],
        'R69 low: the IBAN link expires, the admin sends a new one and the old one stops working');
    $r69iAdmin = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/RefundPayout.php');
    $r69iRoutes = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Request.php');
    assert_true(str_contains($r69iAdmin, 'data-refund-payout-link') && str_contains($r69iRoutes, "'order:refund_payout_link'"),
        'R69 low: the payout list lets the admin send the IBAN link again');
    $r69iForm = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/refund-account.html');
    assert_true(!str_contains($r69iForm, '{{#unless has_iban}} required'), 'R69 low: the link page always asks for the whole IBAN');
} catch (Throwable $e) {
    $r69iFailed('IBAN link', $e);
}

try {
    // Low. A Czech or Slovak account in its domestic form ("prefix-number/bank") becomes its IBAN; a number failing the
    // national check stays invalid. Given on the form of a Czech order, it is saved as the IBAN.
    $r69iConvert = method_exists(ManualRefundPayout::class, 'ibanFromInput')
        ? [ManualRefundPayout::ibanFromInput('19-2000145399/0800'), ManualRefundPayout::ibanFromInput(' 2000145399 / 0800'),
            ManualRefundPayout::ibanFromInput('19-2000145398/0800'), ManualRefundPayout::ibanFromInput('19-2000145399/0100'),
            ManualRefundPayout::ibanFromInput('sk31 1200 0000 1987 4263 7541')]
        : [];
    // R70 (review round 29, medium 3): the bank code, not the order, gives the country (AuditRound70IbanRegression).
    assert_equals(['CZ6508000000192000145399', 'CZ7908000000002000145399', false, true, $r69iIban],
        $r69iConvert === [] ? [] : [$r69iConvert[0], $r69iConvert[1], BankTransferInstructions::validIban($r69iConvert[2]), BankTransferInstructions::validIban($r69iConvert[3]), $r69iConvert[4]],
        'R69 low: a Czech account in its domestic form becomes its IBAN (a failing national check does not)');
    [$r69iId, $r69iLine] = $r69iOrder('r69i-cz', 'bank', 'CZ');
    $r69iCz = Withdrawal::submit(Orders::byId($r69iId), 'R69I', [$r69iLine], '', '19-2000145399/0800');
    assert_equals([true, 'CZ6508000000192000145399'], [$r69iCz['ok'], (string)(Rma::byId((int)$r69iCz['rma_id'])['refund_iban'] ?? '')],
        'R69 low: the withdrawal form of a Czech order takes the domestic account form (was: iban_invalid)');
} catch (Throwable $e) {
    $r69iFailed('domestic account', $e);
}

try {
    // Low. The acknowledgement of a cash-on-delivery withdrawal says the money goes back by bank transfer, not "the same
    // way you paid"; a bank transfer's keeps it.
    $r69iCod = MailService::render('withdrawal_received', 'sk', ['cash_on_delivery' => true] + EmailTemplates::SAMPLE)['html'];
    $r69iBank = MailService::render('withdrawal_received', 'sk', ['cash_on_delivery' => false] + EmailTemplates::SAMPLE)['html'];
    assert_equals([false, true, true, false], [str_contains($r69iCod, 'rovnakým spôsobom'), str_contains($r69iCod, 'bankovým prevodom'), str_contains($r69iBank, 'rovnakým spôsobom'),
        str_contains($r69iBank, 'bankovým prevodom')], 'R69 low: a cash-on-delivery withdrawal is refunded by bank transfer, not "the same way you paid"');
    $r69iSource = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Withdrawal.php');
    assert_true(str_contains($r69iSource, "'cash_on_delivery' =>") && array_key_exists('cash_on_delivery', EmailTemplates::SAMPLE),
        'R69 low: the acknowledgement is told whether the order was cash on delivery');
} catch (Throwable $e) {
    $r69iFailed('COD text', $e);
}

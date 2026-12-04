<?php
$pdo ??= test_commerce_fixture();

// R74 (review round 32, medium 5, low 10, 11, 12, 13, 15): a paid order cancelled after the customer withdrew from it
// killed the e-mailed IBAN link and showed the withdrawal settled while the shop still held the money (medium 5); a link
// job queued before an erasure mailed the erased statement (low 10); an erased partial withdrawal kept its IBAN once its
// own goods were refunded (low 11); the shipped part of a cancelled CZK order was credited unrounded beside the rounded
// rest (low 12); the account offered cancelled units for return (low 13); the panel said "already sent — wait for the
// return" beside "Return: Received" (low 15).
echo "\n--- Audit round 74: withdrawal of a cancelled paid order, erased statements, whole-unit rest, returnable units, panel ---\n";

Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r74w-jobs'));
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shipments.php';
$r74wFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R74 withdrawal {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r74wIban = 'SK3112000000198742637541';

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r74wMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r74wMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r74wCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r74w-wh', 'R74W', -75, 0)");
    $r74wWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r74w-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (97451, 'default', {$r74wCategory}, 'R74W-A', 'r74w-a', 'simple', 'R74W A', 4000, 'eur', 100, 'active', 'deny'),
        (97452, 'default', {$r74wCategory}, 'R74W-B', 'r74w-b', 'simple', 'R74W B', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r74wWh, 'R74W-A', 100, 'count', 'test', 'r74w-opening-a');
    Warehouse::setStock($r74wWh, 'R74W-B', 100, 'count', 'test', 'r74w-opening-b');

    // A consumer order of [SKU, qty, unit price] lines in $currency by bank transfer, accepted, its invoice issued; paid
    // (the admin records the transfer) unless $paid is false.
    $r74wOrder = static function (string $code, array $lines, string $currency = 'eur', bool $paid = true) use ($pdo): int {
        $items = [];
        $vatLines = [];
        foreach ($lines as [$sku, $qty, $price]) {
            $pid = $sku === 'R74W-A' ? 97451 : 97452;
            $items[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
            $vatLines[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty, 'total' => $price * $qty, 'available' => true,
                'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => $currency, 'price_formatted' => '', 'total_formatted' => ''];
        }
        $subtotal = array_sum(array_map(static fn(array $l): int => $l['total'], $vatLines));
        $orderId = Orders::create($items, ['name' => 'R74W Buyer', 'email' => $code . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
            'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        // The default store prices in euros: an order of a koruna store is the same order in its currency.
        $pdo->prepare('UPDATE orders SET currency = ? WHERE id = ?')->execute([$currency, $orderId]);
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatItems = Cart::applyVat(['items' => $vatLines, 'subtotal' => $subtotal, 'currency' => $currency], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => $currency, 'effective_date' => ShopTime::date('Y-m-d')]);
        $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = 'bank_transfer', payment_method_snapshot = ?, vat_scenario = 'domestic',
                shipping_addr = ?, billing_addr = ?, locale = 'sk', financial_snapshot = ? WHERE id = ?")
            ->execute([json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), json_encode(['country' => 'SK']), json_encode(['country' => 'SK']),
                json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $orderId]);
        assert_true(InvoiceService::issue($orderId) !== null, 'R74 withdrawal: the invoice of the accepted order is issued');
        if ($paid) PaymentService::recordAdminPayment(Orders::byId($orderId), 'paid', 0, 'R74W transfer', 'r74w-admin');
        return $orderId;
    };
    $r74wShip = static function (int $orderId, array $byIndex) use ($r74wWh): int {
        $items = Orders::items($orderId);
        $lines = [];
        foreach ($byIndex as $index => $quantity) $lines[] = ['order_item_id' => (int)$items[$index]['id'], 'sku' => (string)$items[$index]['sku'], 'quantity' => $quantity];
        $parcel = Fulfillment::createShipment($orderId, $r74wWh, $lines, 'r74w-parcel-' . $orderId . '-' . implode('-', array_keys($byIndex)));
        Fulfillment::ship($parcel, 'gls', 'R74W' . $orderId . 'P' . $parcel);
        return $parcel;
    };
    $r74wCard = static function (int $orderId): string {
        $role = $_SESSION['admin_role'] ?? null;
        $_SESSION['admin_role'] = 'owner';
        try {
            ob_start();
            renderOrderWithdrawals(Orders::byId($orderId), Withdrawal::forOrder($orderId));
            return (string)ob_get_clean();
        } finally {
            if ($role === null) unset($_SESSION['admin_role']); else $_SESSION['admin_role'] = $role;
        }
    };
    $r74wStatement = static fn(int $orderId): array => $pdo->query("SELECT * FROM withdrawal_requests WHERE order_id = {$orderId} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $r74wFail('setup', $e);
}

try {
    // --- Medium 5: paid by transfer, withdrawn from before shipping with an IBAN, then cancelled as the panel advises ----
    $r74wCancelled = $r74wOrder('r74w-cancelled', [['R74W-A', 2, 4000]]);
    $r74wSubmit = Withdrawal::submit(Orders::byId($r74wCancelled), 'R74W', [(int)Orders::items($r74wCancelled)[0]['id']], '', $r74wIban);
    assert_true((bool)$r74wSubmit['ok'], 'R74 medium 5: the withdrawal of the paid order is received');
    OrderWorkflow::transition($r74wCancelled, 'cancelled', 'R74W withdrawn');
    $r74wOrderNow = Orders::byId($r74wCancelled);
    $r74wToken = ManualRefundPayout::issueStatementToken((int)$r74wSubmit['id']);
    $r74wSettlement = Withdrawal::settlement($r74wStatement($r74wCancelled), $r74wOrderNow);
    assert_equals([true, true, false], [Withdrawal::holdsPayment($r74wOrderNow), $r74wToken !== '' && ManualRefundPayout::statementByIbanToken($r74wToken) !== null, $r74wSettlement['settled']],
        'R74 medium 5: the cancelled order whose money the shop still holds keeps the IBAN link working and is not settled (payment ' . (string)$r74wOrderNow['payment_status'] . '; was: the link dead, "settled" in green)');
    assert_true(!str_contains($r74wCard($r74wCancelled), 'data-withdrawals-settled'), 'R74 medium 5: the panel is not green while the money is at the shop');
} catch (Throwable $e) {
    $r74wFail('medium 5', $e);
}

try {
    // --- Low 10: the statement's link job runs after the customer's data was erased -----------------------------------
    $r74wErased = $r74wOrder('r74w-erased', [['R74W-A', 1, 4000]]);
    $r74wErasedSubmit = Withdrawal::submit(Orders::byId($r74wErased), 'R74W', [(int)Orders::items($r74wErased)[0]['id']], '', '');
    $pdo->prepare('UPDATE withdrawal_requests SET erased_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$r74wErasedSubmit['id']]);
    assert_equals(['skipped', ''], [Withdrawal::statementAccountMail(Orders::byId($r74wErased), (int)$r74wErasedSubmit['id']),
        ManualRefundPayout::issueStatementToken((int)$r74wErasedSubmit['id'])],
        'R74 low 10: an erased statement gets no link mail and no token (was: a token minted and mailed to the erased address)');
} catch (Throwable $e) {
    $r74wFail('low 10', $e);
}

try {
    // --- Low 11: a partial withdrawal (A of A+B) erased; its 40 € refunded, the rest of the order kept and paid ---------
    $r74wPartial = $r74wOrder('r74w-partial', [['R74W-A', 1, 4000], ['R74W-B', 1, 3000]]);
    $r74wPartialSubmit = Withdrawal::submit(Orders::byId($r74wPartial), 'R74W', [(int)Orders::items($r74wPartial)[0]['id']], '', $r74wIban);
    $pdo->prepare('UPDATE withdrawal_requests SET erased_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$r74wPartialSubmit['id']]);
    GdprService::forgetSettledStatementIbans();
    $r74wKept = (string)($r74wStatement($r74wPartial)['refund_iban'] ?? '');
    PaymentService::transitionPayment($r74wPartial, 'partially_refunded', 'admin.partially_refunded', 4000, 'r74w-partial-refund', ['actor' => 'r74w-admin']);
    GdprService::forgetSettledStatementIbans();
    assert_equals([true, ''], [$r74wKept !== '', (string)($r74wStatement($r74wPartial)['refund_iban'] ?? '')],
        'R74 low 11: the erased statement keeps its IBAN while its 40 € are owed and drops it once they went back, the rest of the order still paid (was: kept 5 years)');
} catch (Throwable $e) {
    $r74wFail('low 11', $e);
}

try {
    // --- Low 12: CZK (whole korunas), 3 × 333,33 Kč, one shipped, the rest cancelled (667 Kč refunded, rounded) --------
    $r74wCzk = $r74wOrder('r74w-czk', [['R74W-A', 3, 33333]], 'czk');
    assert_equals(0, Money::decimals('czk'), 'R74 low 12: korunas are shown whole');
    $r74wShip($r74wCzk, [0 => 1]);
    OrderWorkflow::transition($r74wCzk, 'cancelled', 'R74W rest out of stock');
    $r74wRest = (int)Fulfillment::unshippedGross($r74wCzk);
    [$r74wOk, $r74wRma, $r74wError] = Rma::create($r74wCzk, null, 'return', [(int)Orders::items($r74wCzk)[0]['id'] => 1], $r74wIban);
    assert_true($r74wOk, 'R74 low 12: the shipped unit is returned (' . (string)$r74wError . ')');
    Rma::setStatus((int)$r74wRma, 'approved');
    $r74wDecisions = [];
    foreach (Rma::items((int)$r74wRma) as $r74wItem) $r74wDecisions[(int)$r74wItem['id']] = ['quantity' => (int)$r74wItem['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$r74wRma, $r74wDecisions, 'r74w-receive-' . $r74wRma);
    $r74wCredit = InvoiceService::credit((int)InvoiceService::byOrderId($r74wCzk)['id'], (int)$r74wRma, InvoiceService::creditableQuantities((int)$r74wRma), 'r74w-credit-' . $r74wRma, false, false);
    assert_equals([66700, 99999], [$r74wRest, $r74wRest - (int)$r74wCredit['total_gross']],
        'R74 low 12: the shipped unit is credited as what the rounded rest leaves of the goods, 332,99 Kč (was: 333,33 Kč, 1 000,33 Kč for 999,99 Kč)');
} catch (Throwable $e) {
    $r74wFail('low 12', $e);
}

try {
    // --- Low 13 and 15: A x2 + B x1, A x1 shipped and delivered, the rest cancelled; withdrawn from, its return received -
    $r74wReturned = $r74wOrder('r74w-returned', [['R74W-A', 2, 4000], ['R74W-B', 1, 3000]]);
    $r74wShip($r74wReturned, [0 => 1]);
    OrderWorkflow::transition($r74wReturned, 'cancelled', 'R74W rest out of stock');
    $r74wOffered = array_map(static fn(array $item): array => [(string)$item['sku'], (int)$item['returnable_quantity']], Rma::returnableItems($r74wReturned));
    assert_equals([['R74W-A', 1]], $r74wOffered, 'R74 low 13: the account offers the one shipped unit for return (was: A x2 and B x1, never sent)');
    $r74wLine = (int)Orders::items($r74wReturned)[0]['id'];
    // Low 18: the request refused for its IBAN shows the form again as typed, the IBAN marked invalid and focused.
    $pdo->prepare('UPDATE orders SET customer_id = 974999 WHERE id = ?')->execute([$r74wReturned]);
    $_SESSION['account_return_form'] = ['order_id' => $r74wReturned, 'items' => [$r74wLine => 1], 'reason' => 'R74W <cracked>', 'refund_iban' => 'SK00 R74W', 'error' => 'iban_invalid'];
    $r74wAccount = (new ReflectionMethod(AccountViewModel::class, 'returns'))->invoke(null, 974999);
    $r74wForm = Template::render('storefront/account-page', ['account' => ['is_returns' => true] + $r74wAccount, 't' => I18n::all()]);
    assert_equals([false, true, true, true, true],
        [isset($_SESSION['account_return_form']), str_contains($r74wForm, 'name="items[' . $r74wLine . ']" value="1"'), str_contains($r74wForm, '>R74W &lt;cracked&gt;</textarea>'),
         (bool)preg_match('~name="refund_iban" value="SK00 R74W"[^>]* aria-invalid="true" aria-describedby="account-return-message [^"]*" autofocus>~', $r74wForm),
         str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/Account.php'), "\$_SESSION['account_return_form'] = \$ok ? null :")],
        'R74 low 18: the account\'s return form refused for its IBAN keeps the quantity, reason and IBAN, the field invalid and focused (was: all lost, no aria-invalid nor focus)');
    $r74wWithdrawal = Withdrawal::submit(Orders::byId($r74wReturned), 'R74W', [$r74wLine], '', $r74wIban, [$r74wLine => 1]);
    assert_true((bool)$r74wWithdrawal['ok'], 'R74 low 15: the shipped unit is withdrawn from');
    $r74wReturnId = (int)($r74wStatement($r74wReturned)['rma_id'] ?? 0);
    assert_true($r74wReturnId > 0, 'R74 low 15: the withdrawal of the shipped unit opened its return');
    Rma::setStatus((int)$r74wReturnId, 'approved');
    Rma::setStatus((int)$r74wReturnId, 'received');
    $r74wPanel = $r74wCard($r74wReturned);
    assert_equals([true, false, true], [str_contains($r74wPanel, I18n::t('admin.withdrawal.line_returned')), str_contains($r74wPanel, I18n::t('admin.withdrawal.line_sent')),
        str_contains($r74wPanel, I18n::t('admin.withdrawal.notice_returned'))],
        'R74 low 15: the withdrawal whose return was received says the goods came back, refund the payment (was: "already sent — wait for the return" beside "Return: Received")');
} catch (Throwable $e) {
    $r74wFail('low 13/15', $e);
}

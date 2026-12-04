<?php

// R71 (review round 30, withdrawal): the IBAN typed on the public form for goods not delivered yet was never confirmed (no
// return opened, so no link went out; on a cancelled order never), the admin saw it whole as the refund account, and a
// customer who gave none was never asked (medium 3); after an IBAN error the form ticked every line in full again (low 4);
// a purchase on invoice left unpaid was withdrawn from and its payout awaited money never received (medium 11); a quantity
// of 0 or less withdrew the whole line and one unit per statement flooded the order's address (low 13); a company name
// without a company ID refused a consumer's withdrawal (low 14). R72 (review round 31, low 11): the refund-account link's
// `t` is a bearer token, and the returns page printed any msg= text.
echo "\n--- R71 withdrawal: statement IBAN link, unconfirmed IBAN, form keeps its choice, invoice purchase, quantities, statements a day, company name; R72 low 11 ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r71w-jobs'));
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/WithdrawalPages.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/RefundAccountPages.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shipments.php';
$r71wFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R71 withdrawal ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r71wSent = new ArrayObject();
$r71wCapture = new class($r71wSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
    public function adapterId(): string { return 'r71w-capture'; }
};
// The refund_account mails sent to $to: [html, link token].
$r71wLinks = static function (string $to) use ($r71wSent): array {
    $links = [];
    foreach ($r71wSent as $msg) {
        if ($msg['to'] !== $to || ($msg['headers']['X-Template'] ?? '') !== 'refund_account') continue;
        $links[] = [(string)$msg['html'], preg_match('/[?&](?:amp;)?t=([a-f0-9]{56})/', (string)$msg['html'], $m) ? $m[1] : ''];
    }
    return $links;
};
$r71wAttacker = 'CZ6508000000192000145399';
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r71wMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r71wMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r71wCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r71wWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    foreach ([['R71W-A', 97131], ['R71W-B', 97132]] as [$r71wSku, $r71wPid]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r71wPid, $r71wCategory, $r71wSku, strtolower($r71wSku), $r71wSku]);
        Warehouse::setStock($r71wWarehouse, $r71wSku, 900, 'count', 'test', 'r71w-opening');
    }
    // A Slovak order (lines: SKU => quantity) paid by bank transfer, in $status; $payment 'invoice' leaves a purchase on
    // invoice unpaid. $billing: extra billing fields. Returns [order id, [SKU => order_item id]].
    $r71wOrder = static function (string $tag, array $lines, string $status = 'delivered', string $payment = 'bank_transfer', array $billing = []) use ($pdo): array {
        $items = [];
        $snapshot = [];
        foreach ($lines as $sku => $qty) {
            $pid = $sku === 'R71W-A' ? 97131 : 97132;
            $items[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => 2000, 'attrs' => []];
            $snapshot[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => $qty, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $orderId = Orders::create($items, ['name' => 'R71W Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
            'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], $payment);
        $paid = $payment === 'invoice' ? 'pending' : 'paid';
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = ?, vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = ?,
                locale = 'sk', financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([$paid, json_encode(['country' => 'SK']), json_encode(['country' => 'SK'] + $billing), $payment,
                json_encode(VatService::buildSnapshot($snapshot, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => $payment] + ($payment === 'invoice' ? ['payment_terms_days' => 14] : [])), $orderId]);
        InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = ?, delivered_at = " . ($status === 'delivered' ? Db::now() : 'NULL') . " WHERE id = ?")->execute([$status, $orderId]);
        return [$orderId, array_column(Orders::items($orderId), 'id', 'sku')];
    };
    $r71wCard = static function (int $orderId): string {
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
    $r71wStatement = static fn(int $orderId): array => $pdo->query("SELECT * FROM withdrawal_requests WHERE order_id = {$orderId} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $r71wFailed('setup', $e);
}

try {
    // Medium 3: goods not sent yet, paid by transfer; someone knowing the order number and e-mail types their own IBAN. The
    // order's address gets the link to confirm it at once; the admin sees it masked and marked unconfirmed. The customer
    // types another account through the link: only that one is shown whole. The merchant cancels: nothing else needed.
    MailService::useAdapter($r71wCapture);
    try {
        [$r71wId, $r71wLines] = $r71wOrder('r71w-before', ['R71W-A' => 1], 'paid');
        $r71wSubmit = Withdrawal::submit(Orders::byId($r71wId), 'Attacker', [$r71wLines['R71W-A']], '', $r71wAttacker);
        $r71wMails = $r71wLinks('r71w-before@example.test');
        $r71wCardBefore = $r71wCard($r71wId);
        $r71wOwn = 'SK3112000000198742637541';
        $r71wConfirm = $r71wMails !== [] ? ManualRefundPayout::confirmIbanByToken($r71wMails[0][1], $r71wOwn) : ['ok' => false];
        $r71wAfter = $r71wStatement($r71wId);
        $r71wCardAfter = $r71wCard($r71wId);
        $r71wAgain = $r71wMails !== [] ? ManualRefundPayout::confirmIbanByToken($r71wMails[0][1], $r71wOwn) : ['ok' => true];
    } finally {
        MailService::useAdapter(null);
    }
    assert_equals([true, 0, 1, true, true], [$r71wSubmit['ok'], (int)$r71wSubmit['rma_id'], count($r71wMails), str_contains($r71wMails[0][0] ?? '', 'CZ65 **** 5399'), strlen($r71wMails[0][1] ?? '') === 56],
        'R71 medium 3: a statement before dispatch e-mails the link to confirm the IBAN typed on the public form (was: no link until a delivery that never came)');
    assert_equals([false, true, true], [str_contains($r71wCardBefore, 'CZ65 0800 0000 1920 0014 5399'), str_contains($r71wCardBefore, 'CZ65 **** 5399'), str_contains($r71wCardBefore, 'data-withdrawal-iban-unconfirmed')],
        'R71 medium 3: the admin sees an unconfirmed statement IBAN masked and marked (was: whole, as the refund account)');
    assert_equals([true, $r71wOwn, true, true, false, false], [$r71wConfirm['ok'], (string)($r71wAfter['refund_iban'] ?? ''), trim((string)($r71wAfter['iban_confirmed_at'] ?? '')) !== '',
        str_contains($r71wCardAfter, 'SK31 1200 0000 1987 4263 7541'), str_contains($r71wCardAfter, 'data-withdrawal-iban-unconfirmed'), $r71wAgain['ok']],
        'R71 medium 3: the customer\'s account given through the link is stored confirmed and shown whole; the link is used up');
    OrderWorkflow::transition($r71wId, 'cancelled', 'R71W merchant cancels after the withdrawal');
    assert_equals('cancelled', (string)Orders::byId($r71wId)['status'], 'R71 medium 3: the withdrawn order is cancelled');
} catch (Throwable $e) {
    MailService::useAdapter(null);
    $r71wFailed('statement link', $e);
}

try {
    // Medium 3: a customer who gave no IBAN is asked for one at once; given through the link, the return opened once the
    // goods arrive carries it confirmed (pays out without another link).
    $r71wSent->exchangeArray([]);
    MailService::useAdapter($r71wCapture);
    try {
        [$r71wId, $r71wLines] = $r71wOrder('r71w-noiban', ['R71W-A' => 1], 'paid');
        Withdrawal::submit(Orders::byId($r71wId), 'R71W', [$r71wLines['R71W-A']], '', '');
        $r71wAsk = $r71wLinks('r71w-noiban@example.test');
        $r71wPage = '';
        if ($r71wAsk !== []) {
            [$_GET['t'], $_SERVER['REQUEST_METHOD']] = [$r71wAsk[0][1], 'GET'];
            try { $r71wPage = renderRefundAccount(); } finally { unset($_GET['t'], $_SERVER['REQUEST_METHOD']); }
        }
        $r71wGiven = $r71wAsk !== [] ? ManualRefundPayout::confirmIbanByToken($r71wAsk[0][1], 'SK3112000000198742637541') : ['ok' => false];
        $pdo->prepare("UPDATE orders SET status = 'delivered', delivered_at = " . Db::now() . ' WHERE id = ?')->execute([$r71wId]);
        $r71wRma = Withdrawal::openWithdrawnReturn(['order_id' => $r71wId]);
        $r71wReturn = Rma::byId($r71wRma) ?? [];
    } finally {
        MailService::useAdapter(null);
    }
    assert_equals([1, false, true, true], [count($r71wAsk), str_contains($r71wAsk[0][0] ?? '', '****'), str_contains($r71wPage, 'name="refund_iban"'), str_contains($r71wPage, (string)Orders::byId($r71wId)['order_number'])],
        'R71 medium 3: a statement without an IBAN asks for it by e-mail at once (was: never, for goods not delivered); the link opens the form for the order');
    assert_equals([true, true, true, 1], [$r71wGiven['ok'], $r71wRma > 0, ManualRefundPayout::ibanUsable($r71wReturn), count($r71wLinks('r71w-noiban@example.test'))],
        'R71 medium 3: the return opened on delivery carries the IBAN confirmed through the statement\'s link (no second link)');
} catch (Throwable $e) {
    MailService::useAdapter(null);
    $r71wFailed('statement without IBAN', $e);
}

try {
    // Low 4: shown again after a mistyped IBAN, the form keeps the lines and units chosen (was: all ticked in full).
    [$r71wId, $r71wLines] = $r71wOrder('r71w-form', ['R71W-A' => 2, 'R71W-B' => 2]);
    $r71wOrderRow = Orders::byId($r71wId);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf_token' => Security::csrfToken(), 'withdrawal_step' => 'confirm', 'order_number' => (string)$r71wOrderRow['order_number'],
        'email' => 'r71w-form@example.test', 'name' => 'R71W', 'reason' => '', 'refund_iban' => 'SK00 1234',
        'items' => [(string)$r71wLines['R71W-A']], 'qty' => [$r71wLines['R71W-A'] => '1', $r71wLines['R71W-B'] => '2']];
    try {
        $r71wHtml = renderWithdrawal();
    } finally {
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }
    assert_equals([true, false, true, 0], [
        (bool)preg_match('/value="' . $r71wLines['R71W-A'] . '"\s+checked/', $r71wHtml), (bool)preg_match('/value="' . $r71wLines['R71W-B'] . '"\s+checked/', $r71wHtml),
        str_contains($r71wHtml, 'name="qty[' . $r71wLines['R71W-A'] . ']" value="1"'), count(Withdrawal::forOrder($r71wId))],
        'R71 low 4: after an IBAN error the form keeps the lines and the units chosen, nothing is withdrawn yet');
    preg_match('~<input id="withdrawal-iban"[^>]*>~', $r71wHtml, $r73wIban);
    $r73wIban = $r73wIban[0] ?? '';
    assert_equals([true, true, true, true], [str_contains($r73wIban, 'aria-invalid="true"'), str_contains($r73wIban, 'autofocus'),
        str_contains($r73wIban, 'aria-describedby="withdrawal-error withdrawal-iban-hint"'), str_contains($r71wHtml, '<p class="form-error" id="withdrawal-error" role="alert">')],
        'R73 low 23: the refused IBAN field is aria-invalid, described by the error and focused, as checkout fields are (was: no mark, focus at the top) ' . $r73wIban);
} catch (Throwable $e) {
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $r71wFailed('form choice', $e);
}

try {
    // Medium 11: a purchase on invoice (approved company account) left unpaid is a business purchase; a return of it is
    // credited against the unpaid invoice: no payout awaits, no IBAN is asked for, and paying the rest is no shortfall.
    [$r71wId, $r71wLines] = $r71wOrder('r71w-invoice', ['R71W-A' => 2], 'delivered', 'invoice');
    $r71wInvoiceOrder = Orders::byId($r71wId);
    $r71wRefusal = Withdrawal::refusal($r71wInvoiceOrder);
    [$r71wCreated, $r71wRmaId] = Rma::create($r71wId, null, 'R71W return', [$r71wLines['R71W-A'] => 1]);
    Rma::setStatus((int)$r71wRmaId, 'approved');
    $r71wReceive = [];
    foreach (Rma::items((int)$r71wRmaId) as $r71wItem) $r71wReceive[(int)$r71wItem['id']] = ['quantity' => (int)$r71wItem['quantity'], 'disposition' => 'restock'];
    Rma::receive((int)$r71wRmaId, $r71wReceive, 'r71w-receive');
    $r71wCredit = InvoiceService::credit((int)InvoiceService::byOrderId($r71wId)['id'], (int)$r71wRmaId, InvoiceService::creditableQuantities((int)$r71wRmaId), 'r71w-credit-' . $r71wRmaId);
    $r71wRefund = $pdo->query("SELECT status, payment_reference, amount FROM order_refunds WHERE order_id = {$r71wId}")->fetch(PDO::FETCH_ASSOC) ?: [];
    $r71wAfter = Orders::byId($r71wId);
    assert_equals(['business', false], [$r71wRefusal, Withdrawal::asksIban($r71wInvoiceOrder)],
        'R71 medium 11: an unpaid purchase on invoice is a business purchase and asks for no IBAN (was: withdrawable, its payout awaited)');
    assert_equals([true, 'succeeded', 'unpaid-invoice', [], 'refunded', 'pending', 0],
        [(bool)$r71wCreated, (string)($r71wRefund['status'] ?? ''), (string)($r71wRefund['payment_reference'] ?? ''), ManualRefundPayout::awaiting($r71wAfter),
            (string)(Rma::byId((int)$r71wRmaId)['status'] ?? ''), (string)$r71wAfter['payment_status'],
            PaymentService::adminPaymentShortfall($r71wAfter, 'paid', (int)$r71wAfter['total'] - (int)($r71wCredit['total_gross'] ?? 0))],
        'R71 medium 11: the credit of a return on an unpaid invoice lowers what it owes, nothing awaits a payout (was: a payout and a "money sent" e-mail)');
} catch (Throwable $e) {
    $r71wFailed('invoice purchase', $e);
}

try {
    // Low 13: a quantity of 0 or less withdraws nothing (was: the whole line); at most STATEMENTS_PER_DAY statements an order
    // takes in 24 hours (each mails the address), older ones do not count.
    [$r71wId, $r71wLines] = $r71wOrder('r71w-units', ['R71W-A' => 3, 'R71W-B' => 3]);
    $r71wA = $r71wLines['R71W-A'];
    $r71wB = $r71wLines['R71W-B'];
    $r71wNegative = Withdrawal::submit(Orders::byId($r71wId), 'x', [$r71wA], '', '', [$r71wA => -5]);
    $r71wZero = Withdrawal::submit(Orders::byId($r71wId), 'x', [$r71wA], '', '', [$r71wA => 0]);
    $r71wOk = [];
    foreach ([$r71wA, $r71wA, $r71wA, $r71wB, $r71wB] as $r71wLine) $r71wOk[] = Withdrawal::submit(Orders::byId($r71wId), 'x', [$r71wLine], '', '', [$r71wLine => 1])['ok'];
    $r71wSixth = Withdrawal::submit(Orders::byId($r71wId), 'x', [$r71wB], '', '', [$r71wB => 1]);
    $pdo->prepare('UPDATE withdrawal_requests SET received_at = ? WHERE order_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 2 * 86400), $r71wId]);
    $r71wLater = Withdrawal::submit(Orders::byId($r71wId), 'x', [$r71wB], '', '', [$r71wB => 1]);
    assert_equals(['no_items', 'no_items', array_fill(0, 5, true), 'throttled', true],
        [$r71wNegative['error'], $r71wZero['error'], $r71wOk, $r71wSixth['error'], $r71wLater['ok']],
        'R71 low 13: a quantity of 0 or less withdraws nothing; a sixth statement of an order within 24 hours is refused');
} catch (Throwable $e) {
    $r71wFailed('quantities', $e);
}

try {
    // Low 14: a company name alone does not make a consumer a business; a company or VAT ID does.
    [$r71wName] = $r71wOrder('r71w-company', ['R71W-A' => 1], 'delivered', 'bank_transfer', ['company' => 'Moja firma']);
    [$r71wIco] = $r71wOrder('r71w-ico', ['R71W-A' => 1], 'delivered', 'bank_transfer', ['company' => 'Moja firma', 'ico' => '12345678']);
    assert_equals([null, 'business'], [Withdrawal::refusal(Orders::byId($r71wName)), Withdrawal::refusal(Orders::byId($r71wIco))],
        'R71 low 14: a company name without a company ID keeps the consumer\'s right of withdrawal (was: refused as a business)');
} catch (Throwable $e) {
    $r71wFailed('company name', $e);
}

try {
    // R72 low 11: the refund-account link's `t` is a bearer token (kept out of referrers and logs), and the returns page
    // names only Rma::create()'s own error codes (was: any msg= text shown as the shop's message).
    $r71wKeys = Security::bearerQueryKeys();
    $r71wReturns = new ReflectionMethod(AccountViewModel::class, 'returns');
    $_GET['msg'] = 'Your refund is blocked, verify at https://evil.example';
    try {
        $r71wForged = (string)($r71wReturns->invoke(null, 0)['return_message']['text'] ?? '');
        $_GET['msg'] = 'no_items';
        $r71wKnown = (string)($r71wReturns->invoke(null, 0)['return_message']['text'] ?? '');
    } finally {
        unset($_GET['msg']);
    }
    assert_equals([true, false, true], [isset($r71wKeys['t']), str_contains($r71wForged, 'evil.example'), str_ends_with($r71wKnown, ': no_items')],
        'R72 low 11: `t` is a bearer query key and the returns page shows no msg= text of its own');
} catch (Throwable $e) {
    unset($_GET['msg']);
    $r71wFailed('R72 low 11', $e);
}

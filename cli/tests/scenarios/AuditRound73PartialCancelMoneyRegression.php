<?php
$pdo ??= test_commerce_fixture();

// R73 (review round 31, medium 2, 3 and 4, low 14): the money of an order whose first parcel shipped and whose rest was
// cancelled before payment ("part shipped, rest cancelled"). The company that paid the invoice's original total got its
// overpayment back as a second credit note (documents, VAT and revenue too low, the payment "partially refunded"); a
// return of the shipped part awaited a payout of money never received and the order still owed it all; returns credited
// on an unpaid invoice held the B2B credit limit; "Transfer received" in Awaiting payments flagged the money owed for a
// manual refund. One notion decides: PaymentService::owedAfterCancel() (what the shipped part still owes, less the
// returns credited on it) and PaymentService::paymentAwaited() (its money has not come in).
echo "\n--- Audit round 73: part shipped, rest cancelled (overpayment, returns on the unpaid invoice, credit limit, transfer received) ---\n";

Bootstrap::initStoreContext('/', '', 'default');
// Literals (PaymentService::OVERPAYMENT_REFUND), so that old code fails each check, not the first.
$r73mFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 part-cancel money {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r73mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r73m-wh', 'R73M', -73, 0)");
    $r73mWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r73m-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (98731, 'default', {$r73mCategory}, 'R73M-A', 'r73m-a', 'simple', 'R73M A', 4000, 'eur', 100, 'active', 'deny'),
        (98732, 'default', {$r73mCategory}, 'R73M-B', 'r73m-b', 'simple', 'R73M B', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r73mWh, 'R73M-A', 100, 'count', 'test', 'r73m-opening-a');
    Warehouse::setStock($r73mWh, 'R73M-B', 100, 'count', 'test', 'r73m-opening-b');

    // A company of its own per case (its credit exposure is that case's alone) and its member.
    $r73mCompany = static function (string $code) use ($pdo): array {
        $pdo->prepare("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
            VALUES ('default', ?, ?, 'approved', 100000, 14, 1, 1)")->execute([$code, $code . ' s.r.o.']);
        $company = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', ?, '!test!', 'R73M Member', ?, 'active')")
            ->execute([$code . '@example.test', $company]);
        return [$company, (int)$pdo->lastInsertId()];
    };
    $r73mLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
    // A x2 (80 €) and B x2 (60 €) on invoice of the member: accepted, unpaid, its invoice issued (140 €).
    $r73mOrder = static function (int $member, string $email) use ($pdo, $r73mLine): int {
        $orderId = Orders::create([$r73mLine(98731, 'R73M-A', 2, 4000), $r73mLine(98732, 'R73M-B', 2, 3000)],
            ['name' => 'R73M', 'email' => $email, 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        // Its financial snapshot, as checkout freezes it (a credit note is computed from it).
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty,
            'total' => $price * $qty, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur',
            'price_formatted' => '', 'total_formatted' => ''];
        $vatItems = Cart::applyVat(['items' => [$vatLine(98731, 'R73M-A', 2, 4000), $vatLine(98732, 'R73M-B', 2, 3000)], 'subtotal' => 14000, 'currency' => 'eur'], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
        $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = 'invoice', payment_method_snapshot = ?, customer_id = ?, vat_scenario = 'domestic', financial_snapshot = ? WHERE id = ?")
            ->execute([json_encode(['code' => 'invoice', 'service_type' => 'invoice', 'payment_terms_days' => 14]), $member,
                json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $orderId]);
        assert_equals(14000, (int)$snapshot['totals']['gross'], 'R73 part-cancel money: the order snapshot is 140 € gross');
        assert_true(InvoiceService::issue($orderId) !== null, 'R73 part-cancel money: the invoice of an accepted purchase on invoice is issued');
        return $orderId;
    };
    $r73mShipACancelRest = static function (int $orderId) use ($r73mWh): void {
        $item = Orders::items($orderId)[0];
        $parcel = Fulfillment::createShipment($orderId, $r73mWh, [['order_item_id' => (int)$item['id'], 'sku' => (string)$item['sku'], 'quantity' => 2]], 'r73m-parcel-' . $orderId);
        Fulfillment::ship($parcel, 'gls', 'R73M-' . $orderId);
        OrderWorkflow::transition($orderId, 'cancelled', 'R73M rest out of stock');
    };
    // Return these [item index => units] through an RMA, receive them and issue their credit note.
    $r73mReturn = static function (int $orderId, array $byIndex): array {
        $items = Orders::items($orderId);
        $units = [];
        foreach ($byIndex as $index => $quantity) $units[(int)$items[$index]['id']] = $quantity;
        [$ok, $rma, $error] = Rma::create($orderId, null, 'return', $units);
        assert_true($ok, 'R73 part-cancel money: the return is opened (' . (string)$error . ')');
        Rma::setStatus((int)$rma, 'approved');
        $decisions = [];
        foreach (Rma::items((int)$rma) as $item) $decisions[(int)$item['id']] = ['quantity' => (int)$item['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rma, $decisions, 'r73m-receive-' . $rma);
        $credit = InvoiceService::credit((int)InvoiceService::byOrderId($orderId)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'r73m-credit-' . $rma, false, false);
        return [(int)$rma, -(int)$credit['total_gross']];
    };
    $r73mLedger = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['status'], (int)$row['amount']],
        $pdo->query('SELECT status, amount FROM payment_transactions WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r73mItemRefunds = static fn(int $orderId): array => array_map(static fn(array $row): array => [(int)$row['amount'], (string)$row['status'], (string)$row['payment_reference']],
        $pdo->query('SELECT amount, status, payment_reference FROM order_refunds WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r73mCreditNotes = static fn(int $orderId): int => (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE order_id = {$orderId} AND type = 'credit_note'")->fetchColumn();
    $r73mRevenue = static fn(): int => (int)Orders::stats()['revenue'];

} catch (Throwable $e) {
    $r73mFail('setup', $e);
}

try {
    // --- Medium 2: the company pays the invoice's original 140 €, the 60 € above the 80 € owed goes back ------------------
    [, $r73mOverMember] = $r73mCompany('r73m-over');
    $r73mOver = $r73mOrder($r73mOverMember, 'r73m-over@example.test');
    $r73mShipACancelRest($r73mOver);
    $r73mRevenueBefore = $r73mRevenue();
    $r73mFlagged = PaymentService::recordAdminPayment(Orders::byId($r73mOver), 'paid', 14000, 'paid the original invoice', 'r73m-admin');
    assert_equals([true, [['cancelled_unpaid', 6000], ['paid', 14000], ['refund_manual_required', 6000]], 14000],
        [$r73mFlagged, $r73mLedger($r73mOver), PaymentService::refundableBalance($r73mOver)],
        'R73 medium 2: 140 € received for 80 € owed: 60 € flagged back and all the money received is refundable (was: 80 €, the received 140 € less nothing)');
    $r73mNotes = $r73mCreditNotes($r73mOver);
    PaymentService::completeManualRefund($r73mOver, 6000, 'r73m-admin', 'overpayment sent back');
    $r73mBack = Orders::byId($r73mOver);
    $r73mLast = $pdo->query("SELECT status, amount, idempotency_key FROM payment_transactions WHERE order_id = {$r73mOver} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_equals(['paid', 8000, 0, 0, 'refund_succeeded', 6000, true],
        [(string)$r73mBack['payment_status'], PaymentService::refundableBalance($r73mOver), PaymentService::refundedAmount($r73mOver), $r73mCreditNotes($r73mOver) - $r73mNotes,
            (string)$r73mLast['status'], (int)$r73mLast['amount'], str_starts_with((string)$r73mLast['idempotency_key'], 'overpayment_refund_')],
        'R73 medium 2: paying the 60 € overpayment back issues no credit note and keeps the payment paid with the 80 € of the shipped goods refundable (was: a second credit note of 60 €, "partially refunded", 20 € refundable)');
    assert_equals(8000, $r73mRevenue() - $r73mRevenueBefore,
        'R73 medium 2: the shop keeps 80 € of revenue for the shipped goods (was: 20 €, the overpayment taken off as a refund)');
    assert_equals([], InvoiceService::uncreditedBookedRefunds($pdo, $r73mOver),
        'R73 medium 2: the overpayment paid back is no booked refund awaiting its credit note');
    PaymentService::completeManualRefund($r73mOver, 3000, 'r73m-admin', 'one A returned by hand');
    assert_equals(['partially_refunded', 5000, 1],
        [(string)Orders::byId($r73mOver)['payment_status'], PaymentService::refundableBalance($r73mOver), $r73mCreditNotes($r73mOver) - $r73mNotes],
        'R73 medium 2: a refund of the goods after it is credited and moves the payment as before');
} catch (Throwable $e) {
    $r73mFail('medium 2', $e);
}

try {
    // --- Medium 3 and 4: the shipped part comes back while its invoice is unpaid ---------------------------------------
    [$r73mBackCompany, $r73mBackMember] = $r73mCompany('r73m-back');
    $r73mUnpaid = $r73mOrder($r73mBackMember, 'r73m-back@example.test');
    $r73mShipACancelRest($r73mUnpaid);
    assert_equals([8000, false, true, 8000],
        [PaymentService::owedAfterCancel(Orders::byId($r73mUnpaid)), ManualRefundPayout::paysOutMoney(Orders::byId($r73mUnpaid)),
            OrderWorkflow::isUnpaidInvoicePurchase(Orders::byId($r73mUnpaid)), Customers::companyOpenTotal($r73mBackCompany)],
        'R73 medium 3: the shipped part of an order cancelled before payment is an unpaid invoice: a return of it pays nothing out, asks no IBAN (was: a payout awaited)');
    [, $r73mCredited] = $r73mReturn($r73mUnpaid, [0 => 2]);
    assert_equals([8000, [[8000, 'succeeded', ManualRefundPayout::RECEIVABLE_REFERENCE]], 0, 0],
        [$r73mCredited, $r73mItemRefunds($r73mUnpaid), PaymentService::owedAfterCancel(Orders::byId($r73mUnpaid)), Customers::companyOpenTotal($r73mBackCompany)],
        'R73 medium 3 and 4: the return of the shipped goods is set against the unpaid invoice: nothing owed, nothing held against the credit limit (was: an 80 € payout pending, 80 € still owed and held)');

    [$r73mFullCompany, $r73mFullMember] = $r73mCompany('r73m-full');
    $r73mDelivered = $r73mOrder($r73mFullMember, 'r73m-full@example.test');
    OrderWorkflow::transition($r73mDelivered, 'shipped', 'R73M shipped');
    OrderWorkflow::transition($r73mDelivered, 'delivered', 'R73M delivered');
    $r73mReturn($r73mDelivered, [0 => 1]);
    assert_equals(10000, Customers::companyOpenTotal($r73mFullCompany),
        'R73 medium 4: one A of a delivered, unpaid order on invoice returned and credited: 100 € held against the limit, not 140 €');
    $r73mReturn($r73mDelivered, [0 => 1, 1 => 2]);
    assert_equals(['delivered', 'pending', 0], [(string)Orders::byId($r73mDelivered)['status'], (string)Orders::byId($r73mDelivered)['payment_status'], Customers::companyOpenTotal($r73mFullCompany)],
        'R73 medium 4: every line returned and credited on the unpaid invoice: nothing held against the credit limit (was: 140 € for good, the next order on invoice refused)');
} catch (Throwable $e) {
    $r73mFail('medium 3 and 4', $e);
}

foreach (['cod', 'bank_transfer'] as $r73mMethod) {
    try {
        // --- Capability review 789: the same for cash on delivery and a bank transfer: the IBAN ask agrees with the credit ---
        [, $r73mMethodMember] = $r73mCompany('r73m-' . $r73mMethod);
        $r73mByMethod = $r73mOrder($r73mMethodMember, 'r73m-' . $r73mMethod . '@example.test');
        $pdo->prepare('UPDATE orders SET payment_method = ?, payment_method_snapshot = ? WHERE id = ?')
            ->execute([$r73mMethod, json_encode(['code' => $r73mMethod, 'service_type' => $r73mMethod]), $r73mByMethod]);
        $r73mShipACancelRest($r73mByMethod);
        $r73mItems = Orders::items($r73mByMethod);
        [$r73mOk, , $r73mError] = Rma::create($r73mByMethod, null, 'return', [(int)$r73mItems[0]['id'] => 1], '');
        assert_equals([8000, false, true, null], [PaymentService::owedAfterCancel(Orders::byId($r73mByMethod)),
            ManualRefundPayout::paysOutMoney(Orders::byId($r73mByMethod)), $r73mOk, $r73mError],
            "R73 capability 789 ({$r73mMethod}): the shipped part owed 80 €: a return asks no IBAN (was: iban_required, while the credit note sets it against the debt)");
        $r73mRma = (int)$pdo->query("SELECT id FROM rma_requests WHERE order_id = {$r73mByMethod} ORDER BY id DESC LIMIT 1")->fetchColumn();
        Rma::setStatus($r73mRma, 'approved');
        $r73mDecisions = [];
        foreach (Rma::items($r73mRma) as $r73mRi) $r73mDecisions[(int)$r73mRi['id']] = ['quantity' => (int)$r73mRi['quantity'], 'disposition' => 'restock'];
        Rma::receive($r73mRma, $r73mDecisions, 'r73m-receive-' . $r73mRma);
        InvoiceService::credit((int)InvoiceService::byOrderId($r73mByMethod)['id'], $r73mRma, InvoiceService::creditableQuantities($r73mRma), 'r73m-credit-' . $r73mRma, false, false);
        assert_equals([[[4000, 'succeeded', 'unpaid-invoice']], 4000, false],
            [$r73mItemRefunds($r73mByMethod), PaymentService::owedAfterCancel(Orders::byId($r73mByMethod)), ManualRefundPayout::paysOutMoney(Orders::byId($r73mByMethod))],
            "R73 capability 789 ({$r73mMethod}): the 40 € return is set against the debt (40 € still owed, no payout, still no IBAN asked)");
    } catch (Throwable $e) {
        $r73mFail('capability 789 ' . $r73mMethod, $e);
    }
}

try {
    // --- Low 14: "Transfer received" in Awaiting payments ---------------------------------------------------------------
    [, $r73mTransferMember] = $r73mCompany('r73m-transfer');
    $r73mTransfer = $r73mOrder($r73mTransferMember, 'r73m-transfer@example.test');
    $r73mShipACancelRest($r73mTransfer);
    $r73mListed = array_values(array_filter(OfflinePaymentQueue::awaiting(), static fn(array $row): bool => (int)$row['id'] === $r73mTransfer));
    assert_equals([1, 8000], [count($r73mListed), (int)($r73mListed[0]['amount_due'] ?? 0)],
        'R73 low 14: Awaiting payments lists the shipped part still owed, with the 80 € it owes (was: not listed)');
    assert_equals(true, OfflinePaymentQueue::confirm($r73mTransfer, 'r73m-admin', 'statement'), 'R73 low 14: the transfer is confirmed');
    assert_equals([['cancelled_unpaid', 6000], ['paid', 8000]], $r73mLedger($r73mTransfer),
        'R73 low 14: the transfer pays the 80 € owed; nothing is flagged for a manual refund (was: 140 € recorded, 80 € flagged, two critical incidents)');
    assert_equals([false, [['cancelled_unpaid', 6000], ['paid', 8000]], []],
        [OfflinePaymentQueue::confirm($r73mTransfer, 'r73m-admin', 'again'), $r73mLedger($r73mTransfer),
            array_values(array_filter(OfflinePaymentQueue::awaiting(), static fn(array $row): bool => (int)$row['id'] === $r73mTransfer))],
        'R73 low 14: a second confirmation records nothing and the order leaves Awaiting payments');
} catch (Throwable $e) {
    $r73mFail('low 14', $e);
}

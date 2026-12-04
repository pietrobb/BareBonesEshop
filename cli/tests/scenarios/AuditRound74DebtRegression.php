<?php
$pdo ??= test_commerce_fixture();

// R74 (review round 32, medium 2, 3 and 4): what an order owes is one function over the ledger (PaymentService::debt():
// what it charges less the returns credited against it), decided under the order lock. Two admins recording the payment
// of a part-shipped order flagged 6000 for a refund the shop never received (the owed amount read before the lock, the
// transition's result ignored); cash on delivery collected at the door before the rest was cancelled was never booked and
// a return was set against that paid "debt" (and a second parcel's COD was booked net of the credit, 7000 for 11000); an
// order not cancelled whose return was credited on its unpaid invoice was listed, confirmed and overpaid at its total.
echo "\n--- Audit round 74: the debt of an order (payment race, cash on delivery collected, credited unpaid invoice) ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r74dFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R74 debt {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r74dCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r74d-wh', 'R74D', -74, 0)");
    $r74dWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r74d-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (97441, 'default', {$r74dCategory}, 'R74D-A', 'r74d-a', 'simple', 'R74D A', 4000, 'eur', 100, 'active', 'deny'),
        (97442, 'default', {$r74dCategory}, 'R74D-B', 'r74d-b', 'simple', 'R74D B', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r74dWh, 'R74D-A', 100, 'count', 'test', 'r74d-opening-a');
    Warehouse::setStock($r74dWh, 'R74D-B', 100, 'count', 'test', 'r74d-opening-b');

    $r74dCompany = static function (string $code) use ($pdo): int {
        $pdo->prepare("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
            VALUES ('default', ?, ?, 'approved', 100000, 14, 1, 1)")->execute([$code, $code . ' s.r.o.']);
        $company = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', ?, '!test!', 'R74D Member', ?, 'active')")
            ->execute([$code . '@example.test', $company]);
        return (int)$pdo->lastInsertId();
    };
    $r74dLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
    // A x2 (80 €) and B x2 (60 €), accepted and unpaid, its invoice issued (140 €); on invoice, or by cash on delivery.
    $r74dOrder = static function (string $code, string $method = 'invoice') use ($pdo, $r74dLine, $r74dCompany): int {
        $member = $r74dCompany($code);
        $orderId = Orders::create([$r74dLine(97441, 'R74D-A', 2, 4000), $r74dLine(97442, 'R74D-B', 2, 3000)],
            ['name' => 'R74D', 'email' => $code . '@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty,
            'total' => $price * $qty, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur',
            'price_formatted' => '', 'total_formatted' => ''];
        $vatItems = Cart::applyVat(['items' => [$vatLine(97441, 'R74D-A', 2, 4000), $vatLine(97442, 'R74D-B', 2, 3000)], 'subtotal' => 14000, 'currency' => 'eur'], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
        $payment = $method === 'invoice' ? ['code' => 'invoice', 'service_type' => 'invoice', 'payment_terms_days' => 14] : ['code' => $method, 'service_type' => $method];
        $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = ?, payment_method_snapshot = ?, customer_id = ?, vat_scenario = 'domestic', financial_snapshot = ? WHERE id = ?")
            ->execute([$method, json_encode($payment), $member, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $orderId]);
        assert_true(InvoiceService::issue($orderId) !== null, 'R74 debt: the invoice of the accepted order is issued');
        return $orderId;
    };
    // Ship [item index => units] in one parcel carrying $cod cash on delivery; returns the shipment id.
    $r74dShip = static function (int $orderId, array $byIndex, ?int $cod = null) use ($pdo, $r74dWh): int {
        $items = Orders::items($orderId);
        $lines = [];
        foreach ($byIndex as $index => $quantity) $lines[] = ['order_item_id' => (int)$items[$index]['id'], 'sku' => (string)$items[$index]['sku'], 'quantity' => $quantity];
        $parcel = Fulfillment::createShipment($orderId, $r74dWh, $lines, 'r74d-parcel-' . $orderId . '-' . implode('-', array_keys($byIndex)));
        Fulfillment::ship($parcel, 'gls', 'R74D' . $orderId . 'P' . $parcel);
        if ($cod !== null) $pdo->prepare('UPDATE shipments SET cod_amount = ? WHERE id = ?')->execute([$cod, $parcel]);
        return $parcel;
    };
    $r74dDeliver = static function (int $parcel) use ($pdo): array {
        $shipment = $pdo->query("SELECT * FROM shipments WHERE id = {$parcel}")->fetch(PDO::FETCH_ASSOC);
        return (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))
            ->invoke(null, $shipment, 'gls', (string)$shipment['tracking_number'], 'delivered', 'r74d-delivered-' . $parcel);
    };
    $r74dReturn = static function (int $orderId, array $byIndex, string $iban = ''): int {
        $items = Orders::items($orderId);
        $units = [];
        foreach ($byIndex as $index => $quantity) $units[(int)$items[$index]['id']] = $quantity;
        [$ok, $rma, $error] = Rma::create($orderId, null, 'return', $units, $iban);
        assert_true($ok, 'R74 debt: the return is opened (' . (string)$error . ')');
        Rma::setStatus((int)$rma, 'approved');
        $decisions = [];
        foreach (Rma::items((int)$rma) as $item) $decisions[(int)$item['id']] = ['quantity' => (int)$item['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rma, $decisions, 'r74d-receive-' . $rma);
        $credit = InvoiceService::credit((int)InvoiceService::byOrderId($orderId)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'r74d-credit-' . $rma, false, false);
        return -(int)$credit['total_gross'];
    };
    $r74dLedger = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['status'], (int)$row['amount']],
        $pdo->query('SELECT status, amount FROM payment_transactions WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r74dItemRefunds = static fn(int $orderId): array => array_map(static fn(array $row): array => [(int)$row['amount'], (string)$row['status'], (string)$row['payment_reference']],
        $pdo->query('SELECT amount, status, payment_reference FROM order_refunds WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r74dCreditNotes = static fn(int $orderId): int => (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE order_id = {$orderId} AND type = 'credit_note'")->fetchColumn();
} catch (Throwable $e) {
    $r74dFail('setup', $e);
}

try {
    // --- Medium 2: the second admin's record, from the page read before the first one's commit, records nothing --------
    $r74dRace = $r74dOrder('r74d-race');
    $r74dShip($r74dRace, [0 => 2]);
    OrderWorkflow::transition($r74dRace, 'cancelled', 'R74D rest out of stock');
    $r74dStale = Orders::byId($r74dRace);
    assert_equals(false, PaymentService::recordAdminPayment(Orders::byId($r74dRace), 'paid', 8000, 'admin 1: the 80 € owed', 'r74d-admin-1'),
        'R74 medium 2: the first admin records the 80 € the shipped part owes');
    $r74dSecond = PaymentService::recordAdminPayment($r74dStale, 'paid', 14000, 'admin 2: the original invoice', 'r74d-admin-2');
    assert_equals([false, [['cancelled_unpaid', 6000], ['paid', 8000]], 8000],
        [$r74dSecond, $r74dLedger($r74dRace), PaymentService::refundableBalance($r74dRace)],
        'R74 medium 2: the second admin\'s payment, its order read before the first commit, records nothing and flags nothing (was: 6000 flagged for a refund of money never received, 14000 refundable)');
} catch (Throwable $e) {
    $r74dFail('medium 2', $e);
}

try {
    // --- Medium 3: cash on delivery, the shipped parcel delivered (paid at the door) before the rest is cancelled --------
    $r74dCodBefore = $r74dOrder('r74d-cod-before', 'cod');
    $r74dParcel = $r74dShip($r74dCodBefore, [0 => 2], 8000);
    $r74dDeliver($r74dParcel);
    OrderWorkflow::transition($r74dCodBefore, 'cancelled', 'R74D rest out of stock');
    $r74dAfter = Orders::byId($r74dCodBefore);
    assert_equals([[['cancelled_unpaid', 6000], ['paid', 8000]], 'paid', true, false],
        [$r74dLedger($r74dCodBefore), (string)$r74dAfter['payment_status'], ManualRefundPayout::paysOutMoney($r74dAfter), ManualRefundPayout::creditLowersDebt($r74dAfter)],
        'R74 medium 3: the 80 € the carrier collected before the cancellation is booked by it; a return of those goods is paid out (was: the payment stayed cancelled, 80 € "owed", the return set against it, no IBAN asked)');
    $r74dClosure = InvoiceService::creditClosure($r74dCodBefore);
    assert_equals(6000, -(int)($r74dClosure['total_gross'] ?? 0),
        'R74 medium 3: the rest never charged is credited although the shipped part is already paid (its closing credit note)');
    assert_equals([false, [['cancelled_unpaid', 6000], ['paid', 8000]]],
        [PaymentService::recordAdminPayment(Orders::byId($r74dCodBefore), 'paid', 8000, 'carrier remittance', 'r74d-admin'), $r74dLedger($r74dCodBefore)],
        'R74 medium 3: the carrier\'s remittance recorded afterwards is the same money: nothing flagged (was: money on a cancelled order, two critical incidents)');

    // Two parcels: the first (A x2, 80 €) delivered and paid at the door, the second (B x1, 30 €) on its way; the rest cancelled.
    $r74dTwo = $r74dOrder('r74d-cod-two', 'cod');
    $r74dFirst = $r74dShip($r74dTwo, [0 => 2], 8000);
    $r74dSecondParcel = $r74dShip($r74dTwo, [1 => 1], 3000);
    $r74dDeliver($r74dFirst);
    OrderWorkflow::transition($r74dTwo, 'cancelled', 'R74D rest out of stock');
    assert_equals([true, false], [ManualRefundPayout::paysOutMoney(Orders::byId($r74dTwo)), ManualRefundPayout::creditLowersDebt(Orders::byId($r74dTwo))],
        'R74 medium 3: a parcel\'s cash collected: the return of its goods asks an IBAN and is paid out (was: set against the 110 € still "owed")');
    assert_equals([3000, 3000, true], [PaymentService::owedAfterCancel(Orders::byId($r74dTwo)), PaymentService::debt(Orders::byId($r74dTwo)),
        PaymentService::paymentAwaited(Orders::byId($r74dTwo))],
        'R74 capability 799: it owes the 30 € on the way, the 80 € paid at the door is not in its debt (was: 110 €)');
    assert_equals(4000, $r74dReturn($r74dTwo, [0 => 1], 'SK6807200002891987426353'), 'R74 medium 3: one A returned and credited');
    assert_equals([[4000, 'pending', '']], $r74dItemRefunds($r74dTwo),
        'R74 medium 3: its 40 € await a payout (was: set against the unpaid invoice, the customer never paid back)');
    $r74dDeliver($r74dSecondParcel);
    assert_equals([['cancelled_unpaid', 3000], ['paid', 11000]], $r74dLedger($r74dTwo),
        'R74 medium 3: the last parcel delivered books what both parcels collected, 110 € as the carrier remits (was: 70 €, net of the credit)');

    // The same two parcels, the admin records the 30 € still owed while the second is on its way.
    $r74dTwoAdmin = $r74dOrder('r74d-cod-two-admin', 'cod');
    $r74dTwoAdminFirst = $r74dShip($r74dTwoAdmin, [0 => 2], 8000);
    $r74dTwoAdminLast = $r74dShip($r74dTwoAdmin, [1 => 1], 3000);
    $r74dDeliver($r74dTwoAdminFirst);
    OrderWorkflow::transition($r74dTwoAdmin, 'cancelled', 'R74D rest out of stock');
    // R74 (capability review 801): the amount is all the money received, the 80 € the carrier remits included.
    assert_equals([0, 8000], [PaymentService::adminPaymentShortfall(Orders::byId($r74dTwoAdmin), 'paid', 11000), PaymentService::adminPaymentShortfall(Orders::byId($r74dTwoAdmin), 'paid', 3000)],
        'R74 capability 801: 110 € (80 € at the door, 30 € by transfer) pays it; 30 € alone leaves the 80 € at the door unreceived');
    assert_equals(false, PaymentService::recordAdminPayment(Orders::byId($r74dTwoAdmin), 'paid', 11000, 'the 80 € remitted and 30 € by transfer', 'r74d-admin'),
        'R74 capability 799: the 110 € recorded flags nothing');
    $r74dDeliver($r74dTwoAdminLast);
    assert_equals([[['cancelled_unpaid', 3000], ['paid', 11000]], 0, 'paid'],
        [$r74dLedger($r74dTwoAdmin), PaymentService::owedAfterCancel(Orders::byId($r74dTwoAdmin)), (string)Orders::byId($r74dTwoAdmin)['payment_status']],
        'R74 capability 799: the ledger holds the 80 € paid at the door with the 30 € once, the last delivery books nothing more');

    // R74 (capability review 800/801): the carrier's remittance of the first parcel's 80 € recorded by hand while the second is
    // on its way is the cash collected at the door: it pays none of what is still owed. Refused, nothing booked or flagged.
    $r74dRefused = static function (int $orderId, int $amount): bool {
        try {
            PaymentService::recordAdminPayment(Orders::byId($orderId), 'paid', $amount, 'carrier remittance parcel 1', 'r74d-admin');
            return false;
        } catch (InvalidArgumentException) {
            return true;
        }
    };
    $r74dRemit = $r74dOrder('r74d-cod-two-remit', 'cod');
    $r74dRemitFirst = $r74dShip($r74dRemit, [0 => 2], 8000);
    $r74dShip($r74dRemit, [1 => 1], 3000);
    $r74dDeliver($r74dRemitFirst);
    OrderWorkflow::transition($r74dRemit, 'cancelled', 'R74D rest out of stock');
    assert_equals([3000, true, [['cancelled_unpaid', 3000]], 3000, 0],
        [PaymentService::adminPaymentShortfall(Orders::byId($r74dRemit), 'paid', 8000), $r74dRefused($r74dRemit, 8000), $r74dLedger($r74dRemit),
            PaymentService::owedAfterCancel(Orders::byId($r74dRemit)), PaymentService::adminPaymentExcess(Orders::byId($r74dRemit), 'paid', 8000)],
        'R74 capability 801: the 80 € remittance of a cancelled order is 30 € short of the 110 € it charges: refused, it still owes the 30 € on the way (was: 110 € booked; 800: 160 € and 50 € flagged)');
    $r74dRemitOpen = $r74dOrder('r74d-cod-open-remit', 'cod');
    $r74dRemitOpenFirst = $r74dShip($r74dRemitOpen, [0 => 2], 8000);
    $r74dShip($r74dRemitOpen, [1 => 1], 3000);
    $r74dDeliver($r74dRemitOpenFirst);
    assert_equals([6000, true, [], 'pending', 6000, true],
        [PaymentService::adminPaymentShortfall(Orders::byId($r74dRemitOpen), 'paid', 8000), $r74dRefused($r74dRemitOpen, 8000), $r74dLedger($r74dRemitOpen),
            (string)Orders::byId($r74dRemitOpen)['payment_status'], PaymentService::debt(Orders::byId($r74dRemitOpen)), PaymentService::paymentAwaited(Orders::byId($r74dRemitOpen))],
        'R74 capability 801: on an order not cancelled the 80 € remittance pays none of the 60 € still owed: refused, the order stays awaiting payment (was: 140 € booked "paid")');
    $r74dRemitOpenLast = $r74dShip($r74dRemitOpen, [1 => 1]);
    assert_equals(3000, ShippingService::parcelCodAmount(Orders::byId($r74dRemitOpen), $r74dRemitOpenLast),
        'R74 capability 801: the rest shipped afterwards still collects its 30 € at the door (was: a prepaid label, 30 € never collected)');
    assert_equals([0, 0], [PaymentService::adminPaymentShortfall(Orders::byId($r74dRemitOpen), 'paid', 14000), PaymentService::adminPaymentExcess(Orders::byId($r74dRemitOpen), 'paid', 14000)],
        'R74 capability 801: the whole 140 € received (80 € at the door included) pays it exactly');
} catch (Throwable $e) {
    $r74dFail('medium 3', $e);
}

try {
    // --- Medium 4: an order not cancelled, B x2 returned and credited on its unpaid invoice: it owes 80 € ---------------
    $r74dOpen = $r74dOrder('r74d-open');
    OrderWorkflow::transition($r74dOpen, 'shipped', 'R74D shipped');
    OrderWorkflow::transition($r74dOpen, 'delivered', 'R74D delivered');
    assert_equals(6000, $r74dReturn($r74dOpen, [1 => 2]), 'R74 medium 4: B x2 returned and credited on the unpaid invoice');
    $r74dListed = array_values(array_filter(OfflinePaymentQueue::awaiting(), static fn(array $row): bool => (int)$row['id'] === $r74dOpen));
    assert_equals([8000, 0], [(int)($r74dListed[0]['amount_due'] ?? 0), PaymentService::adminPaymentShortfall(Orders::byId($r74dOpen), 'paid', 8000)],
        'R74 medium 4: Awaiting payments lists the 80 € it owes (was: 140 €)');
    assert_equals(true, OfflinePaymentQueue::confirm($r74dOpen, 'r74d-admin', 'statement 80 €'), 'R74 medium 4: the transfer is confirmed');
    assert_equals([[['paid', 8000]], 8000], [$r74dLedger($r74dOpen), PaymentService::refundableBalance($r74dOpen)],
        'R74 medium 4: "Transfer received" records the 80 € owed (was: 140 €)');

    $r74dOver = $r74dOrder('r74d-over');
    OrderWorkflow::transition($r74dOver, 'shipped', 'R74D shipped');
    OrderWorkflow::transition($r74dOver, 'delivered', 'R74D delivered');
    $r74dReturn($r74dOver, [1 => 2]);
    assert_equals(6000, PaymentService::adminPaymentExcess(Orders::byId($r74dOver), 'paid', 14000),
        'R74 medium 4: 140 € recorded for the 80 € owed is 60 € too much (was: no warning, compared with the 140 € total)');
    assert_equals([false, [['paid', 14000], ['refund_manual_required', 6000]], 14000],
        [PaymentService::recordAdminPayment(Orders::byId($r74dOver), 'paid', 14000, 'paid the original invoice', 'r74d-admin'), $r74dLedger($r74dOver),
            PaymentService::refundableBalance($r74dOver)],
        'R74 medium 4: the 60 € above what it owes are flagged as an overpayment to pay back (was: not refundable)');
    $r74dNotes = $r74dCreditNotes($r74dOver);
    PaymentService::completeManualRefund($r74dOver, 6000, 'r74d-admin', 'overpayment sent back');
    $r74dLast = $pdo->query("SELECT status, amount, idempotency_key FROM payment_transactions WHERE order_id = {$r74dOver} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assert_equals(['paid', 8000, 0, 'refund_succeeded', true],
        [(string)Orders::byId($r74dOver)['payment_status'], PaymentService::refundableBalance($r74dOver), $r74dCreditNotes($r74dOver) - $r74dNotes,
            (string)$r74dLast['status'], str_starts_with((string)$r74dLast['idempotency_key'], 'overpayment_refund_')],
        'R74 medium 4: paying the 60 € back issues no second credit note; the 80 € of the goods kept stay refundable (was: a credit note of -60 €, documents 20 €, VAT 11,22 € too low)');
} catch (Throwable $e) {
    $r74dFail('medium 4', $e);
}

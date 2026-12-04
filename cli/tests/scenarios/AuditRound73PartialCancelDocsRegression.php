<?php
$pdo ??= test_commerce_fixture();

// R73 (review round 31, medium 5, low 15, 16 and 17): the documents, reports and withdrawal of an order whose first parcel
// shipped and whose rest was cancelled ("part shipped, rest cancelled", Fulfillment::isShippedPartOfCancelled()). Cash on
// delivery: the shipped part was never invoiced and the money its parcel collected could not be recorded; the best sellers
// counted the cancelled goods as sold; a withdrawal from a manually paid order dropped its IBAN and opened no return; in
// forints the debt and the closing credit note had fillér nobody can pay.
echo "\n--- Audit round 73: part shipped, rest cancelled (invoice and COD, best sellers, withdrawal, whole forints) ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r73dFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 part-cancel docs {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r73dJobsDir = test_fixture_path('r73d-jobs');
    JobQueue::setDir($r73dJobsDir);
    // The types of the jobs queued for the order.
    $r73dQueued = static fn(int $orderId): array => array_values(array_map(static fn(array $job): string => (string)$job['type'], array_filter(
        array_map(static fn(string $file): array => json_decode((string)file_get_contents($file), true) ?: [], glob($r73dJobsDir . '/pending/*.json') ?: []),
        static fn(array $job): bool => (int)($job['payload']['order_id'] ?? 0) === $orderId)));
    $r73dCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r73d-wh', 'R73D', -73, 0)");
    $r73dWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r73d-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (98741, 'default', {$r73dCategory}, 'R73D-A', 'r73d-a', 'simple', 'R73D A', 4000, 'eur', 1000, 'active', 'deny'),
        (98742, 'default', {$r73dCategory}, 'R73D-B', 'r73d-b', 'simple', 'R73D B', 3000, 'eur', 1000, 'active', 'deny')");
    Warehouse::setStock($r73dWh, 'R73D-A', 1000, 'count', 'test', 'r73d-opening-a');
    Warehouse::setStock($r73dWh, 'R73D-B', 1000, 'count', 'test', 'r73d-opening-b');

    $r73dLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
    // A x$a and B x$b at $priceA/$priceB in $currency, $shipping and $discount on top; accepted and paid by $method.
    $r73dOrder = static function (string $email, string $method, string $serviceType, string $currency = 'eur', int $a = 2, int $b = 2, int $priceA = 4000, int $priceB = 3000,
            int $shipping = 0, int $discount = 0, ?int $customerId = null) use ($pdo, $r73dLine): int {
        // Created in the store's euros, then in $currency (as an order of a store selling in it).
        $orderId = Orders::create([$r73dLine(98741, 'R73D-A', $a, $priceA), $r73dLine(98742, 'R73D-B', $b, $priceB)],
            ['name' => 'R73D', 'email' => $email, 'phone' => '', 'address' => [], 'shipping_cost' => $shipping, 'tax_amount' => 0, 'coupon_discount' => $discount, 'currency' => 'eur'], $method);
        $pdo->prepare('UPDATE orders SET currency = ? WHERE id = ?')->execute([$currency, $orderId]);
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatLine = static fn(int $id, string $sku, int $qty, int $price, string $class): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty,
            'total' => $price * $qty, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => $class, 'currency' => $currency,
            'price_formatted' => '', 'total_formatted' => ''];
        $subtotal = $a * $priceA + $b * $priceB;
        $vatItems = Cart::applyVat(['items' => [$vatLine(98741, 'R73D-A', $a, $priceA, 'standard'), $vatLine(98742, 'R73D-B', $b, $priceB, 'reduced')], 'subtotal' => $subtotal, 'currency' => $currency], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => $currency, 'shipping' => $shipping, 'discount' => $discount, 'effective_date' => ShopTime::date('Y-m-d')]);
        $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = ?, payment_method_snapshot = ?, customer_id = ?, vat_scenario = 'domestic', financial_snapshot = ?, total = ? WHERE id = ?")
            ->execute([$method, json_encode(['code' => $method, 'service_type' => $serviceType, 'payment_terms_days' => 14]), $customerId,
                json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$snapshot['totals']['gross'], $orderId]);
        return $orderId;
    };
    // Ship $units of the A line in one parcel, then cancel the rest.
    $r73dShipACancelRest = static function (int $orderId, int $units = 2) use ($r73dWh): int {
        $item = Orders::items($orderId)[0];
        $parcel = Fulfillment::createShipment($orderId, $r73dWh, [['order_item_id' => (int)$item['id'], 'sku' => (string)$item['sku'], 'quantity' => $units]], 'r73d-parcel-' . $orderId);
        Fulfillment::ship($parcel, 'gls', 'R73D-' . $orderId);
        OrderWorkflow::transition($orderId, 'cancelled', 'R73D rest out of stock');
        return (int)$parcel;
    };
    $r73dDocs = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['type'], (int)$row['total_gross']],
        $pdo->query("SELECT type, total_gross FROM invoices WHERE order_id = {$orderId} AND status = 'issued' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
    $r73dLedger = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['status'], (int)$row['amount']],
        $pdo->query('SELECT status, amount FROM payment_transactions WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $e) {
    $r73dFail('setup', $e);
}

try {
    // --- Medium 5: cash on delivery, A x2 (80 €) shipped, B x2 cancelled; shipping 1,50 € ------------------------------
    $r73dCod = $r73dOrder('r73d-cod@example.test', 'cod', 'cod', 'eur', 2, 2, 4000, 3000, 150);
    $r73dParcel = $r73dShipACancelRest($r73dCod);
    $r73dParcelCod = (int)$pdo->query("SELECT cod_amount FROM shipments WHERE id = {$r73dParcel}")->fetchColumn();
    $r73dJobs = $r73dQueued($r73dCod);
    assert_equals([true, true], [in_array('invoice_issue', $r73dJobs, true), in_array('closure_credit_note', $r73dJobs, true)],
        'R73 medium 5: cancelling the rest of a part-shipped cash-on-delivery order queues the invoice of its shipped part and the credit note of the rest');
    // What the worker runs for them.
    InvoiceService::issue($r73dCod);
    InvoiceService::creditClosure($r73dCod);
    $r73dCodOrder = Orders::byId($r73dCod);
    assert_equals([true, true, $r73dParcelCod, [['invoice', 14150], ['credit_note', $r73dParcelCod - 14150]]],
        [Fulfillment::isShippedPartOfCancelled($r73dCodOrder), InvoiceService::canIssue($r73dCodOrder), PaymentService::owedAfterCancel($r73dCodOrder), $r73dDocs($r73dCod)],
        'R73 medium 5: the shipped part of a cancelled cash-on-delivery order is invoiced, the rest its parcel does not collect credited, and it owes what the parcel collects (was: no invoice at all, and 1,50 € more owed than the carrier collects)');
} catch (Throwable $e) {
    $r73dFail('medium 5 invoice', $e);
}

try {
    $r73dTrack = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
    $r73dShipment = $pdo->query("SELECT id, store_id, order_id FROM shipments WHERE id = {$r73dParcel}")->fetch(PDO::FETCH_ASSOC);
    $r73dDelivered = $r73dTrack->invoke(null, $r73dShipment, 'gls', 'R73D-' . $r73dCod, 'delivered', '{"r73d":"delivered"}');
    $r73dPaid = Orders::byId($r73dCod);
    assert_equals([true, 'cancelled', 'paid', 0, [['cancelled_unpaid', 14150 - $r73dParcelCod], ['paid', $r73dParcelCod]]],
        [(bool)($r73dDelivered['cod_collected'] ?? false), (string)$r73dPaid['status'], (string)$r73dPaid['payment_status'], PaymentService::owedAfterCancel($r73dPaid), $r73dLedger($r73dCod)],
        'R73 medium 5: the delivery of its parcel records the cash on delivery the carrier collected, nothing flagged back (was: nothing recorded, the remittance refused as too little)');
    $r73dTrack->invoke(null, $r73dShipment, 'gls', 'R73D-' . $r73dCod, 'delivered', '{"r73d":"delivered again"}');
    assert_equals([['cancelled_unpaid', 14150 - $r73dParcelCod], ['paid', $r73dParcelCod]], $r73dLedger($r73dCod),
        'R73 medium 5: a repeated delivery event records the collection once');
} catch (Throwable $e) {
    $r73dFail('medium 5', $e);
}

try {
    // --- Low 15: the best sellers count the shipped units of that order only -------------------------------------------
    $r73dGroups = SalesReport::productGroups('default', gmdate('Y-m-d H:i:s', time() - 86400), gmdate('Y-m-d H:i:s', time() + 86400));
    $r73dGroup = static fn(int $product): array => array_values(array_filter($r73dGroups, static fn(array $group): bool => (int)$group['product_id'] === $product));
    assert_equals([[[2, 8000]], []], [array_map(static fn(array $group): array => [(int)$group['quantity'], (int)round($group['revenue'])], $r73dGroup(98741)), $r73dGroup(98742)],
        'R73 low 15: of the part-shipped order the best sellers count A x2 shipped for 80 € and none of the cancelled B (was: B x2 sold too)');
} catch (Throwable $e) {
    $r73dFail('low 15', $e);
}

try {
    // --- Low 16: a paid bank transfer, A x2 shipped and delivered, the rest cancelled; the consumer withdraws from A ------
    $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', 'r73d-wd@example.test', '!test!', 'R73D Jana', 'active')")->execute();
    $r73dJana = (int)$pdo->lastInsertId();
    $r73dWd = $r73dOrder('r73d-wd@example.test', 'bank_transfer', 'bank_transfer', 'eur', 2, 2, 4000, 3000, 0, 0, $r73dJana);
    PaymentService::recordAdminPayment(Orders::byId($r73dWd), 'paid', 14000, 'transfer', 'r73d-admin');
    $r73dWdItem = Orders::items($r73dWd)[0];
    $r73dWdParcel = Fulfillment::createShipment($r73dWd, $r73dWh, [['order_item_id' => (int)$r73dWdItem['id'], 'sku' => 'R73D-A', 'quantity' => 2]], 'r73d-wd-parcel');
    Fulfillment::ship($r73dWdParcel, 'gls', 'R73D-WD');
    $pdo->prepare("UPDATE shipments SET tracking_status = 'delivered', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$r73dWdParcel]);
    OrderWorkflow::transition($r73dWd, 'cancelled', 'R73D B out of stock');
    $r73dWdOrder = Orders::byId($r73dWd);
    $r73dReturnable = (new ReflectionMethod(AccountViewModel::class, 'returns'))->invoke(null, $r73dJana)['returnable_orders'];
    assert_equals([true, true, [$r73dWd]], [Withdrawal::asksIban($r73dWdOrder), Withdrawal::holdsPayment($r73dWdOrder), array_column($r73dReturnable, 'id')],
        'R73 low 16: the shipped part of the cancelled, manually paid order asks for the IBAN of its refund and is returnable from the account (was: closed, the IBAN dropped, not listed)');
    $r73dSubmit = Withdrawal::submit($r73dWdOrder, 'Jana', [(int)$r73dWdItem['id']], '', 'SK6807200002891987426353');
    $r73dRma = (int)($r73dSubmit['rma_id'] ?? 0);
    $r73dRmaIban = $r73dRma > 0 ? (string)$pdo->query("SELECT refund_iban FROM rma_requests WHERE id = {$r73dRma}")->fetchColumn() : '';
    assert_equals([true, true, true, false], [(bool)($r73dSubmit['ok'] ?? false), $r73dRma > 0, $r73dRmaIban !== '', Withdrawal::awaitsReturn($r73dWd)],
        'R73 low 16: the withdrawal opens the return of A carrying the IBAN and awaits nothing more (was: no return, the IBAN dropped, awaitsReturn for good)');
} catch (Throwable $e) {
    $r73dFail('low 16', $e);
}

try {
    // --- Low 17: forints, 15 % coupon, on invoice: A x3 (4 999 Ft) and B x2 (1 299 Ft), A x2 shipped, the rest cancelled ---
    $r73dHuf = $r73dOrder('r73d-huf@example.test', 'invoice', 'invoice', 'huf', 3, 2, 499900, 129900, 0, 263900);
    assert_true(InvoiceService::issue($r73dHuf) !== null, 'R73 low 17 setup: the invoice of the forint order is issued');
    $r73dShipACancelRest($r73dHuf);
    InvoiceService::creditClosure($r73dHuf);
    $r73dHufOrder = Orders::byId($r73dHuf);
    $r73dOwed = PaymentService::owedAfterCancel($r73dHufOrder);
    $r73dHufDocs = $r73dDocs($r73dHuf);
    $r73dHufSum = array_sum(array_column($r73dHufDocs, 1));
    assert_equals([0, 0, $r73dOwed, $r73dOwed],
        [$r73dOwed % 100, ($r73dHufDocs[1][1] ?? 1) % 100, $r73dHufSum, Money::parseInput(number_format($r73dOwed / 100, 2, '.', ''), 'huf')],
        'R73 low 17: the debt and the closing credit note are whole forints and the documents add up to the debt, which can be typed (was: 8 498,44 Ft owed and a note of -6 457,56 Ft)');
    $r73dFlag = PaymentService::recordAdminPayment($r73dHufOrder, 'paid', $r73dOwed, 'transfer', 'r73d-admin');
    assert_equals([false, 'paid', 0], [$r73dFlag, (string)Orders::byId($r73dHuf)['payment_status'],
        (int)$pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id = {$r73dHuf} AND status = 'refund_manual_required'")->fetchColumn()],
        'R73 low 17: paying exactly what the documents say pays the order and flags nothing back (was: 0,56 Ft flagged with two critical incidents)');
} catch (Throwable $e) {
    $r73dFail('low 17', $e);
}

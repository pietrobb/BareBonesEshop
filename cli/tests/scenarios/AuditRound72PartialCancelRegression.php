<?php
$pdo ??= test_commerce_fixture();

// R72 (review round 31, medium 4 and 5, low 12): an order whose first parcel shipped and whose rest was cancelled
// ("part shipped, rest cancelled", status cancelled). The B2B credit limit left out its shipped, still unpaid part and
// kept a returned order on invoice for good; the company's payment of that part was flagged as money on a cancelled
// order (manual refund, critical incident) and left the whole total refundable; the reports counted no revenue of it;
// cancelling the rest gave a one-use coupon back; the public withdrawal form refused it.
echo "\n--- Audit round 72: part shipped, rest cancelled (credit limit, debt payment, revenue, coupon, withdrawal) ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r72pUncharged = 'cancelled_unpaid'; // PaymentService::UNCHARGED, a literal so that old code fails each check, not the first
$r72pFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R72 part-cancel {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r72pCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r72p-wh', 'R72P', -72, 0)");
    $r72pWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r72p-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (98721, 'default', {$r72pCategory}, 'R72P-A', 'r72p-a', 'simple', 'R72P A', 4000, 'eur', 100, 'active', 'deny'),
        (98722, 'default', {$r72pCategory}, 'R72P-B', 'r72p-b', 'simple', 'R72P B', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r72pWh, 'R72P-A', 100, 'count', 'test', 'r72p-opening-a');
    Warehouse::setStock($r72pWh, 'R72P-B', 100, 'count', 'test', 'r72p-opening-b');
    $pdo->exec("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
        VALUES ('default', 'r72p-co', 'R72P s.r.o.', 'approved', 15000, 14, 1, 1)");
    $r72pCompany = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', 'r72p-member@example.test', '!test!', 'R72P Member', ?, 'active')")
        ->execute([$r72pCompany]);
    $r72pMember = (int)$pdo->lastInsertId();

    $r72pLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
    // An order of A x2 (80 €) and B x2 (60 €); on invoice of the company member, or a consumer's bank transfer.
    $r72pOrder = static function (string $email, bool $invoice, array $lines = []) use ($pdo, $r72pLine, $r72pMember): int {
        $orderId = Orders::create($lines ?: [$r72pLine(98721, 'R72P-A', 2, 4000), $r72pLine(98722, 'R72P-B', 2, 3000)],
            ['name' => 'R72P', 'email' => $email, 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        if ($invoice) {
            $pdo->prepare("UPDATE orders SET payment_method = 'invoice', payment_method_snapshot = ?, customer_id = ? WHERE id = ?")
                ->execute([json_encode(['code' => 'invoice', 'service_type' => 'invoice', 'payment_terms_days' => 14]), $r72pMember, $orderId]);
        }
        // As checkout leaves an order on invoice or cash on delivery: accepted, unpaid.
        $pdo->prepare("UPDATE orders SET status = 'processing' WHERE id = ?")->execute([$orderId]);
        return $orderId;
    };
    // Ship the A line (both units) in one parcel, then cancel the rest.
    $r72pShipACancelRest = static function (int $orderId) use ($r72pWh): void {
        $item = Orders::items($orderId)[0];
        $parcel = Fulfillment::createShipment($orderId, $r72pWh, [['order_item_id' => (int)$item['id'], 'sku' => (string)$item['sku'], 'quantity' => 2]], 'r72p-parcel-' . $orderId);
        Fulfillment::ship($parcel, 'gls', 'R72P-' . $orderId);
        OrderWorkflow::transition($orderId, 'cancelled', 'R72P rest out of stock');
    };
    $r72pLedger = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['status'], (int)$row['amount']],
        $pdo->query('SELECT status, amount FROM payment_transactions WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));

    // --- Medium 4: credit exposure -----------------------------------------------------------------------------------
    $r72pReturned = $r72pOrder('r72p-member@example.test', true, [$r72pLine(98721, 'R72P-A', 2, 4000)]);
    OrderWorkflow::transition($r72pReturned, 'shipped', 'R72P shipped');
    OrderWorkflow::transition($r72pReturned, 'returned', 'R72P parcel back');
    assert_equals(['returned', 'pending', 0], [(string)Orders::byId($r72pReturned)['status'], (string)Orders::byId($r72pReturned)['payment_status'], Customers::companyOpenTotal($r72pCompany)],
        'R72 medium 4: an order on invoice that came back (its invoice credited) holds none of the credit limit (was: 80 € for good, the next order on invoice refused)');

    $r72pPart = $r72pOrder('r72p-member@example.test', true);
    $pdo->prepare("INSERT INTO coupon_uses (coupon_code, order_id, customer_email, discount, store_id) VALUES ('R72PONCE', ?, 'r72p-member@example.test', 0, 'default')")->execute([$r72pPart]);
    $r72pShipACancelRest($r72pPart);
    $r72pAfter = Orders::byId($r72pPart);
    assert_equals(['cancelled', 'cancelled', [[$r72pUncharged, 6000]], 8000],
        [(string)$r72pAfter['status'], (string)$r72pAfter['payment_status'], $r72pLedger($r72pPart), Customers::companyOpenTotal($r72pCompany)],
        'R72 medium 4: A x2 shipped, B x2 cancelled before payment: the ledger keeps the 60 € cancelled and the shipped 80 € still count against the limit (was: 0, the company went over it)');

    // --- Low 12: the coupon stays with the shipped goods -------------------------------------------------------------
    assert_equals(1, (int)$pdo->query("SELECT COUNT(*) FROM coupon_uses WHERE coupon_code = 'R72PONCE' AND order_id = {$r72pPart}")->fetchColumn(),
        'R72 low 12: cancelling the rest of a part-shipped order keeps its coupon use (was: given back, a one-use coupon used again)');
    $r72pNothing = $r72pOrder('r72p-nothing@example.test', false);
    $pdo->prepare("INSERT INTO coupon_uses (coupon_code, order_id, customer_email, discount, store_id) VALUES ('R72PONCE', ?, 'r72p-nothing@example.test', 0, 'default')")->execute([$r72pNothing]);
    OrderWorkflow::transition($r72pNothing, 'cancelled', 'R72P nothing shipped');
    assert_equals([0, []], [(int)$pdo->query("SELECT COUNT(*) FROM coupon_uses WHERE order_id = {$r72pNothing}")->fetchColumn(), $r72pLedger($r72pNothing)],
        'R72 low 12: an order cancelled before anything shipped still gives its coupon back and records nothing uncharged');

    // --- Medium 5: the company pays the shipped part -----------------------------------------------------------------
    $r72pRevenue = static fn(): int => (int)Orders::stats()['revenue'];
    $r72pWindow = static fn(): int => (int)(SalesReport::revenueRows('default', gmdate('Y-m-d H:i:s', time() - 86400), gmdate('Y-m-d H:i:s', time() + 86400))['eur']['revenue'] ?? 0);
    [$r72pStatsBefore, $r72pRowsBefore] = [$r72pRevenue(), $r72pWindow()];
    assert_equals([3000, 0, 0], [PaymentService::adminPaymentShortfall($r72pAfter, 'paid', 5000), PaymentService::adminPaymentShortfall($r72pAfter, 'paid', 8000),
        PaymentService::adminPaymentShortfall($r72pAfter, 'paid', 0)],
        'R72 medium 5: 50 € typed for the 80 € still owed lacks 30 €; 80 € or the empty field (the amount owed) pays it');
    $r72pFlagged = PaymentService::recordAdminPayment($r72pAfter, 'paid', 8000, 'bank statement', 'r72p-admin');
    $r72pPaid = Orders::byId($r72pPart);
    assert_equals([false, 'cancelled', 'paid', [[$r72pUncharged, 6000], ['paid', 8000]], 8000, 0],
        [$r72pFlagged, (string)$r72pPaid['status'], (string)$r72pPaid['payment_status'], $r72pLedger($r72pPart), PaymentService::refundableBalance($r72pPart), Customers::companyOpenTotal($r72pCompany)],
        'R72 medium 5: the 80 € paid for the shipped part pays it: no manual refund, no incident, 80 € refundable (was: refund_manual_required, 140 € refundable)');

    // --- Low 12: revenue -------------------------------------------------------------------------------------------
    assert_equals([8000, 8000], [$r72pRevenue() - $r72pStatsBefore, $r72pWindow() - $r72pRowsBefore],
        'R72 low 12: the shipped part paid for counts 80 € of revenue in the statistics and the sales report (was: no revenue of a cancelled order)');

    // --- Medium 5: money above the shipped part is still flagged -----------------------------------------------------
    $r72pOver = $r72pOrder('r72p-member@example.test', true);
    $r72pShipACancelRest($r72pOver);
    assert_equals(true, PaymentService::recordAdminPayment(Orders::byId($r72pOver), 'paid', 9000, 'too much', 'r72p-admin'),
        'R72 medium 5: 90 € recorded for 80 € owed is reported as money on a cancelled order');
    assert_equals([[$r72pUncharged, 6000], ['paid', 9000], ['refund_manual_required', 1000]], $r72pLedger($r72pOver),
        'R72 medium 5: only the 10 € above the shipped part is flagged for a manual refund');

    // --- Low 12: the consumer may still withdraw from the shipped goods ----------------------------------------------
    $r72pConsumer = $r72pOrder('r72p-consumer@example.test', false);
    $r72pShipACancelRest($r72pConsumer);
    $r72pOpen = Withdrawal::openItems(Orders::byId($r72pConsumer));
    assert_equals([null, [['R72P-A', 2]]], [Withdrawal::refusal(Orders::byId($r72pConsumer)),
        array_map(static fn(array $item): array => [(string)$item['sku'], (int)$item['quantity']], $r72pOpen)],
        'R72 low 12: the withdrawal form takes a part-shipped order whose rest was cancelled, for its shipped units only (was: "not applicable")');
    assert_equals('not_applicable', Withdrawal::refusal(Orders::byId($r72pNothing)), 'R72 low 12: an order cancelled before anything shipped stays closed');
} catch (Throwable $e) {
    $r72pFail('scenario', $e);
}

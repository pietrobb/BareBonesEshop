<?php
$pdo ??= test_commerce_fixture();

// R76 (review round 34, medium 1-4, low 7): cash on delivery in several parcels, each collecting its own cash at the door.
// A return belongs to the parcel its units came in: units of a delivered parcel (cash collected) are paid out, units of a
// refused parcel (or one never delivered) lower what the order owes. Decided once per return, recorded when it is opened.
echo "\n--- Audit round 76: a cash-on-delivery return decided by the parcel its units came in ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r76cFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R76 COD {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r76cCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r76c-wh', 'R76C', -76, 0)");
    $r76cWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r76c-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (97651, 'default', {$r76cCategory}, 'R76C-C', 'r76c-c', 'simple', 'R76C C', 1000, 'eur', 100, 'active', 'deny'),
        (97652, 'default', {$r76cCategory}, 'R76C-P', 'r76c-p', 'simple', 'R76C P', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r76cWh, 'R76C-C', 100, 'count', 'test', 'r76c-opening-c');
    Warehouse::setStock($r76cWh, 'R76C-P', 100, 'count', 'test', 'r76c-opening-p');
    $pdo->exec("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', 'r76c-own@example.test', '!test!', 'R76C Own', 'active')");
    $r76cCustomer = (int)$pdo->lastInsertId();

    // [[product id, sku, units, unit price]] by cash on delivery, accepted and unpaid, its invoice issued; the customer's.
    $r76cOrder = static function (string $code, array $lines) use ($pdo, $r76cCustomer): int {
        $orderLines = $vatLines = [];
        $subtotal = 0;
        foreach ($lines as [$id, $sku, $qty, $price]) {
            $orderLines[] = ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
            $vatLines[] = ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty, 'total' => $price * $qty, 'available' => true,
                'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur', 'price_formatted' => '', 'total_formatted' => ''];
            $subtotal += $price * $qty;
        }
        $orderId = Orders::create($orderLines, ['name' => 'R76C', 'email' => $code . '@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0,
            'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatItems = Cart::applyVat(['items' => $vatLines, 'subtotal' => $subtotal, 'currency' => 'eur'], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
        $pdo->prepare("UPDATE orders SET status = 'processing', customer_id = ?, payment_method = 'cod', payment_method_snapshot = ?, vat_scenario = 'domestic', financial_snapshot = ? WHERE id = ?")
            ->execute([$r76cCustomer, json_encode(['code' => 'cod', 'service_type' => 'cod']), json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $orderId]);
        assert_true(InvoiceService::issue($orderId) !== null, 'R76 COD: the invoice of the accepted order is issued');
        return $orderId;
    };
    // Ship [item index => units] in one parcel carrying $cod cash on delivery; returns the shipment id.
    $r76cShip = static function (int $orderId, array $byIndex, int $cod) use ($pdo, $r76cWh): int {
        $items = Orders::items($orderId);
        $lines = [];
        foreach ($byIndex as $index => $quantity) $lines[] = ['order_item_id' => (int)$items[$index]['id'], 'sku' => (string)$items[$index]['sku'], 'quantity' => $quantity];
        $parcel = Fulfillment::createShipment($orderId, $r76cWh, $lines, 'r76c-parcel-' . $orderId . '-' . bin2hex(random_bytes(4)));
        Fulfillment::ship($parcel, 'gls', 'R76C' . $orderId . 'P' . $parcel);
        $pdo->prepare('UPDATE shipments SET cod_amount = ? WHERE id = ?')->execute([$cod, $parcel]);
        return $parcel;
    };
    $r76cTrack = static function (int $parcel, string $status) use ($pdo): void {
        $shipment = $pdo->query("SELECT * FROM shipments WHERE id = {$parcel}")->fetch(PDO::FETCH_ASSOC);
        (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))
            ->invoke(null, $shipment, 'gls', (string)$shipment['tracking_number'], $status, 'r76c-' . $status . '-' . $parcel);
    };
    // The customer opens a return of [item index => units] from the account; returns the rma id.
    $r76cOpen = static function (int $orderId, array $byIndex) use ($r76cCustomer): int {
        $items = Orders::items($orderId);
        $units = [];
        foreach ($byIndex as $index => $quantity) $units[(int)$items[$index]['id']] = $quantity;
        [$ok, $rma, $error] = Rma::create($orderId, $r76cCustomer, 'return', $units, 'SK6807200002891987426353');
        assert_true($ok, 'R76 COD: the customer opens the return (' . (string)$error . ')');
        return (int)$rma;
    };
    // Approve, receive and credit return $rma whole, as one click on "Refunded" does.
    $r76cCredit = static function (int $orderId, int $rma): array {
        Rma::setStatus($rma, 'approved');
        $decisions = [];
        foreach (Rma::items($rma) as $item) $decisions[(int)$item['id']] = ['quantity' => (int)$item['quantity'], 'disposition' => 'restock'];
        Rma::receive($rma, $decisions, 'r76c-receive-' . $rma);
        return InvoiceService::credit((int)InvoiceService::byOrderId($orderId)['id'], $rma, InvoiceService::creditableQuantities($rma), 'r76c-credit-' . $rma, false, false);
    };
    $r76cRefunds = static fn(int $orderId): array => array_map(static fn(array $row): array => [(int)$row['amount'], (string)$row['status'], (string)$row['payment_reference']],
        $pdo->query('SELECT amount, status, payment_reference FROM order_refunds WHERE order_id = ' . $orderId . ' ORDER BY amount, id')->fetchAll(PDO::FETCH_ASSOC));
    $r76cReceivable = ManualRefundPayout::RECEIVABLE_REFERENCE;
} catch (Throwable $e) {
    $r76cFail('setup', $e);
}

try {
    // --- Medium 1: C x5, parcel 1 (C x1) refused, parcel 2 (C x3) delivered and paid at the door, the rest cancelled; the
    // customer returns C x4 in one return: 30 € paid out, the refused 10 € set against the debt ----------------------------
    $r76cMixed = $r76cOrder('r76c-mixed', [[97651, 'R76C-C', 5, 1000]]);
    $r76cMixedFirst = $r76cShip($r76cMixed, [0 => 1], 1000);
    $r76cMixedSecond = $r76cShip($r76cMixed, [0 => 3], 3000);
    $r76cTrack($r76cMixedFirst, 'failed');
    OrderWorkflow::transition($r76cMixed, 'cancelled', 'R76C rest out of stock');
    $r76cTrack($r76cMixedSecond, 'delivered');
    $r76cCredit($r76cMixed, $r76cOpen($r76cMixed, [0 => 4]));
    $r76cMixedOrder = Orders::byId($r76cMixed);
    assert_equals([[[1000, 'succeeded', $r76cReceivable], [3000, 'pending', '']], 0, 0],
        [$r76cRefunds($r76cMixed), PaymentService::debt($r76cMixedOrder), PaymentService::adminPaymentShortfall($r76cMixedOrder, 'paid', 3000)],
        'R76 medium 1: one return of a line over a refused and a delivered parcel credits all four units, 30 € paid out and 10 € off the debt; the carrier\'s 30 € is recorded (was: 3 units credited, all paid out, 10 € still owed, the remittance refused)');
} catch (Throwable $e) {
    $r76cFail('mixed line', $e);
}

try {
    // --- Medium 3: C x2 (parcel 1, 20 €) and P x1 (parcel 2, 30 €) both shipped, parcel 1 delivered, then the order is
    // cancelled and parcel 2 refused: the shop's return of the refused P lowers what the order owes, nothing is paid out --
    $r76cAll = $r76cOrder('r76c-all', [[97651, 'R76C-C', 2, 1000], [97652, 'R76C-P', 1, 3000]]);
    $r76cAllFirst = $r76cShip($r76cAll, [0 => 2], 2000);
    $r76cAllSecond = $r76cShip($r76cAll, [1 => 1], 3000);
    $r76cTrack($r76cAllFirst, 'delivered');
    OrderWorkflow::transition($r76cAll, 'cancelled', 'R76C customer cancelled after shipping');
    $r76cTrack($r76cAllSecond, 'failed');
    [$r76cAllOk, $r76cAllRma] = Rma::create($r76cAll, null, 'refused parcel back', [(int)Orders::items($r76cAll)[1]['id'] => 1], 'SK6807200002891987426353');
    assert_true($r76cAllOk, 'R76 medium 3: the shop opens the return of the refused P');
    $r76cCredit($r76cAll, (int)$r76cAllRma);
    $r76cAllOrder = Orders::byId($r76cAll);
    assert_equals([[[3000, 'succeeded', $r76cReceivable]], 0, 0],
        [$r76cRefunds($r76cAll), PaymentService::debt($r76cAllOrder), PaymentService::adminPaymentShortfall($r76cAllOrder, 'paid', 2000)],
        'R76 medium 3: the refused parcel of an order cancelled after every parcel shipped is set against the debt and the carrier\'s 20 € is recorded (was: 30 € awaiting a payout the customer never paid)');
} catch (Throwable $e) {
    $r76cFail('all shipped then cancelled', $e);
}

try {
    // --- Medium 2: C x3, one unit per parcel, the rest cancelled; parcel 2 refused and the customer returns that unit
    // before parcel 1 is delivered: it stays set against the debt, whatever was delivered by the time it is credited -----
    $r76cLate = $r76cOrder('r76c-late', [[97651, 'R76C-C', 3, 1000]]);
    $r76cLateFirst = $r76cShip($r76cLate, [0 => 1], 1000);
    $r76cLateSecond = $r76cShip($r76cLate, [0 => 1], 1000);
    OrderWorkflow::transition($r76cLate, 'cancelled', 'R76C rest out of stock');
    $r76cTrack($r76cLateSecond, 'failed');
    $r76cLateRma = $r76cOpen($r76cLate, [0 => 1]);
    assert_equals([0], array_map('intval', array_column(Rma::items($r76cLateRma), 'paid_quantity')),
        'R76 medium 2: opened while no parcel was delivered, the return records no unit paid at the door');
    $r76cTrack($r76cLateFirst, 'delivered');
    $r76cCredit($r76cLate, $r76cLateRma);
    $r76cLateOrder = Orders::byId($r76cLate);
    assert_equals([[[1000, 'succeeded', $r76cReceivable]], 0, 0],
        [$r76cRefunds($r76cLate), PaymentService::debt($r76cLateOrder), PaymentService::adminPaymentShortfall($r76cLateOrder, 'paid', 1000)],
        'R76 medium 2: the refused unit returned before parcel 1 arrived lowers the debt; the carrier\'s 10 € is recorded (was: 10 € paid out for goods never paid, 10 € still owed)');
    // The customer then returns the unit received in parcel 1: recorded as paid at the door, paid out.
    $r76cLateOwn = $r76cOpen($r76cLate, [0 => 1]);
    assert_equals([1], array_map('intval', array_column(Rma::items($r76cLateOwn), 'paid_quantity')), 'R76 medium 2: the return of the unit delivered records it paid at the door');
    $r76cCredit($r76cLate, $r76cLateOwn);
    assert_equals([[1000, 'succeeded', $r76cReceivable], [1000, 'pending', '']], $r76cRefunds($r76cLate), 'R76 medium 2: ... and it awaits its payout');
} catch (Throwable $e) {
    $r76cFail('chronology', $e);
}

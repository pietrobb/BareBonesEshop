<?php
$pdo ??= test_commerce_fixture();

// R76 (review round 34, medium 1-4, low 7): cash on delivery in several parcels, each collecting its own cash at the door.
// A return belongs to the parcel its units came in: units of a delivered parcel (cash collected) are paid out, units of a
// refused parcel (or one never delivered) lower what the order owes. Decided once per return, recorded when it is opened.
echo "\n--- Audit round 76: a cash-on-delivery return decided by the parcel its units came in ---\n";

Bootstrap::initStoreContext('/', '', 'default');
// The shared fixture of a full run is built before this round's migration.
(require TEST_CLI_DIR . '/../migrations/20261206090000_rma_parcel_attribution.php')->up($pdo, Db::driver() === 'sqlite');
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
    // shop returns C x4 in one return: 30 € paid out, the refused 10 € set against the debt -------------------------------
    $r76cMixed = $r76cOrder('r76c-mixed', [[97651, 'R76C-C', 5, 1000]]);
    $r76cMixedFirst = $r76cShip($r76cMixed, [0 => 1], 1000);
    $r76cMixedSecond = $r76cShip($r76cMixed, [0 => 3], 3000);
    $r76cTrack($r76cMixedFirst, 'failed');
    OrderWorkflow::transition($r76cMixed, 'cancelled', 'R76C rest out of stock');
    $r76cTrack($r76cMixedSecond, 'delivered');
    // The customer returns the C x3 received only (the refused C is not theirs to return) ...
    $r76cMixedOwn = $r76cOpen($r76cMixed, [0 => 4]);
    assert_equals([[3, 3]], array_map(static fn(array $item): array => [(int)$item['quantity'], (int)$item['paid_quantity']], Rma::items($r76cMixedOwn)),
        'R76 medium 1-2: the customer\'s return of C x4 holds the C x3 received, all paid at the door');
    $pdo->prepare("UPDATE rma_requests SET status = 'rejected' WHERE id = ?")->execute([$r76cMixedOwn]);
    // ... the shop's one return of the line, C x4 over both parcels (refused first), is split once.
    [, $r76cMixedShop] = Rma::create($r76cMixed, null, 'parcels back', [(int)Orders::items($r76cMixed)[0]['id'] => 4], 'SK6807200002891987426353');
    $r76cCredit($r76cMixed, (int)$r76cMixedShop);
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
    // --- Medium 2: C x3, one unit per parcel, the rest cancelled; parcel 2 refused while parcel 1 travels. The customer
    // returns goods received only: nothing yet, then the unit of parcel 1 once delivered (paid out); the refused unit
    // comes back through "refused parcel came back" and lowers the debt, whatever was delivered by the time -------------
    $r76cLate = $r76cOrder('r76c-late', [[97651, 'R76C-C', 3, 1000]]);
    $r76cLateFirst = $r76cShip($r76cLate, [0 => 1], 1000);
    $r76cLateSecond = $r76cShip($r76cLate, [0 => 1], 1000);
    OrderWorkflow::transition($r76cLate, 'cancelled', 'R76C rest out of stock');
    $r76cTrack($r76cLateSecond, 'failed');
    // Capability review 810: while parcel 1 travels the customer returns its unit only (not the refused one), bound to it.
    $r76cLateOwn = $r76cOpen($r76cLate, [0 => 2]);
    assert_equals([[[1, 0]], [[$r76cLateFirst, 1]]], [array_map(static fn(array $item): array => [(int)$item['quantity'], (int)$item['paid_quantity']], Rma::items($r76cLateOwn)),
        array_map(static fn(array $row): array => array_map('intval', $row), $pdo->query("SELECT p.shipment_id, p.quantity FROM rma_item_parcels p JOIN rma_items ri ON ri.id = p.rma_item_id WHERE ri.rma_id = {$r76cLateOwn}")->fetchAll(PDO::FETCH_NUM))],
        'R76 medium 2: while parcel 1 travels and parcel 2 is refused the customer returns parcel 1\'s unit only, bound to parcel 1 (was: the refused unit, taken for the one received)');
    $r76cTrack($r76cLateFirst, 'delivered');
    [, $r76cLateBack] = Rma::openRefusedParcel($r76cLate, $r76cLateSecond, 'Refused parcel came back');
    $r76cBackItem = Rma::items((int)$r76cLateBack)[0];
    Rma::receive((int)$r76cLateBack, [(int)$r76cBackItem['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r76c-receive-late-back');
    InvoiceService::credit((int)InvoiceService::byOrderId($r76cLate)['id'], (int)$r76cLateBack, InvoiceService::creditableQuantities((int)$r76cLateBack), 'r76c-credit-late-back', false, false);
    $r76cLateOrder = Orders::byId($r76cLate);
    assert_equals([[[1000, 'succeeded', $r76cReceivable]], 0, 0],
        [$r76cRefunds($r76cLate), PaymentService::debt($r76cLateOrder), PaymentService::adminPaymentShortfall($r76cLateOrder, 'paid', 1000)],
        'R76 medium 2: the refused unit lowers the debt after parcel 1 was delivered; the carrier\'s 10 € is recorded (was: 10 € paid out for goods never paid, 10 € still owed)');
    $r76cCredit($r76cLate, $r76cLateOwn);
    assert_equals([[1000, 'succeeded', $r76cReceivable], [1000, 'pending', '']], $r76cRefunds($r76cLate), 'R76 medium 2: the unit received awaits its payout');
} catch (Throwable $e) {
    $r76cFail('chronology', $e);
}

try {
    // --- Capability review 810: C x5, parcel 1 (C x1) refused, parcel 2 (C x3) still travelling, the rest cancelled. The
    // customer's return opened then holds parcel 2's C x3 bound to it; parcel 2 delivered afterwards, its C x3 credited
    // are paid out (30 €), the refused parcel 1 still owes its 10 €. The shop's return of the same parcels, opened while
    // parcel 2 travels and credited once it is refused, sets all against the debt --------------------------------------
    $r76cParcelsOf = static fn(int $rma): array => array_map(static fn(array $row): array => array_map('intval', $row),
        $pdo->query("SELECT p.shipment_id, p.quantity FROM rma_item_parcels p JOIN rma_items ri ON ri.id = p.rma_item_id WHERE ri.rma_id = {$rma} ORDER BY p.id")->fetchAll(PDO::FETCH_NUM));
    $r76cTravel = $r76cOrder('r76c-travel', [[97651, 'R76C-C', 5, 1000]]);
    $r76cTravelFirst = $r76cShip($r76cTravel, [0 => 1], 1000);
    $r76cTravelSecond = $r76cShip($r76cTravel, [0 => 3], 3000);
    $r76cTrack($r76cTravelFirst, 'failed');
    OrderWorkflow::transition($r76cTravel, 'cancelled', 'R76C rest out of stock');
    $r76cTravelOwn = $r76cOpen($r76cTravel, [0 => 4]);
    assert_equals([[[3, 0]], [[$r76cTravelSecond, 3]]],
        [array_map(static fn(array $item): array => [(int)$item['quantity'], (int)$item['paid_quantity']], Rma::items($r76cTravelOwn)), $r76cParcelsOf($r76cTravelOwn)],
        'Capability review 810: while parcel 2 travels the customer\'s return holds its C x3 (not the refused C), bound to parcel 2 (was: recorded unpaid for good)');
    $r76cTrack($r76cTravelSecond, 'delivered');
    $r76cCredit($r76cTravel, $r76cTravelOwn);
    $r76cTravelOrder = Orders::byId($r76cTravel);
    assert_equals([[[3000, 'pending', '']], 1000],
        [$r76cRefunds($r76cTravel), PaymentService::debt($r76cTravelOrder)],
        'Capability review 810: parcel 2 delivered after the return was opened, its C x3 credited await a 30 € payout; the refused parcel 1 still owes 10 € (was: 30 € set against the debt, nothing paid back, the refused parcel\'s 10 € wiped out)');

    $r76cWay = $r76cOrder('r76c-way', [[97651, 'R76C-C', 5, 1000]]);
    $r76cWayFirst = $r76cShip($r76cWay, [0 => 1], 1000);
    $r76cWaySecond = $r76cShip($r76cWay, [0 => 3], 3000);
    $r76cTrack($r76cWayFirst, 'delivered');
    OrderWorkflow::transition($r76cWay, 'cancelled', 'R76C rest out of stock');
    [$r76cWayOk, $r76cWayShop] = Rma::create($r76cWay, null, 'parcels back', [(int)Orders::items($r76cWay)[0]['id'] => 4], 'SK6807200002891987426353');
    assert_equals([true, [[4, 1]], [[$r76cWaySecond, 3]]],
        [$r76cWayOk, array_map(static fn(array $item): array => [(int)$item['quantity'], (int)$item['paid_quantity']], Rma::items((int)$r76cWayShop)), $r76cParcelsOf((int)$r76cWayShop)],
        'Capability review 810: the shop\'s return opened while parcel 2 travels: parcel 1\'s C paid at the door, parcel 2\'s C x3 bound to it');
    $r76cTrack($r76cWaySecond, 'failed');
    $r76cCredit($r76cWay, (int)$r76cWayShop);
    assert_equals([[[1000, 'pending', ''], [3000, 'succeeded', $r76cReceivable]], 0],
        [$r76cRefunds($r76cWay), PaymentService::debt(Orders::byId($r76cWay))],
        'Capability review 810: parcel 2 refused, its C x3 are set against the debt (30 €), parcel 1\'s 10 € paid at the door awaits its payout');
} catch (Throwable $e) {
    $r76cFail('travelling parcel', $e);
}

try {
    // --- Capability review 812: C x4 (or x5, the rest cancelled) by cash on delivery in two parcels of C x2 (20 € each),
    // parcel A delivered, the order cancelled, parcel B still on its way. The customer's return of C x4 is credited while
    // B travels: A's C x2 await a 20 € payout, B's C x2 lower the debt. B delivered afterwards: its 20 € collected at the
    // door are flagged to pay back. B refused instead: nothing flagged, the debt lowered only -----------------------------
    foreach (['all shipped' => [4, 'delivered', 2000], 'rest cancelled' => [5, 'delivered', 2000], 'refused' => [4, 'failed', 0]] as $r76pCase => [$r76pQty, $r76pEnd, $r76pFlag]) {
        $r76p = $r76cOrder('r76c-p812-' . str_replace(' ', '-', $r76pCase), [[97651, 'R76C-C', $r76pQty, 1000]]);
        $r76pA = $r76cShip($r76p, [0 => 2], 2000);
        $r76pB = $r76cShip($r76p, [0 => 2], 2000);
        $r76cTrack($r76pA, 'delivered');
        OrderWorkflow::transition($r76p, 'cancelled', 'R76C customer cancelled after shipping');
        $r76pRma = $r76cOpen($r76p, [0 => 4]);
        $r76cCredit($r76p, $r76pRma);
        $r76pCredited = $r76cRefunds($r76p);
        $r76cTrack($r76pB, $r76pEnd);
        $r76pOrder = Orders::byId($r76p);
        assert_equals([[[2000, 'succeeded', $r76cReceivable], [2000, 'pending', '']], $r76pFlag, $r76pFlag],
            [$r76pCredited, PaymentService::excessReceived($r76pOrder), PaymentService::excessOutstanding($r76pOrder)],
            "Capability review 812 ({$r76pCase}): credited while parcel B travels, A's 20 € await a payout and B's 20 € lower the debt; B " . ($r76pEnd === 'delivered'
                ? 'delivered afterwards, its 20 € paid at the door are flagged to pay back (was: booked or left as payment, nothing paid back)' : 'refused, nothing is flagged'));
        $r76cTrack($r76pB, $r76pEnd);
        assert_equals($r76pFlag, PaymentService::excessReceived(Orders::byId($r76p)), "Capability review 812 ({$r76pCase}): the carrier's report repeated flags nothing more");
        if ($r76pCase === 'all shipped') {
            PaymentService::recordAdminPayment(Orders::byId($r76p), 'paid', 4000, 'carrier remittance', 'r76c-admin');
            assert_equals(2000, PaymentService::excessReceived(Orders::byId($r76p)), 'Capability review 812: the carrier\'s 40 € recorded afterwards flags nothing twice');
        }
    }
} catch (Throwable $e) {
    $r76cFail('credited while on its way', $e);
}

try {
    // --- The admin's "refused parcel came back": C x2 (parcel 1, 20 €) delivered, P x1 (parcel 2, 30 €) refused, the order
    // not cancelled. The admin opens the return of exactly that parcel; credited, it lowers the debt; nothing is paid out --
    if (!function_exists('pageOrder')) {
        if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
        require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php';
    }
    $r76cPage = static function (int $orderId): string {
        [$role, $_GET] = [$_SESSION['admin_role'] ?? null, ['id' => (string)$orderId]];
        $_SESSION['admin_role'] = 'owner';
        ob_start();
        try {
            pageOrder();
            return (string)ob_get_clean();
        } finally {
            $_GET = [];
            if ($role === null) unset($_SESSION['admin_role']); else $_SESSION['admin_role'] = $role;
        }
    };
    $r76cBack = $r76cOrder('r76c-back', [[97651, 'R76C-C', 2, 1000], [97652, 'R76C-P', 1, 3000]]);
    $r76cBackFirst = $r76cShip($r76cBack, [0 => 2], 2000);
    $r76cBackSecond = $r76cShip($r76cBack, [1 => 1], 3000);
    $r76cTrack($r76cBackFirst, 'delivered');
    assert_true(!str_contains($r76cPage($r76cBack), 'data-refused-back'), 'R76: no "refused parcel came back" before a parcel is refused');
    $r76cTrack($r76cBackSecond, 'failed');
    assert_true(str_contains($r76cPage($r76cBack), 'data-refused-back'), 'R76: the order page offers "refused parcel came back" on the refused parcel');
    assert_equals([false, 'not_refused'], [Rma::openRefusedParcel($r76cBack, $r76cBackFirst, 'x')[0], Rma::openRefusedParcel($r76cBack, $r76cBackFirst, 'x')[2]],
        'R76: a delivered parcel does not come back this way');
    [$r76cBackOk, $r76cBackRma] = Rma::openRefusedParcel($r76cBack, $r76cBackSecond, 'Refused parcel came back');
    $r76cBackItems = Rma::items((int)$r76cBackRma);
    assert_equals([true, 'approved', $r76cBackSecond, [[(int)Orders::items($r76cBack)[1]['id'], 1, 0]]],
        [$r76cBackOk, (string)Rma::byId((int)$r76cBackRma)['status'], (int)Rma::byId((int)$r76cBackRma)['shipment_id'],
            array_map(static fn(array $item): array => [(int)$item['order_item_id'], (int)$item['quantity'], (int)$item['paid_quantity']], $r76cBackItems)],
        'R76: the return of the refused parcel holds exactly its P x1, approved, bound to the parcel, no unit paid at the door');
    assert_equals([false, null, 'rma_exists'], Rma::openRefusedParcel($r76cBack, $r76cBackSecond, 'x'), 'R76: the parcel\'s return is opened once');
    assert_true(str_contains($r76cPage($r76cBack), 'data-refused-back-rma') && !str_contains($r76cPage($r76cBack), 'data-refused-back>'),
        'R76: the order page then names the parcel\'s return instead of offering it again');
    Rma::receive((int)$r76cBackRma, [(int)$r76cBackItems[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r76c-receive-back');
    InvoiceService::credit((int)InvoiceService::byOrderId($r76cBack)['id'], (int)$r76cBackRma, InvoiceService::creditableQuantities((int)$r76cBackRma), 'r76c-credit-back', false, false);
    $r76cBackOrder = Orders::byId($r76cBack);
    assert_equals([[[3000, 'succeeded', $r76cReceivable]], 0, 0],
        [$r76cRefunds($r76cBack), PaymentService::debt($r76cBackOrder), PaymentService::adminPaymentShortfall($r76cBackOrder, 'paid', 2000)],
        'R76: the refused parcel credited lowers the debt by its 30 €, nothing is paid out, the carrier\'s 20 € is recorded (was: no admin way to credit it, the order "owed" 30 € for good)');
} catch (Throwable $e) {
    $r76cFail('refused parcel came back', $e);
}

try {
    // --- Medium 4, low 7: the upgrade migration 20261205090000 on orders in flight. A unit counts as paid at the door only
    // when its parcel was delivered by the time the return was credited --------------------------------------------------
    $r76cMigration = require TEST_CLI_DIR . '/../migrations/20261205090000_cod_door_cash_returns_paid_out.php';
    $r76cMigrate = static function () use ($pdo, $r76cMigration): void {
        $r76cMigration->up($pdo, !Db::isMysql());
    };
    $r76cRefundAt = static fn(int $orderId): string => (string)$pdo->query("SELECT MAX(created_at) FROM order_refunds WHERE order_id = {$orderId}")->fetchColumn();
    $r76cShift = static fn(string $at, int $seconds): string => gmdate('Y-m-d H:i:s', (int)strtotime($at . ' UTC') + $seconds);
    $r76cState = static fn(int $orderId, int $rma): array => [$r76cRefunds($orderId), (string)Rma::byId($rma)['status'],
        array_sum(array_map('intval', array_column(Rma::items($rma), 'refunded_quantity'))),
        (int)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM payment_transactions WHERE order_id = {$orderId} AND status = 'refund_manual_required'")->fetchColumn()];
    // The shop's return of [order item id => units] as the code before R76 opened it while parcel $travelling still travelled
    // (now refused: capability review 810); its units recorded unpaid, as a travelling parcel's were.
    $r76cOldShopReturn = static function (int $orderId, array $units, int $travelling) use ($pdo): array {
        $tracking = (string)$pdo->query("SELECT tracking_status FROM shipments WHERE id = {$travelling}")->fetchColumn();
        $pdo->prepare("UPDATE shipments SET tracking_status = 'failed' WHERE id = ?")->execute([$travelling]);
        $opened = Rma::create($orderId, null, 'parcels back', $units, 'SK6807200002891987426353');
        $pdo->prepare('UPDATE shipments SET tracking_status = ? WHERE id = ?')->execute([$tracking, $travelling]);
        if ($opened[0]) $pdo->prepare('UPDATE rma_items SET paid_quantity = 0 WHERE rma_id = ?')->execute([(int)$opened[1]]);
        return $opened;
    };

    // Medium 4: C x3 one unit per parcel, the rest cancelled, parcel 2 refused; the customer's return of one unit credited
    // against the debt before parcel 1 was delivered stays so (was: turned into a 10 € payout, the order "owing" again).
    $r76cEarly = $r76cOrder('r76c-early', [[97651, 'R76C-C', 3, 1000]]);
    $r76cEarlyFirst = $r76cShip($r76cEarly, [0 => 1], 1000);
    $r76cEarlySecond = $r76cShip($r76cEarly, [0 => 1], 1000);
    OrderWorkflow::transition($r76cEarly, 'cancelled', 'R76C rest out of stock');
    $r76cTrack($r76cEarlySecond, 'failed');
    // The customer's own return of that unit, as the code before R76 let it open.
    [, $r76cEarlyRma] = Rma::create($r76cEarly, null, 'refused parcel', [(int)Orders::items($r76cEarly)[0]['id'] => 1], 'SK6807200002891987426353');
    $r76cEarlyRma = (int)$r76cEarlyRma;
    $pdo->prepare('UPDATE rma_requests SET customer_id = ? WHERE id = ?')->execute([$r76cCustomer, $r76cEarlyRma]);
    $r76cCredit($r76cEarly, $r76cEarlyRma);
    $r76cTrack($r76cEarlyFirst, 'delivered');
    $pdo->prepare('UPDATE shipments SET delivered_at = ? WHERE id = ?')->execute([$r76cShift($r76cRefundAt($r76cEarly), 3600), $r76cEarlyFirst]);
    $r76cEarlyBefore = $r76cState($r76cEarly, $r76cEarlyRma);
    $r76cMigrate();
    assert_equals($r76cEarlyBefore, $r76cState($r76cEarly, $r76cEarlyRma),
        'R76 medium 4: a return credited against the debt before any parcel of its units was delivered is left as it is (was: a 10 € payout of goods never paid, the carrier\'s remittance refused)');

    // Low 7a: C x2 (parcel 1, 20 €) delivered and P x1 (parcel 2, 30 €) refused credited in one credit note against the
    // debt (the code before R74): the C paid at the door is paid out, the P stays set against the debt.
    $r76cOne = $r76cOrder('r76c-one', [[97651, 'R76C-C', 2, 1000], [97652, 'R76C-P', 1, 3000]]);
    $r76cOneFirst = $r76cShip($r76cOne, [0 => 2], 2000);
    $r76cOneSecond = $r76cShip($r76cOne, [1 => 1], 3000);
    $r76cTrack($r76cOneSecond, 'failed');
    OrderWorkflow::transition($r76cOne, 'cancelled', 'R76C customer cancelled after shipping');
    $r76cOneItems = Orders::items($r76cOne);
    [$r76cOneOk, $r76cOneRma, $r76cOneError] = $r76cOldShopReturn($r76cOne, [(int)$r76cOneItems[0]['id'] => 2, (int)$r76cOneItems[1]['id'] => 1], $r76cOneFirst);
    assert_true($r76cOneOk, 'R76 low 7a: the shop opens the return of both parcels (' . (string)$r76cOneError . ')');
    $r76cCredit($r76cOne, (int)$r76cOneRma);
    $pdo->prepare("UPDATE shipments SET tracking_status = 'delivered', delivered_at = ? WHERE id = ?")->execute([$r76cShift($r76cRefundAt($r76cOne), -3600), $r76cOneFirst]);
    assert_equals([[5000, 'succeeded', $r76cReceivable]], $r76cRefunds($r76cOne), 'R76 low 7a: the order as the code before R74 left it, one credit note set against the debt');
    $r76cMigrate();
    $r76cOneAfter = $r76cState($r76cOne, (int)$r76cOneRma);
    assert_equals([[[2000, 'pending', ''], [3000, 'succeeded', $r76cReceivable]], 'received', 1, 0], $r76cOneAfter,
        'R76 low 7a: of the credit note set against the debt the C x2 paid at the door (20 €) awaits its payout, the refused P (30 €) stays set against the debt (was: skipped, never paid back)');

    // Low 7a, a line of both: C x3, one unit delivered, one refused, the rest cancelled; the shop's credit of C x2 against
    // the debt stays so, the 10 € paid at the door for the delivered C is flagged to be paid back by hand.
    $r76cHalf = $r76cOrder('r76c-half', [[97651, 'R76C-C', 3, 1000]]);
    $r76cHalfFirst = $r76cShip($r76cHalf, [0 => 1], 1000);
    $r76cTrack($r76cShip($r76cHalf, [0 => 1], 1000), 'failed');
    OrderWorkflow::transition($r76cHalf, 'cancelled', 'R76C rest out of stock');
    [, $r76cHalfRma] = $r76cOldShopReturn($r76cHalf, [(int)Orders::items($r76cHalf)[0]['id'] => 2], $r76cHalfFirst);
    $r76cCredit($r76cHalf, (int)$r76cHalfRma);
    $pdo->prepare("UPDATE shipments SET tracking_status = 'delivered', delivered_at = ? WHERE id = ?")->execute([$r76cShift($r76cRefundAt($r76cHalf), -3600), $r76cHalfFirst]);
    $r76cMigrate();
    $r76cHalfAfter = $r76cState($r76cHalf, (int)$r76cHalfRma);
    assert_equals([[[2000, 'succeeded', $r76cReceivable]], 'refunded', 2, 1000], $r76cHalfAfter,
        'R76 low 7a: a line of a delivered and a refused unit credited together against the debt stays so; its 10 € paid at the door is flagged to be paid back');

    // Low 7b: the shop's return of the refused P left awaiting a payout by R75 (its refunds not set against the debt then)
    // is set against the debt: nothing was paid for it.
    $r76cWait = $r76cOrder('r76c-wait', [[97651, 'R76C-C', 2, 1000], [97652, 'R76C-P', 1, 3000]]);
    $r76cTrack($r76cShip($r76cWait, [0 => 2], 2000), 'delivered');
    $r76cWaitSecond = $r76cShip($r76cWait, [1 => 1], 3000);
    OrderWorkflow::transition($r76cWait, 'cancelled', 'R76C customer cancelled after shipping');
    $r76cTrack($r76cWaitSecond, 'failed');
    [, $r76cWaitRma] = Rma::create($r76cWait, null, 'refused parcel back', [(int)Orders::items($r76cWait)[1]['id'] => 1], 'SK6807200002891987426353');
    $r76cCredit($r76cWait, (int)$r76cWaitRma);
    $pdo->prepare("UPDATE order_refunds SET status = 'pending', payment_reference = NULL WHERE order_id = ?")->execute([$r76cWait]);
    $pdo->prepare('UPDATE rma_items SET refunded_quantity = 0 WHERE rma_id = ?')->execute([(int)$r76cWaitRma]);
    $pdo->prepare("UPDATE rma_requests SET status = 'received' WHERE id = ?")->execute([(int)$r76cWaitRma]);
    $r76cMigrate();
    $r76cWaitAfter = $r76cState($r76cWait, (int)$r76cWaitRma);
    assert_equals([[[3000, 'succeeded', $r76cReceivable]], 'refunded', 1, 0], $r76cWaitAfter,
        'R76 low 7b: the refused parcel\'s return awaiting a payout is set against the debt, its unit refunded, the return closed (was: 30 € awaiting a payout never paid)');

    // Low 7b: R74's payout of C x2 delivered and P x1 refused in one credit note: the payout keeps the C (20 €), the P
    // (30 €) moves to a refund set against the debt.
    $r76cBoth = $r76cOrder('r76c-both', [[97651, 'R76C-C', 2, 1000], [97652, 'R76C-P', 1, 3000]]);
    $r76cBothFirst = $r76cShip($r76cBoth, [0 => 2], 2000);
    $r76cTrack($r76cShip($r76cBoth, [1 => 1], 3000), 'failed');
    OrderWorkflow::transition($r76cBoth, 'cancelled', 'R76C customer cancelled after shipping');
    $r76cBothItems = Orders::items($r76cBoth);
    [, $r76cBothRma] = $r76cOldShopReturn($r76cBoth, [(int)$r76cBothItems[0]['id'] => 2, (int)$r76cBothItems[1]['id'] => 1], $r76cBothFirst);
    $r76cBothRma = (int)$r76cBothRma;
    $r76cCredit($r76cBoth, $r76cBothRma);
    $pdo->prepare("UPDATE order_refunds SET status = 'pending', payment_reference = NULL WHERE order_id = ?")->execute([$r76cBoth]);
    $pdo->prepare('UPDATE rma_items SET refunded_quantity = 0 WHERE rma_id = ?')->execute([$r76cBothRma]);
    $pdo->prepare("UPDATE rma_requests SET status = 'received' WHERE id = ?")->execute([$r76cBothRma]);
    $pdo->prepare("UPDATE shipments SET tracking_status = 'delivered', delivered_at = ? WHERE id = ?")->execute([$r76cShift($r76cRefundAt($r76cBoth), -3600), $r76cBothFirst]);
    $r76cMigrate();
    $r76cBothAfter = [$r76cState($r76cBoth, $r76cBothRma), array_map(static fn(array $item): int => (int)$item['refunded_quantity'], Rma::items($r76cBothRma)),
        array_map('intval', $pdo->query("SELECT ci.quantity FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id WHERE r.order_id = {$r76cBoth} AND r.status = 'pending' ORDER BY ci.id")->fetchAll(PDO::FETCH_COLUMN))];
    assert_equals([[[[2000, 'pending', ''], [3000, 'succeeded', $r76cReceivable]], 'received', 1, 0], [0, 1], [2]], $r76cBothAfter,
        'R76 low 7b: the payout of paid and refused lines keeps the C x2 paid at the door (20 €); the refused P x1 (30 €) is set against the debt, its unit refunded (was: 50 € awaiting a payout)');

    $r76cMigrate();
    assert_equals($r76cBothAfter, [$r76cState($r76cBoth, $r76cBothRma), array_map(static fn(array $item): int => (int)$item['refunded_quantity'], Rma::items($r76cBothRma)),
        array_map('intval', $pdo->query("SELECT ci.quantity FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id WHERE r.order_id = {$r76cBoth} AND r.status = 'pending' ORDER BY ci.id")->fetchAll(PDO::FETCH_COLUMN))],
        'R76 low 7b: run again, the split payout stays as it is');
    assert_equals([$r76cEarlyBefore, $r76cOneAfter, $r76cHalfAfter, $r76cWaitAfter],
        [$r76cState($r76cEarly, $r76cEarlyRma), $r76cState($r76cOne, (int)$r76cOneRma), $r76cState($r76cHalf, (int)$r76cHalfRma), $r76cState($r76cWait, (int)$r76cWaitRma)],
        'R76 medium 4, low 7: the migration run again changes nothing');
} catch (Throwable $e) {
    $r76cFail('upgrade', $e);
}

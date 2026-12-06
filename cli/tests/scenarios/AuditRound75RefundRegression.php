<?php
$pdo ??= test_commerce_fixture();

// R75 (review round 33, medium 1): cash on delivery in two parcels, the first delivered (its cash collected at the door), the
// second refused: whether a return is paid out or set against what the order owes is decided by the returned units, not by
// the order. Was: once any parcel's cash was collected every return was paid out, so the 30 € of goods the customer refused
// (never paid) awaited a payout, the order still "owed" them and the carrier's 80 € remittance was refused.
echo "\n--- Audit round 75: a return of cash on delivery paid out or set against the debt by parcel ---\n";

Bootstrap::initStoreContext('/', '', 'default');
$r75rFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R75 refund {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

try {
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r75rCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (store_id, code, name, priority, is_default) VALUES ('default', 'r75r-wh', 'R75R', -75, 0)");
    $r75rWh = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r75r-wh'")->fetchColumn();
    $pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy) VALUES
        (97551, 'default', {$r75rCategory}, 'R75R-A', 'r75r-a', 'simple', 'R75R A', 4000, 'eur', 100, 'active', 'deny'),
        (97552, 'default', {$r75rCategory}, 'R75R-B', 'r75r-b', 'simple', 'R75R B', 3000, 'eur', 100, 'active', 'deny')");
    Warehouse::setStock($r75rWh, 'R75R-A', 100, 'count', 'test', 'r75r-opening-a');
    Warehouse::setStock($r75rWh, 'R75R-B', 100, 'count', 'test', 'r75r-opening-b');

    $r75rLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => $price, 'attrs' => []];
    // A x2 (80 €) and B x2 (60 €) by cash on delivery, accepted and unpaid, its invoice issued (140 €).
    // $off: cents off the A line (a discount that leaves its gross odd: 79,99 € for two units).
    $r75rOrder = static function (string $code, int $off = 0) use ($pdo, $r75rLine): int {
        $orderId = Orders::create([$r75rLine(97551, 'R75R-A', 2, 4000), $r75rLine(97552, 'R75R-B', 2, 3000)],
            ['name' => 'R75R', 'email' => $code . '@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $context = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
        $vatLine = static fn(int $id, string $sku, int $qty, int $price): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty,
            'total' => $price * $qty, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur',
            'price_formatted' => '', 'total_formatted' => ''];
        $vatItems = Cart::applyVat(['items' => [$vatLine(97551, 'R75R-A', 2, 4000), $vatLine(97552, 'R75R-B', 2, 3000)], 'subtotal' => 14000, 'currency' => 'eur'], $context)['items'];
        $snapshot = VatService::buildSnapshot($vatItems, $context, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]
            + ($off > 0 ? ['discount' => $off, 'line_discounts' => [0 => $off]] : []));
        $pdo->prepare("UPDATE orders SET status = 'processing', payment_method = 'cod', payment_method_snapshot = ?, vat_scenario = 'domestic', financial_snapshot = ?, total = total - ? WHERE id = ?")
            ->execute([json_encode(['code' => 'cod', 'service_type' => 'cod']), json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $off, $orderId]);
        assert_true(InvoiceService::issue($orderId) !== null, 'R75 refund: the invoice of the accepted order is issued');
        return $orderId;
    };
    // Ship [item index => units] in one parcel carrying $cod cash on delivery; returns the shipment id.
    $r75rShip = static function (int $orderId, array $byIndex, int $cod) use ($pdo, $r75rWh): int {
        $items = Orders::items($orderId);
        $lines = [];
        foreach ($byIndex as $index => $quantity) $lines[] = ['order_item_id' => (int)$items[$index]['id'], 'sku' => (string)$items[$index]['sku'], 'quantity' => $quantity];
        $parcel = Fulfillment::createShipment($orderId, $r75rWh, $lines, 'r75r-parcel-' . $orderId . '-' . json_encode($byIndex));
        Fulfillment::ship($parcel, 'gls', 'R75R' . $orderId . 'P' . $parcel);
        $pdo->prepare('UPDATE shipments SET cod_amount = ? WHERE id = ?')->execute([$cod, $parcel]);
        return $parcel;
    };
    $r75rTrack = static function (int $parcel, string $status) use ($pdo): void {
        $shipment = $pdo->query("SELECT * FROM shipments WHERE id = {$parcel}")->fetch(PDO::FETCH_ASSOC);
        (new ReflectionMethod(ShippingService::class, 'applyShipmentTracking'))
            ->invoke(null, $shipment, 'gls', (string)$shipment['tracking_number'], $status, 'r75r-' . $status . '-' . $parcel);
    };
    // Open, receive and credit a return of [item index => units]; returns [rma id, credit key].
    $r75rReturn = static function (int $orderId, array $byIndex, string $key = ''): array {
        $items = Orders::items($orderId);
        $units = [];
        foreach ($byIndex as $index => $quantity) $units[(int)$items[$index]['id']] = $quantity;
        [$ok, $rma, $error] = Rma::create($orderId, null, 'return', $units, 'SK6807200002891987426353');
        assert_true($ok, 'R75 refund: the return is opened (' . (string)$error . ')');
        Rma::setStatus((int)$rma, 'approved');
        $decisions = [];
        foreach (Rma::items((int)$rma) as $item) $decisions[(int)$item['id']] = ['quantity' => (int)$item['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rma, $decisions, 'r75r-receive-' . $rma);
        $key = $key !== '' ? $key : 'r75r-credit-' . $rma;
        InvoiceService::credit((int)InvoiceService::byOrderId($orderId)['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), $key, false, false);
        return [(int)$rma, $key];
    };
    $r75rItemRefunds = static fn(int $orderId): array => array_map(static fn(array $row): array => [(int)$row['amount'], (string)$row['status'], (string)$row['payment_reference']],
        $pdo->query('SELECT amount, status, payment_reference FROM order_refunds WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r75rLedger = static fn(int $orderId): array => array_map(static fn(array $row): array => [(string)$row['status'], (int)$row['amount']],
        $pdo->query('SELECT status, amount FROM payment_transactions WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    $r75rReceivable = ManualRefundPayout::RECEIVABLE_REFERENCE;
} catch (Throwable $e) {
    $r75rFail('setup', $e);
}

try {
    // --- The reviewer's scenario: parcel 1 (A x2, 80 €) delivered, parcel 2 (B x1, 30 €) refused, the rest cancelled -----
    $r75rN1 = $r75rOrder('r75r-n1');
    $r75rN1First = $r75rShip($r75rN1, [0 => 2], 8000);
    $r75rN1Second = $r75rShip($r75rN1, [1 => 1], 3000);
    $r75rTrack($r75rN1First, 'delivered');
    OrderWorkflow::transition($r75rN1, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rN1Second, 'failed');
    $r75rReturn($r75rN1, [1 => 1]);
    assert_equals([[[3000, 'succeeded', $r75rReceivable]], 0],
        [$r75rItemRefunds($r75rN1), PaymentService::debt(Orders::byId($r75rN1))],
        'R75 medium 1: the refused parcel\'s 30 € credited lower what the order owes, nothing awaits a payout (was: 30 € pending payout to the customer, 30 € still "owed")');
    assert_equals([0, false, [['cancelled_unpaid', 3000], ['paid', 8000]]],
        [PaymentService::adminPaymentShortfall(Orders::byId($r75rN1), 'paid', 8000),
            PaymentService::recordAdminPayment(Orders::byId($r75rN1), 'paid', 8000, 'carrier remittance parcel 1', 'r75r-admin'), $r75rLedger($r75rN1)],
        'R75 medium 1: the carrier\'s 80 € remittance is recorded as is, nothing flagged (was: refused, 30 € short; only 110 € could be recorded)');
} catch (Throwable $e) {
    $r75rFail('refused parcel', $e);
}

try {
    // --- One return of A x1 (delivered parcel, paid at the door) and the refused B x1: two credit notes ----------------
    $r75rMixed = $r75rOrder('r75r-mixed');
    $r75rMixedFirst = $r75rShip($r75rMixed, [0 => 2], 8000);
    $r75rMixedSecond = $r75rShip($r75rMixed, [1 => 1], 3000);
    $r75rTrack($r75rMixedFirst, 'delivered');
    OrderWorkflow::transition($r75rMixed, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rMixedSecond, 'failed');
    [$r75rMixedRma, $r75rMixedKey] = $r75rReturn($r75rMixed, [0 => 1, 1 => 1]);
    assert_equals([[3000, 'succeeded', $r75rReceivable], [4000, 'pending', '']], $r75rItemRefunds($r75rMixed),
        'R75 medium 1: the refused B is set against the debt, the A paid at the door awaits its payout, each on its own credit note (was: 70 € paid out)');
    $r75rNotes = (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE order_id = {$r75rMixed} AND type = 'credit_note'")->fetchColumn();
    $r75rAgain = InvoiceService::credit((int)InvoiceService::byOrderId($r75rMixed)['id'], $r75rMixedRma,
        array_column(Rma::items($r75rMixedRma), 'received_quantity', 'id'), $r75rMixedKey, false, false);
    assert_equals([4000, $r75rNotes], [-(int)$r75rAgain['total_gross'], (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE order_id = {$r75rMixed} AND type = 'credit_note'")->fetchColumn()],
        'R75 medium 1: the same credit repeated under its key returns the payout credit note and issues nothing more');
    assert_equals([0, 0], [PaymentService::debt(Orders::byId($r75rMixed)), PaymentService::adminPaymentShortfall(Orders::byId($r75rMixed), 'paid', 8000)],
        'R75 medium 1: nothing is owed and the carrier\'s 80 € can be recorded');
} catch (Throwable $e) {
    $r75rFail('mixed return', $e);
}

try {
    // --- B x2 split over two parcels, one delivered and one refused: the refused unit comes back first ----------------
    $r75rSplit = $r75rOrder('r75r-split');
    $r75rSplitFirst = $r75rShip($r75rSplit, [0 => 1, 1 => 1], 7000);
    $r75rSplitSecond = $r75rShip($r75rSplit, [1 => 1], 3000);
    $r75rTrack($r75rSplitFirst, 'delivered');
    OrderWorkflow::transition($r75rSplit, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rSplitSecond, 'failed');
    $r75rReturn($r75rSplit, [1 => 1]);
    assert_equals([[3000, 'succeeded', $r75rReceivable]], $r75rItemRefunds($r75rSplit),
        'R75 medium 1: the first B returned is the refused one, set against the 30 € still owed');
    $r75rReturn($r75rSplit, [1 => 1]);
    assert_equals([[3000, 'succeeded', $r75rReceivable], [3000, 'pending', '']], $r75rItemRefunds($r75rSplit),
        'R75 medium 1: the second B returned came in the delivered parcel, paid at the door: it awaits its payout');
} catch (Throwable $e) {
    $r75rFail('split line', $e);
}

try {
    // --- Capability review 807: the same split B x2, but the customer's own return of the B received comes first ---------
    $pdo->exec("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', 'r75r-own@example.test', '!test!', 'R75R Own', 'active')");
    $r75rOwnCustomer = (int)$pdo->lastInsertId();
    $r75rOwn = $r75rOrder('r75r-own');
    $pdo->prepare('UPDATE orders SET customer_id = ? WHERE id = ?')->execute([$r75rOwnCustomer, $r75rOwn]);
    $r75rOwnFirst = $r75rShip($r75rOwn, [0 => 1, 1 => 1], 7000);
    $r75rOwnSecond = $r75rShip($r75rOwn, [1 => 1], 3000);
    $r75rTrack($r75rOwnFirst, 'delivered');
    OrderWorkflow::transition($r75rOwn, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rOwnSecond, 'failed');
    [$r75rOwnOk, $r75rOwnRma, $r75rOwnError] = Rma::create($r75rOwn, $r75rOwnCustomer, 'withdrawal', [(int)Orders::items($r75rOwn)[1]['id'] => 1], 'SK6807200002891987426353');
    assert_true($r75rOwnOk, 'R75 review 807: the customer opens the return of the B received (' . (string)$r75rOwnError . ')');
    Rma::setStatus((int)$r75rOwnRma, 'approved');
    $r75rOwnItem = Rma::items((int)$r75rOwnRma)[0];
    Rma::receive((int)$r75rOwnRma, [(int)$r75rOwnItem['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r75r-receive-own');
    InvoiceService::credit((int)InvoiceService::byOrderId($r75rOwn)['id'], (int)$r75rOwnRma, InvoiceService::creditableQuantities((int)$r75rOwnRma), 'r75r-credit-own', false, false);
    assert_equals([[3000, 'pending', '']], $r75rItemRefunds($r75rOwn),
        'R75 review 807: the customer\'s return of the B paid at the door awaits its payout although the refused B was not credited yet (was: set against the debt, nothing paid out)');
    $r75rReturn($r75rOwn, [1 => 1]);
    assert_equals([[3000, 'pending', ''], [3000, 'succeeded', $r75rReceivable]], $r75rItemRefunds($r75rOwn),
        'R75 review 807: the shop\'s return of the refused B afterwards is set against the 30 € still owed (was: awaited a payout)');
    assert_equals(0, PaymentService::debt(Orders::byId($r75rOwn)), 'R75 review 807: nothing is owed once both B are back');
} catch (Throwable $e) {
    $r75rFail('customer first', $e);
}

try {
    // --- R75 (low 4): an order in flight at the upgrade: before R74 the return of goods paid at the door was credited
    // against the "debt" (succeeded 'unpaid-invoice'); the migration turns it into the payout it is now ------------------
    $r75rOld = $r75rOrder('r75r-upgrade');
    $r75rOldFirst = $r75rShip($r75rOld, [0 => 2], 8000);
    $r75rOldSecond = $r75rShip($r75rOld, [1 => 1], 3000);
    $r75rTrack($r75rOldFirst, 'delivered');
    OrderWorkflow::transition($r75rOld, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rOldSecond, 'failed');
    $r75rReturn($r75rOld, [1 => 1]);
    [$r75rOldRma] = $r75rReturn($r75rOld, [0 => 2]);
    $r75rOldRefund = (int)$pdo->query("SELECT id FROM order_refunds WHERE order_id = {$r75rOld} AND status = 'pending'")->fetchColumn();
    // What the code before R74 did with it: set against the unpaid invoice, its units refunded, the return closed.
    Rma::completeRefund($r75rOldRefund, ManualRefundPayout::RECEIVABLE_REFERENCE);
    assert_equals([[3000, 'succeeded', $r75rReceivable], [8000, 'succeeded', $r75rReceivable]], $r75rItemRefunds($r75rOld),
        'R75 low 4: the order as the code before R74 left it, both returns set against the debt');
    $r75rMigration = require TEST_CLI_DIR . '/../migrations/20261205090000_cod_door_cash_returns_paid_out.php';
    $r75rMigration->up($pdo, !Db::isMysql());
    $r75rAfter = [$r75rItemRefunds($r75rOld), (string)Rma::byId($r75rOldRma)['status'], array_sum(array_map('intval', array_column(Rma::items($r75rOldRma), 'refunded_quantity')))];
    assert_equals([[[3000, 'succeeded', $r75rReceivable], [8000, 'pending', '']], 'received', 0], $r75rAfter,
        'R75 low 4: the return of the goods paid at the door awaits its payout again (its units not refunded, the return open); the refused parcel\'s stays set against the debt (was: the customer\'s 80 € never paid back)');
    $r75rMigration->up($pdo, !Db::isMysql());
    assert_equals($r75rAfter, [$r75rItemRefunds($r75rOld), (string)Rma::byId($r75rOldRma)['status'], array_sum(array_map('intval', array_column(Rma::items($r75rOldRma), 'refunded_quantity')))],
        'R75 low 4: the migration run again changes nothing');
    assert_equals(true, ManualRefundPayout::confirm($r75rOld, $r75rOldRefund, 'r75r-admin', 'sent by transfer'),
        'R75 low 4: the admin confirms the payout');
    // Capability review 807: the customer's own return of the B received of a line split over a delivered and a refused
    // parcel, set against the debt before R74 while the refused B was never credited, is a payout as well.
    $r75rOwnOld = $r75rOrder('r75r-own-upgrade');
    $pdo->prepare('UPDATE orders SET customer_id = ? WHERE id = ?')->execute([$r75rOwnCustomer, $r75rOwnOld]);
    $r75rTrack($r75rShip($r75rOwnOld, [0 => 1, 1 => 1], 7000), 'delivered');
    $r75rOwnOldSecond = $r75rShip($r75rOwnOld, [1 => 1], 3000);
    OrderWorkflow::transition($r75rOwnOld, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rOwnOldSecond, 'failed');
    [, $r75rOwnOldRma] = Rma::create($r75rOwnOld, $r75rOwnCustomer, 'withdrawal', [(int)Orders::items($r75rOwnOld)[1]['id'] => 1], 'SK6807200002891987426353');
    Rma::setStatus((int)$r75rOwnOldRma, 'approved');
    Rma::receive((int)$r75rOwnOldRma, [(int)Rma::items((int)$r75rOwnOldRma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r75r-receive-own-old');
    InvoiceService::credit((int)InvoiceService::byOrderId($r75rOwnOld)['id'], (int)$r75rOwnOldRma, InvoiceService::creditableQuantities((int)$r75rOwnOldRma), 'r75r-credit-own-old', false, false);
    Rma::completeRefund((int)$pdo->query("SELECT id FROM order_refunds WHERE order_id = {$r75rOwnOld} AND status = 'pending'")->fetchColumn(), ManualRefundPayout::RECEIVABLE_REFERENCE);
    $r75rMigration->up($pdo, !Db::isMysql());
    assert_equals([[3000, 'pending', '']], $r75rItemRefunds($r75rOwnOld),
        'R75 review 807: the migration turns the customer\'s return of a split line\'s B paid at the door into its payout (was: left set against the debt, the refused B taking its place)');
} catch (Throwable $e) {
    $r75rFail('upgrade', $e);
}

try {
    // --- R75 (low 14): A x2 at 79,99 € shipped one unit per parcel, the rest (B x2) cancelled: the parcels collect the
    // shipped slice exactly, so the rest charged nothing equals its closing credit note ------------------------------
    $r75rCent = $r75rOrder('r75r-cent', 1);
    $r75rCentParcels = [];
    foreach ([1, 2] as $r75rN) {
        $r75rItems = Orders::items($r75rCent);
        $r75rParcel = Fulfillment::createShipment($r75rCent, $r75rWh, [['order_item_id' => (int)$r75rItems[0]['id'], 'sku' => 'R75R-A', 'quantity' => 1]], 'r75r-cent-' . $r75rN);
        Fulfillment::ship($r75rParcel, 'gls', 'R75RC' . $r75rParcel);
        $pdo->prepare('UPDATE shipments SET cod_amount = ? WHERE id = ?')->execute([ShippingService::parcelCodAmount(Orders::byId($r75rCent), $r75rParcel), $r75rParcel]);
        $r75rCentParcels[] = $r75rParcel;
    }
    assert_equals(7999, (int)$pdo->query("SELECT SUM(cod_amount) FROM shipments WHERE order_id = {$r75rCent}")->fetchColumn(),
        'R75 low 14: the two parcels of A together collect the line\'s 79,99 € (was: 39,99 € each, 79,98 €)');
    OrderWorkflow::transition($r75rCent, 'cancelled', 'R75R rest out of stock');
    $r75rClosure = InvoiceService::creditClosure($r75rCent);
    $r75rDocs = (int)$pdo->query("SELECT COALESCE(SUM(total_gross), 0) FROM invoices WHERE order_id = {$r75rCent} AND status = 'issued'")->fetchColumn();
    assert_equals([6000, 7999, 7999], [-(int)($r75rClosure['total_gross'] ?? 0), PaymentService::chargedTotal(Orders::byId($r75rCent)), $r75rDocs],
        'R75 low 14: the rest is charged nothing and credited 60 €, the documents are the 79,99 € charged (was: 60,01 € uncharged, documents 1 cent above the money)');
} catch (Throwable $e) {
    $r75rFail('cent', $e);
}

try {
    // --- R75 (low 7): the refused parcel's B credited against the debt before parcel 1 (A x2, 80 €) is delivered: the order
    // owes 0 and its door holds 80 €; the carrier's 79 € (its fee kept) is short, and what is recorded is what was entered -
    $r75rShort = $r75rOrder('r75r-short');
    $r75rShortFirst = $r75rShip($r75rShort, [0 => 2], 8000);
    $r75rShortSecond = $r75rShip($r75rShort, [1 => 1], 3000);
    OrderWorkflow::transition($r75rShort, 'cancelled', 'R75R rest out of stock');
    $r75rTrack($r75rShortSecond, 'failed');
    $r75rReturn($r75rShort, [1 => 1]);
    $r75rTrack($r75rShortFirst, 'delivered');
    $r75rShortOrder = Orders::byId($r75rShort);
    $r75rShortRefused = false;
    try {
        PaymentService::recordAdminPayment($r75rShortOrder, 'paid', 7900, 'carrier remittance less fee', 'r75r-admin');
    } catch (InvalidArgumentException) {
        $r75rShortRefused = true;
    }
    assert_equals([0, 100, true, [['cancelled_unpaid', 3000]]],
        [PaymentService::debt($r75rShortOrder), PaymentService::adminPaymentShortfall($r75rShortOrder, 'paid', 7900), $r75rShortRefused, $r75rLedger($r75rShort)],
        'R75 low 7: 79 € for the 80 € collected at the door of a cancelled order owing nothing else is 1 € short and refused (was: accepted and booked as 80 €)');
    assert_equals([false, [['cancelled_unpaid', 3000], ['paid', 8000]]],
        [PaymentService::recordAdminPayment(Orders::byId($r75rShort), 'paid', 8000, 'carrier remittance parcel 1', 'r75r-admin'), $r75rLedger($r75rShort)],
        'R75 low 7: the 80 € collected is recorded as entered, nothing flagged');
} catch (Throwable $e) {
    $r75rFail('cod shortcut', $e);
}

try {
    // --- R75 (low 8): a bank transfer order delivered unpaid, every unit returned and credited on its unpaid invoice ------
    $r75rZero = $r75rOrder('r75r-zero');
    $pdo->prepare("UPDATE orders SET payment_method = 'bank_transfer', payment_method_snapshot = ? WHERE id = ?")
        ->execute([json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $r75rZero]);
    $r75rShip($r75rZero, [0 => 2, 1 => 2], 0);
    $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = {$r75rZero}");
    $r75rAwaitingIds = static fn(): array => array_map(static fn(array $row): int => (int)$row['id'], OfflinePaymentQueue::awaiting());
    assert_true(in_array($r75rZero, $r75rAwaitingIds(), true), 'R75 low 8: the unpaid delivered order awaits its transfer');
    [$r75rZeroRma, $r75rZeroKey] = $r75rReturn($r75rZero, [0 => 2, 1 => 2]);
    $r75rZeroCredit = InvoiceService::credit((int)InvoiceService::byOrderId($r75rZero)['id'], $r75rZeroRma, array_column(Rma::items($r75rZeroRma), 'received_quantity', 'id'), $r75rZeroKey, false, false);
    $r75rZeroRefused = false;
    try {
        OfflinePaymentQueue::confirm($r75rZero, 'r75r-admin', 'transfer');
    } catch (DomainException) {
        $r75rZeroRefused = true;
    }
    $r75rZeroNow = Orders::byId($r75rZero);
    assert_equals([0, false, true, [], 'pending', 'delivered'],
        [PaymentService::debt($r75rZeroNow), in_array($r75rZero, $r75rAwaitingIds(), true), $r75rZeroRefused, $r75rLedger($r75rZero),
            (string)$r75rZeroNow['payment_status'], (string)$r75rZeroNow['status']],
        'R75 low 8: the order owing nothing leaves Awaiting payments and "Transfer received" is refused, nothing booked (was: listed with 0,00 €, a 0 € payment booked it paid)');
    assert_equals(false, PaymentService::recordDebtPaid($r75rZero, 'admin.offline_payment_received', 'r75r-zero-direct', []),
        'R75 low 8: and under the order lock nothing owed records nothing');
    // R76 (review round 34, low 9): nor does the order page's "Paid" with the amount left empty.
    $r76lZeroRefused = false;
    try {
        PaymentService::recordAdminPayment($r75rZeroNow, 'paid', 0, 'r76', 'r75r-admin');
    } catch (DomainException) {
        $r76lZeroRefused = true;
    }
    assert_equals([true, [], 'pending'], [$r76lZeroRefused, $r75rLedger($r75rZero), (string)Orders::byId($r75rZero)['payment_status']],
        'R76 low 9: "Paid" on the order page of an order owing nothing is refused, nothing booked (was: Paid 0,00 €, its digital delivery queued)');
    assert_equals(I18n::format('admin.rma.credited_against_debt', ['id' => $r75rZeroRma, 'amount' => I18n::price(14000, 'eur')]),
        ManualRefundPayout::rmaCreditMessage($r75rZeroNow, $r75rZeroRma, $r75rZeroCredit),
        'R75 low 8: the admin reads that the 140 € were taken off what the order owes (was: "140 € awaits its payout, send the money")');
    // The return of goods paid at the door awaits its payout and says so (the mixed return above).
    assert_equals(I18n::format('admin.rma.payout_awaiting', ['id' => $r75rMixedRma, 'amount' => I18n::price(4000, 'eur')]),
        ManualRefundPayout::rmaCreditMessage(Orders::byId($r75rMixed), $r75rMixedRma, $r75rAgain),
        'R75 low 8: a return paid at the door names its payout');
} catch (Throwable $e) {
    $r75rFail('awaiting zero', $e);
}

try {
    // --- R75 (low 9): the admin's payment messages, the manual refund form and the cash collected at the door ------------
    if (!function_exists('pageOrder')) {
        if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
        require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php';
    }
    $r75rPage = static function (int $orderId): string {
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
    $r75rEn = require dirname(TEST_CLI_DIR) . '/lang/en.php';
    assert_equals([false, true, false, true], [str_contains($r75rEn['admin.order.msg.paid_partial'], 'order total'), str_contains($r75rEn['admin.order.msg.paid_partial'], 'owes'),
        str_contains($r75rEn['admin.order.msg.paid_over'], 'order total'), str_contains($r75rEn['admin.order.msg.paid_over'], 'owed')],
        'R75 low 9: the payment messages name what the order owes, not its total (was: "153,76 € more than the order total 41,98 €" of a 195,74 € order)');
    // R76 (review round 34, low 11): the cash collected at the door is named only when some was (was: on every order).
    $r76lOrdersSource = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php');
    assert_equals([false, true, true],
        [str_contains($r75rEn['admin.order.msg.paid_partial'], 'door'), str_contains($r75rEn['admin.order.msg.paid_partial_cod'], 'door'),
         preg_match("/PaymentService::codCollected\(\\\$order\) > 0 \? 'admin\.order\.msg\.paid_partial_cod' : 'admin\.order\.msg\.paid_partial'/", $r76lOrdersSource) === 1],
        'R76 low 11: a partial payment of an order with no cash on delivery collected does not mention the door (was: on an invoice or transfer order too)');
    // A bank transfer order of 140 €, delivered unpaid, B x2 (60 €) returned and credited on the unpaid invoice; the
    // customer then pays the original 140 €: 60 € above what it owes.
    $r75rOver = $r75rOrder('r75r-over');
    $pdo->prepare("UPDATE orders SET payment_method = 'bank_transfer', payment_method_snapshot = ? WHERE id = ?")
        ->execute([json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $r75rOver]);
    $r75rShip($r75rOver, [0 => 2, 1 => 2], 0);
    $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = {$r75rOver}");
    $r75rReturn($r75rOver, [1 => 2]);
    PaymentService::recordAdminPayment(Orders::byId($r75rOver), 'paid', 14000, 'the original invoice', 'r75r-admin');
    $r75rOverPage = $r75rPage($r75rOver);
    assert_true(preg_match('/data-manual-refund.*?name="amount"[^>]*value="([^"]*)"/s', $r75rOverPage, $r75rOverValue) === 1, 'R75 low 9: the manual refund form is offered');
    assert_equals([6000, Money::decimal(6000, 'eur')], [PaymentService::excessOutstanding(Orders::byId($r75rOver)), $r75rOverValue[1] ?? ''],
        'R75 low 9: the manual refund is pre-filled with the 60 € overpayment (was: the whole 140 €, which also refunded the goods kept with a credit note)');
    // Cash on delivery: parcel 1 (80 €) delivered, its cash not recorded yet (the mixed return above).
    assert_true(str_contains($r75rPage($r75rMixed), 'data-cod-collected') && str_contains($r75rPage($r75rMixed), (string)I18n::price(8000, 'eur')),
        'R75 low 9: the order page shows the 80 € collected at the door (was: nowhere)');
    assert_true(!str_contains($r75rOverPage, 'data-cod-collected'), 'R75 low 9: ... and no such line where nothing was collected');
} catch (Throwable $e) {
    $r75rFail('payment form', $e);
}

try {
    // --- R75 (low 6): forints (whole units), A 4 999 Ft x3 at the standard rate and B 1 299 Ft x2 at the reduced rate, 15 %
    // off; paid, A x2 and B x1 shipped, the rest cancelled and refunded in whole forints, then the shipped units returned:
    // the rest's credit note rounds the rate the return gives the rounding back at, so the order nets to 0 Ft ----------
    $r75rHufVat = static fn(int $id, string $sku, int $qty, int $price, string $class): array => ['product_id' => $id, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => $qty,
        'total' => $price * $qty, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => $class, 'currency' => 'huf',
        'price_formatted' => '', 'total_formatted' => ''];
    $r75rHuf = Orders::create([$r75rLine(97551, 'R75R-A', 3, 499900), $r75rLine(97552, 'R75R-B', 2, 129900)],
        ['name' => 'R75R', 'email' => 'r75r-huf@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $r75rHufContext = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
    $r75rHufItems = Cart::applyVat(['items' => [$r75rHufVat(97551, 'R75R-A', 3, 499900, 'standard'), $r75rHufVat(97552, 'R75R-B', 2, 129900, 'reduced')],
        'subtotal' => 1759500, 'currency' => 'huf'], $r75rHufContext)['items'];
    $r75rHufSnapshot = VatService::buildSnapshot($r75rHufItems, $r75rHufContext, ['currency' => 'huf', 'effective_date' => ShopTime::date('Y-m-d'), 'discount' => 263925]);
    $r75rHufTotal = 1759500 - 263925;
    $pdo->prepare("UPDATE orders SET status = 'processing', currency = 'huf', payment_method = 'bank_transfer', payment_method_snapshot = ?, vat_scenario = 'domestic', financial_snapshot = ?, subtotal = 1759500, total = ? WHERE id = ?")
        ->execute([json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), json_encode($r75rHufSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $r75rHufTotal, $r75rHuf]);
    assert_true(InvoiceService::issue($r75rHuf) !== null, 'R75 low 6: the invoice of the forint order is issued');
    $r75rHufInvoice = InvoiceService::byOrderId($r75rHuf);
    assert_equals(2, count(json_decode((string)$r75rHufInvoice['vat_breakdown'], true)), 'R75 low 6: the invoice has two VAT rates');
    PaymentService::recordAdminPayment(Orders::byId($r75rHuf), 'paid', 0, 'R75R transfer', 'r75r-admin');
    $r75rHufItemsNow = Orders::items($r75rHuf);
    $r75rHufParcel = Fulfillment::createShipment($r75rHuf, $r75rWh, [['order_item_id' => (int)$r75rHufItemsNow[0]['id'], 'sku' => 'R75R-A', 'quantity' => 2],
        ['order_item_id' => (int)$r75rHufItemsNow[1]['id'], 'sku' => 'R75R-B', 'quantity' => 1]], 'r75r-huf-parcel');
    Fulfillment::ship($r75rHufParcel, 'gls', 'R75RH' . $r75rHufParcel);
    OrderWorkflow::transition($r75rHuf, 'cancelled', 'R75R rest out of stock');
    $r75rHufRest = (int)Fulfillment::unshippedGross($r75rHuf);
    // The rest's money goes back (the refund job's credit note of the refund ledger).
    $r75rHufRestNote = InvoiceService::creditRefund($r75rHuf, $r75rHufRest, 'r75r-huf-rest');
    $r75rHufCredit = 0;
    foreach ([0 => 2, 1 => 1] as $r75rHufIndex => $r75rHufUnits) {
        for ($r75rHufK = 0; $r75rHufK < $r75rHufUnits; $r75rHufK++) {
            [$ok, $rma, $error] = Rma::create($r75rHuf, null, 'return', [(int)$r75rHufItemsNow[$r75rHufIndex]['id'] => 1], 'SK6807200002891987426353');
            assert_true($ok, 'R75 low 6: the shipped unit is returned (' . (string)$error . ')');
            Rma::setStatus((int)$rma, 'approved');
            $decisions = [];
            foreach (Rma::items((int)$rma) as $item) $decisions[(int)$item['id']] = ['quantity' => (int)$item['quantity'], 'disposition' => 'restock'];
            Rma::receive((int)$rma, $decisions, 'r75r-huf-receive-' . $rma);
            $r75rHufCredit -= (int)InvoiceService::credit((int)$r75rHufInvoice['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'r75r-huf-credit-' . $rma, false, false)['total_gross'];
        }
    }
    $r75rHufLeft = [];
    foreach ((array)json_decode((string)$r75rHufInvoice['vat_breakdown'], true) as $r75rHufKey => $r75rHufInfo) {
        $r75rHufLeft[$r75rHufKey] = (int)$r75rHufInfo['net'] + (int)$r75rHufInfo['vat'];
    }
    foreach ($pdo->query("SELECT vat_breakdown FROM invoices WHERE order_id = {$r75rHuf} AND type = 'credit_note' AND status = 'issued'")->fetchAll(PDO::FETCH_COLUMN) as $r75rHufNote) {
        foreach ((array)json_decode((string)$r75rHufNote, true) as $r75rHufKey => $r75rHufInfo) $r75rHufLeft[$r75rHufKey] += (int)$r75rHufInfo['net'] + (int)$r75rHufInfo['vat'];
    }
    assert_equals([0, $r75rHufTotal, [0, 0]], [$r75rHufRest % 100, $r75rHufRest + $r75rHufCredit, array_values($r75rHufLeft)],
        'R75 low 6: the rest refunded in whole forints (' . $r75rHufRest . ', note ' . -(int)($r75rHufRestNote['total_gross'] ?? 0) . ') and the returns credit the whole order, every rate to 0 (was: 0,08 Ft left at the reduced rate, never paid back)');
} catch (Throwable $e) {
    $r75rFail('two rates', $e);
}

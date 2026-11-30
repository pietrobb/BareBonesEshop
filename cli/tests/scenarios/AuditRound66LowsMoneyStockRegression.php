<?php

// Review round 26 (R66), low findings on money and stock: a capped credit gave its last line the rounded-off cents
// ("Refunded in full" 1–2 cents over the item's value); "Payout sent" committed the refund before settling the payment;
// IBANs written with double spaces, dots or glued to "IBAN" stayed in the audit log; "Deliver e-book" reported success
// when nothing was sent; a won dispute mailed a new download link with its count back at 0; the cod_fee_once migration
// made cash on delivery free on a carrier the merchant added; a resubmitted stock transfer moved the units again and its
// audit note stayed in English.
echo "\n--- R66 lows: money and stock ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r66lJobs = test_fixture_path('r66l-jobs-' . getmypid());
JobQueue::setDir($r66lJobs);
$r66lFail = static fn(string $case, Throwable $e) => assert_true(false, 'R66 lows ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r66lRead = static fn(string $sql, array $args = []): string => (string)(($stmt = $pdo->prepare($sql)) && $stmt->execute($args) ? $stmt->fetchColumn() : '');

// 1. A credit capped at what its rate has left: no line above its own value (3 × 10.00 € capped at 29.99 €).
try {
    $r66lKey = VatService::breakdownKey(2300);
    $r66lLines = [];
    foreach ([1, 2, 3] as $i) {
        $r66lLines[] = ['order_item_id' => $i, 'rma_item_id' => $i, 'sku' => 'R66L-' . $i, 'name' => 'R66L ' . $i, 'quantity' => 1, 'unit_gross' => 1000,
            'gross' => 1000, 'net' => 813, 'vat' => 187, 'rate_basis_points' => 2300];
    }
    $r66lCap = new ReflectionMethod(InvoiceService::class, 'capToUncredited');
    $r66lCap->setAccessible(true);
    [$r66lCapped] = $r66lCap->invoke(null, $r66lLines, [$r66lKey => ['gross' => 2999, 'net' => 2438]],
        ['vat_breakdown' => json_encode([$r66lKey => ['net' => 2439, 'vat' => 561]])]);
    $r66lGross = array_map(static fn(array $line): int => (int)$line['gross'], array_values($r66lCapped));
    assert_equals([true, 2999], [max($r66lGross) <= 1000, array_sum($r66lGross)],
        'R66 lows: a capped credit gives no line more than its value (was: the last line 10.01 € of 10.00 €) ' . json_encode($r66lGross));
} catch (Throwable $e) { $r66lFail('capped credit', $e); }

// 2. IBANs in an admin's note: double spaces, non-breaking spaces, dots, glued to "IBAN".
try {
    $r66lMasked = array_map([ManualRefundPayout::class, 'maskIbansIn'], [
        'sent to SK31  1200  0000  1987  4263  7541', "sent to SK31\u{00A0}1200\u{00A0}0000\u{00A0}1987\u{00A0}4263\u{00A0}7541",
        'sent to SK31.1200.0000.1987.4263.7541', 'IBANSK3112000000198742637541 ok', 'iban:sk3112000000198742637541',
    ]);
    assert_equals([0, 5], [count(array_filter($r66lMasked, static fn(string $s): bool => str_contains(preg_replace('/\D+/u', '', $s), '1987426375'))),
        count(array_filter($r66lMasked, static fn(string $s): bool => stripos($s, 'SK31 **** 7541') !== false))],
        'R66 lows: an IBAN with double or non-breaking spaces, dots or glued to "IBAN" is masked in the audit note (was: kept in full) ' . json_encode($r66lMasked, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) { $r66lFail('IBAN masking', $e); }

// 3. "Payout sent" is one transaction: a failure settling the payment leaves the refund pending, nothing mailed.
$r66lTrigger = false;
try {
    $r66lCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r66lWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
        VALUES (96661, 'default', ?, 'R66L-PAY', 'r66l-pay', 'simple', 'R66L Pay', 1000, 'eur', 900, 'active', 'deny', 'standard')")->execute([$r66lCategory]);
    Warehouse::setStock($r66lWarehouse, 'R66L-PAY', 900, 'count', 'test', 'r66l-opening');
    $r66lOrderId = Orders::create([['product_id' => 96661, 'variant_id' => null, 'sku' => 'R66L-PAY', 'name' => 'P', 'qty' => 2, 'price' => 1000, 'attrs' => []]],
        ['name' => 'R66L Buyer', 'email' => 'r66l@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0, 'tax_amount' => 0,
            'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = '', vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
        ->execute([json_encode(VatService::buildSnapshot([['product_id' => 96661, 'sku' => 'R66L-PAY', 'qty' => 2, 'price' => 1000, 'product_type' => 'simple', 'vat_class' => 'standard']],
            ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])), $r66lOrderId]);
    $r66lSource = (int)InvoiceService::issue($r66lOrderId)['id'];
    $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = {$r66lOrderId}");
    $r66lItem = (int)Orders::items($r66lOrderId)[0]['id'];
    [, $r66lRma] = Rma::create($r66lOrderId, null, 'R66L', [$r66lItem => 1], 'SK3112000000198742637541');
    Rma::setStatus((int)$r66lRma, 'approved');
    Rma::receive((int)$r66lRma, [(int)Rma::items((int)$r66lRma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r66l-receipt');
    $r66lRefund = (int)InvoiceService::credit($r66lSource, (int)$r66lRma, InvoiceService::creditableQuantities((int)$r66lRma), 'r66l-credit')['refund_id'];
    $r66lMails = static function () use ($r66lJobs, $r66lOrderId): int {
        $n = 0;
        foreach (glob($r66lJobs . '/pending/*.json') ?: [] as $file) {
            $job = json_decode((string)file_get_contents($file), true);
            if (($job['type'] ?? '') === 'email_send' && ($job['payload']['template'] ?? '') === 'refund_issued' && (int)($job['payload']['order_id'] ?? 0) === $r66lOrderId) $n++;
        }
        return $n;
    };
    // The payment's settlement fails (a trigger stands in for a deadlock that outlived its retries).
    $pdo->exec(Db::isMysql()
        ? "CREATE TRIGGER r66l_settle_fails BEFORE UPDATE ON orders FOR EACH ROW BEGIN IF NEW.id = {$r66lOrderId} AND NEW.payment_status <> OLD.payment_status THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'r66l settle fails'; END IF; END"
        : "CREATE TRIGGER r66l_settle_fails BEFORE UPDATE OF payment_status ON orders WHEN NEW.id = {$r66lOrderId} AND NEW.payment_status <> OLD.payment_status BEGIN SELECT RAISE(ABORT, 'r66l settle fails'); END");
    $r66lTrigger = true;
    $r66lThrown = false;
    try { ManualRefundPayout::confirm($r66lOrderId, $r66lRefund, 'r66l-admin', 'Sent'); } catch (Throwable $e) { $r66lThrown = true; }
    $r66lAfterFail = [$r66lThrown, $r66lRead('SELECT status FROM order_refunds WHERE id = ?', [$r66lRefund]), $r66lRead('SELECT payment_status FROM orders WHERE id = ?', [$r66lOrderId]),
        (int)$r66lRead("SELECT COUNT(*) FROM audit_log WHERE entity = 'order_refund' AND entity_id = ? AND note LIKE '%paid out by hand%'", [$r66lOrderId]), $r66lMails()];
    $pdo->exec('DROP TRIGGER r66l_settle_fails');
    $r66lTrigger = false;
    assert_equals([true, 'pending', 'paid', 0, 0], $r66lAfterFail,
        'R66 lows: "Payout sent" that fails settling the payment leaves the refund pending, unaudited and unmailed (was: refund succeeded, payment "Paid")');
    assert_equals([true, 'succeeded', 'partially_refunded', 1],
        [ManualRefundPayout::confirm($r66lOrderId, $r66lRefund, 'r66l-admin', 'Sent'), $r66lRead('SELECT status FROM order_refunds WHERE id = ?', [$r66lRefund]),
            $r66lRead('SELECT payment_status FROM orders WHERE id = ?', [$r66lOrderId]), $r66lMails()],
        'R66 lows: "Payout sent" clicked again completes the refund, settles the payment and mails the customer once');
} catch (Throwable $e) { $r66lFail('atomic payout', $e); } finally {
    if ($r66lTrigger) $pdo->exec('DROP TRIGGER IF EXISTS r66l_settle_fails');
}

// 4. "Deliver e-book" says what happens; 5. a won dispute gives the delivered download back, count kept, no new link.
try {
    $r66lEbookSku = 'R66L-EBOOK-' . getmypid();
    $r66lProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path) VALUES (?, 'default', 'r66l/book.pdf')")->execute([$r66lEbookSku]);
    $r66lEbook = static function (string $tag, string $created) use ($pdo, $r66lProduct, $r66lEbookSku): int {
        $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount,
                total, currency, status, payment_status, payment_method, payment_method_snapshot, shipping_method, store_id, created_at)
            VALUES (?, 'R66L', 'r66l-ebook@example.test', '', '{\"country\":\"SK\"}', 1500, 0, 0, 0, 1500, 'eur', 'paid', 'paid', 'bank_transfer', ?, 'standard', 'default', ?)")
            ->execute(['R66L-' . $tag . '-' . getmypid(), json_encode(['code' => 'bank_transfer', 'provider' => 'manual', 'service_type' => 'bank_transfer']), $created]);
        $orderId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'R66L e-book', 1, 1500, 1500)")
            ->execute([$orderId, $r66lProduct, $r66lEbookSku]);
        return $orderId;
    };
    $r66lQueued = static fn(int $orderId): int => count(array_filter(JobQueue::pull(1000), static fn(array $job): bool => ($job['type'] ?? '') === 'digital_fulfill'
        && (int)($job['payload']['order_id'] ?? 0) === $orderId));
    $r66lOld = $r66lEbook('old', gmdate('Y-m-d H:i:s', time() - 60 * 86400));
    DigitalDelivery::markDelivered(array_column(DigitalDelivery::grant($r66lOld), 'id'));
    $r66lNew = $r66lEbook('new', gmdate('Y-m-d H:i:s'));
    JobQueue::setDir(test_fixture_path('r66l-ebook-' . getmypid()));
    assert_equals(['delivered', 'held', 0, 0],
        [DigitalDelivery::queueManualDelivery(Orders::byId($r66lOld), 'r66l-admin'), DigitalDelivery::queueManualDelivery(Orders::byId($r66lNew), 'r66l-admin'),
            $r66lQueued($r66lOld), $r66lQueued($r66lNew)],
        'R66 lows: "Deliver e-book" reports "already delivered" and "held until the withdrawal period ends" and queues nothing (was: "links sent")');
    $r66lEn = require TEST_CLI_DIR . '/../lang/en.php';
    assert_true(isset($r66lEn['admin.order.msg.digital_delivery_delivered'], $r66lEn['admin.order.msg.digital_delivery_held'])
        && str_contains($r66lEn['admin.order.msg.digital_delivery_held'], '{date}')
        && str_contains((string)file_get_contents(TEST_CLI_DIR . '/../src/Entrypoints/Admin/OrderDigital.php'), "'admin.order.msg.digital_delivery_' . \$outcome"),
        'R66 lows: the admin\'s message names the outcome of "Deliver e-book"');

    $r66lEntitlement = (int)$r66lRead("SELECT id FROM digital_entitlements WHERE order_id = ? AND status = 'active'", [$r66lOld]);
    $pdo->prepare('UPDATE digital_entitlements SET download_count = 2 WHERE id = ?')->execute([$r66lEntitlement]);
    DigitalDelivery::revokeOrder($r66lOld, 'disputed');
    $r66lRegranted = DigitalDelivery::grant($r66lOld);
    assert_equals([[], 1, $r66lEntitlement, '2'],
        [$r66lRegranted, (int)$r66lRead('SELECT COUNT(*) FROM digital_entitlements WHERE order_id = ?', [$r66lOld]),
            (int)$r66lRead("SELECT id FROM digital_entitlements WHERE order_id = ? AND status = 'active'", [$r66lOld]),
            $r66lRead("SELECT download_count FROM digital_entitlements WHERE order_id = ? AND status = 'active'", [$r66lOld])],
        'R66 lows: a won dispute reactivates the delivered download with its count, no new link mailed (was: a new link, count 0)');
} catch (Throwable $e) { $r66lFail('e-book', $e); } finally {
    JobQueue::setDir($r66lJobs);
}

// 6. The COD fee taken away by cod_fee_once comes back where a carrier the merchant added has no COD surcharge.
try {
    $r66lCod = $pdo->query("SELECT fixed_fee, updated_at, created_at FROM payment_methods WHERE store_id = 'default' AND code = 'cod'")->fetch(PDO::FETCH_ASSOC);
    if ($r66lCod) {
        $pdo->exec("UPDATE payment_methods SET fixed_fee = 0, percent_fee_bps = 0, updated_at = created_at WHERE store_id = 'default' AND code = 'cod'");
        $pdo->exec("DELETE FROM shipping_rates WHERE store_id = 'default' AND method_code = 'r66l-own'");
        $pdo->exec("DELETE FROM shipping_methods WHERE store_id = 'default' AND code = 'r66l-own'");
        $pdo->exec("INSERT INTO shipping_methods (store_id, code, carrier, name, adapter_class, service_type, supports_cod, supports_pickup, free_above, max_weight_g, max_volume_cm3, sort_order)
            VALUES ('default', 'r66l-own', 'r66l-own', 'R66L own courier', '', 'parcel', 1, 0, NULL, 30000, 100000, 90)");
        $pdo->exec("INSERT INTO shipping_rates (store_id, method_code, carrier, country, zone_code, weight_from_g, weight_to_g, price, cod_surcharge, delivery_days, sort_order)
            VALUES ('default', 'r66l-own', 'r66l-own', 'SK', 'domestic', 0, 30000, 500, 0, '1-2', 90)");
        $pdo->exec(Db::insertIgnore() . " INTO payment_method_shipping (store_id, method_code, shipping_method_code) VALUES ('default', 'cod', 'r66l-own')");
        (require TEST_CLI_DIR . '/../migrations/20261130110000_cod_fee_own_carrier.php')->up($pdo, !Db::isMysql());
        $r66lFee = (int)$r66lRead("SELECT fixed_fee FROM payment_methods WHERE store_id = 'default' AND code = 'cod'");
        $pdo->exec("DELETE FROM payment_method_shipping WHERE store_id = 'default' AND shipping_method_code = 'r66l-own'");
        $pdo->exec("DELETE FROM shipping_rates WHERE store_id = 'default' AND method_code = 'r66l-own'");
        $pdo->exec("DELETE FROM shipping_methods WHERE store_id = 'default' AND code = 'r66l-own'");
        $pdo->prepare("UPDATE payment_methods SET fixed_fee = ?, updated_at = ? WHERE store_id = 'default' AND code = 'cod'")->execute([(int)$r66lCod['fixed_fee'], $r66lCod['updated_at']]);
        assert_equals(120, $r66lFee, 'R66 lows: COD offered on the merchant\'s own carrier without a COD surcharge gets its seeded fee back (was: free cash on delivery)');
    } else {
        assert_true(true, 'R66 lows: no COD method in this database');
    }
} catch (Throwable $e) { $r66lFail('COD fee', $e); }

// 7. A stock transfer is booked once per form; its audit note is translated.
try {
    $pdo->exec("DELETE FROM warehouses WHERE code = 'r66l-second'");
    $r66lSecond = Warehouse::save(['code' => 'r66l-second', 'name' => 'R66L Second', 'priority' => 0, 'is_dropship' => 0, 'is_default' => 0, 'contact' => '', 'notes' => '']);
    $pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, 'R66L-MOVE', 'r66l-move', 'R66L Move', 900, 50, 'active')")
        ->execute([$r66lCategory ?: null]);
    $pdo->prepare("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, reserved) VALUES ('default', ?, 'R66L-MOVE', 50, 0)")->execute([$r66lWarehouse]);
    $r66lKeyed = str_repeat('ab', 16);
    $r66lMoved = [Warehouse::transfer($r66lWarehouse, $r66lSecond, 'R66L-MOVE', 10, $r66lKeyed), Warehouse::transfer($r66lWarehouse, $r66lSecond, 'R66L-MOVE', 10, $r66lKeyed)];
    $r66lBy = array_column(Warehouse::stockBySku('R66L-MOVE'), 'qty', 'code');
    $r66lLocale = I18n::locale();
    I18n::setLocale('sk');
    assert_equals([[true, false], 10, 2, 'Presun zásob medzi skladmi'],
        [$r66lMoved, (int)($r66lBy['r66l-second'] ?? -1),
            (int)$r66lRead("SELECT COUNT(*) FROM stock_movements WHERE sku = 'R66L-MOVE' AND reference_type = 'warehouse_transfer'"),
            AuditLogLabels::note('warehouse', $r66lWarehouse, 'Admin stock transfer')],
        'R66 lows: a resubmitted stock transfer moves nothing again (was: twice) and its audit note is in the admin\'s language');
    $r66lForm = (string)file_get_contents(TEST_CLI_DIR . '/../src/Entrypoints/Admin/WarehouseStock.php');
    assert_true(str_contains($r66lForm, 'name="transfer_key"') && str_contains($r66lForm, 'Warehouse::transfer($fromId, $toId, $sku, $qty, $key)'),
        'R66 lows: the transfer form carries a one-time key the transfer is booked under');
} catch (Throwable $e) { $r66lFail('stock transfer', $e); } finally {
    if (isset($r66lLocale)) I18n::setLocale($r66lLocale);
}

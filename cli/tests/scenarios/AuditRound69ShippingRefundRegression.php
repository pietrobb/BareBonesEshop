<?php

// Review round 28 (R69, delivery refund on withdrawal): medium 3 the free-shipping threshold was compared with the goods'
// price before the discount (a coupon that took the order under it refunded no delivery); medium 4 the cap was today's
// cheapest standard delivery, not the one offered with the order; lows: returns of all goods through the account without
// a separate statement refunded no delivery, a business purchase refunded it automatically, and two returns credited at
// once each saw the other's goods still out, so the delivery was never refunded.
echo "\n--- R69 delivery refund: discount, price at the order, no statement, business, concurrent credits ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r69sJobs = test_fixture_path('r69s-jobs');
JobQueue::setDir($r69sJobs);
$r69sFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R69 ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r69sIban = 'SK3112000000198742637541';
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r69sMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r69sMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r69sCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r69sWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $r69sProducts = ['A' => ['R69S-A', 96971, 3000], 'B' => ['R69S-B', 96972, 2500]];
    foreach ($r69sProducts as [$r69sSku, $r69sPid, $r69sPrice]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, ?, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r69sPid, $r69sCategory, $r69sSku, strtolower($r69sSku), $r69sSku, $r69sPrice]);
        Warehouse::setStock($r69sWarehouse, $r69sSku, 900, 'count', 'test', 'r69s-opening-' . $r69sSku);
    }
    // A delivered, paid (bank transfer) order of A and B with $shipping paid for delivery, $discount off the goods, and
    // optionally the standard delivery recorded at checkout and a billing address.
    $r69sOrder = static function (string $tag, int $shipping, int $discount = 0, ?int $standard = null, ?array $billing = null) use ($pdo, $r69sProducts): array {
        $order = $snap = [];
        foreach ($r69sProducts as $name => [$sku, $pid, $price]) {
            $order[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => 1, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => 1, 'price' => $price, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $orderId = Orders::create($order, ['name' => 'R69S Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => $shipping, 'tax_amount' => 0, 'coupon_discount' => $discount, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', billing_addr = ?,
                discount_amount = ?, shipping_rate_snapshot = ?, financial_snapshot = ?, payment_method = 'bank_transfer', payment_method_snapshot = ? WHERE id = ?")
            ->execute([$billing !== null ? json_encode($billing) : null, $discount, json_encode(['method_code' => 'r69s', 'price' => $shipping] + ($standard !== null ? ['standard_delivery' => $standard] : [])),
                json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur', 'shipping' => $shipping, 'discount' => $discount])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = 'delivered', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$orderId]);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        return [$orderId, (int)$invoice['id'], $items];
    };
    $r69sReceive = static function (int $rmaId, string $key): void {
        Rma::setStatus($rmaId, 'approved');
        $decisions = [];
        foreach (Rma::items($rmaId) as $line) $decisions[(int)$line['id']] = ['quantity' => (int)$line['quantity'], 'disposition' => 'restock'];
        Rma::receive($rmaId, $decisions, $key . '-receipt');
    };
    $r69sCredit = static function (int $sourceId, int $rmaId, string $key) use ($r69sReceive): int {
        $r69sReceive($rmaId, $key);
        return -(int)InvoiceService::credit($sourceId, $rmaId, InvoiceService::creditableQuantities($rmaId), $key . '-credit')['total_gross'];
    };
    // A full withdrawal of A and B by statement, credited in one return: what the credit note paid back.
    $r69sWithdrawAll = static function (array $made, string $key) use ($r69sCredit, $r69sIban): int {
        [$orderId, $sourceId, $items] = $made;
        $rmaId = (int)Withdrawal::submit(Orders::byId($orderId), 'R69S', [$items['A'], $items['B']], '', $r69sIban)['rma_id'];
        return $r69sCredit($sourceId, $rmaId, $key);
    };
    // The delivery credit lines of the order (0 when none).
    $r69sDeliveryCredits = static fn(int $orderId, ?PDO $db = null): int => (int)($db ?? $pdo)->query("SELECT COUNT(*) FROM credit_note_items cni JOIN invoices i ON i.id = cni.credit_note_id
        WHERE i.order_id = {$orderId} AND cni.rma_item_id = 0 AND cni.order_item_id = " . (-$orderId))->fetchColumn();
} catch (Throwable $e) {
    $r69sFailed('setup', $e);
}

try {
    // Medium 3. Goods for 55 €, a 10 € coupon, delivery paid 2,99 €; a parcel method free from 50 € and 1,50 € below. The
    // buyer paid 45 € for the goods, under the threshold: the delivery is refunded (was: 55 € met it, free, nothing).
    $pdo->exec("INSERT INTO shipping_methods (code, carrier, name, service_type, supports_cod, supports_pickup, free_above, sort_order) VALUES ('r69sship', 'gls', 'R69S parcel', 'parcel', 0, 0, 5000, 1)");
    $pdo->exec("INSERT INTO shipping_rates (carrier, country, zone_code, method_code, weight_from_g, weight_to_g, price, cod_surcharge, sort_order)
        VALUES ('gls', '', 'domestic', 'r69sship', 0, 999999, 150, 0, 1)");
    $r69sDiscounted = $r69sOrder('r69s-coupon', 299, 1000);
    $r69sDelivery = $r69sWithdrawAll($r69sDiscounted, 'r69s-coupon') - 4500;
    assert_true($r69sDelivery > 0 && $r69sDelivery <= 150,
        'R69 medium 3: the free-shipping threshold is met by what the buyer paid for the goods after the coupon; the delivery is refunded up to the cheapest standard delivery (was: none, got ' . $r69sDelivery . ')');
} catch (Throwable $e) {
    $r69sFailed('medium 3', $e);
} finally {
    $pdo->exec("DELETE FROM shipping_rates WHERE method_code = 'r69sship'");
    $pdo->exec("DELETE FROM shipping_methods WHERE code = 'r69sship'");
}

try {
    // Medium 4. The cheapest standard delivery recorded with the order (2,50 €) caps the refund, whatever the shop offers
    // now (was: today's offer — a cheaper rate or a new free-shipping promotion lowered it).
    $r69sKept = $r69sWithdrawAll($r69sOrder('r69s-recorded', 399, 0, 250), 'r69s-recorded');
    $r69sRecordedAbove = $r69sWithdrawAll($r69sOrder('r69s-recorded-above', 199, 0, 250), 'r69s-recorded-above');
    assert_equals([5500 + 250, 5500 + 199], [$r69sKept, $r69sRecordedAbove],
        'R69 medium 4: the delivery refund is capped by the cheapest standard delivery offered with the order, not by today\'s prices');
    // Checkout and the manual order record it in the shipping snapshot.
    foreach (['src/Http/ApiHandlers.php' => "\$selectedRate['standard_delivery']", 'src/ManualOrder.php' => "\$rate['standard_delivery']"] as $r69sFile => $r69sNeedle) {
        assert_true(str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/' . $r69sFile), $r69sNeedle), 'R69 medium 4: ' . $r69sFile . ' records the standard delivery in the shipping snapshot');
    }
    assert_equals([150, null], [ShippingService::cheapestStandardPrice([
        ['method_code' => 'pickup', 'carrier' => 'pickup', 'price' => 0], ['method_code' => 'x', 'carrier' => 'gls', 'price' => 400, 'base_price' => 150],
        ['method_code' => 'y', 'carrier' => 'dpd', 'price' => 390]]), ShippingService::cheapestStandardPrice([['method_code' => 'pickup', 'carrier' => 'pickup', 'price' => 0]])],
        'R69 medium 4: the cheapest standard delivery leaves in-store pickup and the COD surcharge out');
} catch (Throwable $e) {
    $r69sFailed('medium 4', $e);
}

try {
    // Low. All goods sent back through the account within the period, no withdrawal statement: the delivery is refunded
    // (was: no statement, no delivery). A business purchase (company in the billing details) refunds none automatically.
    [$r69sId, $r69sSource, $r69sItems] = $r69sOrder('r69s-account', 399, 0, 250);
    [, $r69sAccountRma] = Rma::create($r69sId, null, 'Withdrawal', [$r69sItems['A'] => 1, $r69sItems['B'] => 1], $r69sIban);
    $r69sAccount = $r69sCredit($r69sSource, (int)$r69sAccountRma, 'r69s-account');
    // R70 (review round 29, medium 6): a business purchase takes no withdrawal statement; its goods come back as a return.
    [$r69sFirmId, $r69sFirmSource, $r69sFirmItems] = $r69sOrder('r69s-business', 399, 0, 250, ['name' => 'R69S Buyer', 'company' => 'R69S s.r.o.', 'ico' => '12345678', 'country' => 'SK']);
    assert_equals([false, 0], [Withdrawal::submit(Orders::byId($r69sFirmId), 'R69S', [$r69sFirmItems['A'], $r69sFirmItems['B']], '', $r69sIban)['ok'], (int)$pdo->query("SELECT COUNT(*) FROM withdrawal_requests WHERE order_id = {$r69sFirmId}")->fetchColumn()],
        'R70 medium 6: a withdrawal statement for a business purchase is refused and records nothing');
    [, $r69sFirmRma] = Rma::create($r69sFirmId, null, 'Withdrawal', [$r69sFirmItems['A'] => 1, $r69sFirmItems['B'] => 1], $r69sIban);
    $r69sBusiness = $r69sCredit($r69sFirmSource, (int)$r69sFirmRma, 'r69s-business');
    $r69sWorkplace = $r69sWithdrawAll($r69sOrder('r69s-workplace', 399, 0, 250, ['name' => 'R69S Buyer', 'country' => 'SK']), 'r69s-workplace');
    assert_equals([5500 + 250, 5500, 5500 + 250], [$r69sAccount, $r69sBusiness, $r69sWorkplace],
        'R69 lows: returns of all goods through the account refund the delivery without a statement; a business purchase does not refund it automatically');
} catch (Throwable $e) {
    $r69sFailed('lows', $e);
}

try {
    // Low-medium. The last two returns credited at once: the delivery is refunded exactly once (was: each saw the other's
    // goods still out, and in most rounds it was never refunded). SQLite: two forked processes over a copy of the database
    // (a file the parent never opened: an SQLite connection must not be carried across fork()).
    if (Db::isSqlite() && function_exists('pcntl_fork')) {
        $r69sRounds = [];
        for ($round = 0; $round < 6; $round++) {
            [$r69sId, $r69sSource, $r69sItems] = $r69sOrder('r69s-race-' . $round, 399, 0, 250);
            $r69sRmas = [];
            foreach (['A', 'B'] as $r69sName) {
                $r69sRmas[] = $r69sRma = (int)Withdrawal::submit(Orders::byId($r69sId), 'R69S', [$r69sItems[$r69sName]], '', $r69sIban)['rma_id'];
                $r69sReceive($r69sRma, 'r69s-race-' . $round . $r69sName);
            }
            $r69sFile = test_fixture_path('r69s-race-' . $round) . '.sqlite';
            // From a connection of its own: the suite's may have a statement still open, and VACUUM refuses to run then.
            $r69sMain = (string)($pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'] ?? '');
            $r69sSource2 = $r69sMain !== '' ? new PDO('sqlite:' . $r69sMain, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]) : $pdo;
            $r69sSource2->exec('VACUUM INTO ' . $r69sSource2->quote($r69sFile));
            $r69sSource2 = null;
            $r69sStart = microtime(true) + 0.3;
            $r69sPids = [];
            foreach ($r69sRmas as $r69sRma) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    Db::reset();
                    Db::init(new PDO('sqlite:' . $r69sFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]), 'sqlite');
                    time_nanosleep(0, max(0, (int)(($r69sStart - microtime(true)) * 1e9)));
                    try {
                        InvoiceService::credit($r69sSource, $r69sRma, InvoiceService::creditableQuantities($r69sRma), 'r69s-race-' . $r69sRma);
                    } catch (Throwable) {
                    }
                    posix_kill(getmypid(), SIGKILL);
                }
                $r69sPids[] = $pid;
            }
            foreach ($r69sPids as $pid) pcntl_waitpid($pid, $status);
            $r69sCopy = new PDO('sqlite:' . $r69sFile);
            $r69sRounds[] = $r69sDeliveryCredits($r69sId, $r69sCopy);
            $r69sCopy = null;
            @unlink($r69sFile);
        }
        assert_equals(array_fill(0, 6, 1), $r69sRounds,
            'R69: two returns credited at once refund the delivery exactly once (the decision is taken under the order lock)');
    }
} catch (Throwable $e) {
    $r69sFailed('concurrent credits', $e);
}

try {
    // The withdrawal texts promise the delivery up to the cheapest standard delivery, not without limit.
    $r69sUnlimited = [];
    foreach (glob(dirname(TEST_CLI_DIR) . '/templates/emails/*/{order_confirmation,withdrawal_received}.html', GLOB_BRACE) ?: [] as $r69sTemplate) {
        $r69sText = (string)file_get_contents($r69sTemplate);
        if (preg_match('/original delivery|pôvodné doručenie|původní doručení|ursprünglichen Lieferung|pierwotnej dostawy|eredeti kiszállítás|entrega original/u', $r69sText)) {
            $r69sUnlimited[] = basename(dirname($r69sTemplate)) . '/' . basename($r69sTemplate);
        }
    }
    assert_equals([], $r69sUnlimited, 'R69: no withdrawal text promises the original delivery refunded without limit');
} catch (Throwable $e) {
    $r69sFailed('texts', $e);
}

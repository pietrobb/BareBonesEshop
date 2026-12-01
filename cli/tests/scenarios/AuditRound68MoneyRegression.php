<?php

// Review round 27 (R68, money): a cancelled payout of a return paid back by hand reversed its credit note line by line.
// M1: the reversed "Refunded in full" still counted the spill of the outside money (goodwill) it moved to another rate,
// so the next "Refunded" (counting that money) took the 19 % share off twice (30.21 € instead of 40.11 €). M2: the
// reversal re-credited a rate the cancelled note gave back although a later return had used that room (23 % over-credited
// by 2.50 €, net -2.03, VAT -0.47). Lows: L8 the reversal is printed as "Credit note reversal" without a refund method;
// L4 Packeta HUF/CZK cash on delivery of an order in several parcels adds up to the order's amount; L3 the COD fee a
// released migration restored for an inactive own carrier goes back to 0 (a new migration).
echo "\n--- R68 money: cancelled payouts, outside money, reversal title, Packeta COD rounding, COD fee fix ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r68mJobs = test_fixture_path('r68m-jobs');
JobQueue::setDir($r68mJobs);
$r68mFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R68 ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
try {
    foreach (['20261022090000_withdrawal_requests', '20261101140000_shipment_cod_amount', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r68mMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r68mMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r68mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r68mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $r68mProducts = ['R68M-S1' => [96861, 'standard'], 'R68M-S2' => [96862, 'standard'], 'R68M-R' => [96863, 'reduced'], 'R68M-S3' => [96864, 'standard'],
        'R68M-BK' => [96865, 'books'], 'R68M-ST' => [96866, 'standard']];
    foreach ($r68mProducts as $r68mSku => [$r68mPid, $r68mClass]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 1000, 'eur', 900, 'active', 'deny', ?)")->execute([$r68mPid, $r68mCategory, $r68mSku, strtolower($r68mSku), $r68mSku, $r68mClass]);
        Warehouse::setStock($r68mWarehouse, $r68mSku, 900, 'count', 'test', 'r68m-opening-' . $r68mSku);
    }
    // A delivered bank-transfer order (paid back by hand) of $lines [name => [sku, unit price, qty]], invoiced; $goodwill
    // cents refunded by hand outside any return, with its own credit note (proportional over the rates).
    $r68mOrder = static function (string $tag, array $lines, int $goodwill, int $shipping = 0) use ($pdo, $r68mProducts): array {
        $order = $snap = [];
        foreach ($lines as $name => [$sku, $price, $qty]) {
            $order[] = ['product_id' => $r68mProducts[$sku][0], 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => $qty, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $r68mProducts[$sku][0], 'sku' => $sku, 'qty' => $qty, 'price' => $price, 'product_type' => 'simple', 'vat_class' => $r68mProducts[$sku][1]];
        }
        $orderId = Orders::create($order, ['name' => 'R68M Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => $shipping, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = '', vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
            ->execute([json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur', 'shipping' => $shipping])), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = " . (int)$orderId);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        if ($goodwill > 0) {
            $pdo->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, currency, idempotency_key, store_id) VALUES (?, 'manual', 'partially_refunded', ?, 'eur', ?, 'default')")
                ->execute([$orderId, $goodwill, $tag . '-goodwill']);
            InvoiceService::creditRefund($orderId, $goodwill, $tag . '-goodwill');
        }
        return [$orderId, (int)$invoice['id'], $items];
    };
    // A return of $lines [name => qty], received.
    $r68mReturn = static function (int $orderId, array $items, array $lines, string $key): int {
        $want = [];
        foreach ($lines as $name => $qty) $want[$items[$name]] = $qty;
        [, $rmaId] = Rma::create($orderId, null, 'R68M return', $want, 'SK3112000000198742637541');
        Rma::setStatus((int)$rmaId, 'approved');
        $decisions = [];
        foreach (Rma::items((int)$rmaId) as $rmaItem) $decisions[(int)$rmaItem['id']] = ['quantity' => (int)$rmaItem['quantity'], 'disposition' => 'restock'];
        Rma::receive((int)$rmaId, $decisions, $key . '-receipt');
        return (int)$rmaId;
    };
    // "Refunded" as handleRmaStatus() does it: 'keep' in full, 'deduct' less the outside money (closed without payout when
    // that money covers it). [credit gross, item refund id] ([0, 0] when closed without payout).
    $r68mRefunded = static function (int $orderId, int $sourceId, int $rmaId, string $choice, string $key): array {
        $outside = Rma::refundedOutsideReturns($orderId);
        $keep = $outside > 0 && $choice === 'keep';
        $quantities = InvoiceService::creditableQuantities($rmaId);
        if ($keep && InvoiceService::rmaCreditKeepingOutside($sourceId, $rmaId, $quantities) === 0) $keep = false;
        if ($outside > 0 && !$keep && InvoiceService::rmaCreditOwed($sourceId, $rmaId, $quantities, $outside)[1] === 0) {
            Rma::closeWithoutPayout($rmaId);
            return [0, 0];
        }
        $credit = InvoiceService::credit($sourceId, $rmaId, $quantities, $key, $outside > 0 && !$keep, $keep);
        return [-(int)$credit['total_gross'], (int)$credit['refund_id']];
    };
    // Per rate of the invoice: what it has uncredited (net, VAT), from it and every credit note on it that is not cancelled.
    $r68mUncredited = static function (int $sourceId) use ($pdo): array {
        $left = [];
        foreach ($pdo->query("SELECT vat_breakdown FROM invoices WHERE (id = {$sourceId} OR refers_to_invoice_id = {$sourceId}) AND status <> 'cancelled'")->fetchAll(PDO::FETCH_COLUMN) as $breakdown) {
            foreach (json_decode((string)$breakdown, true) ?: [] as $rate => $info) {
                if (!is_array($info)) continue;
                $left[(string)(int)$rate]['net'] = ($left[(string)(int)$rate]['net'] ?? 0) + (int)$info['net'];
                $left[(string)(int)$rate]['vat'] = ($left[(string)(int)$rate]['vat'] ?? 0) + (int)$info['vat'];
            }
        }
        krsort($left, SORT_NUMERIC);
        return $left;
    };
    $r68mNegative = static fn(array $left): array => array_filter($left, static fn(array $part): bool => $part['net'] < 0 || $part['vat'] < 0);

} catch (Throwable $e) {
    $r68mFailed('setup', $e);
}
try {
    // M1. 3×10 € and 3×4.71 € and 14 € at 23 %, 3×12 € at 19 %: 94.13 € by bank transfer; the 23 % and 19 % lines of 10 €
    // and 12 € come back (66 €), 25.89 € goodwill was refunded by hand. "Refunded in full" (keep, 66 € payout) is cancelled,
    // then "Refunded" counting the goodwill pays 66 € - 25.89 € = 40.11 € (was: 30.21 €), as it does without the detour.
    $r68mU = ['U0' => ['R68M-S1', 471, 3], 'U1' => ['R68M-S2', 1000, 3], 'U2' => ['R68M-R', 1200, 3], 'U3' => ['R68M-S3', 1400, 1]];
    $r68mPaid = [];
    foreach (['direct' => [], 'keep-cancel' => ['keep'], 'deduct-cancel' => ['deduct']] as $r68mLabel => $r68mFirst) {
        [$r68mId, $r68mSource, $r68mItems] = $r68mOrder('r68m-u-' . $r68mLabel, $r68mU, 2589);
        $r68mRma = $r68mReturn($r68mId, $r68mItems, ['U1' => 3, 'U2' => 3], 'r68m-u-' . $r68mLabel);
        $r68mSteps = [];
        foreach ($r68mFirst as $r68mChoice) {
            [$r68mGross, $r68mRefund] = $r68mRefunded($r68mId, $r68mSource, $r68mRma, $r68mChoice, 'r68m-u-' . $r68mLabel . '-1');
            $r68mSteps[] = $r68mGross;
            $r68mSteps[] = ManualRefundPayout::cancel($r68mId, $r68mRefund, 'r68m-admin', 'wrong click');
        }
        [$r68mGross] = $r68mRefunded($r68mId, $r68mSource, $r68mRma, 'deduct', 'r68m-u-' . $r68mLabel . '-2');
        $r68mSteps[] = $r68mGross;
        $r68mPaid[$r68mLabel] = $r68mSteps;
    }
    assert_equals(['direct' => [4011], 'keep-cancel' => [6600, true, 4011], 'deduct-cancel' => [4011, true, 4011]], $r68mPaid,
        'R68 M1: after a cancelled "Refunded in full" the return less the 25.89 € goodwill pays 40.11 € like at once (was: 30.21 €, the 19 % share taken off twice)');

} catch (Throwable $e) {
    $r68mFailed('M1', $e);
}
try {
    // M2. A 10 € at 23 % and a 10 € book at 5 %, 5 € goodwill by hand. The book's return less the goodwill pays 5 € (its
    // credit gives 23 % back what the goodwill credited there), A's return then credits all of 23 % and is paid out; the
    // book's payout is cancelled. The reversal takes back at 23 % only what is left there (nothing): no rate over-credited
    // (was: 23 % net -2.03, VAT -0.47), and the book refunded again pays 5 € and leaves nothing uncredited.
    [$r68mId, $r68mSource, $r68mItems] = $r68mOrder('r68m-c1', ['A' => ['R68M-ST', 1000, 1], 'B' => ['R68M-BK', 1000, 1]], 500);
    $r68mBook = $r68mReturn($r68mId, $r68mItems, ['B' => 1], 'r68m-c1-b');
    [$r68mBookGross, $r68mBookRefund] = $r68mRefunded($r68mId, $r68mSource, $r68mBook, 'deduct', 'r68m-c1-b-1');
    $r68mA = $r68mReturn($r68mId, $r68mItems, ['A' => 1], 'r68m-c1-a');
    [$r68mAGross, $r68mARefund] = $r68mRefunded($r68mId, $r68mSource, $r68mA, 'deduct', 'r68m-c1-a-1');
    $r68mAConfirmed = ManualRefundPayout::confirm($r68mId, $r68mARefund, 'r68m-admin', 'sent');
    $r68mCancelled = ManualRefundPayout::cancel($r68mId, $r68mBookRefund, 'r68m-admin', 'bounced');
    $r68mAfterCancel = $r68mUncredited($r68mSource);
    [$r68mAgain, $r68mAgainRefund] = $r68mRefunded($r68mId, $r68mSource, $r68mBook, 'deduct', 'r68m-c1-b-2');
    $r68mAgainConfirmed = ManualRefundPayout::confirm($r68mId, $r68mAgainRefund, 'r68m-admin', 'sent');
    assert_equals([500, 1000, true, true, [], ['23' => ['net' => 0, 'vat' => 0], '5' => ['net' => 476, 'vat' => 24]], 500, true,
            ['23' => ['net' => 0, 'vat' => 0], '5' => ['net' => 0, 'vat' => 0]]],
        [$r68mBookGross, $r68mAGross, $r68mAConfirmed, $r68mCancelled, $r68mNegative($r68mAfterCancel), $r68mAfterCancel, $r68mAgain, $r68mAgainConfirmed, $r68mUncredited($r68mSource)],
        'R68 M2: a cancelled payout whose credit gave back a rate a later return used leaves no rate over-credited (was: 23 % net -2.03, VAT -0.47) and the return refunded again settles the rest');

} catch (Throwable $e) {
    $r68mFailed('M2', $e);
}
try {
    // M2 (second case): 2 × 12.72 € at 23 %, a 3.08 € book at 5 %, 9 € delivery; 20.08 € goodwill. The book "Refunded in
    // full" is cancelled, one 12.72 € unit refunded in full, the book then closed without payout: nothing left at 5 %, the
    // kept unit and the delivery (21.72 €) less the goodwill's rest at 23 % (was: 1.43 € left at 5 %).
    [$r68mId, $r68mSource, $r68mItems] = $r68mOrder('r68m-k3', ['st' => ['R68M-ST', 1272, 2], 'bk' => ['R68M-BK', 308, 1]], 2008, 900);
    $r68mSt = $r68mReturn($r68mId, $r68mItems, ['st' => 1], 'r68m-k3-st');
    $r68mBk = $r68mReturn($r68mId, $r68mItems, ['bk' => 1], 'r68m-k3-bk');
    [, $r68mBkRefund] = $r68mRefunded($r68mId, $r68mSource, $r68mBk, 'keep', 'r68m-k3-bk-1');
    ManualRefundPayout::cancel($r68mId, $r68mBkRefund, 'r68m-admin', 'x');
    [, $r68mStRefund] = $r68mRefunded($r68mId, $r68mSource, $r68mSt, 'keep', 'r68m-k3-st-1');
    ManualRefundPayout::confirm($r68mId, $r68mStRefund, 'r68m-admin', 'sent');
    $r68mClosed = $r68mRefunded($r68mId, $r68mSource, $r68mBk, 'deduct', 'r68m-k3-bk-2');
    $r68mLeft = $r68mUncredited($r68mSource);
    assert_equals([[0, 0], ['net' => 0, 'vat' => 0], 472, 'refunded'],
        [$r68mClosed, $r68mLeft['5'] ?? null, ($r68mLeft['23']['net'] ?? 0) + ($r68mLeft['23']['vat'] ?? 0), (string)Rma::byId($r68mBk)['status']],
        'R68 M2: keep, cancel, keep on another return, then closed without payout leaves nothing at 5 % and the kept goods at 23 % (was: 1.43 € left at 5 %)');

} catch (Throwable $e) {
    $r68mFailed('M2b', $e);
}
try {
    // L8. The reversal of a cancelled payout is titled as one and names no refund method (was: "Credit note No." with
    // "Refund method: by bank transfer", three "credit notes" after a payout was cancelled and sent again).
    $r68mLabels = (new ReflectionMethod(InvoiceService::class, 'loadInvoiceLabels'))->invoke(null, 'en');
    $r68mReversal = $pdo->query("SELECT * FROM invoices WHERE order_id = {$r68mId} AND credit_snapshot LIKE '%\"kind\":\"reversal\"%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $r68mPdf = (new ReflectionMethod(InvoiceService::class, 'renderPdf'))->invoke(null, ['locale' => 'en'] + $r68mReversal, [], [], [], ['rates' => []]);
    preg_match_all('/Td \(([^)]*)\) Tj/', $r68mPdf, $r68mTexts);
    assert_equals([true, false, []],
        [in_array($r68mLabels['reversal_title'] . ' ' . $r68mReversal['number'], $r68mTexts[1], true), in_array($r68mLabels['credit_title'] . ' ' . $r68mReversal['number'], $r68mTexts[1], true),
            preg_grep('/^' . preg_quote($r68mLabels['refund_method'], '/') . ': /', $r68mTexts[1])],
        'R68 L8: a reversal reads "Credit note reversal No." and names no refund method (was: "Credit note No." and "Refund method: by bank transfer")');

} catch (Throwable $e) {
    $r68mFailed('L8', $e);
}
try {
    // L4. Packeta takes HUF cash on delivery in multiples of 5 Ft (CZK in whole crowns): an order of 20 116 Ft in two
    // parcels (12 343 + 7 773 Ft) collects 20 115 Ft — 12 345 + 7 770 — not 12 345 + 7 775 = 20 120 Ft.
    require_once dirname(TEST_CLI_DIR) . '/adapters/contrib/PacketaShipping.php';
    $r68mHuf = Orders::create([['product_id' => 96861, 'variant_id' => null, 'sku' => 'R68M-S1', 'name' => 'S1', 'qty' => 1, 'price' => 2011600, 'attrs' => []]],
        ['name' => 'R68M Buyer', 'email' => 'r68m-huf@example.test', 'phone' => '', 'address' => ['country' => 'HU'], 'shipping_cost' => 0, 'tax_amount' => 0,
            'coupon_discount' => 0, 'currency' => 'eur'], 'cod');
    $pdo->prepare("UPDATE orders SET currency = 'huf', total = 2011600, payment_id = '', payment_status = 'pending', status = 'processing' WHERE id = ?")->execute([$r68mHuf]);
    $r68mParcels = [];
    foreach ([1234300, 777300] as $r68mCod) {
        $pdo->prepare("INSERT INTO shipments (order_id, store_id, status, cod_amount, idempotency_key) VALUES (?, 'default', 'planned', ?, ?)")->execute([$r68mHuf, $r68mCod, 'r68m-huf-' . $r68mCod]);
        $r68mParcels[] = (int)$pdo->lastInsertId();
    }
    $r68mLabel = static fn(int $shipment, int $cod): string => PacketaShipping::codAmount($cod, 'HUF', ['id' => $r68mHuf, 'shipment_id' => $shipment, 'parcel_count' => 2, 'total' => 2011600]);
    assert_equals(['12345', '7770', '20115', '9255'],
        [$r68mLabel($r68mParcels[0], 1234300), $r68mLabel($r68mParcels[1], 777300), PacketaShipping::codAmount(2011600, 'HUF'), PacketaShipping::codAmount(925700, 'HUF')],
        'R68 L4: the parcel closing a HUF order\'s cash on delivery takes the order\'s amount rounded once less the other parcels (12 345 + 7 770 = 20 115 Ft; was 7 775, 20 120 Ft)');

} catch (Throwable $e) {
    $r68mFailed('L4', $e);
}
try {
    // L3. The seeded COD fee 20261130110000_cod_fee_own_carrier restored because of an inactive own carrier without a COD
    // surcharge (or in-store pickup) is 0 again; one restored for an active carrier taking COD without a surcharge stays.
    $r68mFee = static fn(): int => (int)$pdo->query("SELECT fixed_fee FROM payment_methods WHERE store_id = 'default' AND code = 'cod'")->fetchColumn();
    $r68mFix = require dirname(TEST_CLI_DIR) . '/migrations/20261202090100_cod_fee_own_carrier_fix.php';
    $r68mOwn = require dirname(TEST_CLI_DIR) . '/migrations/20261130110000_cod_fee_own_carrier.php';
    $pdo->exec("UPDATE payment_methods SET fixed_fee = 0, updated_at = created_at WHERE store_id = 'default' AND code = 'cod'");
    $pdo->exec("INSERT INTO shipping_methods (store_id, code, name, carrier, active, supports_cod) VALUES ('default', 'r68m-courier', 'Courier', 'r68m-courier', 0, 1)");
    $pdo->exec("INSERT INTO payment_method_shipping (store_id, method_code, shipping_method_code) VALUES ('default', 'cod', 'r68m-courier')");
    $pdo->exec("INSERT INTO shipping_rates (store_id, method_code, carrier, country, zone_code, weight_from_g, weight_to_g, price, cod_surcharge, active, sort_order)
        VALUES ('default', 'r68m-courier', 'r68m-courier', 'SK', NULL, 0, 5000, 300, 0, 1, 100)");
    $r68mOwn->up($pdo, Db::driver() === 'sqlite');
    $r68mRestored = $r68mFee();
    $r68mFix->up($pdo, Db::driver() === 'sqlite');
    $r68mFixed = $r68mFee();
    $r68mFix->up($pdo, Db::driver() === 'sqlite');
    $r68mAgainFee = $r68mFee();
    $pdo->exec("UPDATE shipping_methods SET active = 1 WHERE store_id = 'default' AND code = 'r68m-courier'");
    $pdo->exec("UPDATE payment_methods SET fixed_fee = 120, updated_at = created_at WHERE store_id = 'default' AND code = 'cod'");
    $r68mFix->up($pdo, Db::driver() === 'sqlite');
    $r68mKept = $r68mFee();
    $pdo->exec("DELETE FROM payment_method_shipping WHERE store_id = 'default' AND shipping_method_code = 'r68m-courier'");
    $pdo->exec("DELETE FROM shipping_rates WHERE store_id = 'default' AND method_code = 'r68m-courier'");
    $pdo->exec("DELETE FROM shipping_methods WHERE store_id = 'default' AND code = 'r68m-courier'");
    assert_equals([120, 0, 0, 120], [$r68mRestored, $r68mFixed, $r68mAgainFee, $r68mKept],
        'R68 L3: the corrective migration sets the COD fee restored for an inactive own carrier back to 0 (idempotent) and keeps it for an active carrier taking COD without a surcharge');
} catch (Throwable $e) {
    $r68mFailed('L3', $e);
}

<?php

// Review round 25 (R65, M8): a partial refund of a return paid back by hand (bank transfer, cash on delivery: no
// payment id) was recorded as done at once — the customer got "we sent back 17.91 €" although nothing was sent, the
// payment stayed "Paid" and the sales totals kept the money — and the return form never asked for the customer's IBAN.
// Now the refund awaits the payout the admin confirms (ManualRefundPayout); the e-mail, the payment status and the
// totals follow that confirmation, and the return form asks for a valid IBAN (masked in the audit log).
echo "\n--- R65 manual refund: a return paid back by hand awaits its payout ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r65mJobs = test_fixture_path('r65m-jobs');
JobQueue::setDir($r65mJobs);
try {
    $r65mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r65mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    foreach (['R65M-A' => 96581, 'R65M-B' => 96582] as $r65mSku => $r65mPid) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 1000, 'eur', 900, 'active', 'deny', 'standard')")->execute([$r65mPid, $r65mCategory, $r65mSku, strtolower($r65mSku), $r65mSku]);
        Warehouse::setStock($r65mWarehouse, $r65mSku, 900, 'count', 'test', 'r65m-opening-' . $r65mSku);
    }
    // A 20 € + B 10 €, paid, invoiced, delivered; $paymentId '' = bank transfer paid back by hand.
    $r65mOrder = static function (string $tag, string $paymentId = '') use ($pdo): array {
        $lines = ['A' => ['R65M-A', 96581, 2000], 'B' => ['R65M-B', 96582, 1000]];
        $order = $snap = [];
        foreach ($lines as $name => [$sku, $pid, $price]) {
            $order[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => 1, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => 1, 'price' => $price, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $orderId = Orders::create($order, ['name' => 'R65M Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = ?, vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
            ->execute([$paymentId, json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = " . (int)$orderId);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        return [$orderId, (int)$invoice['id'], $items];
    };
    // "Refunded" on a received return of item $name, as handleRmaStatus() does it: the credit note and its item refund.
    $r65mRefund = static function (int $orderId, int $sourceId, int $rmaId, string $key): array {
        Rma::setStatus($rmaId, 'approved');
        Rma::receive($rmaId, [(int)Rma::items($rmaId)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], $key . '-receipt');
        $credit = InvoiceService::credit($sourceId, $rmaId, InvoiceService::creditableQuantities($rmaId), $key . '-credit');
        return [(int)$credit['refund_id'], -(int)$credit['total_gross']];
    };
    $r65mMails = static function (int $orderId) use ($r65mJobs): array {
        $mails = [];
        foreach (glob($r65mJobs . '/pending/*.json') ?: [] as $file) {
            $job = json_decode((string)file_get_contents($file), true);
            $payload = is_array($job) ? ($job['payload'] ?? []) : [];
            if (($job['type'] ?? '') === 'email_send' && ($payload['template'] ?? '') === 'refund_issued' && (int)($payload['order_id'] ?? 0) === $orderId) $mails[] = (int)($payload['refund_amount'] ?? 0);
        }
        sort($mails);
        return $mails;
    };
    $r65mRevenue = static fn(): int => (int)(SalesReport::totals('default', SalesReport::sinceUtc(1))['eur']['revenue'] ?? 0);
    $r65mRead = static fn(string $sql, array $args = []): string => (string)(($stmt = $pdo->prepare($sql)) && $stmt->execute($args) ? $stmt->fetchColumn() : '');

    [$r65mId, $r65mSource, $r65mItems] = $r65mOrder('r65m-transfer');

    // The return form of an order paid back by hand asks for the IBAN: required once asked, checked (ISO 13616), stored
    // compact. Not asked (a shop's older theme copy): the return goes through without one.
    $r65mAsked = [Rma::create($r65mId, null, 'R65M', [$r65mItems['B'] => 1], '   ')[2], Rma::create($r65mId, null, 'R65M', [$r65mItems['B'] => 1], 'SK31 1200 0000 1987 4263 7540')[2]];
    [$r65mOk, $r65mRmaB] = Rma::create($r65mId, null, 'R65M B', [$r65mItems['B'] => 1], 'sk31 1200-0000 1987 4263 7541');
    assert_equals(['iban_required', 'iban_invalid', true, 'SK3112000000198742637541'],
        [$r65mAsked[0], $r65mAsked[1], $r65mOk, $r65mRead('SELECT refund_iban FROM rma_requests WHERE id = ?', [(int)$r65mRmaB])],
        'R65 manual refund: the return form requires a valid IBAN for an order paid back by hand and stores it compact (was: never asked)');
    [$r65mCardId, , $r65mCardItems] = $r65mOrder('r65m-card', 'pi_r65m_card');
    assert_equals([true, true], [Rma::create($r65mCardId, null, 'R65M card', [$r65mCardItems['B'] => 1], '')[0], Rma::create($r65mId, null, 'R65M old theme', [$r65mItems['A'] => 1])[0]],
        'R65 manual refund: a card payment refunded by its provider needs no IBAN, and a form that did not ask (null) is not refused');
    $pdo->exec("DELETE FROM rma_items WHERE rma_id IN (SELECT id FROM rma_requests WHERE order_id = {$r65mId} AND reason = 'R65M old theme')");
    $pdo->exec("DELETE FROM rma_requests WHERE order_id = {$r65mId} AND reason = 'R65M old theme'");

    // "Refunded" on return B (10 €): the credit note is issued, the refund awaits its payout. No e-mail, payment paid, the
    // return still received, the totals unchanged. Was: completed and "we sent back 10 €" mailed at once.
    $r65mBefore = $r65mRevenue();
    [$r65mRefundB, $r65mAmountB] = $r65mRefund($r65mId, $r65mSource, (int)$r65mRmaB, 'r65m-b');
    $r65mAwaiting = ManualRefundPayout::awaiting(Orders::byId($r65mId));
    assert_equals([1000, 1, 'SK3112000000198742637541', 1000, 'pending', 'paid', 'received', [], $r65mBefore],
        [$r65mAmountB, count($r65mAwaiting), $r65mAwaiting[0]['iban'] ?? '', ManualRefundPayout::awaitingForRma((int)$r65mRmaB),
            $r65mRead('SELECT status FROM order_refunds WHERE id = ?', [$r65mRefundB]), $r65mRead('SELECT payment_status FROM orders WHERE id = ?', [$r65mId]),
            $r65mRead('SELECT status FROM rma_requests WHERE id = ?', [(int)$r65mRmaB]), $r65mMails($r65mId), $r65mRevenue()],
        'R65 manual refund: "Refunded" leaves the refund awaiting payout to the customer\'s IBAN — no e-mail, payment paid, totals unchanged');

    // "Payout sent": completed, the payment partially refunded, the totals 10 € less, the customer told once.
    assert_equals([false, true, false], [ManualRefundPayout::confirm($r65mId, $r65mRefundB, 'r65m-admin', ''),
        ManualRefundPayout::confirm($r65mId, $r65mRefundB, 'r65m-admin', 'Sent to SK31 1200 0000 1987 4263 7541 ref 42'),
        ManualRefundPayout::confirm($r65mId, $r65mRefundB, 'r65m-admin', 'again')],
        'R65 manual refund: "Payout sent" needs a note and confirms a payout once');
    $r65mNote = $r65mRead("SELECT note FROM audit_log WHERE entity = 'order_refund' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$r65mId]);
    assert_equals(['succeeded', 'partially_refunded', 'refunded', [1000], $r65mBefore - 1000, [], true, false],
        [$r65mRead('SELECT status FROM order_refunds WHERE id = ?', [$r65mRefundB]), $r65mRead('SELECT payment_status FROM orders WHERE id = ?', [$r65mId]),
            $r65mRead('SELECT status FROM rma_requests WHERE id = ?', [(int)$r65mRmaB]), $r65mMails($r65mId), $r65mRevenue(), ManualRefundPayout::awaiting(Orders::byId($r65mId)),
            str_contains($r65mNote, 'SK31 **** 7541 ref 42'), str_contains(str_replace(' ', '', $r65mNote), '1987426375')],
        'R65 manual refund: after "Payout sent" the payment is partially refunded, the totals 10 € less, one e-mail, the IBAN masked in the audit log (was: "Paid", totals unchanged)');

    // The rest (A, 20 €) once paid out: the payment refunded, the order out of the totals.
    [, $r65mRmaA] = Rma::create($r65mId, null, 'R65M A', [$r65mItems['A'] => 1], 'SK3112000000198742637541');
    [$r65mRefundA] = $r65mRefund($r65mId, $r65mSource, (int)$r65mRmaA, 'r65m-a');
    $r65mMid = $r65mRevenue();
    ManualRefundPayout::confirm($r65mId, $r65mRefundA, 'r65m-admin', 'Sent');
    assert_equals(['refunded', [1000, 2000], $r65mMid - 2000],
        [$r65mRead('SELECT payment_status FROM orders WHERE id = ?', [$r65mId]), $r65mMails($r65mId), $r65mRevenue()],
        'R65 manual refund: the last return paid out refunds the payment and the order leaves the totals');

    // Card order: its item refund is the provider's (payment_refund job), never one awaiting a payout by hand.
    assert_equals([[], 0], [ManualRefundPayout::awaiting(Orders::byId($r65mCardId)), ManualRefundPayout::awaitingForRma(0)],
        'R65 manual refund: nothing awaits a payout by hand on an order its provider refunds');

    // The form field, its error messages, the masking helpers and the erasure of the IBAN.
    $r65mTheme = (string)file_get_contents(TEST_CLI_DIR . '/../themes/default/blocks/storefront/account-page.html');
    $r65mRetention = json_decode((string)file_get_contents(TEST_CLI_DIR . '/../config/data-retention.json'), true);
    assert_equals([true, 'SK31 **** 7541', 'SK31 1200 0000 1987 4263 7541', 'paid to SK31 **** 7541, not to SK00 1234 5678 9012 3456', true],
        [(bool)preg_match('/\{\{#if asks_iban\}\}.*name="refund_iban".*\{\{\/if\}\}<button class="btn">\{\{\.\.\/t\.account\.submit_return\}\}/', $r65mTheme),
            ManualRefundPayout::maskIban('sk31 1200 0000 1987 4263 7541'), ManualRefundPayout::formatIban('SK3112000000198742637541'),
            ManualRefundPayout::maskIbansIn('paid to SK31-1200-0000-1987-4263-7541, not to SK00 1234 5678 9012 3456'),
            in_array('refund_iban', $r65mRetention['policies']['rma_requests_text']['scrub_fields'] ?? $r65mRetention['rma_requests_text']['scrub_fields'] ?? [], true)],
        'R65 manual refund: the return form asks for the IBAN, lists show it masked, the payout form in groups of four, retention erases it');
} catch (Throwable $e) {
    assert_true(false, 'R65 manual refund (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

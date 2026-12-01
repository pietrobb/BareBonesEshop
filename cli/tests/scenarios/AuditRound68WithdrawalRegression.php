<?php

// Review round 27 (R68, withdrawal): M7a a full withdrawal refunded the goods but never the delivery; M7b a cash-on-
// delivery withdrawal sent while the parcel was on its way asked for no IBAN, so at delivery no return opened (a guest
// had no way to the refund); M7c an erasure kept the IBAN only while a payout was already pending, and a cancelled payout
// dropped it although the money was still owed; M7d the form said "we have already accepted your withdrawal" when only a
// waived e-book was left. Lows: L1 one return per statement, exactly its lines (a customer's own return no longer takes
// a statement's IBAN); L2 the erased IBAN goes after the payout by the erasure's own flag; L5 the approval of a refused
// parcel's return says nothing about sending goods back, and approve/reject is compare-and-set; L6 an IBAN typed on the
// public form is paid to only after the customer confirmed it through the e-mailed link.
echo "\n--- R68 withdrawal: delivery refund, COD IBAN, erasure, waived e-book, IBAN link ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r68wJobs = test_fixture_path('r68w-jobs');
JobQueue::setDir($r68wJobs);
$r68wFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R68 ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r68wMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r68wMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r68wCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r68wWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $r68wProducts = ['A' => ['R68W-A', 96871, 2000], 'B' => ['R68W-B', 96872, 1000], 'C' => ['R68W-C', 96873, 500]];
    foreach ($r68wProducts as [$r68wSku, $r68wPid, $r68wPrice]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, ?, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r68wPid, $r68wCategory, $r68wSku, strtolower($r68wSku), $r68wSku, $r68wPrice]);
        Warehouse::setStock($r68wWarehouse, $r68wSku, 900, 'count', 'test', 'r68w-opening-' . $r68wSku);
    }
    $r68wIban = 'SK3112000000198742637541';
    // An order of A, B, C (or $want) in $status; 'bank' paid, 'cod' unpaid until delivery, 'card' paid with a payment id.
    $r68wOrder = static function (string $tag, string $pay = 'bank', string $status = 'delivered', ?int $customerId = null, array $want = ['A', 'B', 'C'], int $shipping = 0)
        use ($pdo, $r68wProducts): array {
        $order = $snap = [];
        foreach ($want as $name) {
            [$sku, $pid, $price] = $r68wProducts[$name];
            $order[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => 1, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => 1, 'price' => $price, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $method = $pay === 'cod' ? 'cod' : 'bank_transfer';
        $orderId = Orders::create($order, ['name' => 'R68W Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => $shipping, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], $method);
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = ?, customer_id = ?, vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}',
                financial_snapshot = ?, payment_method = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([$pay === 'card' ? 'pi_' . $tag : '', $customerId,
                json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur', 'shipping' => $shipping])),
                $method, json_encode(['provider' => $pay === 'card' ? 'stripe' : 'manual', 'service_type' => $pay === 'cod' ? 'cod' : ($pay === 'card' ? 'card' : 'bank_transfer')]), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = ?, payment_status = ?, delivered_at = " . ($status === 'delivered' ? Db::now() : 'NULL') . " WHERE id = ?")
            ->execute([$status, $pay === 'cod' && $status !== 'delivered' ? 'pending' : 'paid', $orderId]);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        return [$orderId, (int)$invoice['id'], $items];
    };
    // The jobs a transition queued for the order, run as the worker does (the withdrawal's return job only).
    $r68wDeliver = static function (int $orderId, string $to = 'delivered'): array {
        OrderWorkflow::transition($orderId, $to, 'r68w carrier');
        $opened = [];
        foreach (JobQueue::pull(1000) as $job) {
            if (($job['type'] ?? '') === Withdrawal::RETURN_JOB && (int)($job['payload']['order_id'] ?? 0) === $orderId) $opened[] = Withdrawal::openWithdrawnReturn((array)$job['payload']);
        }
        return $opened;
    };
    $r68wReceive = static function (int $rmaId, string $key): void {
        Rma::setStatus($rmaId, 'approved');
        $decisions = [];
        foreach (Rma::items($rmaId) as $line) $decisions[(int)$line['id']] = ['quantity' => (int)$line['quantity'], 'disposition' => 'restock'];
        Rma::receive($rmaId, $decisions, $key . '-receipt');
    };
    $r68wCredit = static function (int $sourceId, int $rmaId, string $key) use ($r68wReceive): array {
        $r68wReceive($rmaId, $key);
        $credit = InvoiceService::credit($sourceId, $rmaId, InvoiceService::creditableQuantities($rmaId), $key . '-credit');
        return [-(int)$credit['total_gross'], (int)$credit['refund_id']];
    };
    $r68wRma = static fn(int $rmaId): array => (array)Rma::byId($rmaId);
    $r68wRmas = static fn(int $orderId): array => array_reverse(Rma::forOrder($orderId));
    $r68wMails = static fn(int $orderId, string $template): int => (int)$pdo->query("SELECT COUNT(*) FROM email_log WHERE order_id = {$orderId} AND template = " . $pdo->quote($template))->fetchColumn();

} catch (Throwable $e) {
    $r68wFailed('setup', $e);
}
try {
    // M7b. Cash on delivery withdrawn from while the parcel is on its way (unpaid): the form asks for the IBAN (optional
    // here: nothing paid yet). Given none, the delivery opens the return anyway and e-mails the guest the link to give
    // it; through the link the IBAN is saved and may be paid to. Was: no IBAN asked, no return, no way for a guest.
    [$r68wId, $r68wSource, $r68wItems] = $r68wOrder('r68w-cod', 'cod', 'shipped');
    $r68wAsks = [Withdrawal::asksIban(Orders::byId($r68wId)), Withdrawal::holdsPayment(Orders::byId($r68wId))];
    $r68wSubmit = Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', '');
    $r68wOpened = $r68wDeliver($r68wId);
    $r68wCodRma = (int)($r68wOpened[0] ?? 0);
    $r68wToken = ManualRefundPayout::issueIbanToken($r68wCodRma);
    $r68wLinked = ManualRefundPayout::confirmIbanByToken($r68wToken, 'SK31 1200 0000 1987 4263 7541');
    $r68wAfter = $r68wRma($r68wCodRma);
    assert_equals([[true, false], true, 1, true, 1, true, $r68wIban, ManualRefundPayout::SOURCE_LINK, true, [$r68wItems['A'] => 1]],
        [$r68wAsks, $r68wSubmit['ok'], count($r68wOpened), $r68wCodRma > 0, $r68wMails($r68wId, 'refund_account'), $r68wLinked['ok'],
            (string)($r68wAfter['refund_iban'] ?? ''), (string)($r68wAfter['iban_source'] ?? ''), ManualRefundPayout::ibanUsable($r68wAfter),
            $r68wCodRma > 0 ? array_map('intval', array_column(Rma::items($r68wCodRma), 'quantity', 'order_item_id')) : []],
        'R68 M7b: a COD withdrawal on the way asks for the IBAN, the delivery opens its return without one and e-mails the link that saves it (was: no IBAN asked, no return)');
    // R69 (review round 28, medium 5): never required, also where the shop holds the money (AuditRound69IbanRegression).
    [$r68wPaidId, , $r68wPaidItems] = $r68wOrder('r68w-required');
    assert_equals(null, Withdrawal::submit(Orders::byId($r68wPaidId), 'R68W', [$r68wPaidItems['A']], '', '')['error'],
        'R68 M7b / R69: a paid bank transfer accepts a withdrawal without an IBAN (asked for by e-mail)');

} catch (Throwable $e) {
    $r68wFailed('M7b', $e);
}
try {
    // L6. An IBAN typed on the public withdrawal form (order number + e-mail is all it takes) pays out only once the
    // customer confirmed it through the e-mailed link; the payout list names where it came from. A used or unknown token
    // does nothing.
    [$r68wId, $r68wSource, $r68wItems] = $r68wOrder('r68w-form');
    $r68wFormRma = (int)Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', $r68wIban)['rma_id'];
    [, $r68wFormRefund] = $r68wCredit($r68wSource, $r68wFormRma, 'r68w-form');
    $r68wAwaiting = ManualRefundPayout::awaiting(Orders::byId($r68wId));
    $r68wEarly = ManualRefundPayout::confirm($r68wId, $r68wFormRefund, 'r68w-admin', 'sent');
    $r68wToken = ManualRefundPayout::issueIbanToken($r68wFormRma);
    $r68wBadToken = ManualRefundPayout::confirmIbanByToken(str_repeat('a', 48), '')['error'];
    $r68wConfirmed = ManualRefundPayout::confirmIbanByToken($r68wToken, $r68wIban)['ok']; // R69: typed again in full
    $r68wReused = ManualRefundPayout::confirmIbanByToken($r68wToken, 'GB82 WEST 1234 5698 7654 32')['error'];
    $r68wPaid = ManualRefundPayout::confirm($r68wId, $r68wFormRefund, 'r68w-admin', 'sent');
    assert_equals([[ManualRefundPayout::SOURCE_WITHDRAWAL_FORM, false], 1, false, 'invalid_link', true, 'invalid_link', true, $r68wIban],
        [[$r68wAwaiting[0]['iban_source'] ?? '', $r68wAwaiting[0]['iban_usable'] ?? null], $r68wMails($r68wId, 'refund_account'), $r68wEarly, $r68wBadToken, $r68wConfirmed,
            $r68wReused, $r68wPaid, (string)$r68wRma($r68wFormRma)['refund_iban']],
        'R68 L6: the withdrawal form\'s IBAN is paid to only after the e-mailed link confirmed it (was: at once, whoever typed it)');
    $r68wAdmin = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/RefundPayout.php');
    assert_true(str_contains($r68wAdmin, 'data-payout-iban-source') && str_contains($r68wAdmin, 'data-payout-iban-unconfirmed') && str_contains($r68wAdmin, 'action=refund_payout_iban'),
        'R68 L6: the payout list shows where the IBAN came from, that it waits for the confirmation, and lets the admin enter one');

} catch (Throwable $e) {
    $r68wFailed('L6', $e);
}
try {
    // M7a. The delivery is refunded with the return that brings the last withdrawn goods back (at most the cheapest
    // standard delivery offered there now); a partial withdrawal refunds none. Paid back by hand and by the provider.
    $r68wShipping = 399;
    [$r68wId, $r68wSource, $r68wItems] = $r68wOrder('r68w-ship', 'bank', 'delivered', null, ['A', 'B'], $r68wShipping);
    $r68wDelivery = min($r68wShipping, Withdrawal::cheapestStandardDelivery(Orders::byId($r68wId)) ?? $r68wShipping);
    $r68wFirst = (int)Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', $r68wIban)['rma_id'];
    [$r68wFirstGross] = $r68wCredit($r68wSource, $r68wFirst, 'r68w-ship-a');
    $r68wSecond = (int)Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['B']], '', $r68wIban)['rma_id'];
    [$r68wSecondGross] = $r68wCredit($r68wSource, $r68wSecond, 'r68w-ship-b');
    [$r68wCardId, $r68wCardSource, $r68wCardItems] = $r68wOrder('r68w-ship-card', 'card', 'delivered', null, ['A', 'B'], $r68wShipping);
    Withdrawal::submit(Orders::byId($r68wCardId), 'R68W', [$r68wCardItems['A'], $r68wCardItems['B']], '');
    [, $r68wCardRma] = Rma::create($r68wCardId, null, 'Withdrawal', [$r68wCardItems['A'] => 1, $r68wCardItems['B'] => 1]);
    [$r68wCardGross] = $r68wCredit($r68wCardSource, (int)$r68wCardRma, 'r68w-ship-card');
    [$r68wPartId, $r68wPartSource, $r68wPartItems] = $r68wOrder('r68w-ship-part', 'bank', 'delivered', null, ['A', 'B'], $r68wShipping);
    $r68wPartRma = (int)Withdrawal::submit(Orders::byId($r68wPartId), 'R68W', [$r68wPartItems['A']], '', $r68wIban)['rma_id'];
    [$r68wPartGross] = $r68wCredit($r68wPartSource, $r68wPartRma, 'r68w-ship-part');
    assert_equals([true, 2000, 1000 + $r68wDelivery, 3000 + $r68wDelivery, 2000],
        [$r68wDelivery > 0, $r68wFirstGross, $r68wSecondGross, $r68wCardGross, $r68wPartGross],
        'R68 M7a: the return of the last withdrawn goods refunds the delivery too (bank transfer and card); a partial withdrawal does not (was: goods only)');

} catch (Throwable $e) {
    $r68wFailed('M7a', $e);
}
try {
    // M7c. An erasure keeps the IBAN of a return that can still lead to a payout (requested here), also after a cancelled
    // payout; it goes once the return is paid out. Was: erased with the open return, dropped by the payout's cancel.
    $pdo->exec("INSERT INTO customers (store_id, email, name, password_hash, status) VALUES ('default', 'r68w-gdpr@example.test', 'R68W', 'x', 'active')");
    $r68wCustomer = (int)$pdo->lastInsertId();
    [$r68wId, $r68wSource, $r68wItems] = $r68wOrder('r68w-gdpr', 'bank', 'delivered', $r68wCustomer);
    [, $r68wGdprRma] = Rma::create($r68wId, $r68wCustomer, 'size', [$r68wItems['A'] => 1], $r68wIban);
    $r68wErased = GdprService::anonymizeCustomer($r68wCustomer, 'r68w-test');
    $r68wKept = [(int)($r68wErased['retained_refund_ibans'] ?? 0), (string)$r68wRma((int)$r68wGdprRma)['refund_iban'], trim((string)$r68wRma((int)$r68wGdprRma)['erased_at']) !== ''];
    [, $r68wGdprRefund] = $r68wCredit($r68wSource, (int)$r68wGdprRma, 'r68w-gdpr');
    ManualRefundPayout::cancel($r68wId, $r68wGdprRefund, 'r68w-admin', 'bounced');
    $r68wAfterCancel = (string)$r68wRma((int)$r68wGdprRma)['refund_iban'];
    $r68wAgain = (int)InvoiceService::credit($r68wSource, (int)$r68wGdprRma, InvoiceService::creditableQuantities((int)$r68wGdprRma), 'r68w-gdpr-again')['refund_id'];
    ManualRefundPayout::confirm($r68wId, $r68wAgain, 'r68w-admin', 'sent');
    assert_equals([[1, $r68wIban, true], $r68wIban, ''], [$r68wKept, $r68wAfterCancel, (string)$r68wRma((int)$r68wGdprRma)['refund_iban']],
        'R68 M7c: the erasure keeps the IBAN of an open return, a cancelled payout keeps it, the payout drops it (was: erased at once, then dropped by the cancel)');

} catch (Throwable $e) {
    $r68wFailed('M7c', $e);
}
try {
    // L2. A guest withdraws on the way without a reason, is erased, the goods arrive: the return's IBAN goes with its
    // payout (was: kept for good, the reason "Withdrawal from the contract, …" carried no erasure marker).
    [$r68wId, $r68wSource, $r68wItems] = $r68wOrder('r68w-guest', 'bank', 'shipped');
    Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', $r68wIban);
    GdprService::anonymizeGuest('r68w-guest@example.test', 'r68w-test');
    $r68wGuestRma = (int)($r68wDeliver($r68wId)[0] ?? 0);
    ManualRefundPayout::confirmIbanByToken(ManualRefundPayout::issueIbanToken($r68wGuestRma), $r68wIban); // R69: typed again in full
    [, $r68wGuestRefund] = $r68wCredit($r68wSource, $r68wGuestRma, 'r68w-guest');
    $r68wGuestPaid = ManualRefundPayout::confirm($r68wId, $r68wGuestRefund, 'r68w-admin', 'sent');
    assert_equals([true, true, ''], [$r68wGuestRma > 0, $r68wGuestPaid, (string)$r68wRma($r68wGuestRma)['refund_iban']],
        'R68 L2: an erased guest\'s withdrawal IBAN goes with the payout by the erasure flag (was: kept, the reason had no marker)');

} catch (Throwable $e) {
    $r68wFailed('L2', $e);
}
try {
    // L1. Two statements on the way (A without an IBAN, B with one), then the registered customer's own return of C between
    // the delivery and the job: each statement gets its own return of exactly its lines, the customer's return keeps its
    // own IBAN. Was: only B's lines (A without an IBAN got none), and the customer's return took the withdrawal's IBAN.
    $pdo->exec("INSERT INTO customers (store_id, email, name, password_hash, status) VALUES ('default', 'r68w-two@example.test', 'R68W', 'x', 'active')");
    $r68wTwoCustomer = (int)$pdo->lastInsertId();
    [$r68wId, , $r68wItems] = $r68wOrder('r68w-two', 'bank', 'shipped', $r68wTwoCustomer);
    $pdo->exec("UPDATE orders SET payment_status = 'pending' WHERE id = {$r68wId}"); // not paid yet: the IBAN is optional
    Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', '');
    Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['B']], '', $r68wIban);
    $pdo->exec("UPDATE orders SET payment_status = 'paid' WHERE id = {$r68wId}");
    OrderWorkflow::transition($r68wId, 'delivered', 'r68w carrier');
    [, $r68wOwn] = Rma::create($r68wId, $r68wTwoCustomer, 'size', [$r68wItems['C'] => 1], 'DE89 3704 0044 0532 0130 00');
    foreach (JobQueue::pull(1000) as $r68wJob) {
        if (($r68wJob['type'] ?? '') === Withdrawal::RETURN_JOB && (int)($r68wJob['payload']['order_id'] ?? 0) === $r68wId) Withdrawal::openWithdrawnReturn((array)$r68wJob['payload']);
    }
    $r68wReturns = [];
    foreach ($r68wRmas($r68wId) as $r68wRow) {
        $r68wReturns[] = [array_map('intval', array_column(Rma::items((int)$r68wRow['id']), 'quantity', 'order_item_id')), (string)($r68wRow['refund_iban'] ?? '')];
    }
    assert_equals([[[$r68wItems['C'] => 1], 'DE89370400440532013000'], [[$r68wItems['A'] => 1], ''], [[$r68wItems['B'] => 1], $r68wIban]], $r68wReturns,
        'R68 L1: one return per withdrawal statement of exactly its lines (also without an IBAN); the customer\'s own return keeps its own IBAN');

} catch (Throwable $e) {
    $r68wFailed('L1', $e);
}
try {
    // M7d. Only a delivered e-book whose withdrawal right was waived is left and nobody withdrew: the form says so
    // (was: "we have already received a withdrawal for every item").
    [$r68wId, , $r68wItems] = $r68wOrder('r68w-ebook', 'bank', 'delivered', null, ['C']);
    $pdo->prepare("UPDATE order_items SET digital = 1 WHERE id = ?")->execute([$r68wItems['C']]);
    $pdo->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, ?, '1', 'waived', '')")->execute([$r68wId, ConsentService::DIGITAL_KEY]);
    $pdo->exec("INSERT INTO digital_assets (sku, storage_path) VALUES ('R68W-C', 'r68w.pdf')");
    $pdo->prepare("INSERT INTO digital_entitlements (order_id, order_item_id, asset_id, token_hash) VALUES (?, ?, ?, ?)")
        ->execute([$r68wId, $r68wItems['C'], (int)$pdo->lastInsertId(), hash('sha256', 'r68w-ebook')]);
    $r68wRefusal = Withdrawal::refusal(Orders::byId($r68wId));
    $r68wText = I18n::t('withdrawal.' . $r68wRefusal);
    assert_equals(['waived', false], [$r68wRefusal, $r68wText === I18n::t('withdrawal.already')],
        'R68 M7d: nothing left but a waived e-book reads as such, not as an accepted withdrawal');

} catch (Throwable $e) {
    $r68wFailed('M7d', $e);
}
try {
    // L5. The approval of the return a refused parcel's withdrawal opened says the goods are back (nothing to send), and
    // the status change is compare-and-set (approve and reject at once send one decision).
    [$r68wId, , $r68wItems] = $r68wOrder('r68w-refused', 'bank', 'shipped');
    Withdrawal::submit(Orders::byId($r68wId), 'R68W', [$r68wItems['A']], '', $r68wIban);
    $r68wBackRma = (int)($r68wDeliver($r68wId, 'returned')[0] ?? 0);
    Rma::setStatus($r68wBackRma, 'approved');
    $r68wVars = [];
    foreach (JobQueue::pull(1000) as $r68wJob) {
        if (($r68wJob['type'] ?? '') === 'email_send' && ($r68wJob['payload']['template'] ?? '') === 'rma_approved' && (int)($r68wJob['payload']['order_id'] ?? 0) === $r68wId) $r68wVars = (array)$r68wJob['payload']['vars'];
    }
    $r68wTemplate = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/templates/emails/en/rma_approved.html');
    $r68wRmaSource = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Rma.php');
    assert_equals([true, true, true, true],
        [$r68wBackRma > 0, ($r68wVars['goods_back'] ?? null) === true, (bool)preg_match('/\{\{#if goods_back\}\}.*\{\{else\}\}.*send the goods back.*\{\{\/if\}\}/s', $r68wTemplate),
            str_contains($r68wRmaSource, '$sql .= " WHERE id = ? AND store_id = ? AND status = ?";')],
        'R68 L5: a refused parcel\'s return is approved without "send the goods back", and the status change compares and sets');
} catch (Throwable $e) {
    $r68wFailed('L5', $e);
}

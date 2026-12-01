<?php

// Review round 26 (R66, M9): a withdrawal from an order paid back by hand (bank transfer, cash on delivery) never asked
// for an IBAN and opened no return, so its refund had no way to a payout; a refund awaiting its payout could only be
// "sent" (which e-mailed the customer that money went out), never cancelled; and a GDPR erasure dropped the IBAN of a
// refund still owed without a word. Now the withdrawal asks for the IBAN and opens the return carrying it (or hands it
// to the order's next return), a pending payout can be cancelled without an e-mail, and the erasure keeps an owed IBAN
// until the payout (and says so).
echo "\n--- R66 refund payout: withdrawal IBAN, payout cancel, erasure of an owed IBAN ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r66pJobs = test_fixture_path('r66p-jobs');
JobQueue::setDir($r66pJobs);
try {
    // The full suite's shared database at this point may predate the migration (as in a targeted run it does not).
    (require dirname(TEST_CLI_DIR) . '/migrations/20261130100000_withdrawal_refund_iban.php')->up($pdo, Db::driver() === 'sqlite');
    $r66pCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r66pWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    foreach (['R66P-A' => 96681, 'R66P-B' => 96682] as $r66pSku => $r66pPid) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 1000, 'eur', 900, 'active', 'deny', 'standard')")->execute([$r66pPid, $r66pCategory, $r66pSku, strtolower($r66pSku), $r66pSku]);
        Warehouse::setStock($r66pWarehouse, $r66pSku, 900, 'count', 'test', 'r66p-opening-' . $r66pSku);
    }
    // A 20 € + B 10 €, paid and invoiced; $paymentId '' = bank transfer paid back by hand; $status delivered or paid.
    $r66pOrder = static function (string $tag, string $paymentId = '', string $status = 'delivered') use ($pdo): array {
        $order = $snap = [];
        foreach (['A' => ['R66P-A', 96681, 2000], 'B' => ['R66P-B', 96682, 1000]] as $name => [$sku, $pid, $price]) {
            $order[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => 1, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => 1, 'price' => $price, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $orderId = Orders::create($order, ['name' => 'R66P Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = ?, vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
            ->execute([$paymentId, json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = ?, delivered_at = " . ($status === 'delivered' ? Db::now() : 'NULL') . " WHERE id = ?")->execute([$status, $orderId]);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        return [$orderId, (int)$invoice['id'], $items];
    };
    // "Refunded" on a received return, as handleRmaStatus() does it: the credit note and its item refund.
    $r66pRefund = static function (int $sourceId, int $rmaId, string $key): int {
        Rma::setStatus($rmaId, 'approved');
        $receipt = [];
        foreach (Rma::items($rmaId) as $line) $receipt[(int)$line['id']] = ['quantity' => (int)$line['quantity'], 'disposition' => 'restock'];
        Rma::receive($rmaId, $receipt, $key . '-receipt');
        return (int)InvoiceService::credit($sourceId, $rmaId, InvoiceService::creditableQuantities($rmaId), $key . '-credit')['refund_id'];
    };
    $r66pMails = static function (int $orderId) use ($r66pJobs): int {
        $count = 0;
        foreach (glob($r66pJobs . '/pending/*.json') ?: [] as $file) {
            $job = json_decode((string)file_get_contents($file), true);
            $payload = is_array($job) ? ($job['payload'] ?? []) : [];
            if (($job['type'] ?? '') === 'email_send' && ($payload['template'] ?? '') === 'refund_issued' && (int)($payload['order_id'] ?? 0) === $orderId) $count++;
        }
        return $count;
    };
    $r66pRead = static fn(string $sql, array $args = []): string => (string)(($stmt = $pdo->prepare($sql)) && $stmt->execute($args) ? $stmt->fetchColumn() : '');
    $r66pIban = 'SK3112000000198742637541';

    // 1) Delivered goods paid by transfer: the withdrawal asks for the IBAN, refuses a mistyped one (nothing recorded),
    //    and opens a return of the withdrawn line carrying it. Was: no IBAN, no return.
    [$r66pId, $r66pSource, $r66pItems] = $r66pOrder('r66p-delivered');
    $r66pOrderRow = Orders::byId($r66pId);
    $r66pBad = Withdrawal::submit($r66pOrderRow, 'R66P Buyer', [$r66pItems['B']], '', 'SK31 1200 0000 1987 4263 7540');
    $r66pCount = $r66pRead('SELECT COUNT(*) FROM withdrawal_requests WHERE order_id = ?', [$r66pId]);
    $r66pDone = Withdrawal::submit($r66pOrderRow, 'R66P Buyer', [$r66pItems['B']], '', 'sk31 1200-0000 1987 4263 7541');
    $r66pRma = (int)($r66pDone['rma_id'] ?? 0);
    assert_equals([true, 'iban_invalid', '0', true, true, $r66pIban, '', [$r66pItems['B'] => 1], 'requested'],
        [Withdrawal::asksIban($r66pOrderRow), $r66pBad['error'], $r66pCount, $r66pDone['ok'], $r66pRma > 0,
            $r66pRead('SELECT refund_iban FROM rma_requests WHERE id = ?', [$r66pRma]),
            $r66pRead("SELECT COALESCE(refund_iban, '') FROM withdrawal_requests WHERE order_id = ?", [$r66pId]),
            array_map('intval', array_column(Rma::items($r66pRma), 'quantity', 'order_item_id')),
            $r66pRead('SELECT status FROM rma_requests WHERE id = ?', [$r66pRma])],
        'R66 refund payout: a withdrawal from delivered goods paid by transfer takes a valid IBAN and opens the return of the withdrawn line carrying it (was: no IBAN, no return)');
    $r66pCard = Orders::byId($r66pOrder('r66p-card', 'pi_r66p_card')[0]);
    $r66pNoIban = Withdrawal::submit(Orders::byId($r66pOrder('r66p-noiban')[0]), 'R66P Buyer', [], '');
    assert_equals([false, 'no_items'], [Withdrawal::asksIban($r66pCard), $r66pNoIban['error']],
        'R66 refund payout: a card order refunded by its provider is not asked for an IBAN');

    // 2) A guest's goods still on their way: the IBAN waits on the statement, and the order's delivery — the transition
    //    the admin status action, the API and carrier tracking all run — queues the job that opens the return of the
    //    withdrawn line carrying it (once). Was: nothing opened it (a guest has no account to open a return from).
    [$r66pWayId, , $r66pWayItems] = $r66pOrder('r66p-onway', '', 'shipped');
    $r66pWay = Withdrawal::submit(Orders::byId($r66pWayId), 'R66P Buyer', [$r66pWayItems['A']], '', $r66pIban);
    $r66pWaiting = $r66pRead('SELECT refund_iban FROM withdrawal_requests WHERE order_id = ?', [$r66pWayId]);
    OrderWorkflow::transition($r66pWayId, 'delivered');
    $r66pWayJobs = array_values(array_filter(JobQueue::pull(1000), static fn(array $job): bool => ($job['type'] ?? '') === 'withdrawal_return'
        && (int)($job['payload']['order_id'] ?? 0) === $r66pWayId));
    $r66pWayRuns = [];
    foreach ([0, 1] as $r66pRun) foreach ($r66pWayJobs as $r66pJob) $r66pWayRuns[] = Withdrawal::openWithdrawnReturn((array)$r66pJob['payload']);
    $r66pWayRma = (int)$r66pRead('SELECT COALESCE(MAX(id), 0) FROM rma_requests WHERE order_id = ?', [$r66pWayId]);
    assert_equals([true, 0, $r66pIban, '', 1, [true, false], '1', $r66pIban, '', [$r66pWayItems['A'] => 1]],
        [$r66pWay['ok'], $r66pWay['rma_id'], $r66pWaiting, $r66pRead("SELECT COALESCE(customer_id, '') FROM orders WHERE id = ?", [$r66pWayId]),
            count($r66pWayJobs), array_map(static fn(int $id): bool => $id > 0, $r66pWayRuns),
            $r66pRead('SELECT COUNT(*) FROM rma_requests WHERE order_id = ?', [$r66pWayId]),
            $r66pRead('SELECT refund_iban FROM rma_requests WHERE id = ?', [$r66pWayRma]),
            $r66pRead("SELECT COALESCE(refund_iban, '') FROM withdrawal_requests WHERE order_id = ?", [$r66pWayId]),
            $r66pWayRma > 0 ? array_map('intval', array_column(Rma::items($r66pWayRma), 'quantity', 'order_item_id')) : []],
        'R66 refund payout: a guest withdrawing before delivery gets the return of the withdrawn line carrying the IBAN once the order is delivered (was: the IBAN waited for a return nothing opened)');
    assert_true(Withdrawal::RETURN_JOB === 'withdrawal_return' && str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/cli/worker.php'),
        'Withdrawal::RETURN_JOB => static fn(array $payload): int => Withdrawal::openWithdrawnReturn($payload)'),
        'R66 refund payout: the worker runs the job the delivery queues');

    // 2b) The other way out after a withdrawal on the way: the guest refuses the parcel and it comes back ("returned").
    //     The return queues the same job; its return of the withdrawn line carries the IBAN, and receiving and refunding
    //     it leaves a payout awaiting to that IBAN, without restocking the goods the order's return restocked already.
    //     Was: no job, Rma::create refused a returned order, the IBAN stayed on the statement with no payout.
    [$r66pBackId, $r66pBackSource, $r66pBackItems] = $r66pOrder('r66p-refused', '', 'shipped');
    $r66pBack = Withdrawal::submit(Orders::byId($r66pBackId), 'R66P Buyer', [$r66pBackItems['A']], '', $r66pIban);
    OrderWorkflow::transition($r66pBackId, 'returned');
    $r66pBackJobs = array_values(array_filter(JobQueue::pull(1000), static fn(array $job): bool => ($job['type'] ?? '') === 'withdrawal_return'
        && (int)($job['payload']['order_id'] ?? 0) === $r66pBackId));
    $r66pBackRuns = [];
    foreach ([0, 1] as $r66pRun) foreach ($r66pBackJobs as $r66pJob) $r66pBackRuns[] = Withdrawal::openWithdrawnReturn((array)$r66pJob['payload']);
    $r66pBackRma = (int)$r66pRead('SELECT COALESCE(MAX(id), 0) FROM rma_requests WHERE order_id = ?', [$r66pBackId]);
    $r66pBackStock = (int)$r66pRead("SELECT COALESCE(SUM(qty), 0) FROM warehouse_stock WHERE sku = 'R66P-A'");
    $r66pBackRefund = $r66pBackRma > 0 ? $r66pRefund($r66pBackSource, $r66pBackRma, 'r66p-refused') : 0;
    $r66pBackAwaiting = ManualRefundPayout::awaiting(Orders::byId($r66pBackId));
    assert_equals([true, 'returned', 1, [true, false], '1', $r66pIban, '', true, 0, [[$r66pBackRefund, 2000, $r66pIban]]],
        [$r66pBack['ok'], $r66pRead('SELECT status FROM orders WHERE id = ?', [$r66pBackId]), count($r66pBackJobs),
            array_map(static fn(int $id): bool => $id > 0, $r66pBackRuns),
            $r66pRead('SELECT COUNT(*) FROM rma_requests WHERE order_id = ?', [$r66pBackId]),
            $r66pRead('SELECT refund_iban FROM rma_requests WHERE id = ?', [$r66pBackRma]),
            $r66pRead("SELECT COALESCE(refund_iban, '') FROM withdrawal_requests WHERE order_id = ?", [$r66pBackId]),
            $r66pBackRefund > 0, (int)$r66pRead("SELECT COALESCE(SUM(qty), 0) FROM warehouse_stock WHERE sku = 'R66P-A'") - $r66pBackStock,
            array_map(static fn(array $row): array => [$row['refund_id'], $row['amount'], $row['iban']], $r66pBackAwaiting)],
        'R66 refund payout: a guest who withdrew and refused the parcel gets the withdrawn line refunded to the IBAN as a payout awaiting (was: no return, no payout, the IBAN parked)');
    // A customer's own return of a returned order stays refused (the goods are back with the shop already).
    assert_equals('order_not_returnable', Rma::create($r66pBackId, 777, 'r66p', [$r66pBackItems['B'] => 1])[2],
        'R66 refund payout: only the withdrawal\'s return may be opened on a returned order');

    // 3) A pending payout can be cancelled: a note is required, the refund fails (credit note reversed), the return can
    //    be refunded again, the customer is not e-mailed, the audit note masks the IBAN. Was: only "Payout sent".
    $r66pRefundId = $r66pRefund($r66pSource, $r66pRma, 'r66p-b');
    $r66pBefore = [count(ManualRefundPayout::awaiting(Orders::byId($r66pId))), $r66pRead('SELECT status FROM order_refunds WHERE id = ?', [$r66pRefundId])];
    $r66pCancel = [ManualRefundPayout::cancel($r66pId, $r66pRefundId, 'r66p-admin', '  '),
        ManualRefundPayout::cancel((int)$r66pCard['id'], $r66pRefundId, 'r66p-admin', 'wrong order'),
        ManualRefundPayout::cancel($r66pId, $r66pRefundId, 'r66p-admin', 'Transfer to SK31 1200 0000 1987 4263 7541 came back'),
        ManualRefundPayout::cancel($r66pId, $r66pRefundId, 'r66p-admin', 'again')];
    $r66pNote = $r66pRead("SELECT note FROM audit_log WHERE entity = 'order_refund' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$r66pId]);
    assert_equals([[1, 'pending'], [false, false, true, false], 'failed', [], 0, 'paid', true, true, false],
        [$r66pBefore, $r66pCancel, $r66pRead('SELECT status FROM order_refunds WHERE id = ?', [$r66pRefundId]),
            ManualRefundPayout::awaiting(Orders::byId($r66pId)), $r66pMails($r66pId), $r66pRead('SELECT payment_status FROM orders WHERE id = ?', [$r66pId]),
            InvoiceService::creditableQuantities($r66pRma) !== [], str_contains($r66pNote, 'SK31 **** 7541'), str_contains(str_replace(' ', '', $r66pNote), '1987426375')],
        'R66 refund payout: a pending payout is cancelled with a note, without an e-mail; the credit note is reversed and the return can be refunded again');
    // Refunded again and paid out: one e-mail, the payment partially refunded.
    $r66pAgain = (int)InvoiceService::credit($r66pSource, $r66pRma, InvoiceService::creditableQuantities($r66pRma), 'r66p-b-again')['refund_id'];
    // R68 (review round 27, L6): an IBAN from the public withdrawal form is paid to once the customer confirmed it by the e-mailed link.
    ManualRefundPayout::confirmIbanByToken(ManualRefundPayout::issueIbanToken($r66pRma), $r66pIban); // R69: confirmed by retyping it
    assert_equals([true, 1, 'partially_refunded'],
        [ManualRefundPayout::confirm($r66pId, $r66pAgain, 'r66p-admin', 'Sent again'), $r66pMails($r66pId), $r66pRead('SELECT payment_status FROM orders WHERE id = ?', [$r66pId])],
        'R66 refund payout: after the cancel the return is refunded and paid out once');

    // 4) GDPR erasure of a guest whose refund awaits its payout: the IBAN stays (the admin is told), then goes once paid
    //    out. A withdrawal's IBAN no return took over stays while the shop has the money; a paid-out one is erased.
    [$r66pGId, $r66pGSource, $r66pGItems] = $r66pOrder('r66p-gdpr');
    $r66pGRma = (int)Withdrawal::submit(Orders::byId($r66pGId), 'R66P Buyer', [$r66pGItems['A']], '', $r66pIban)['rma_id'];
    $r66pGRefund = $r66pRefund($r66pGSource, $r66pGRma, 'r66p-g');
    [$r66pWId, , $r66pWItems] = $r66pOrder('r66p-gdpr', '', 'paid');
    Withdrawal::submit(Orders::byId($r66pWId), 'R66P Buyer', [$r66pWItems['B']], '', $r66pIban);
    $r66pErased = GdprService::anonymizeGuest('r66p-gdpr@example.test', 'r66p-test');
    $r66pKept = [$r66pErased['retained_refund_ibans'] ?? null, $r66pRead('SELECT refund_iban FROM rma_requests WHERE id = ?', [$r66pGRma]),
        $r66pRead("SELECT COALESCE(refund_iban, '') FROM withdrawal_requests WHERE order_id = ?", [$r66pWId])];
    ManualRefundPayout::confirmIbanByToken(ManualRefundPayout::issueIbanToken($r66pGRma), $r66pIban); // R68 (L6) / R69: confirmed by retyping it in the customer's link
    ManualRefundPayout::confirm($r66pGId, $r66pGRefund, 'r66p-admin', 'Sent');
    assert_equals([[2, $r66pIban, $r66pIban], ''],
        [$r66pKept, $r66pRead("SELECT COALESCE(refund_iban, '') FROM rma_requests WHERE id = ?", [$r66pGRma])],
        'R66 refund payout: an erasure keeps the IBAN of a refund still owed and reports it, and the payout drops it (was: erased silently)');
    [$r66pPId, , $r66pPItems] = $r66pOrder('r66p-gdpr2', '', 'paid');
    Withdrawal::submit(Orders::byId($r66pPId), 'R66P Buyer', [$r66pPItems['B']], '', $r66pIban);
    $pdo->prepare("UPDATE orders SET payment_status = 'refunded' WHERE id = ?")->execute([$r66pPId]);
    $r66pErased2 = GdprService::anonymizeGuest('r66p-gdpr2@example.test', 'r66p-test');
    assert_equals([0, ''], [$r66pErased2['retained_refund_ibans'] ?? null, $r66pRead("SELECT COALESCE(refund_iban, '') FROM withdrawal_requests WHERE order_id = ?", [$r66pPId])],
        'R66 refund payout: the erasure drops a withdrawal IBAN once the money went back');

    // 5) The withdrawal form asks for the IBAN (optional), the admin can cancel a payout, retention erases the IBANs.
    $r66pTheme = (string)file_get_contents(TEST_CLI_DIR . '/../themes/default/blocks/storefront/withdrawal.html');
    $r66pAdmin = (string)file_get_contents(TEST_CLI_DIR . '/../src/Entrypoints/Admin/RefundPayout.php');
    $r66pRoutes = (string)file_get_contents(TEST_CLI_DIR . '/../src/Entrypoints/Admin/Request.php');
    $r66pRetention = json_decode((string)file_get_contents(TEST_CLI_DIR . '/../config/data-retention.json'), true);
    assert_equals([true, false, true, true, true],
        [(bool)preg_match('/\{\{#if asks_iban\}\}.*name="refund_iban".*\{\{\/if\}\}/s', $r66pTheme), (bool)preg_match('/name="refund_iban"[^>]*required/', $r66pTheme),
            str_contains($r66pAdmin, 'action=refund_payout_cancel') && str_contains($r66pAdmin, "adminRequire('orders.refund')"),
            str_contains($r66pRoutes, "'order:refund_payout_cancel' => handleOrderRefundPayoutCancel()"),
            in_array('refund_iban', $r66pRetention['policies']['withdrawal_requests_pii']['scrub_fields'] ?? [], true)],
        'R66 refund payout: the withdrawal form asks for an optional IBAN, the order page cancels a payout (orders.refund), retention erases a withdrawal IBAN');
} catch (Throwable $e) {
    assert_true(false, 'R66 refund payout (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

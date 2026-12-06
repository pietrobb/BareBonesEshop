<?php

// R70 (review round 29, IBAN and withdrawal lows): the statement stayed claimed when Rma::create failed (open from round 28),
// a new IBAN link could be issued for a return whose IBAN was confirmed meanwhile, a new link killed the old one even when
// its e-mail was not sent, the acknowledgement promised the delivery refund for a partial withdrawal, the return's reason was
// stored in English, and the form could not withdraw only part of a line's quantity.
echo "\n--- R70 withdrawal lows: claim released, link only while unconfirmed and kept on a failed mail, partial text, reason language, quantities ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r70wJobs = test_fixture_path('r70w-jobs');
JobQueue::setDir($r70wJobs);
$r70wFailed = static function (string $case, Throwable $e): void {
    assert_true(false, 'R70 withdrawal lows ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r70wIban = 'SK3112000000198742637541';
$r70wSent = new ArrayObject();
$r70wCapture = new class($r70wSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
    public function adapterId(): string { return 'r70w-capture'; }
};
$r70wDown = new class implements MailAdapter {
    public function send(array $msg): array { return ['status' => 'failed', 'message' => 'r70w mail down', 'raw' => null]; }
    public function adapterId(): string { return 'r70w-down'; }
};
try {
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation'] as $r70wMigration) {
        (require dirname(TEST_CLI_DIR) . '/migrations/' . $r70wMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r70wCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r70wWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    foreach ([['R70W-A', 97031], ['R70W-B', 97032]] as [$r70wSku, $r70wPid]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r70wPid, $r70wCategory, $r70wSku, strtolower($r70wSku), $r70wSku]);
        Warehouse::setStock($r70wWarehouse, $r70wSku, 900, 'count', 'test', 'r70w-opening');
    }
    // A delivered Slovak order paid by bank transfer: $lines maps SKU => quantity. Returns [order id, [SKU => order_item id]].
    $r70wOrder = static function (string $tag, array $lines) use ($pdo): array {
        $items = [];
        $snapshot = [];
        foreach ($lines as $sku => $qty) {
            $pid = $sku === 'R70W-A' ? 97031 : 97032;
            $items[] = ['product_id' => $pid, 'variant_id' => null, 'sku' => $sku, 'name' => $sku, 'qty' => $qty, 'price' => 2000, 'attrs' => []];
            $snapshot[] = ['product_id' => $pid, 'sku' => $sku, 'qty' => $qty, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard'];
        }
        $orderId = Orders::create($items, ['name' => 'R70W Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
            'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $address = json_encode(['country' => 'SK']);
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, payment_method = 'bank_transfer',
                locale = 'sk', financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([$address, $address, json_encode(VatService::buildSnapshot($snapshot, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $orderId]);
        InvoiceService::issue($orderId);
        $pdo->prepare("UPDATE orders SET status = 'delivered', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$orderId]);
        return [$orderId, array_column(Orders::items($orderId), 'id', 'sku')];
    };
    $r70wStatements = static fn(int $orderId): array => $pdo->query("SELECT items, rma_id FROM withdrawal_requests WHERE order_id = {$orderId} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $r70wFailed('setup', $e);
}

$r70wTrigger = false;
try {
    // Round 28 low (still open): Rma::create failing (here: the insert refused) left the statement claimed (rma_id 0), so
    // no later run opened its return. Now the claim is released and the next run opens it; the customer's form still succeeds.
    [$r70wId, $r70wLines] = $r70wOrder('r70w-claim', ['R70W-A' => 1]);
    $pdo->exec(Db::driver() === 'sqlite'
        ? "CREATE TRIGGER r70w_block_rma BEFORE INSERT ON rma_requests WHEN NEW.order_id = {$r70wId} BEGIN SELECT RAISE(ABORT, 'r70w rma down'); END"
        : "CREATE TRIGGER r70w_block_rma BEFORE INSERT ON rma_requests FOR EACH ROW BEGIN IF NEW.order_id = {$r70wId} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'r70w rma down'; END IF; END");
    $r70wTrigger = true;
    try {
        $r70wSubmit = Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLines['R70W-A']], '', '');
        $r70wSubmit = [$r70wSubmit['ok'], $r70wSubmit['rma_id']];
    } catch (Throwable $e) {
        $r70wSubmit = [get_class($e) . ': ' . $e->getMessage()];
    }
    $pdo->exec('DROP TRIGGER IF EXISTS r70w_block_rma');
    $r70wTrigger = false;
    $r70wRows = $r70wStatements($r70wId);
    $r70wClaim = $r70wRows !== [] && array_key_exists('rma_id', $r70wRows[0]) ? $r70wRows[0]['rma_id'] : 'none';
    $r70wReopened = Withdrawal::openWithdrawnReturn(['order_id' => $r70wId]);
    assert_equals([[true, 0], null, true], [$r70wSubmit, $r70wClaim, $r70wReopened > 0],
        'R70 low (round 28): a failed Rma::create releases the statement (rma_id NULL) and the next run opens its return; the form succeeds (was: claimed for good)');
} catch (Throwable $e) {
    $r70wFailed('claim', $e);
} finally {
    if ($r70wTrigger) $pdo->exec('DROP TRIGGER IF EXISTS r70w_block_rma');
}

try {
    // Low: no new link for a return whose IBAN was confirmed meanwhile (the admin's page read it unconfirmed); its stored
    // token stays as it was.
    [$r70wId, $r70wLines] = $r70wOrder('r70w-confirmed', ['R70W-A' => 1]);
    $r70wRma = (int)Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLines['R70W-A']], '', $r70wIban)['rma_id'];
    $r70wToken = ManualRefundPayout::issueIbanToken($r70wRma);
    $r70wConfirmed = ManualRefundPayout::confirmIbanByToken($r70wToken, $r70wIban)['ok'];
    $r70wLate = ManualRefundPayout::issueIbanToken($r70wRma);
    $r70wStored = $pdo->query("SELECT iban_token FROM rma_requests WHERE id = {$r70wRma}")->fetchColumn();
    assert_equals([true, '', null], [$r70wConfirmed, $r70wLate, $r70wStored === false ? 'none' : $r70wStored],
        'R70 low: no new IBAN link once the IBAN is confirmed (was: a fresh token that could replace the confirmed account)');

    // Low: the new link replaces the old one only once its e-mail went out; a failed e-mail keeps the old link working.
    [$r70wId, $r70wLines] = $r70wOrder('r70w-resend', ['R70W-A' => 1]);
    $r70wRma = (int)Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLines['R70W-A']], '', $r70wIban)['rma_id'];
    $r70wOld = ManualRefundPayout::issueIbanToken($r70wRma);
    MailService::useAdapter($r70wDown);
    try {
        $r70wResent = ManualRefundPayout::resendIbanLink($r70wId, $r70wRma);
    } finally {
        MailService::useAdapter(null);
    }
    assert_equals(['queued', true], [$r70wResent, ManualRefundPayout::returnByIbanToken($r70wOld) !== null],
        'R70 low: a new IBAN link whose e-mail failed leaves the old link working (was: the old one dead, no new one sent)');

    // R76 (review round 34, low 12): with the mail provider misconfigured the new link is only written to the log - it
    // reached nobody. The admin is told it is queued, the old link keeps working and job rma_account_mail sends it later
    // (was: told sent, the working link replaced by the logged one, nothing queued).
    $r70wQueued = static function () use ($r70wJobs): array {
        $found = [];
        if (!is_dir($r70wJobs)) return [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r70wJobs, FilesystemIterator::SKIP_DOTS)) as $file) {
            $job = json_decode((string)file_get_contents($file->getPathname()), true);
            if (is_array($job) && ($job['type'] ?? '') === 'rma_account_mail') {
                $found[] = (int)($job['payload']['rma_id'] ?? 0);
                @unlink($file->getPathname());
            }
        }
        return $found;
    };
    $r70wQueued();
    [$r70wId, $r70wLines] = $r70wOrder('r76-resend-fellback', ['R70W-A' => 1]);
    $r70wRma = (int)Withdrawal::submit(Orders::byId($r70wId), 'R76', [$r70wLines['R70W-A']], '', $r70wIban)['rma_id'];
    $r70wQueued();
    $r70wOld = ManualRefundPayout::issueIbanToken($r70wRma);
    $r70wEnv = getenv('MAIL_ADAPTER');
    putenv('MAIL_ADAPTER=smtp.');
    try {
        $r70wResent = ManualRefundPayout::resendIbanLink($r70wId, $r70wRma);
    } finally {
        putenv($r70wEnv === false ? 'MAIL_ADAPTER' : 'MAIL_ADAPTER=' . $r70wEnv);
    }
    assert_equals(['queued', true, [$r70wRma]], [$r70wResent, ManualRefundPayout::returnByIbanToken($r70wOld) !== null, $r70wQueued()],
        'R76 low 12: a new IBAN link only logged for a misconfigured provider is queued, the old link keeps working (was: told sent, the link dead, nothing queued)');
    $r70wAdmin = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/RefundPayout.php');
    assert_true(str_contains($r70wAdmin, "'admin.order.msg.payout_link_' . \$outcome") && I18n::t('admin.order.msg.payout_link_queued') !== 'admin.order.msg.payout_link_queued',
        'R76 low 12: the admin is told the link is queued, not sent');

    // R76 (review round 34, low 13): a return whose customer was erased (GDPR) while its money is owed gets no link; the
    // admin is told so and enters the IBAN by hand (was: "the IBAN is confirmed already or the return is not this order's").
    [$r70wId, $r70wLines] = $r70wOrder('r76-resend-erased', ['R70W-A' => 1]);
    $r70wRma = (int)Withdrawal::submit(Orders::byId($r70wId), 'R76', [$r70wLines['R70W-A']], '', $r70wIban)['rma_id'];
    $pdo->prepare('UPDATE rma_requests SET erased_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $r70wRma]);
    $r70wQueued();
    $r70wMailsBefore = count($r70wSent);
    MailService::useAdapter($r70wCapture);
    try {
        $r70wResent = ManualRefundPayout::resendIbanLink($r70wId, $r70wRma);
    } finally {
        MailService::useAdapter(null);
    }
    $r70wByAdmin = ManualRefundPayout::setIbanByAdmin($r70wId, $r70wRma, $r70wIban, 'r76');
    assert_equals(['erased', $r70wMailsBefore, [], true, true], [$r70wResent, count($r70wSent), $r70wQueued(), $r70wByAdmin, ManualRefundPayout::ibanUsable((array)Rma::byId($r70wRma))],
        'R76 low 13: the IBAN link of an erased return is refused as erased, nothing mailed or queued; the admin enters the IBAN by hand');
    assert_true(str_contains($r70wAdmin, 'data-refund-payout-erased') && I18n::t('admin.order.msg.payout_link_erased') !== 'admin.order.msg.payout_link_erased',
        'R76 low 13: the payout list tells the admin the erased customer gets no link (no resend button) and to enter the IBAN by hand');
} catch (Throwable $e) {
    MailService::useAdapter(null);
    $r70wFailed('IBAN link', $e);
}

try {
    // Low: the acknowledgement of a partial withdrawal does not promise the delivery refund (it is refunded only when all
    // goods are withdrawn from: InvoiceService::withdrawnDeliveryLine()); withdrawing from all goods keeps the promise.
    // Low: the return opened for a statement without a reason has its reason in the order's language (was: English).
    MailService::useAdapter($r70wCapture);
    try {
        [$r70wId, $r70wLines] = $r70wOrder('r70w-partial', ['R70W-A' => 1, 'R70W-B' => 1]);
        Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLines['R70W-A']], '', '');
        [$r70wAllId, $r70wAllLines] = $r70wOrder('r70w-whole', ['R70W-A' => 1, 'R70W-B' => 1]);
        $r70wAll = Withdrawal::submit(Orders::byId($r70wAllId), 'R70W', array_values($r70wAllLines), '', '');
    } finally {
        MailService::useAdapter(null);
    }
    $r70wAck = static function (string $to) use ($r70wSent): string {
        foreach ($r70wSent as $msg) if ($msg['to'] === $to && ($msg['headers']['X-Template'] ?? '') === 'withdrawal_received') return (string)$msg['html'];
        return '';
    };
    $r70wPartialHtml = $r70wAck('r70w-partial@example.test');
    $r70wWholeHtml = $r70wAck('r70w-whole@example.test');
    assert_equals([true, false, true], [$r70wPartialHtml !== '', str_contains($r70wPartialHtml, 'vrátane nákladov na doručenie'), str_contains($r70wWholeHtml, 'vrátane nákladov na doručenie')],
        'R70 low: a partial withdrawal is not promised the delivery refund, a whole one is (was: always promised)');
    $r70wDiffers = [];
    foreach (['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'] as $r70wLocale) {
        $r70wDiffers[$r70wLocale] = MailService::render('withdrawal_received', $r70wLocale, ['partial_withdrawal' => true] + EmailTemplates::SAMPLE)['html']
            !== MailService::render('withdrawal_received', $r70wLocale, ['partial_withdrawal' => false] + EmailTemplates::SAMPLE)['html'];
    }
    assert_equals(array_fill_keys(['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'], true), $r70wDiffers, 'R70 low: every language has the partial-withdrawal text');
    assert_true(array_key_exists('partial_withdrawal', EmailTemplates::SAMPLE), 'R70 low: the template editor knows partial_withdrawal');
    $r70wReason = (string)(Rma::byId((int)$r70wAll['rma_id'])['reason'] ?? '');
    assert_true(str_starts_with($r70wReason, 'Odstúpenie od zmluvy, '), 'R70 low: the return of a statement without a reason has it in the order\'s language (was: "' . $r70wReason . '")');
} catch (Throwable $e) {
    MailService::useAdapter(null);
    $r70wFailed('partial text / reason', $e);
}

try {
    // Low: the form withdraws part of a line's quantity; the rest stays open for a later statement (clamped to it), and
    // only all units count as the whole line withdrawn from.
    [$r70wId, $r70wLines] = $r70wOrder('r70w-qty', ['R70W-A' => 3]);
    $r70wLine = $r70wLines['R70W-A'];
    $r70wFirst = Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLine], '', '', [$r70wLine => 1]);
    $r70wOpen = array_column(Withdrawal::openItems(Orders::byId($r70wId)), 'quantity', 'id');
    $r70wHalf = Withdrawal::withdrewAllGoods(Orders::byId($r70wId), Orders::items($r70wId));
    $r70wSecond = Withdrawal::submit(Orders::byId($r70wId), 'R70W', [$r70wLine], '', '', [$r70wLine => 5]);
    $r70wItems = array_map(static fn(array $row): array => (array)json_decode((string)$row['items'], true), $r70wStatements($r70wId));
    assert_equals([true, [$r70wLine => 2], false, true, [[$r70wLine => 1], [$r70wLine => 2]], [], true],
        [$r70wFirst['ok'], $r70wOpen, $r70wHalf, $r70wSecond['ok'], $r70wItems, Withdrawal::openItems(Orders::byId($r70wId)), Withdrawal::withdrewAllGoods(Orders::byId($r70wId), Orders::items($r70wId))],
        'R70 low: part of a line\'s quantity is withdrawn, the rest stays open (was: the whole line)');
    $r70wPage = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/WithdrawalPages.php');
    $r70wForm = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/withdrawal.html');
    assert_true(str_contains($r70wPage, "\$_POST['qty']") && str_contains($r70wForm, 'name="qty[{{id}}]"'), 'R70 low: the withdrawal form asks how many units of each line');
} catch (Throwable $e) {
    $r70wFailed('quantities', $e);
}

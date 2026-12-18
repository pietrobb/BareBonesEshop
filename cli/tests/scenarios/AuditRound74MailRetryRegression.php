<?php
$pdo ??= test_commerce_fixture();

// R74 (review round 32, medium 6 and 7, low 19): customer mail is tried again through one helper
// (WorkerJobs::retryCustomerMail()). Tries the mail server refused used up the recipient's budget (the 11th try of a job
// retrying through an outage was rate_limited and the job ended as done); a rate-limited withdrawal IBAN link, invoice or
// payment link was dropped; a manual order's payment link refused inline was never sent; the withdrawal IBAN link only logged
// for a misconfigured provider counted as sent; the acknowledgement of a withdrawal was sent once inline, never again.
echo "\n--- R74 medium 6, 7, low 19: customer mail retried through one helper ---\n";
Bootstrap::initStoreContext('/', '', 'default');
$r74mRoot = dirname(TEST_CLI_DIR);
$r74mJobs = sys_get_temp_dir() . '/r74m-' . bin2hex(random_bytes(4));
mkdir($r74mJobs . '/jobs', 0700, true);
$r74mJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r74mOldDir = $r74mJobsDir->getValue();
$r74mEnvNames = array_merge(array_values(MailSettings::ENV), ['MAIL_ADAPTER', 'MAIL_FROM']);
$r74mEnv = [];
foreach ($r74mEnvNames as $r74mName) $r74mEnv[$r74mName] = getenv($r74mName);
$r74mCfgProp = new ReflectionProperty(Security::class, 'cfg');
$r74mCfgBefore = $r74mCfgProp->getValue();
$r74mInstances = new ReflectionProperty(Adapters::class, 'instances');
$r74mInstancesBefore = $r74mInstances->getValue();
$r74mFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R74 mail retry {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r74mRefuse = new class implements MailAdapter {
    public function adapterId(): string { return 'smtp-r74m'; }
    public function send(array $msg): array { throw new RuntimeException('451 try again later'); }
};
$r74mSent = new ArrayObject();
$r74mCapture = new class($r74mSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function adapterId(): string { return 'smtp-r74m'; }
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
};
$r74mFresh = ['attempts' => 0, 'max_attempts' => 3, 'priority' => 5];
// The jobs queued (pending or delayed) of $type, taken: [payload, ...].
$r74mQueued = static function (string $type) use ($r74mJobs): array {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r74mJobs . '/jobs', FilesystemIterator::SKIP_DOTS)) as $file) {
        $job = json_decode((string)file_get_contents($file->getPathname()), true);
        if (is_array($job) && ($job['type'] ?? '') === $type) {
            $found[] = $job['payload'];
            @unlink($file->getPathname());
        }
    }
    return $found;
};
// $count rows of $template to $to for $orderId in the last minutes with $status (the recipient's rate-limit budget).
$r74mLogRows = static function (int $count, string $to, string $template, int $orderId, string $status) use ($pdo): void {
    $stmt = $pdo->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, payload, created_at)
        VALUES ('default', ?, ?, ?, 'r74m', 'smtp-r74m', ?, '{}', ?)");
    for ($i = 0; $i < $count; $i++) $stmt->execute([$orderId, $to, $template, $status, gmdate('Y-m-d H:i:s', time() - 60)]);
};
try {
    JobQueue::setDir($r74mJobs . '/jobs');
    putenv('MAIL_FROM=noreply@r74m.example.test');
    $r74mCfgProp->setValue(null, ['app_url' => 'https://r74m.example.test'] + (is_array($r74mCfgBefore) ? $r74mCfgBefore : []));
    $r74mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r74mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();

    // 1. Medium 6: ten tries the server refused leave the budget of the order's mail untouched.
    try {
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale)
            VALUES (?, 'processing', 'paid', 'R74M', 'r74m-window@example.test', 'card', 'pi_r74m', 5000, 5000, 'eur', 'default', 'en')")->execute(['R74MW-' . bin2hex(random_bytes(3))]);
        $r74mWindowOrder = (int)$pdo->lastInsertId();
        $r74mLogRows(10, 'r74m-window@example.test', 'order_confirmation', $r74mWindowOrder, 'failed');
        MailService::useAdapter($r74mCapture);
        $r74mWindow = MailService::send('order_confirmation', 'r74m-window@example.test', 'en', ['order_number' => 'R74MW'], $r74mWindowOrder);
        $r74mLogRows(10, 'r74m-window@example.test', 'order_confirmation', $r74mWindowOrder, 'sent');
        $r74mSpent = MailService::send('order_confirmation', 'r74m-window@example.test', 'en', ['order_number' => 'R74MW'], $r74mWindowOrder);
        assert_equals(['sent', 'rate_limited'], [$r74mWindow['status'] ?? null, $r74mSpent['status'] ?? null],
            'R74 medium 6: tries the mail server refused do not spend the recipient\'s budget, mail sent does (was: the 11th try of a retrying job was rate_limited)');
    } catch (Throwable $e) {
        $r74mFail('window', $e);
    }

    // 2. Medium 7: a manual order's payment link refused inline is queued.
    try {
        Adapters::set('payment.r74m-gateway', new class {});
        $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount, total, currency, status, payment_status, payment_method, payment_id, payment_method_snapshot, store_id, created_at)
            VALUES (?, 'R74M', 'r74m-link@r74m.example.test', '', '{}', 1000, 0, 0, 0, 1000, 'eur', 'pending', 'pending', 'r74m-gateway', '', ?, 'default', " . Db::now() . ')')
            ->execute(['R74ML-' . bin2hex(random_bytes(4)), json_encode(['provider' => 'r74m-gateway', 'service_type' => 'online_card', 'requires_online' => true])]);
        $r74mLinkOrder = (int)$pdo->lastInsertId();
        $r74mQueued('payment_link_send');
        MailService::useAdapter($r74mRefuse);
        (new ReflectionMethod(ManualOrder::class, 'notify'))->invoke(null, $r74mLinkOrder);
        $r74mAgain = $r74mQueued('payment_link_send');
        MailService::useAdapter($r74mCapture);
        $r74mSent->exchangeArray([]);
        foreach ($r74mAgain as $r74mPayload) WorkerJobs::handlePaymentLinkSend($r74mPayload, $r74mFresh);
        assert_equals([[$r74mLinkOrder], ['r74m-link@r74m.example.test']],
            [array_map(static fn(array $p): int => (int)$p['order_id'], $r74mAgain), array_column((array)$r74mSent, 'to')],
            'R74 medium 7: a manual order\'s payment link the server refused is queued and sent by the worker (was: never sent)');
    } catch (Throwable $e) {
        $r74mFail('manual order link', $e);
    }

    // 3. A withdrawal of goods not sent on an order paid by transfer: acknowledgement and IBAN link.
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r74mMigration) {
        (require $r74mRoot . '/migrations/' . $r74mMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
        VALUES (974201, 'default', ?, 'R74M-W', 'r74m-w', 'simple', 'R74M-W', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r74mCategory]);
    Warehouse::setStock($r74mWarehouse, 'R74M-W', 900, 'count', 'test', 'r74m-w');
    $r74mW = Orders::create([['product_id' => 974201, 'variant_id' => null, 'sku' => 'R74M-W', 'name' => 'R74M-W', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
        ['name' => 'R74M Buyer', 'email' => 'r74m-w@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
         'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, locale = 'sk',
            financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
        ->execute([json_encode(['country' => 'SK']), json_encode(['country' => 'SK']),
            json_encode(VatService::buildSnapshot([['product_id' => 974201, 'sku' => 'R74M-W', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
            json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $r74mW]);
    InvoiceService::issue($r74mW);
    $r74mQueued('merchant_notify');
    $r74mTemplates = static fn(): array => array_map(static fn(array $msg): string => (string)($msg['headers']['X-Template'] ?? ''), (array)$r74mSent);

    // Low 19: the acknowledgement refused at submit is sent by its job, once.
    $r74mReceived = [];
    $r74mAccount = [];
    try {
        MailService::useAdapter($r74mRefuse);
        $r74mSubmit = Withdrawal::submit(Orders::byId($r74mW), 'R74M', [(int)Orders::items($r74mW)[0]['id']], '', '');
        $r74mReceived = $r74mQueued('withdrawal_received_mail');
        $r74mAccount = $r74mQueued('withdrawal_account_mail');
        MailService::useAdapter($r74mCapture);
        $r74mSent->exchangeArray([]);
        foreach ($r74mReceived as $r74mPayload) WorkerJobs::handleWithdrawalReceivedMail($r74mPayload, $r74mFresh);
        foreach ($r74mReceived as $r74mPayload) WorkerJobs::handleWithdrawalReceivedMail($r74mPayload, $r74mFresh);
        $r74mStatus = (string)$pdo->query('SELECT confirmation_status FROM withdrawal_requests WHERE id = ' . (int)$r74mSubmit['id'])->fetchColumn();
        assert_equals([true, 'failed', 1, ['withdrawal_received'], ['r74m-w@example.test'], 'sent'],
            [$r74mSubmit['ok'], $r74mSubmit['confirmation'], count($r74mReceived), $r74mTemplates(), array_column((array)$r74mSent, 'to'), $r74mStatus],
            'R74 low 19: the withdrawal acknowledgement the server refused is sent once by its job (was: sent once inline, never again)');
    } catch (Throwable $e) {
        $r74mFail('acknowledgement', $e);
    }

    // Capability review 803 (low 19's siblings): the return request's acknowledgement and the complaint's receipt and
    // decision, receipts on a durable medium, refused inline are sent by their jobs (was: sent once inline, never again).
    try {
        $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', 'r74m-rma@example.test', '!test!', 'R74M Buyer', 'active')")->execute();
        $r74mCustomer = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_id, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, locale, delivered_at)
            VALUES (?, 'delivered', 'paid', ?, 'R74M Buyer', 'r74m-rma@example.test', 'card', 2000, 2000, 'eur', 'default', 'en', ?)")
            ->execute(['R74MR-' . bin2hex(random_bytes(3)), $r74mCustomer, gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
        $r74mRmaOrder = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, 974201, 'R74M-W', 'R74M-W', 2, 1000, 2000)")->execute([$r74mRmaOrder]);
        $r74mRmaLine = (int)$pdo->lastInsertId();
        MailService::useAdapter($r74mRefuse);
        [$r74mRmaOk, $r74mRmaId] = Rma::create($r74mRmaOrder, $r74mCustomer, 'R74M too small', [$r74mRmaLine => 1]);
        $r74mComplaint = Complaints::submit(Orders::byId($r74mRmaOrder), $r74mRmaLine, 'R74M Buyer', 'R74M cracked leg', 'repair');
        $r74mDecided = Complaints::setStatus((int)$r74mComplaint['id'], 'accepted', 'R74M we repair it');
        $r74mRmaJobs = $r74mQueued('rma_received_mail');
        $r74mComplaintJobs = $r74mQueued('complaint_mail');
        usort($r74mComplaintJobs, static fn(array $a, array $b): int => strcmp((string)($b['template'] ?? ''), (string)($a['template'] ?? '')));
        $r74mQueued('merchant_notify');
        assert_equals([true, true, 'failed', null, 1, ['complaint_received', 'complaint_decided']],
            [$r74mRmaOk, $r74mComplaint['ok'], $r74mComplaint['confirmation'], $r74mDecided, count($r74mRmaJobs), array_column($r74mComplaintJobs, 'template')],
            'R74 capability 803: the return acknowledgement and the complaint receipt and decision the server refused are queued (was: no job, never sent again)');
        MailService::useAdapter($r74mCapture);
        $r74mSent->exchangeArray([]);
        foreach ($r74mRmaJobs as $r74mPayload) WorkerJobs::handleRmaReceivedMail($r74mPayload, $r74mFresh);
        foreach ($r74mComplaintJobs as $r74mPayload) WorkerJobs::handleComplaintMail($r74mPayload, $r74mFresh);
        $r74mBodies = implode(' ', array_map(static fn(array $msg): string => (string)($msg['html'] ?? ''), (array)$r74mSent));
        $r74mRmaNumber = (string)(Rma::byId((int)$r74mRmaId)['rma_number'] ?? '-');
        $r74mComplaintRow = Complaints::byId((int)$r74mComplaint['id']) ?? [];
        assert_equals([['rma_received', 'complaint_received', 'complaint_decided'], array_fill(0, 3, 'r74m-rma@example.test'), 'sent', [true, true, true, true]],
            [$r74mTemplates(), array_column((array)$r74mSent, 'to'), (string)($r74mComplaintRow['confirmation_status'] ?? ''),
             [str_contains($r74mBodies, $r74mRmaNumber), str_contains($r74mBodies, 'R74M too small'), str_contains($r74mBodies, (string)($r74mComplaintRow['complaint_number'] ?? '-')),
              str_contains($r74mBodies, 'R74M we repair it')]],
            'R74 capability 803: the worker sends each of them, built from the return and the complaint (was: never sent)');
    } catch (Throwable $e) {
        $r74mFail('return and complaint receipts', $e);
    }

    // Capability review 803: every MailService::send() in src/ is one of these; a new one fails here until it is decided
    // whether its result reaches WorkerJobs::retryCustomerMail().
    $r74mSends = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r74mRoot . '/src', FilesystemIterator::SKIP_DOTS)) as $r74mFile) {
        if ($r74mFile->getExtension() !== 'php') continue;
        preg_match_all('/MailService::send\(\s*([^,\s]+)\s*,/', (string)file_get_contents($r74mFile->getPathname()), $r74mCalls);
        foreach ($r74mCalls[1] as $r74mCall) $r74mSends[] = $r74mFile->getFilename() . ' ' . trim($r74mCall, "'");
    }
    sort($r74mSends);
    $r74mClassified = [
        // Customer mail whose result goes to WorkerJobs::retryCustomerMail() (inline: queued as its job; in a job: requeued).
        'Complaints.php $template', 'PaymentLink.php order_payment_link', 'Rma.php rma_received', 'Withdrawal.php refund_account',
        'Withdrawal.php withdrawal_received', 'WorkerJobs.php $template', 'WorkerJobs.php invoice_issued',
        // Retried by their own job (requeueMailAfterError(), requeueLoggedMail(), per-request next_try_at).
        'WorkerJobs.php digital_delivery', 'BackInStock.php back_in_stock',
        // Answer to a request the customer is looking at (the page says whether it went), or an admin resend shown in the admin.
        'AccountViewModel.php account_welcome', 'BackInStock.php back_in_stock_confirm', 'Customers.php account_password_reset',
        'Customers.php account_email_verification', 'GuestCheckoutAccount.php account_offer', 'GuestCheckoutAccount.php account_welcome',
        'Orders.php invoice_issued', 'UploadedInvoices.php self::TEMPLATE',
        // To the merchant, not the customer.
        'IncidentMonitor.php merchant_incident', 'IncidentMonitor.php merchant_incident', 'MerchantNotifier.php $template', 'StockAlerts.php merchant_stock_low',
    ];
    sort($r74mClassified);
    $r74mSource = static fn(string $path): string => (string)file_get_contents($r74mRoot . '/src/' . $path);
    assert_true($r74mSends === $r74mClassified && str_contains($r74mSource('Rma.php'), "WorkerJobs::retryCustomerMail('rma_received_mail'")
        && substr_count($r74mSource('Complaints.php'), "WorkerJobs::retryCustomerMail('complaint_mail'") === 2,
        'R74 capability 803: every customer mail in src/ is classified, the receipts on a durable medium are retried through WorkerJobs::retryCustomerMail() (new or gone: '
        . json_encode(array_values(array_merge(array_diff($r74mSends, $r74mClassified), array_diff($r74mClassified, $r74mSends)))) . ')');

    // Medium 6: the IBAN link rate-limited by the recipient's budget is queued again after the window (was: the job ended as done).
    try {
        $r74mSent->exchangeArray([]);
        $r74mLogRows(10, 'r74m-w@example.test', 'refund_account', $r74mW, 'sent');
        $r74mRate = '';
        try { WorkerJobs::handleWithdrawalAccountMail($r74mAccount[0] ?? [], $r74mFresh); } catch (Throwable $e) { $r74mRate = get_class($e); }
        $r74mDeferred = $r74mQueued('withdrawal_account_mail');
        $pdo->prepare("DELETE FROM email_log WHERE order_id = ? AND template = 'refund_account'")->execute([$r74mW]);
        assert_equals([1, '', [], [1]],
            [count($r74mAccount), $r74mRate, $r74mTemplates(), array_map(static fn(array $p): int => (int)($p['_rate_limit_retries'] ?? 0), $r74mDeferred)],
            'R74 medium 6: a rate-limited withdrawal IBAN link is queued again after the window (was: the job ended as done, the link never sent)');
    } catch (Throwable $e) {
        $r74mFail('rate limit', $e);
    }

    // Low 19: written to the log for a misconfigured provider, the IBAN link is tried again (was: counted as sent).
    try {
        foreach (array_values(MailSettings::ENV) as $r74mName) putenv($r74mName);
        putenv('MAIL_ADAPTER=smtp.');
        MailService::useAdapter(null);
        $r74mLogged = Withdrawal::statementAccountMail(Orders::byId($r74mW), (int)($r74mAccount[0]['statement_id'] ?? 0));
        WorkerJobs::handleWithdrawalAccountMail($r74mAccount[0] ?? [], $r74mFresh);
        $r74mFellBack = $r74mQueued('withdrawal_account_mail');
        assert_equals(['logged', [1]],
            [$r74mLogged, array_map(static fn(array $p): int => (int)($p['_mail_fallback_tries'] ?? 0), $r74mFellBack)],
            'R74 low 19: the withdrawal IBAN link only logged for a misconfigured provider is tried again (was: counted as sent)');
    } catch (Throwable $e) {
        $r74mFail('logged', $e);
    }
} catch (Throwable $e) {
    $r74mFail('setup', $e);
} finally {
    MailService::useAdapter(null);
    $r74mCfgProp->setValue(null, $r74mCfgBefore);
    $r74mInstances->setValue(null, $r74mInstancesBefore);
    $r74mJobsDir->setValue(null, $r74mOldDir);
    foreach ($r74mEnv as $r74mName => $r74mValue) putenv($r74mValue === false ? $r74mName : $r74mName . '=' . $r74mValue);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r74mJobs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r74mEntry) {
        $r74mEntry->isDir() ? rmdir($r74mEntry->getPathname()) : unlink($r74mEntry->getPathname());
    }
    rmdir($r74mJobs);
}

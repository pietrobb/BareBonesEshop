<?php
$pdo ??= test_commerce_fixture();

// R75 (review round 33, medium 2, low 11, 12, 13): the return's IBAN link refused at the return's opening was never sent
// again; the withdrawal's IBAN link rate-limited or only logged at submit was dropped; a return's acknowledgement queued
// before the customer's erasure was mailed after it; a mail server that stores the mail and drops the connection after
// DATA (every try reads as failed) got 39 copies of one invoice.
echo "\n--- R75 medium 2, low 11-13: customer mail retries ---\n";
Bootstrap::initStoreContext('/', '', 'default');
$r75mRoot = dirname(TEST_CLI_DIR);
$r75mJobs = sys_get_temp_dir() . '/r75m-' . bin2hex(random_bytes(4));
mkdir($r75mJobs . '/jobs', 0700, true);
$r75mJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r75mOldDir = $r75mJobsDir->getValue();
$r75mEnvNames = array_merge(array_values(MailSettings::ENV), ['MAIL_ADAPTER', 'MAIL_FROM']);
$r75mEnv = [];
foreach ($r75mEnvNames as $r75mName) $r75mEnv[$r75mName] = getenv($r75mName);
$r75mCfgProp = new ReflectionProperty(Security::class, 'cfg');
$r75mCfgBefore = $r75mCfgProp->getValue();
$r75mFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R75 mail {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r75mRefuse = new class implements MailAdapter {
    public function adapterId(): string { return 'smtp-r75m'; }
    public function send(array $msg): array { throw new RuntimeException('451 try again later'); }
};
$r75mSent = new ArrayObject();
$r75mCapture = new class($r75mSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function adapterId(): string { return 'smtp-r75m'; }
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
};
$r75mFresh = ['attempts' => 0, 'max_attempts' => 3, 'priority' => 5];
// The jobs queued (pending or delayed) of $type, taken: [payload, ...].
$r75mQueued = static function (string $type) use ($r75mJobs): array {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r75mJobs . '/jobs', FilesystemIterator::SKIP_DOTS)) as $file) {
        $job = json_decode((string)file_get_contents($file->getPathname()), true);
        if (is_array($job) && ($job['type'] ?? '') === $type) {
            $found[] = $job['payload'];
            @unlink($file->getPathname());
        }
    }
    return $found;
};
$r75mTemplates = static fn(): array => array_map(static fn(array $msg): string => (string)($msg['headers']['X-Template'] ?? ''), (array)$r75mSent);
// $count rows of $template to $to for $orderId in the last minutes with $status.
$r75mLogRows = static function (int $count, string $to, string $template, int $orderId, string $status) use ($pdo): void {
    $stmt = $pdo->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, payload, created_at)
        VALUES ('default', ?, ?, ?, 'r75m', 'smtp-r75m', ?, '{}', ?)");
    for ($i = 0; $i < $count; $i++) $stmt->execute([$orderId, $to, $template, $status, gmdate('Y-m-d H:i:s', time() - 60)]);
};
try {
    JobQueue::setDir($r75mJobs . '/jobs');
    putenv('MAIL_FROM=noreply@r75m.example.test');
    $r75mCfgProp->setValue(null, ['app_url' => 'https://r75m.example.test'] + (is_array($r75mCfgBefore) ? $r75mCfgBefore : []));
    foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r75mMigration) {
        (require $r75mRoot . '/migrations/' . $r75mMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
    }
    $r75mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r75mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
        VALUES (975301, 'default', ?, 'R75M-W', 'r75m-w', 'simple', 'R75M-W', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r75mCategory]);
    Warehouse::setStock($r75mWarehouse, 'R75M-W', 900, 'count', 'test', 'r75m-w');
    // An order of one W paid by bank transfer (paid back by hand), invoiced; $status 'delivered' or 'paid' (not sent yet).
    $r75mOrder = static function (string $tag, string $status) use ($pdo): array {
        $id = Orders::create([['product_id' => 975301, 'variant_id' => null, 'sku' => 'R75M-W', 'name' => 'R75M-W', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
            ['name' => 'R75M Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
             'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, locale = 'sk',
                financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([json_encode(['country' => 'SK']), json_encode(['country' => 'SK']),
                json_encode(VatService::buildSnapshot([['product_id' => 975301, 'sku' => 'R75M-W', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                    ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $id]);
        InvoiceService::issue($id);
        $pdo->prepare('UPDATE orders SET status = ?, delivered_at = ' . ($status === 'delivered' ? Db::now() : 'NULL') . ' WHERE id = ?')->execute([$status, $id]);
        return [$id, (int)Orders::items($id)[0]['id']];
    };

    // 1. Medium 2: the IBAN link of the return a withdrawal of delivered goods opens, refused, is sent by its job.
    try {
        [$r75mD, $r75mDLine] = $r75mOrder('r75m-delivered', 'delivered');
        MailService::useAdapter($r75mRefuse);
        $r75mSubmit = Withdrawal::submit(Orders::byId($r75mD), 'R75M Buyer', [$r75mDLine], '', '');
        $r75mRma = (int)($r75mSubmit['rma_id'] ?? 0);
        $r75mJobsQueued = $r75mQueued('rma_account_mail');
        $r75mQueued('withdrawal_received_mail');
        $r75mQueued('merchant_notify');
        MailService::useAdapter($r75mCapture);
        $r75mSent->exchangeArray([]);
        foreach ($r75mJobsQueued as $r75mPayload) WorkerJobs::handleRmaAccountMail($r75mPayload, $r75mFresh);
        $r75mToken = (string)$pdo->query('SELECT COALESCE(iban_token, \'\') FROM rma_requests WHERE id = ' . $r75mRma)->fetchColumn();
        assert_equals([true, true, [['order_id' => $r75mD, 'rma_id' => $r75mRma]], ['refund_account'], ['r75m-delivered@example.test'], true, []],
            [$r75mSubmit['ok'], $r75mRma > 0, array_map(static fn(array $p): array => ['order_id' => (int)$p['order_id'], 'rma_id' => (int)$p['rma_id']], $r75mJobsQueued), $r75mTemplates(), array_column((array)$r75mSent, 'to'), $r75mToken !== '', $r75mQueued('rma_account_mail')],
            'R75 medium 2: the return\'s IBAN link the server refused at the return\'s opening is queued and sent by the worker (was: dropped, the refund stalled)');
        // A job left over once the return is closed or erased mails nothing (its link would be dead).
        $pdo->prepare('UPDATE rma_requests SET iban_token = NULL, erased_at = ' . Db::now() . ' WHERE id = ?')->execute([$r75mRma]);
        $r75mSent->exchangeArray([]);
        WorkerJobs::handleRmaAccountMail(['order_id' => $r75mD, 'rma_id' => $r75mRma], $r75mFresh);
        assert_equals([[], []], [$r75mTemplates(), $r75mQueued('rma_account_mail')],
            'R75 medium 2: the job of an erased return mails nothing');
    } catch (Throwable $e) {
        $r75mFail('return IBAN link', $e);
    }

    // 2. Low 11: the withdrawal's own IBAN link (goods not sent yet) rate-limited or only logged at submit is queued.
    try {
        [$r75mP, $r75mPLine] = $r75mOrder('r75m-ratelimit', 'paid');
        $r75mLogRows(10, 'r75m-ratelimit@example.test', 'refund_account', $r75mP, 'sent');
        MailService::useAdapter($r75mCapture);
        $r75mSent->exchangeArray([]);
        Withdrawal::submit(Orders::byId($r75mP), 'R75M Buyer', [$r75mPLine], '', '');
        $r75mDeferred = $r75mQueued('withdrawal_account_mail');
        assert_equals([['withdrawal_received'], [1]],
            [$r75mTemplates(), array_map(static fn(array $p): int => (int)($p['_rate_limit_retries'] ?? 0), $r75mDeferred)],
            'R75 low 11: the withdrawal IBAN link rate-limited at submit is queued after the window (was: failed only)');

        [$r75mL, $r75mLLine] = $r75mOrder('r75m-logged', 'paid');
        foreach (array_values(MailSettings::ENV) as $r75mName) putenv($r75mName);
        putenv('MAIL_ADAPTER=smtp.');
        MailService::useAdapter(null);
        Withdrawal::submit(Orders::byId($r75mL), 'R75M Buyer', [$r75mLLine], '', '');
        $r75mLogged = $r75mQueued('withdrawal_account_mail');
        assert_equals([1],
            array_map(static fn(array $p): int => (int)($p['_mail_fallback_tries'] ?? 0), $r75mLogged),
            'R75 low 11: the withdrawal IBAN link only logged for a misconfigured provider at submit is tried again (was: failed only)');
    } catch (Throwable $e) {
        $r75mFail('withdrawal IBAN link', $e);
    } finally {
        foreach ($r75mEnv as $r75mName => $r75mValue) if ($r75mName !== 'MAIL_FROM') putenv($r75mValue === false ? $r75mName : $r75mName . '=' . $r75mValue);
    }

    // 3. Low 12: a return's acknowledgement queued before the customer's erasure is not mailed after it; a complaint's
    //    receipt is (the complaint is retained for the liability period, its receipt owed).
    try {
        $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', 'r75m-erase@example.test', '!test!', 'R75M Buyer', 'active')")->execute();
        $r75mCustomer = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_id, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, locale, delivered_at)
            VALUES (?, 'delivered', 'paid', ?, 'R75M Buyer', 'r75m-erase@example.test', 'card', 2000, 2000, 'eur', 'default', 'en', ?)")
            ->execute(['R75ME-' . bin2hex(random_bytes(3)), $r75mCustomer, gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
        $r75mEOrder = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, 975301, 'R75M-W', 'R75M-W', 2, 1000, 2000)")->execute([$r75mEOrder]);
        $r75mELine = (int)$pdo->lastInsertId();
        MailService::useAdapter($r75mRefuse);
        [, $r75mERma] = Rma::create($r75mEOrder, $r75mCustomer, 'R75M too small', [$r75mELine => 1]);
        $r75mComplaint = Complaints::submit(Orders::byId($r75mEOrder), $r75mELine, 'R75M Buyer', 'R75M cracked leg', 'repair');
        $r75mRmaJobs = $r75mQueued('rma_received_mail');
        $r75mComplaintJobs = $r75mQueued('complaint_mail');
        $r75mQueued('merchant_notify');
        $pdo->prepare('UPDATE rma_requests SET erased_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$r75mERma]);
        MailService::useAdapter($r75mCapture);
        $r75mSent->exchangeArray([]);
        foreach ($r75mRmaJobs as $r75mPayload) WorkerJobs::handleRmaReceivedMail($r75mPayload, $r75mFresh);
        foreach ($r75mComplaintJobs as $r75mPayload) WorkerJobs::handleComplaintMail($r75mPayload, $r75mFresh);
        assert_equals([1, 1, ['complaint_received'], null],
            [count($r75mRmaJobs), count($r75mComplaintJobs), $r75mTemplates(), Rma::acknowledge((int)$r75mERma)],
            'R75 low 12: the acknowledgement of an erased return is not mailed (was: mailed to the retained address, the erasure marker as its reason); the retained complaint\'s receipt is');
    } catch (Throwable $e) {
        $r75mFail('erasure', $e);
    }

    // 4. Low 13: tries the server may have delivered have their own cap (R76: 3 a day, refused tries not counted): a server
    //    that stores the mail and drops the connection after DATA gets no 39 copies; below the cap the mail still goes out.
    try {
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale)
            VALUES (?, 'processing', 'paid', 'R75M', 'r75m-cap@example.test', 'card', 'pi_r75m', 5000, 5000, 'eur', 'default', 'en')")->execute(['R75MC-' . bin2hex(random_bytes(3))]);
        $r75mCapOrder = (int)$pdo->lastInsertId();
        MailService::useAdapter($r75mCapture);
        $r75mLogRows(2, 'r75m-cap@example.test', 'invoice_issued', $r75mCapOrder, 'failed');
        $pdo->prepare("UPDATE email_log SET error = 'unconfirmed: no reply after the message was sent' WHERE order_id = ?")->execute([$r75mCapOrder]);
        $r75mBelow = MailService::send('invoice_issued', 'r75m-cap@example.test', 'en', ['order_number' => 'R75MC'], $r75mCapOrder);
        $pdo->prepare("UPDATE email_log SET status = 'failed', error = 'unconfirmed: no reply after the message was sent' WHERE id = ?")->execute([(int)$r75mBelow['log_id']]);
        $r75mAtCap = MailService::send('invoice_issued', 'r75m-cap@example.test', 'en', ['order_number' => 'R75MC'], $r75mCapOrder);
        $pdo->prepare("UPDATE email_log SET created_at = ? WHERE order_id = ? AND status = 'failed'")->execute([gmdate('Y-m-d H:i:s', time() - 86400 - 60), $r75mCapOrder]);
        $r75mNextDay = MailService::send('invoice_issued', 'r75m-cap@example.test', 'en', ['order_number' => 'R75MC'], $r75mCapOrder);
        assert_equals(['sent', 'rate_limited', 86460, 'sent'],
            [$r75mBelow['status'] ?? null, $r75mAtCap['status'] ?? null, (int)($r75mAtCap['retry_after'] ?? 0), $r75mNextDay['status'] ?? null],
            'R75 low 13: the 4th try in a day of a mail the server may have delivered is not sent (was: 39 copies of one invoice)');
    } catch (Throwable $e) {
        $r75mFail('failed cap', $e);
    }

    // Medium 2: the R74 source check counted the shared refund_account sender once; every caller of it is checked now —
    // its result goes to WorkerJobs::retryCustomerMail() on the next line, or it is the admin's resend shown in the admin.
    $r75mCallers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r75mRoot . '/src', FilesystemIterator::SKIP_DOTS)) as $r75mFile) {
        if ($r75mFile->getExtension() !== 'php') continue;
        preg_match_all('/^(?!\s*(?:\*|\/\/|\/\*))[^\n]*(?:Withdrawal|self)::(refundAccountMail|statementAccountMail)\([^\n]*\n([^\n]*)/m', (string)file_get_contents($r75mFile->getPathname()), $r75mCalls, PREG_SET_ORDER);
        foreach ($r75mCalls as $r75mCall) {
            $r75mCallers[] = $r75mFile->getFilename() . ' ' . $r75mCall[1] . ' ' . (str_contains($r75mCall[2], 'retryCustomerMail(') ? 'retried' : 'not retried');
        }
    }
    sort($r75mCallers);
    assert_equals(['ManualRefundPayout.php refundAccountMail not retried', 'Withdrawal.php refundAccountMail retried', 'Withdrawal.php statementAccountMail retried',
        'WorkerJobs.php refundAccountMail retried', 'WorkerJobs.php statementAccountMail retried'], $r75mCallers,
        'R75 medium 2: every sender of the refund_account mail hands its result to WorkerJobs::retryCustomerMail(), but the admin\'s resend shown in the admin');
} catch (Throwable $e) {
    $r75mFail('setup', $e);
} finally {
    MailService::useAdapter(null);
    $r75mCfgProp->setValue(null, $r75mCfgBefore);
    $r75mJobsDir->setValue(null, $r75mOldDir);
    foreach ($r75mEnv as $r75mName => $r75mValue) putenv($r75mValue === false ? $r75mName : $r75mName . '=' . $r75mValue);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r75mJobs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r75mEntry) {
        $r75mEntry->isDir() ? rmdir($r75mEntry->getPathname()) : unlink($r75mEntry->getPathname());
    }
    rmdir($r75mJobs);
}

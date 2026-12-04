<?php
$pdo ??= test_commerce_fixture();

// R73 (review round 31, medium 7): R72 queued an order mail or invoice the SMTP server refused again after the queue's own
// three attempts (~20 s); every other mail job still gave up: the download links (revoked, never sent), the merchant's
// notices, back in stock, the payment link of a manual order (the job even ended as done) and the withdrawal's IBAN link
// (sent inline once, never again).
echo "\n--- R73 medium 7: every mail job is queued again after the SMTP server refused it ---\n";
Bootstrap::initStoreContext('/', '', 'default');
$r73mRoot = dirname(TEST_CLI_DIR);
$r73mJobs = sys_get_temp_dir() . '/r73m-' . bin2hex(random_bytes(4));
mkdir($r73mJobs . '/jobs', 0700, true);
$r73mJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r73mOldDir = $r73mJobsDir->getValue();
$r73mOldFrom = getenv('MAIL_FROM');
$r73mSuiteConfig = TEST_DATA_DIR . '/' . AppConfig::SUITE_FILE;
$r73mSavedConfig = (string)file_get_contents($r73mSuiteConfig);
$r73mCfgProp = new ReflectionProperty(Security::class, 'cfg');
$r73mCfgBefore = $r73mCfgProp->getValue();
$r73mInstances = new ReflectionProperty(Adapters::class, 'instances');
$r73mInstancesBefore = $r73mInstances->getValue();
$r73mFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 mail retry {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r73mRefuse = new class implements MailAdapter {
    public function adapterId(): string { return 'smtp-r73m'; }
    public function send(array $msg): array { throw new RuntimeException('451 try again later'); }
};
$r73mSent = new ArrayObject();
$r73mCapture = new class($r73mSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function adapterId(): string { return 'smtp-r73m'; }
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
};
$r73mLast = ['attempts' => 2, 'max_attempts' => 3, 'priority' => 5];
// The jobs queued (pending or delayed) of $type, taken: [payload, ...].
$r73mQueued = static function (string $type) use ($r73mJobs): array {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r73mJobs . '/jobs', FilesystemIterator::SKIP_DOTS)) as $file) {
        $job = json_decode((string)file_get_contents($file->getPathname()), true);
        if (is_array($job) && ($job['type'] ?? '') === $type) {
            $found[] = $job['payload'];
            @unlink($file->getPathname());
        }
    }
    return $found;
};
// The thrown exception's class, or '' when the handler returned.
$r73mRun = static function (callable $handler): string {
    try { $handler(); } catch (Throwable $e) { return get_class($e); }
    return '';
};
try {
    JobQueue::setDir($r73mJobs . '/jobs');
    putenv('MAIL_FROM=noreply@r73m.example.test');
    $r73mCfg = require $r73mSuiteConfig;
    $r73mCfg['merchant_notifications'] = ['enabled' => true, 'recipients' => ['r73m-merchant@example.test']];
    file_put_contents($r73mSuiteConfig, '<?php return ' . var_export($r73mCfg, true) . ";\n");
    $r73mBaseCfg = is_array($r73mCfgBefore) ? $r73mCfgBefore : $r73mCfg;
    $r73mCfgProp->setValue(null, ['app_url' => 'https://r73m.example.test'] + $r73mBaseCfg);
    DigitalDelivery::setConfigForTesting(['app_url' => 'https://r73m.example.test'] + $r73mBaseCfg);
    $r73mProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();

    // 1. Download links: revoked when refused, queued again, granted anew and delivered once the server takes mail.
    try {
        $r73mSku = 'R73M-EBOOK-' . bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path, download_name) VALUES (?, 'default', 'r73m/book.pdf', 'book.pdf')")->execute([$r73mSku]);
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale, financial_snapshot)
            VALUES (?, 'processing', 'paid', 'R73M Buyer', 'r73m-book@r73m.example.test', 'card', 'pi_r73m', 500, 500, 'eur', 'default', 'en', '{}')")->execute(['R73M-' . bin2hex(random_bytes(3))]);
        $r73mBook = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'R73M E-book', 1, 500, 500)")->execute([$r73mBook, $r73mProduct, $r73mSku]);
        $pdo->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'r73m', '')")->execute([$r73mBook]);
        $r73mLinks = static fn(): array => $pdo->query("SELECT status, COALESCE(revoked_reason, '') FROM digital_entitlements WHERE order_id = {$r73mBook} ORDER BY id")->fetchAll(PDO::FETCH_NUM);
        MailService::useAdapter($r73mRefuse);
        $r73mFirst = $r73mRun(static fn() => WorkerJobs::handleDigitalFulfill(['order_id' => $r73mBook], ['attempts' => 0, 'max_attempts' => 3]));
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handleDigitalFulfill(['order_id' => $r73mBook], $r73mLast));
        $r73mAgain = $r73mQueued('digital_fulfill');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mAgain as $r73mPayload) WorkerJobs::handleDigitalFulfill($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        $r73mDelivered = array_values(array_filter($r73mLinks(), static fn(array $link): bool => $link[0] === 'active'));
        assert_equals([MailDeliveryFailed::class, '', [1], [['active', '']], ['r73m-book@r73m.example.test']],
            [$r73mFirst, $r73mLastTry, array_map(static fn(array $p): int => (int)($p['_mail_error_requeues'] ?? 0), $r73mAgain), $r73mDelivered,
             array_values(array_unique(array_column((array)$r73mSent, 'to')))],
            'R73 medium 7: refused download links are queued again on the last attempt and new links are delivered (was: revoked, never sent)');
    } catch (Throwable $e) {
        $r73mFail('digital', $e);
    }

    // 2. The merchant's notice: queued again; the retry mails it once.
    try {
        $r73mSent->exchangeArray([]);
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale)
            VALUES (?, 'processing', 'paid', 'R73M Shop', 'r73m-order@example.test', 'card', 'pi_r73m2', 5000, 5000, 'eur', 'default', 'sk')")->execute(['R73MN-' . bin2hex(random_bytes(3))]);
        $r73mOrder = (int)$pdo->lastInsertId();
        MailService::useAdapter($r73mRefuse);
        $r73mNotify = ['order_id' => $r73mOrder, 'event' => 'paid'];
        $r73mFirst = $r73mRun(static fn() => WorkerJobs::handleMerchantNotify($r73mNotify, ['attempts' => 0, 'max_attempts' => 3]));
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handleMerchantNotify($r73mNotify, $r73mLast));
        $r73mAgain = $r73mQueued('merchant_notify');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mAgain as $r73mPayload) WorkerJobs::handleMerchantNotify($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        assert_equals([MailDeliveryFailed::class, '', 1, ['r73m-merchant@example.test']],
            [$r73mFirst, $r73mLastTry, count($r73mAgain), array_column((array)$r73mSent, 'to')],
            'R73 medium 7: a refused merchant notice is queued again and sent by the retry (was: failed after 3 attempts)');
    } catch (Throwable $e) {
        $r73mFail('merchant notice', $e);
    }

    // 3. Back in stock: the refused requests stay and the job is queued again.
    try {
        $r73mSent->exchangeArray([]);
        $r73mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, stock, status, inventory_policy)
            VALUES (973101, 'default', ?, 'R73M-BIS', 'r73m-bis', 'simple', 'R73M back', 1000, 5, 'active', 'deny')")->execute([$r73mCategory]);
        $r73mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
        Warehouse::setStock($r73mWarehouse, 'R73M-BIS', 5, 'count', 'test', 'r73m-bis');
        $pdo->prepare("INSERT INTO back_in_stock_requests (store_id, product_id, email, locale, token_hash, confirmed_at, created_at)
            VALUES ('default', 973101, 'r73m-bis@example.test', 'en', ?, " . Db::now() . ', ' . Db::now() . ')')->execute([bin2hex(random_bytes(16))]);
        MailService::useAdapter($r73mRefuse);
        $r73mBis = ['skus' => ['R73M-BIS'], '_store_id' => 'default'];
        $r73mFirst = $r73mRun(static fn() => BackInStock::handleJob($r73mBis, ['attempts' => 0, 'max_attempts' => 3]));
        $r73mLastTry = $r73mRun(static fn() => BackInStock::handleJob($r73mBis, $r73mLast));
        $r73mAgain = $r73mQueued('back_in_stock');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mAgain as $r73mPayload) BackInStock::handleJob($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        assert_equals([MailDeliveryFailed::class, '', 1, ['r73m-bis@example.test'], 0],
            [$r73mFirst, $r73mLastTry, count($r73mAgain), array_column((array)$r73mSent, 'to'),
             (int)$pdo->query("SELECT COUNT(*) FROM back_in_stock_requests WHERE email = 'r73m-bis@example.test'")->fetchColumn()],
            'R73 medium 7: a refused back-in-stock notice is queued again and sent by the retry');
    } catch (Throwable $e) {
        $r73mFail('back in stock', $e);
    }

    // 4. A manual order's payment link: a refused mail fails the job, and is queued again on the last attempt (was: done).
    try {
        $r73mSent->exchangeArray([]);
        Adapters::set('payment.r73m-gateway', new class {});
        $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount, total, currency, status, payment_status, payment_method, payment_id, payment_method_snapshot, store_id, created_at)
            VALUES (?, 'R73M', 'r73m-link@r73m.example.test', '', '{}', 1000, 0, 0, 0, 1000, 'eur', 'pending', 'pending', 'r73m-gateway', '', ?, 'default', " . Db::now() . ')')
            ->execute(['R73ML-' . bin2hex(random_bytes(4)), json_encode(['provider' => 'r73m-gateway', 'service_type' => 'online_card', 'requires_online' => true])]);
        $r73mLink = ['order_id' => (int)$pdo->lastInsertId()];
        MailService::useAdapter($r73mRefuse);
        $r73mFirst = $r73mRun(static fn() => WorkerJobs::handlePaymentLinkSend($r73mLink, ['attempts' => 0, 'max_attempts' => 3]));
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handlePaymentLinkSend($r73mLink, $r73mLast));
        $r73mAgain = $r73mQueued('payment_link_send');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mAgain as $r73mPayload) WorkerJobs::handlePaymentLinkSend($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        assert_equals([MailDeliveryFailed::class, '', 1, ['r73m-link@r73m.example.test']],
            [$r73mFirst, $r73mLastTry, count($r73mAgain), array_column((array)$r73mSent, 'to')],
            'R73 medium 7: a refused payment link fails the job and is queued again (was: the job ended as done, the link never sent)');
    } catch (Throwable $e) {
        $r73mFail('payment link', $e);
    }

    // 5. The withdrawal's IBAN link (goods not sent, paid by transfer): refused at submit, sent by the worker.
    try {
        $r73mSent->exchangeArray([]);
        foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r73mMigration) {
            (require $r73mRoot . '/migrations/' . $r73mMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
        }
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (973102, 'default', ?, 'R73M-W', 'r73m-w', 'simple', 'R73M-W', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r73mCategory]);
        Warehouse::setStock($r73mWarehouse, 'R73M-W', 900, 'count', 'test', 'r73m-w');
        $r73mW = Orders::create([['product_id' => 973102, 'variant_id' => null, 'sku' => 'R73M-W', 'name' => 'R73M-W', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
            ['name' => 'R73M Buyer', 'email' => 'r73m-w@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
             'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, locale = 'sk',
                financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([json_encode(['country' => 'SK']), json_encode(['country' => 'SK']),
                json_encode(VatService::buildSnapshot([['product_id' => 973102, 'sku' => 'R73M-W', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                    ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $r73mW]);
        InvoiceService::issue($r73mW);
        $r73mQueued('merchant_notify');
        MailService::useAdapter($r73mRefuse);
        $r73mSubmit = Withdrawal::submit(Orders::byId($r73mW), 'R73M', [(int)Orders::items($r73mW)[0]['id']], '', '');
        $r73mAgain = $r73mQueued('withdrawal_account_mail');
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handleWithdrawalAccountMail($r73mAgain[0] ?? [], $r73mLast));
        $r73mRequeued = $r73mQueued('withdrawal_account_mail');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mRequeued as $r73mPayload) WorkerJobs::handleWithdrawalAccountMail($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        $r73mIbanMails = array_values(array_filter((array)$r73mSent, static fn(array $msg): bool => ($msg['headers']['X-Template'] ?? '') === 'refund_account'));
        assert_equals([true, 1, '', [1], ['r73m-w@example.test'], true],
            [$r73mSubmit['ok'], count($r73mAgain), $r73mLastTry, array_map(static fn(array $p): int => (int)($p['_mail_error_requeues'] ?? 0), $r73mRequeued),
             array_column($r73mIbanMails, 'to'), (bool)preg_match('/[?&](?:amp;)?t=[a-f0-9]{56}/', (string)($r73mIbanMails[0]['html'] ?? ''))],
            'R73 medium 7: the withdrawal\'s IBAN link refused at submit is sent by the worker, queued again while refused (was: never sent)');
    } catch (Throwable $e) {
        $r73mFail('withdrawal IBAN link', $e);
    }

    // 6. Sibling (grep of the mail jobs): the merchant's stock alert, rolled back when refused, alerts again from the retry.
    try {
        $r73mSent->exchangeArray([]);
        StockAlerts::setConfigForTesting(['app_url' => 'https://r73m.example.test', 'stock_alerts' => ['low' => 5, 'critical' => 2, 'recipients' => ['r73m-stock@example.test']]]);
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, stock, status, inventory_policy)
            VALUES (98764, 'default', ?, 'R73M-LOW', 'r73m-low', 'simple', 'R73M low', 1000, 1, 'active', 'deny')")->execute([$r73mCategory]);
        Warehouse::setStock($r73mWarehouse, 'R73M-LOW', 1, 'count', 'test', 'r73m-low');
        $r73mQueued('stock_alert');
        MailService::useAdapter($r73mRefuse);
        $r73mAlert = ['skus' => ['R73M-LOW'], '_store_id' => 'default'];
        $r73mFirst = $r73mRun(static fn() => WorkerJobs::handleStockAlert($r73mAlert, ['attempts' => 0, 'max_attempts' => 3]));
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handleStockAlert($r73mAlert, $r73mLast));
        $r73mAgain = $r73mQueued('stock_alert');
        MailService::useAdapter($r73mCapture);
        foreach ($r73mAgain as $r73mPayload) WorkerJobs::handleStockAlert($r73mPayload, ['attempts' => 0, 'max_attempts' => 3]);
        assert_equals([MailDeliveryFailed::class, '', 1, ['r73m-stock@example.test']],
            [$r73mFirst, $r73mLastTry, count($r73mAgain), array_column((array)$r73mSent, 'to')],
            'R73 medium 7 sibling: a refused stock alert is queued again and sent by the retry (was: failed after 3 attempts)');
    } catch (Throwable $e) {
        $r73mFail('stock alert', $e);
    }

    // 7. The same requeue on the database queue: a delayed pending row with the requeue count (was: only the file queue tested).
    try {
        JobQueue::useBackend(new DatabaseQueue($pdo));
        $pdo->exec("DELETE FROM queue_jobs WHERE type = 'payment_link_send'");
        MailService::useAdapter($r73mRefuse);
        $r73mLastTry = $r73mRun(static fn() => WorkerJobs::handlePaymentLinkSend($r73mLink, $r73mLast));
        $r73mRow = $pdo->query("SELECT state, payload, available_at FROM queue_jobs WHERE type = 'payment_link_send'")->fetchAll(PDO::FETCH_ASSOC);
        assert_equals(['', 1, 'pending', 1, true],
            [$r73mLastTry, count($r73mRow), $r73mRow[0]['state'] ?? null, (int)(json_decode((string)($r73mRow[0]['payload'] ?? ''), true)['_mail_error_requeues'] ?? 0),
             strtotime((string)($r73mRow[0]['available_at'] ?? '') . ' UTC') >= time() + 290],
            'R73 medium 7: on the database queue a refused mail job is queued again as a delayed pending row');
    } catch (Throwable $e) {
        $r73mFail('database queue', $e);
    } finally {
        JobQueue::useBackend(null);
        $pdo->exec("DELETE FROM queue_jobs WHERE type = 'payment_link_send'");
    }
} catch (Throwable $e) {
    $r73mFail('setup', $e);
} finally {
    MailService::useAdapter(null);
    DigitalDelivery::setConfigForTesting(null);
    StockAlerts::setConfigForTesting(null);
    $r73mCfgProp->setValue(null, $r73mCfgBefore);
    $r73mInstances->setValue(null, $r73mInstancesBefore);
    file_put_contents($r73mSuiteConfig, $r73mSavedConfig);
    $r73mJobsDir->setValue(null, $r73mOldDir);
    putenv($r73mOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r73mOldFrom);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r73mJobs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r73mEntry) {
        $r73mEntry->isDir() ? rmdir($r73mEntry->getPathname()) : unlink($r73mEntry->getPathname());
    }
    rmdir($r73mJobs);
}

<?php
$pdo ??= test_commerce_fixture();

// R76 (review round 34, medium 5, 6, low 14): R75's cap of 20 failed tries a day counted every refused try. An SMTP outage
// of ~1.5 h silenced the merchant's incident mail for the rest of the day (merchant_incident has no order, all incidents share
// the cap); one of ~4.3 h left download links and merchant notices failing on rate_limited until their jobs died, and every
// other mail waited a day. A server that takes the mail and drops the connection after DATA still got a copy every day, and
// each copy of the IBAN link carried a dead link (the token was put back after every "failed" try).
echo "\n--- R76 medium 5, 6, low 14: the daily cap counts only tries that may have been delivered ---\n";
Bootstrap::initStoreContext('/', '', 'default');
$r76mRoot = dirname(TEST_CLI_DIR);
$r76mJobs = sys_get_temp_dir() . '/r76m-' . bin2hex(random_bytes(4));
mkdir($r76mJobs . '/jobs', 0700, true);
$r76mJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r76mOldDir = $r76mJobsDir->getValue();
$r76mOldFrom = getenv('MAIL_FROM');
$r76mSuiteConfig = TEST_DATA_DIR . '/' . AppConfig::SUITE_FILE;
$r76mSavedConfig = (string)file_get_contents($r76mSuiteConfig);
$r76mCfgProp = new ReflectionProperty(Security::class, 'cfg');
$r76mCfgBefore = $r76mCfgProp->getValue();
$r76mFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R76 mail {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r76mSent = new ArrayObject();
$r76mCapture = new class($r76mSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function adapterId(): string { return 'smtp-r76m'; }
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => null]; }
};
// The server took the message and dropped the connection before answering it: it may have been delivered.
$r76mDropped = new class($r76mSent) implements MailAdapter {
    public function __construct(private ArrayObject $box) {}
    public function adapterId(): string { return 'smtp-r76m'; }
    public function send(array $msg): array { $this->box[] = $msg; return ['status' => 'failed', 'message' => 'connection closed after the message was sent', 'unconfirmed' => true, 'raw' => null]; }
};
$r76mFresh = ['attempts' => 0, 'max_attempts' => 3, 'priority' => 5];
$r76mQueued = static function (string $type) use ($r76mJobs): array {
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r76mJobs . '/jobs', FilesystemIterator::SKIP_DOTS)) as $file) {
        $job = json_decode((string)file_get_contents($file->getPathname()), true);
        if (is_array($job) && ($job['type'] ?? '') === $type) {
            $found[] = $job['payload'];
            @unlink($file->getPathname());
        }
    }
    return $found;
};
$r76mRun = static function (callable $handler): string {
    try { $handler(); } catch (Throwable $e) { return get_class($e); }
    return '';
};
// $count email_log rows of $template to $to ($orderId or none) a minute ago with $status and $error.
$r76mLogRows = static function (int $count, string $to, string $template, ?int $orderId, string $status, string $error = '') use ($pdo): void {
    $stmt = $pdo->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, error, payload, created_at)
        VALUES ('default', ?, ?, ?, 'r76m', 'smtp-r76m', ?, ?, '{}', ?)");
    for ($i = 0; $i < $count; $i++) $stmt->execute([$orderId, $to, $template, $status, $error, gmdate('Y-m-d H:i:s', time() - 60)]);
};
$r76mPaidOrder = static function (string $tag) use ($pdo): int {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale, financial_snapshot)
        VALUES (?, 'processing', 'paid', 'R76M Buyer', ?, 'card', 'pi_r76m', 500, 500, 'eur', 'default', 'en', '{}')")->execute(['R76M-' . bin2hex(random_bytes(3)), $tag . '@example.test']);
    return (int)$pdo->lastInsertId();
};
try {
    JobQueue::setDir($r76mJobs . '/jobs');
    putenv('MAIL_FROM=noreply@r76m.example.test');
    $r76mCfg = require $r76mSuiteConfig;
    $r76mCfg['merchant_notifications'] = ['enabled' => true, 'recipients' => ['r76m-merchant@example.test']];
    file_put_contents($r76mSuiteConfig, '<?php return ' . var_export($r76mCfg, true) . ";\n");
    $r76mBaseCfg = is_array($r76mCfgBefore) ? $r76mCfgBefore : $r76mCfg;
    $r76mCfgProp->setValue(null, ['app_url' => 'https://r76m.example.test'] + $r76mBaseCfg);
    DigitalDelivery::setConfigForTesting(['app_url' => 'https://r76m.example.test'] + $r76mBaseCfg);
    $r76mProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();

    // 1. Medium 5 and 6: tries the server refused (no 220 greeting: nothing was delivered) do not count; the merchant's
    //    incident mail has no cap at all.
    try {
        MailService::useAdapter($r76mCapture);
        $r76mLogRows(25, 'r76m-ops@example.test', 'merchant_incident', null, 'failed', 'no 220 greeting');
        $r76mIncident = MailService::send('merchant_incident', 'r76m-ops@example.test', 'en', ['title' => 'R76M']);
        $r76mLogRows(5, 'r76m-ops@example.test', 'merchant_incident', null, 'failed', 'unconfirmed: connection closed after the message was sent');
        $r76mIncident2 = MailService::send('merchant_incident', 'r76m-ops@example.test', 'en', ['title' => 'R76M']);
        $r76mInvoiceOrder = $r76mPaidOrder('r76m-invoice');
        $r76mLogRows(25, 'r76m-invoice@example.test', 'invoice_issued', $r76mInvoiceOrder, 'failed', 'no 220 greeting');
        $r76mInvoice = MailService::send('invoice_issued', 'r76m-invoice@example.test', 'en', ['order_number' => 'R76M'], $r76mInvoiceOrder);
        assert_equals(['sent', 'sent', 'sent'], [$r76mIncident['status'] ?? null, $r76mIncident2['status'] ?? null, $r76mInvoice['status'] ?? null],
            'R76 medium 5, 6: after an outage of refused tries the incident mail and the invoice go out (was: rate_limited for a day)');
    } catch (Throwable $e) {
        $r76mFail('refused tries', $e);
    }

    // 2. Low 14: a try the server may have delivered counts; three a day, then the mail is not sent again (was: a copy
    //    on each of 39 tries a day, every day).
    try {
        $r76mDupOrder = $r76mPaidOrder('r76m-dup');
        MailService::useAdapter($r76mDropped);
        $r76mSent->exchangeArray([]);
        $r76mTries = [];
        for ($i = 0; $i < 4; $i++) $r76mTries[] = MailService::send('invoice_issued', 'r76m-dup@example.test', 'en', ['order_number' => 'R76MD'], $r76mDupOrder);
        $r76mDeferred = MailService::deferRateLimited(['order_id' => $r76mDupOrder, 'template' => 'invoice_issued'], $r76mTries[3]);
        $r76mLogged = $pdo->query("SELECT error FROM email_log WHERE order_id = {$r76mDupOrder} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        assert_equals([['failed', 'failed', 'failed', 'rate_limited'], true, 3, false, true],
            [array_map(static fn(array $r): string => (string)($r['status'] ?? ''), $r76mTries), !empty($r76mTries[3]['unconfirmed_spent']), count($r76mSent), $r76mDeferred,
             count($r76mLogged) === 3 && str_starts_with((string)$r76mLogged[0], 'unconfirmed: ')],
            'R76 low 14: three tries a day the server may have delivered, then the mail is not sent again (was: 39 copies a day, every day)');
        $r76mQueued('email_send');
    } catch (Throwable $e) {
        $r76mFail('unconfirmed cap', $e);
    }

    // 3. Medium 6: download links rate-limited are queued after the window (was: MailDeliveryFailed, retries burnt on
    //    rate_limited until the job died, the entitlement revoked for good).
    try {
        $r76mSku = 'R76M-EBOOK-' . bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path, download_name) VALUES (?, 'default', 'r76m/book.pdf', 'book.pdf')")->execute([$r76mSku]);
        $r76mBook = $r76mPaidOrder('r76m-book');
        $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'R76M E-book', 1, 500, 500)")->execute([$r76mBook, $r76mProduct, $r76mSku]);
        $pdo->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'r76m', '')")->execute([$r76mBook]);
        $r76mLogRows(10, 'r76m-book@example.test', 'digital_delivery', $r76mBook, 'sent');
        MailService::useAdapter($r76mCapture);
        $r76mSent->exchangeArray([]);
        $r76mFirst = $r76mRun(static fn() => WorkerJobs::handleDigitalFulfill(['order_id' => $r76mBook], $r76mFresh));
        $r76mAgain = $r76mQueued('digital_fulfill');
        $pdo->exec("DELETE FROM email_log WHERE order_id = {$r76mBook}");
        foreach ($r76mAgain as $r76mPayload) WorkerJobs::handleDigitalFulfill($r76mPayload, $r76mFresh);
        $r76mActive = (int)$pdo->query("SELECT COUNT(*) FROM digital_entitlements WHERE order_id = {$r76mBook} AND status = 'active' AND delivered_at IS NOT NULL")->fetchColumn();
        assert_equals(['', [1], 1, ['r76m-book@example.test']],
            [$r76mFirst, array_map(static fn(array $p): int => (int)($p['_rate_limit_retries'] ?? 0), $r76mAgain), $r76mActive, array_column((array)$r76mSent, 'to')],
            'R76 medium 6: rate-limited download links wait for the window and are delivered then (was: a failed try, the job died)');
    } catch (Throwable $e) {
        $r76mFail('digital', $e);
    }

    // 4. Medium 6: the merchant's notice rate-limited is queued after the window and sent once.
    try {
        $r76mNoticeOrder = $r76mPaidOrder('r76m-notice');
        $r76mLogRows(10, 'r76m-merchant@example.test', 'merchant_complaint_received', $r76mNoticeOrder, 'sent');
        MailService::useAdapter($r76mCapture);
        $r76mSent->exchangeArray([]);
        $r76mNotify = ['order_id' => $r76mNoticeOrder, 'event' => 'complaint:976'];
        $r76mFirst = $r76mRun(static fn() => WorkerJobs::handleMerchantNotify($r76mNotify, $r76mFresh));
        $r76mAgain = $r76mQueued('merchant_notify');
        $pdo->exec("DELETE FROM email_log WHERE order_id = {$r76mNoticeOrder}");
        foreach ($r76mAgain as $r76mPayload) WorkerJobs::handleMerchantNotify($r76mPayload, $r76mFresh);
        assert_equals(['', [1], ['r76m-merchant@example.test']],
            [$r76mFirst, array_map(static fn(array $p): int => (int)($p['_rate_limit_retries'] ?? 0), $r76mAgain), array_column((array)$r76mSent, 'to')],
            'R76 medium 6: a rate-limited merchant notice waits for the window and is sent then (was: a failed try, the job died)');
    } catch (Throwable $e) {
        $r76mFail('merchant notice', $e);
    }

    // 5. Low 14: the IBAN link in a copy the server may have delivered stays valid (was: the token was put back, the link dead).
    try {
        foreach (['20261022090000_withdrawal_requests', '20261130100000_withdrawal_refund_iban', '20261202090000_refund_iban_confirmation', '20261203090000_withdrawal_iban_link'] as $r76mMigration) {
            (require $r76mRoot . '/migrations/' . $r76mMigration . '.php')->up($pdo, Db::driver() === 'sqlite');
        }
        $r76mCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
        $r76mWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class, weight_g)
            VALUES (976301, 'default', ?, 'R76M-W', 'r76m-w', 'simple', 'R76M-W', 2000, 'eur', 900, 'active', 'deny', 'standard', 500)")->execute([$r76mCategory]);
        Warehouse::setStock($r76mWarehouse, 'R76M-W', 900, 'count', 'test', 'r76m-w');
        $r76mW = Orders::create([['product_id' => 976301, 'variant_id' => null, 'sku' => 'R76M-W', 'name' => 'R76M-W', 'qty' => 1, 'price' => 2000, 'attrs' => []]],
            ['name' => 'R76M Buyer', 'email' => 'r76m-iban@example.test', 'phone' => '', 'address' => ['country' => 'SK'], 'shipping_cost' => 0,
             'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', vat_scenario = 'domestic', shipping_addr = ?, billing_addr = ?, locale = 'sk',
                financial_snapshot = ?, payment_method_snapshot = ? WHERE id = ?")
            ->execute([json_encode(['country' => 'SK']), json_encode(['country' => 'SK']),
                json_encode(VatService::buildSnapshot([['product_id' => 976301, 'sku' => 'R76M-W', 'qty' => 1, 'price' => 2000, 'product_type' => 'simple', 'vat_class' => 'standard']],
                    ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])),
                json_encode(['provider' => 'manual', 'service_type' => 'bank_transfer']), $r76mW]);
        InvoiceService::issue($r76mW);
        $pdo->prepare('UPDATE orders SET status = ?, delivered_at = ' . Db::now() . ' WHERE id = ?')->execute(['delivered', $r76mW]);
        MailService::useAdapter($r76mDropped);
        $r76mSent->exchangeArray([]);
        $r76mSubmit = Withdrawal::submit(Orders::byId($r76mW), 'R76M Buyer', [(int)Orders::items($r76mW)[0]['id']], '', '');
        $r76mRma = (int)($r76mSubmit['rma_id'] ?? 0);
        $r76mIbanMails = array_values(array_filter((array)$r76mSent, static fn(array $msg): bool => ($msg['headers']['X-Template'] ?? '') === 'refund_account'));
        preg_match('/[?&](?:amp;)?t=([a-f0-9]{56})/', (string)($r76mIbanMails[0]['html'] ?? ''), $r76mToken);
        assert_equals([true, 1, true],
            [$r76mRma > 0, count($r76mIbanMails), isset($r76mToken[1]) && ManualRefundPayout::returnByIbanToken($r76mToken[1]) !== null],
            'R76 low 14: the IBAN link in a copy the server may have delivered still opens the form (was: dead, the token put back)');
        // Its tries spent, the next one is not mailed: the last copy's link stays (was: 'unconfirmed' on the refusal kept a new, never-mailed token).
        $r76mLast = $r76mToken[1] ?? '';
        $r76mStatuses = [];
        for ($r76mI = 0; $r76mI < 4; $r76mI++) {
            $r76mSent->exchangeArray([]);
            Withdrawal::refundAccountMail(Orders::byId($r76mW), $r76mRma, $r76mRes);
            $r76mStatuses[] = (string)($r76mRes['status'] ?? '');
            $r76mMail = array_values(array_filter((array)$r76mSent, static fn(array $msg): bool => ($msg['headers']['X-Template'] ?? '') === 'refund_account'));
            if (preg_match('/[?&](?:amp;)?t=([a-f0-9]{56})/', (string)($r76mMail[0]['html'] ?? ''), $r76mM)) $r76mLast = $r76mM[1];
        }
        assert_equals([['failed', 'failed', 'rate_limited', 'rate_limited'], true],
            [$r76mStatuses, $r76mLast !== '' && ManualRefundPayout::returnByIbanToken($r76mLast) !== null],
            'R76 low 14: once its tries are spent the last delivered copy\'s link still opens the form (was: replaced by a never-mailed one)');
        foreach (['rma_account_mail', 'withdrawal_received_mail', 'merchant_notify'] as $r76mType) $r76mQueued($r76mType);
    } catch (Throwable $e) {
        $r76mFail('IBAN link', $e);
    }

    // 6. Low 14: SmtpMail tells a message it sent and got no answer to (may be delivered) from one the server refused.
    try {
        $r76mDir = sys_get_temp_dir() . '/r76m-smtp-' . bin2hex(random_bytes(3));
        mkdir($r76mDir, 0700, true);
        file_put_contents($r76mDir . '/smtp.php', <<<'PHP'
<?php
[$_, $portFile, $mode] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
file_put_contents($portFile, (string)parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT));
$conn = stream_socket_accept($server, 20);
if (!$conn) exit(1);
if ($mode === 'refuse') { fwrite($conn, "421 busy\r\n"); exit(0); }
fwrite($conn, "220 r76m ESMTP\r\n");
while (($line = fgets($conn)) !== false) {
    $verb = strtoupper(substr(trim($line), 0, 4));
    if (in_array($verb, ['EHLO', 'MAIL', 'RCPT'], true)) { fwrite($conn, "250 ok\r\n"); continue; }
    if ($verb === 'DATA') {
        fwrite($conn, "354 go\r\n");
        while (($chunk = fgets($conn)) !== false && $chunk !== ".\r\n") {}
        if ($mode === 'dataclose') exit(0);
        fwrite($conn, "554 rejected\r\n");
    }
}
PHP);
        $r76mSmtp = static function (string $mode) use ($r76mDir): array {
            $portFile = $r76mDir . '/' . $mode . '.port';
            $proc = proc_open([PHP_BINARY, $r76mDir . '/smtp.php', $portFile, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            for ($i = 0; $i < 100 && !is_file($portFile); $i++) usleep(50000);
            $result = (new SmtpMail(['smtp_host' => '127.0.0.1', 'smtp_port' => (int)@file_get_contents($portFile), 'smtp_encryption' => 'none', 'smtp_timeout' => 3]))
                ->send(['to' => 'buyer@example.test', 'from' => 'shop@example.test', 'subject' => 's', 'text' => 't']);
            fclose($pipes[0]);
            proc_terminate($proc);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            return [(string)($result['status'] ?? ''), !empty($result['unconfirmed'])];
        };
        assert_equals([['failed', true], ['failed', false], ['failed', false]], [$r76mSmtp('dataclose'), $r76mSmtp('reject'), $r76mSmtp('refuse')],
            'R76 low 14: SmtpMail marks a message the server took and dropped the connection on as unconfirmed; a refusal is not');
        foreach (glob($r76mDir . '/*') ?: [] as $r76mFile) unlink($r76mFile);
        rmdir($r76mDir);
    } catch (Throwable $e) {
        $r76mFail('smtp', $e);
    }
} catch (Throwable $e) {
    $r76mFail('setup', $e);
} finally {
    MailService::useAdapter(null);
    DigitalDelivery::setConfigForTesting(null);
    $r76mCfgProp->setValue(null, $r76mCfgBefore);
    file_put_contents($r76mSuiteConfig, $r76mSavedConfig);
    $r76mJobsDir->setValue(null, $r76mOldDir);
    putenv($r76mOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r76mOldFrom);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r76mJobs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r76mEntry) {
        $r76mEntry->isDir() ? rmdir($r76mEntry->getPathname()) : unlink($r76mEntry->getPathname());
    }
    rmdir($r76mJobs);
}

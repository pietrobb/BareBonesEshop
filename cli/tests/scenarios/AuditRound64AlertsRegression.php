<?php

// R64: incident alerts reach the merchant on Telegram as well as by e-mail (each channel on its own), a storefront
// page that dies is a critical incident with a plain 500 page, and shop-script errors in customers' browsers are
// reported (file and line only) and alerted as a digest.
echo "\n--- R64 alerts: Telegram, storefront crashes, browser errors ---\n";
$r64aRoot = test_fixture_path('r64-alerts');
mkdir($r64aRoot, 0700, true);
$r64aPreviousDb = Db::get();
$r64aPreviousStore = StoreContext::current();
$r64aLoggerConfig = new ReflectionProperty(Logger::class, 'config');
$r64aMonitorConfig = new ReflectionProperty(IncidentMonitor::class, 'config');
$r64aMailAdapter = new ReflectionProperty(MailService::class, 'adapterOverride');
$r64aJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r64aOldLogger = $r64aLoggerConfig->getValue();
$r64aOldMonitor = $r64aMonitorConfig->getValue();
$r64aOldMail = $r64aMailAdapter->getValue();
$r64aOldJobs = $r64aJobsDir->getValue();
$r64aOldCorrelation = Logger::correlationId();
$r64aOldFrom = getenv('MAIL_FROM');
$r64aSnapshot = new PDO('sqlite:' . $testDbPath);
$r64aSnapshot->exec('VACUUM INTO ' . $r64aSnapshot->quote($r64aRoot . '/shop.sqlite'));
$r64aSnapshot = null;
$r64aDb = new PDO('sqlite:' . $r64aRoot . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
(require dirname(TEST_CLI_DIR) . '/migrations/20261012090000_operational_incidents.php')->up($r64aDb, true);
Db::init($r64aDb, 'sqlite');
Bootstrap::initStoreContext('/', '', 'default');
$r64aToken = '123456789:AAEhBP0av28TlrM7_secret-token-value-xyz';
$r64aConfig = ['app_url' => 'https://shop.example.test', 'structured_log_file' => $r64aRoot . '/application.jsonl', 'admin_email' => 'owner@example.test', 'jobs_dir' => $r64aRoot . '/jobs',
    'incident_alerts' => ['enabled' => true, 'window_seconds' => 900, 'cooldown_seconds' => 900, 'telegram' => ['bot_token' => $r64aToken, 'chat_id' => '-1001234567890']]];
$r64aLoggerConfig->setValue(null, $r64aConfig);
$r64aMonitorConfig->setValue(null, $r64aConfig);
JobQueue::setDir($r64aRoot . '/jobs');
putenv('MAIL_FROM=noreply@example.test');
$r64aMail = new class implements MailAdapter {
    public bool $fail = false;
    public array $messages = [];
    public function adapterId(): string { return 'smtp-fixture'; }
    public function send(array $msg): array {
        if ($this->fail) throw new RuntimeException('smtp down');
        $this->messages[] = $msg;
        return ['status' => 'sent', 'message' => '', 'raw' => 'fixture'];
    }
};
MailService::useAdapter($r64aMail);
$r64aTelegram = ['fail' => false, 'requests' => []];
JsonHttpClient::setFixtureTransport(static function (string $method, string $url, string $body) use (&$r64aTelegram): array {
    if ($r64aTelegram['fail']) return ['status' => 502, 'body' => '{"ok":false,"error_code":502}'];
    $r64aTelegram['requests'][] = ['method' => $method, 'url' => $url, 'body' => json_decode($body, true)];
    return ['status' => 200, 'body' => '{"ok":true,"result":{"message_id":1}}'];
});
$r64aState = static fn(string $fingerprint): array => $r64aDb->query('SELECT * FROM operational_alert_state WHERE fingerprint = ' . $r64aDb->quote($fingerprint))->fetch();
try {
    Logger::setCorrelationId('r64-alert-correlation');

    // 1. A critical incident goes to the e-mail recipient and to the Telegram chat.
    IncidentMonitor::report('payment.session_failed', 'payment', 'critical', ['order_id' => 7, 'exception' => new RuntimeException('Jana Novakova jana@example.test')]);
    $r64aPayment = hash('sha256', 'default|payment.session_failed|payment');
    assert_equals(2, IncidentMonitor::notify($r64aPayment), 'R64 alerts: a critical incident is sent by e-mail and to Telegram');
    assert_equals([1, 1], [count($r64aMail->messages), count($r64aTelegram['requests'])], 'R64 alerts: one e-mail and one Telegram message');
    $r64aRequest = $r64aTelegram['requests'][0];
    assert_equals(['POST', 'https://api.telegram.org/bot' . $r64aToken . '/sendMessage', '-1001234567890'], [$r64aRequest['method'], $r64aRequest['url'], $r64aRequest['body']['chat_id']],
        'R64 alerts: the message goes to the configured bot and chat');
    $r64aText = (string)$r64aRequest['body']['text'];
    assert_true(str_contains($r64aText, '[shop.example.test] CRITICAL') && str_contains($r64aText, 'payment.session_failed') && str_contains($r64aText, 'r64-alert-correlation'),
        'R64 alerts: the Telegram text names the shop, severity, code and correlation id: ' . $r64aText);
    assert_true(!str_contains($r64aText, 'jana') && !str_contains($r64aText, 'Novakova') && !isset($r64aRequest['body']['parse_mode']),
        'R64 alerts: the Telegram text has no customer data and no markup mode');
    assert_equals('accepted', $r64aState($r64aPayment)['notification_status'], 'R64 alerts: both channels accepted');
    assert_equals(0, IncidentMonitor::notify($r64aPayment), 'R64 alerts: a replay sends nothing again');

    // 2. Telegram down: the e-mail still goes out; the retry sends only the Telegram message.
    $r64aTelegram['fail'] = true;
    IncidentMonitor::report('mail.delivery_failed', 'mail', 'critical');
    $r64aMailIncident = hash('sha256', 'default|mail.delivery_failed|mail');
    $r64aThrown = '';
    try { IncidentMonitor::notify($r64aMailIncident); } catch (RuntimeException $e) { $r64aThrown = $e->getMessage(); }
    assert_equals('Incident notification failed', $r64aThrown, 'R64 alerts: a failing Telegram makes the notification retry');
    assert_equals(2, count($r64aMail->messages), 'R64 alerts: the e-mail is sent although Telegram failed');
    assert_true(!str_contains((string)@file_get_contents($r64aRoot . '/application.jsonl'), 'secret-token-value'), 'R64 alerts: the bot token is never logged');
    assert_equals('failed', $r64aDb->query("SELECT status FROM operational_monitor_state WHERE probe = 'telegram'")->fetchColumn(), 'R64 alerts: the Telegram failure is visible in operations');
    $r64aTelegram['fail'] = false;
    assert_equals(1, IncidentMonitor::notify($r64aMailIncident), 'R64 alerts: the retry delivers the Telegram message');
    assert_equals([2, 2], [count($r64aMail->messages), count($r64aTelegram['requests'])], 'R64 alerts: the retry does not send the e-mail twice');

    // 3. Mail down: Telegram is not held back by it; the retry sends only the e-mail.
    $r64aMail->fail = true;
    IncidentMonitor::report('worker.job_failed', 'worker', 'critical');
    $r64aWorker = hash('sha256', 'default|worker.job_failed|worker');
    $r64aThrown = '';
    try { IncidentMonitor::notify($r64aWorker); } catch (RuntimeException $e) { $r64aThrown = $e->getMessage(); }
    assert_true($r64aThrown === 'Incident notification failed' && count($r64aTelegram['requests']) === 3, 'R64 alerts: a failing mail server does not hold back the Telegram alert');
    $r64aMail->fail = false;
    assert_equals(1, IncidentMonitor::notify($r64aWorker), 'R64 alerts: the retry delivers the e-mail');
    assert_equals([3, 3], [count($r64aMail->messages), count($r64aTelegram['requests'])], 'R64 alerts: the retry does not repeat the Telegram message');

    // 4. A malformed token or chat is refused (logged), and e-mail alerts go on.
    foreach ([['bot_token' => 'not-a-token', 'chat_id' => '1'], ['bot_token' => $r64aToken, 'chat_id' => 'chat; rm']] as $r64aBad) {
        assert_equals(null, TelegramNotifier::target(['telegram' => $r64aBad]), 'R64 alerts: a malformed Telegram setting is refused');
    }
    assert_equals(null, TelegramNotifier::target(['telegram' => ['bot_token' => '', 'chat_id' => '']]), 'R64 alerts: Telegram off by default');
    assert_equals(['token' => $r64aToken, 'chat_id' => '@shop_alerts'], TelegramNotifier::target(['telegram' => ['bot_token' => $r64aToken, 'chat_id' => '@shop_alerts']]), 'R64 alerts: a @channel chat is accepted');

    // 5. Browser errors: only the shop's own scripts count, only file and line are kept, and five are alerted.
    foreach ([
        ['https://shop.example.test/themes/aeon/assets/aeon.js', 12, 'aeon.js:12'],
        ['https://cdn.other.example/lib.js', 3, null],
        ['chrome-extension://abc/content.js', 3, null],
        ['https://shop.example.test/index.php', 3, null],
        ['https://shop.example.test/themes/default/assets/storefront.js', 0, null],
        ['https://shop.example.test/themes/default/assets/storefront.js', '7', null],
    ] as [$r64aSource, $r64aLine, $r64aExpected]) {
        assert_equals($r64aExpected, ClientErrorReports::location($r64aSource, $r64aLine, ['shop.example.test']), 'R64 browser errors: ' . $r64aSource . ' line ' . var_export($r64aLine, true));
    }
    assert_true(!ClientErrorReports::ingest(str_repeat('x', ClientErrorReports::MAX_BODY_BYTES + 1), ['shop.example.test']) && !ClientErrorReports::ingest('{"source":1}', ['shop.example.test']),
        'R64 browser errors: an oversized or malformed report is dropped');
    $r64aJsFingerprint = hash('sha256', 'default|storefront.js_error|browser');
    $r64aJsAlerts = static fn(): int => count(array_filter(JobQueue::pull(100), static fn(array $job): bool => ($job['payload']['fingerprint'] ?? '') === $r64aJsFingerprint));
    $r64aJs = json_encode(['source' => 'https://shop.example.test/themes/default/assets/storefront.js', 'line' => 120, 'message' => 'Jana Novakova jana@example.test']);
    for ($r64aI = 0; $r64aI < 4; $r64aI++) assert_true(ClientErrorReports::ingest($r64aJs, ['shop.example.test'], '198.51.100.' . ($r64aI + 1)), 'R64 browser errors: a shop-script error is recorded');
    assert_equals(0, $r64aJsAlerts(), 'R64 browser errors: four errors in the window are not alerted yet');
    ClientErrorReports::ingest($r64aJs, ['shop.example.test'], '198.51.100.5');
    assert_equals(1, $r64aJsAlerts(), 'R64 browser errors: the fifth error in the window queues one alert');
    $r64aJsRows = $r64aDb->query("SELECT context_json FROM operational_incidents WHERE code = 'storefront.js_error'")->fetchAll(PDO::FETCH_COLUMN);
    assert_equals(5, count($r64aJsRows), 'R64 browser errors: every report is an incident row');
    assert_equals(['location' => 'storefront.js:120'], json_decode($r64aJsRows[0], true), 'R64 browser errors: only the script and line are stored, never the message');

    // 6. A storefront page that dies: a critical incident and a plain 500 page without the exception message.
    $r64aGuardReported = new ReflectionProperty(StorefrontCrashGuard::class, 'reported');
    $r64aGuardBase = new ReflectionProperty(StorefrontCrashGuard::class, 'baseLevel');
    $r64aGuardReported->setValue(null, false);
    $r64aPhpLog = ini_set('error_log', $r64aRoot . '/php-error.log');
    ob_start(); // stands for the client: what the guard leaves here is what the customer gets
    $r64aGuardBase->setValue(null, ob_get_level());
    ob_start();
    echo '<html><body>half a page';
    ob_start();
    echo 'nested';
    try {
        StorefrontCrashGuard::handleException(new LogicException('Jana Novakova jana@example.test'));
    } finally {
        $r64aPage = (string)ob_get_clean();
        ini_set('error_log', (string)$r64aPhpLog);
        $r64aGuardBase->setValue(null, 0);
    }
    assert_true(str_starts_with($r64aPage, '<!DOCTYPE html>') && str_contains($r64aPage, '<h1>500</h1>') && str_contains($r64aPage, 'noindex'),
        'R64 crash: the customer gets a plain 500 page, not half a page: ' . $r64aPage);
    assert_true(!str_contains($r64aPage, 'Jana') && !str_contains($r64aPage, 'LogicException') && !str_contains($r64aPage, 'half a page'), 'R64 crash: the page shows no exception detail');
    $r64aCrash = $r64aDb->query("SELECT severity, context_json FROM operational_incidents WHERE code = 'storefront.crashed'")->fetchAll();
    assert_equals(1, count($r64aCrash), 'R64 crash: the crash is one incident');
    $r64aCrashContext = json_decode($r64aCrash[0]['context_json'], true);
    assert_true($r64aCrash[0]['severity'] === 'critical' && ($r64aCrashContext['exception_type'] ?? '') === 'LogicException'
        && str_starts_with((string)($r64aCrashContext['exception_at'] ?? ''), 'AuditRound64AlertsRegression.php:') && !str_contains($r64aCrash[0]['context_json'], 'Jana'),
        'R64 crash: a critical incident with the exception type and location, without its message: ' . $r64aCrash[0]['context_json']);
    assert_equals('queued', $r64aState(hash('sha256', 'default|storefront.crashed|storefront'))['notification_status'], 'R64 crash: the merchant alert is queued at once');
    $r64aGuardReported->setValue(null, false);

    // 7. Capability review run 706: cli/monitor.php --scenarios-failed reports only the channels that delivered THIS
    //    failed run. Was: the stored status of the previous alert, so a second run inside the cooldown, or one whose
    //    incident the upgrade could not record, said "delivered" and the runner skipped its own Telegram.
    $r64aSent = static function () use ($r64aMail, &$r64aTelegram): array { return [count($r64aMail->messages), count($r64aTelegram['requests'])]; };
    $r64aBefore = $r64aSent();
    IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => 1]);
    assert_equals(['mail', 'telegram'], IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy'), 'R64 deliverNow: a failed run is delivered by e-mail and Telegram at once');
    assert_equals([$r64aBefore[0] + 1, $r64aBefore[1] + 1], $r64aSent(), 'R64 deliverNow: one e-mail and one Telegram message');
    IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => 2]);
    assert_equals(['mail', 'telegram'], IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy'), 'R64 deliverNow: a second failed run inside the cooldown is alerted again');
    assert_equals([$r64aBefore[0] + 2, $r64aBefore[1] + 2], $r64aSent(), 'R64 deliverNow: and really sent again');
    assert_equals([], IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy'), 'R64 deliverNow: nothing new to deliver is not reported as delivered');
    $r64aDb->exec('ALTER TABLE operational_incidents RENAME TO r64a_incidents_broken');
    try {
        IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => 3]);
        assert_equals([], IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy'), 'R64 deliverNow: a run the shop could not record is not reported as delivered by the earlier alert');
    } finally {
        $r64aDb->exec('ALTER TABLE r64a_incidents_broken RENAME TO operational_incidents');
    }
    assert_equals([$r64aBefore[0] + 2, $r64aBefore[1] + 2], $r64aSent(), 'R64 deliverNow: and nothing was sent for it');
    $r64aTelegram['fail'] = true;
    IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => 4]);
    assert_equals(['mail'], IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy'), 'R64 deliverNow: a Telegram failure leaves only the e-mail, so the runner sends Telegram itself');
    $r64aTelegram['fail'] = false;
} finally {
    JsonHttpClient::setFixtureTransport(null);
    Db::init($r64aPreviousDb, 'sqlite');
    StoreContext::activate($r64aPreviousStore);
    $r64aLoggerConfig->setValue(null, $r64aOldLogger);
    $r64aMonitorConfig->setValue(null, $r64aOldMonitor);
    $r64aMailAdapter->setValue(null, $r64aOldMail);
    $r64aJobsDir->setValue(null, $r64aOldJobs);
    Logger::setCorrelationId($r64aOldCorrelation);
    putenv($r64aOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r64aOldFrom);
    $r64aState = null; // holds the fixture database open (Windows cannot delete an open file)
    $r64aDb = null;
    $r64aPreviousDb = null;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r64aRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r64aFile) {
        $r64aFile->isDir() ? rmdir($r64aFile->getPathname()) : unlink($r64aFile->getPathname());
    }
    rmdir($r64aRoot);
}

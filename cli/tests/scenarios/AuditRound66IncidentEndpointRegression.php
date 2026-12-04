<?php

// R66 (review round 26, medium 8): the public browser-error endpoint. The shop's hosts come from configuration, not
// from the Host header the sender chooses; one sender (IPv4 address or IPv6 /64) counts once per alert window, a store
// records a capped number of reports an hour, the browser-error alert repeats at most once per browser cooldown, and
// old incidents and idle alert states are purged by the daily cleanup.
echo "\n--- R66 incident endpoint: configured host, flood limits, alert dedup, retention ---\n";
$r66iRoot = test_fixture_path('r66-incident-endpoint');
mkdir($r66iRoot, 0700, true);
$r66iPreviousDb = Db::get();
$r66iPreviousStore = StoreContext::current();
$r66iLoggerConfig = new ReflectionProperty(Logger::class, 'config');
$r66iMonitorConfig = new ReflectionProperty(IncidentMonitor::class, 'config');
$r66iSecurityConfig = new ReflectionProperty(Security::class, 'cfg');
$r66iRateDb = new ReflectionProperty(Security::class, 'rateDb');
$r66iMailAdapter = new ReflectionProperty(MailService::class, 'adapterOverride');
$r66iJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r66iOld = [$r66iLoggerConfig->getValue(), $r66iMonitorConfig->getValue(), $r66iSecurityConfig->getValue(), $r66iRateDb->getValue(), $r66iMailAdapter->getValue(), $r66iJobsDir->getValue()];
$r66iOldFrom = getenv('MAIL_FROM');
$r66iOldHost = $_SERVER['HTTP_HOST'] ?? null;
$r66iSnapshot = new PDO('sqlite:' . $testDbPath);
$r66iSnapshot->exec('VACUUM INTO ' . $r66iSnapshot->quote($r66iRoot . '/shop.sqlite'));
$r66iSnapshot = null;
$r66iDb = new PDO('sqlite:' . $r66iRoot . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
(require dirname(TEST_CLI_DIR) . '/migrations/20261012090000_operational_incidents.php')->up($r66iDb, true);
$r66iDb->exec("DELETE FROM operational_incidents");
$r66iDb->exec("DELETE FROM operational_alert_state");
Db::init($r66iDb, 'sqlite');
Bootstrap::initStoreContext('/', '', 'default');
$r66iConfig = ['app_url' => 'https://shop.example.test', 'structured_log_file' => $r66iRoot . '/application.jsonl', 'admin_email' => 'owner@example.test', 'jobs_dir' => $r66iRoot . '/jobs',
    'incident_alerts' => ['enabled' => true, 'window_seconds' => 900, 'cooldown_seconds' => 900, 'browser_errors' => 5,
        'telegram' => ['bot_token' => '123456789:AAEhBP0av28TlrM7_secret-token-value-xyz', 'chat_id' => '-1001234567890']]];
$r66iLoggerConfig->setValue(null, $r66iConfig);
$r66iMonitorConfig->setValue(null, $r66iConfig);
$r66iSecurityConfig->setValue(null, ['app_url' => 'https://shop.example.test'] + (array)$r66iOld[2]);
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
JobQueue::setDir($r66iRoot . '/jobs');
putenv('MAIL_FROM=noreply@example.test');
$r66iMail = new class implements MailAdapter {
    public array $messages = [];
    public function adapterId(): string { return 'smtp-fixture'; }
    public function send(array $msg): array { $this->messages[] = $msg; return ['status' => 'sent', 'message' => '', 'raw' => 'fixture']; }
};
MailService::useAdapter($r66iMail);
$r66iTelegram = 0;
JsonHttpClient::setFixtureTransport(static function () use (&$r66iTelegram): array {
    $r66iTelegram++;
    return ['status' => 200, 'body' => '{"ok":true,"result":{"message_id":1}}'];
});
$r66iFingerprint = hash('sha256', 'default|storefront.js_error|browser');
$r66iRows = static fn(): int => (int)$r66iDb->query("SELECT COUNT(*) FROM operational_incidents WHERE code = 'storefront.js_error'")->fetchColumn();
// Alert jobs queued so far (pull() leaves them queued, so the count is cumulative).
$r66iAlerts = static fn(): int => count(array_filter(JobQueue::pull(1000), static fn(array $job): bool => ($job['payload']['fingerprint'] ?? '') === $r66iFingerprint));
$r66iReport = static fn(string $host = 'shop.example.test', int $line = 120): string => json_encode(['source' => "https://{$host}/themes/default/assets/storefront.js", 'line' => $line]);
try {
    // 1. The Host header is the sender's choice: a report "from" its own host is dropped, the configured one counts.
    $_SERVER['HTTP_HOST'] = 'attacker.example';
    $r66iHosts = ClientErrorReports::shopHosts();
    assert_true(in_array('shop.example.test', $r66iHosts, true) && !in_array('attacker.example', $r66iHosts, true),
        'R66 endpoint: the shop hosts come from app_url, not from the Host header: ' . implode(',', $r66iHosts));
    assert_true(!ClientErrorReports::ingest($r66iReport('attacker.example'), $r66iHosts, '192.0.2.1'), 'R66 endpoint: a script "served" by the spoofed Host is not recorded');
    assert_equals(0, $r66iRows(), 'R66 endpoint: no incident row for the spoofed host');
    $r66iHandlers = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php');
    $r66iHandler = preg_match('/function apiClientError\(\).*?\n}\n/s', $r66iHandlers, $r66iM) ? $r66iM[0] : '';
    assert_true($r66iHandler !== '' && !str_contains($r66iHandler, 'HTTP_HOST') && str_contains($r66iHandler, 'ClientErrorReports::shopHosts()'),
        'R66 endpoint: apiClientError() passes the configured hosts, never $_SERVER[HTTP_HOST]');

    // 2. One sender flooding (one IPv4 address, or every address of one IPv6 /64) counts once per window: no alert.
    for ($r66iI = 0; $r66iI < 50; $r66iI++) ClientErrorReports::ingest($r66iReport('shop.example.test', 100 + $r66iI), $r66iHosts, '203.0.113.7');
    for ($r66iI = 1; $r66iI <= 30; $r66iI++) ClientErrorReports::ingest($r66iReport(), $r66iHosts, '2001:db8:1:2::' . dechex($r66iI));
    assert_equals(2, $r66iRows(), 'R66 endpoint: 50 reports of one IPv4 sender and 30 of one IPv6 /64 are recorded once each');
    // R73 (R71 #18 remainder): a customer line gets a /48 or /56; six more /64s of the same /48 are the same sender.
    for ($r66iI = 3; $r66iI <= 8; $r66iI++) ClientErrorReports::ingest($r66iReport(), $r66iHosts, "2001:db8:1:{$r66iI}::1");
    assert_equals(2, $r66iRows(), 'R73 endpoint: reports from six more /64s of the same IPv6 /48 are not recorded again (was: six more reporters)');
    assert_equals(0, $r66iAlerts(), 'R66 endpoint: one sender alone cannot reach the alert digest');

    // 3. Five different clients are a broken page: one alert, e-mail and Telegram once each.
    for ($r66iI = 1; $r66iI <= 3; $r66iI++) assert_true(ClientErrorReports::ingest($r66iReport(), $r66iHosts, "198.51.100.{$r66iI}"), 'R66 endpoint: a report of another client is recorded');
    assert_equals(1, $r66iAlerts(), 'R66 endpoint: the fifth client in the window queues one alert');
    assert_equals(2, IncidentMonitor::notify($r66iFingerprint), 'R66 endpoint: the alert goes out by e-mail and to Telegram');
    assert_equals([1, 1], [count($r66iMail->messages), $r66iTelegram], 'R66 endpoint: one e-mail and one Telegram message');

    // 4. Past the normal cooldown (15 min) but inside the browser cooldown (6 h): new clients in a new window are recorded,
    //    but the merchant is not alerted again. After 6 h the still-broken page is alerted once more.
    $r66iDb->prepare('UPDATE operational_alert_state SET last_queued_at = ?, window_started_at = ? WHERE fingerprint = ?')->execute([time() - 1000, time() - 1000, $r66iFingerprint]);
    for ($r66iI = 10; $r66iI < 16; $r66iI++) ClientErrorReports::ingest($r66iReport(), $r66iHosts, "198.51.100.{$r66iI}");
    IncidentMonitor::sweep();
    assert_equals(1, $r66iAlerts(), 'R66 endpoint: forged reports cannot re-alert every 15 minutes (browser cooldown)');
    $r66iDb->prepare('UPDATE operational_alert_state SET last_queued_at = ? WHERE fingerprint = ?')->execute([time() - 21601, $r66iFingerprint]);
    IncidentMonitor::sweep();
    assert_equals(2, $r66iAlerts(), 'R66 endpoint: after the browser cooldown the pending errors are alerted again');

    // 5. Many senders (a botnet): a store records at most STORE_HOURLY_CAP reports an hour.
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $r66iBefore = $r66iRows();
    for ($r66iI = 0; $r66iI < ClientErrorReports::STORE_HOURLY_CAP + 30; $r66iI++) {
        ClientErrorReports::ingest($r66iReport(), $r66iHosts, '10.66.' . intdiv($r66iI, 250) . '.' . ($r66iI % 250 + 1));
    }
    assert_equals(ClientErrorReports::STORE_HOURLY_CAP, $r66iRows() - $r66iBefore, 'R66 endpoint: a store records at most ' . ClientErrorReports::STORE_HOURLY_CAP . ' browser errors an hour');

    // 6. Retention: old incidents of every store and idle alert states are deleted by the daily cleanup; recent ones,
    //    and an alert being sent right now, stay.
    $r66iOld91 = time() - 91 * 86400;
    $r66iInsert = $r66iDb->prepare("INSERT INTO operational_incidents (id, store_id, code, phase, severity, correlation_id, occurred_at, context_json) VALUES (?, ?, 'checkout.failed', 'checkout', 'error', 'c', ?, '{}')");
    foreach (['default', 'sk', 'removed-store'] as $r66iStore) {
        for ($r66iI = 0; $r66iI < 3; $r66iI++) $r66iInsert->execute([bin2hex(random_bytes(16)), $r66iStore, $r66iOld91]);
    }
    $r66iInsert->execute([bin2hex(random_bytes(16)), 'sk', time() - 86400]);
    $r66iState = $r66iDb->prepare("INSERT INTO operational_alert_state (fingerprint, store_id, code, phase, severity, correlation_id, window_started_at, last_queued_at, notification_status, processing_until, delivered_hashes)
        VALUES (?, 'sk', ?, 'checkout', 'error', 'c', ?, ?, ?, ?, '[]')");
    $r66iState->execute([str_repeat('a', 64), 'idle.old', $r66iOld91, $r66iOld91, 'accepted', 0]);
    $r66iState->execute([str_repeat('b', 64), 'sending.old', $r66iOld91, $r66iOld91, 'processing', time() + 300]);
    $r66iTotal = (int)$r66iDb->query('SELECT COUNT(*) FROM operational_incidents')->fetchColumn();
    $r66iDeleted = RetentionCleanup::run(['jobs_dir' => $r66iRoot . '/jobs']);
    assert_equals(9, $r66iDeleted['incidents'] ?? null, 'R66 retention: the daily cleanup deletes incidents older than 90 days in every store');
    assert_equals($r66iTotal - 9, (int)$r66iDb->query('SELECT COUNT(*) FROM operational_incidents')->fetchColumn(), 'R66 retention: recent incidents are kept');
    $r66iCodes = $r66iDb->query('SELECT code FROM operational_alert_state ORDER BY code')->fetchAll(PDO::FETCH_COLUMN);
    assert_equals(['sending.old', 'storefront.js_error'], $r66iCodes, 'R66 retention: an idle old alert state is deleted; a recent one and one being sent stay');
    assert_equals(0, IncidentMonitor::purge(time(), 90), 'R66 retention: a second purge has nothing left to delete');
} finally {
    JsonHttpClient::setFixtureTransport(null);
    if ($r66iOldHost === null) unset($_SERVER['HTTP_HOST']); else $_SERVER['HTTP_HOST'] = $r66iOldHost;
    Db::init($r66iPreviousDb, 'sqlite');
    StoreContext::activate($r66iPreviousStore);
    $r66iLoggerConfig->setValue(null, $r66iOld[0]);
    $r66iMonitorConfig->setValue(null, $r66iOld[1]);
    $r66iSecurityConfig->setValue(null, $r66iOld[2]);
    $r66iRateDb->setValue(null, $r66iOld[3]);
    $r66iMailAdapter->setValue(null, $r66iOld[4]);
    $r66iJobsDir->setValue(null, $r66iOld[5]);
    putenv($r66iOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r66iOldFrom);
    $r66iState = $r66iInsert = null;
    $r66iDb = null;
    $r66iPreviousDb = null;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r66iRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r66iFile) {
        $r66iFile->isDir() ? rmdir($r66iFile->getPathname()) : unlink($r66iFile->getPathname());
    }
    rmdir($r66iRoot);
}

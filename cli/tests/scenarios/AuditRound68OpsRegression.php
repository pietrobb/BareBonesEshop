<?php

// Review round 27 (R68, high H2): a shop on hosting without a shell (operations.web_worker) had no backup and no GDPR
// retention (only cli/backup.php and cli/gdpr-gc.php --apply from cron), and doctor stayed green on "backup configuration
// enabled". The worker now queues both once a day, with cron or the web worker; doctor checks the age of the newest backup
// (and the MySQL dump client) and fails on a retention that never ran; the dashboard asks for no cron line it does not need.
echo "\n--- R68 ops: daily backup and GDPR retention from the worker ---\n";
$r68oRoot = test_fixture_path('r68-ops');
mkdir($r68oRoot . '/jobs', 0700, true);
$r68oApp = dirname(TEST_CLI_DIR);
$r68oPreviousDb = Db::get();
$r68oPreviousDriver = Db::driver();
$r68oPreviousStore = StoreContext::current();
$r68oJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r68oMonitorConfig = new ReflectionProperty(IncidentMonitor::class, 'config');
[$r68oOldJobs, $r68oOldMonitor] = [$r68oJobsDir->getValue(), $r68oMonitorConfig->getValue()];
// Its own freshly migrated database: the jobs below back it up and apply the GDPR retention to it.
$r68oDb = new ShopPDO('sqlite:' . $r68oRoot . '/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$r68oDb->exec('PRAGMA journal_mode = WAL');
Db::init($r68oDb, 'sqlite');
(new Migrator($r68oDb, $r68oApp . '/migrations', $r68oRoot . '/migrate.lock'))->apply();
// A shop installed a while ago (a shop installed in the last day gets a warning until the worker's first run, below).
$r68oDb->exec("UPDATE schema_migrations SET applied_at = '2026-01-01 00:00:00'");
Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir($r68oRoot . '/jobs');
$r68oStorage = $r68oRoot . '/backups';
$r68oCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r68oRoot . '/shop.sqlite', 'jobs_dir' => $r68oRoot . '/jobs', 'backup_storage_dir' => $r68oStorage,
    'structured_log_file' => $r68oRoot . '/application.jsonl', 'operations' => ['web_worker' => true, 'worker_cron' => '']];
$r68oMonitorConfig->setValue(null, $r68oCfg);
$r68oBackupCfg = ['enabled' => true, 'storage_dir' => $r68oStorage, 'auto_gc_on_backup' => false, 'compression' => false, 'files' => [],
    'log_file' => $r68oRoot . '/logs/backup.log', 'recovery_dir' => $r68oRoot . '/restore-recovery'];
$r68oRunning = $r68oRoot . '/jobs/scheduled-backup.running'; // ScheduledMaintenance::RUNNING_FILE
$r68oOptions = static fn(int $now, array $cfg = []): array => ['root' => $r68oApp, 'config' => $cfg + $r68oCfg, 'backup_config' => $r68oBackupCfg,
    'running_file' => $r68oRunning, 'now' => $now];
$r68oQueued = static fn(string $type): int => count(array_filter(JobQueue::fileJobs(static fn(array $job): bool => ($job['type'] ?? '') === $type),
    static fn(array $entry): bool => $entry['state'] === 'pending'));
$r68oIncidents = static fn(string $code): int => (int)$r68oDb->query('SELECT COUNT(*) FROM operational_incidents WHERE code = ' . $r68oDb->quote($code))->fetchColumn();
$r68oFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R68 ops {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
try {
    // 1. The worker queues the day's backup once (the retention follows it), with cron or the web worker alike.
    try {
        $r68oNow = time();
        $r68oMarker = $r68oRoot . '/jobs/scheduled-maintenance.last';
        $r68oFirst = ScheduledMaintenance::enqueueIfDue($r68oMarker, $r68oCfg, $r68oNow);
        $r68oAgain = ScheduledMaintenance::enqueueIfDue($r68oMarker, $r68oCfg, $r68oNow + 3600);
        $r68oBackups = $r68oQueued(ScheduledMaintenance::BACKUP_JOB);
        unlink($r68oMarker);
        $r68oOwnBackups = ScheduledMaintenance::enqueueIfDue($r68oMarker, ['operations' => ['scheduled_backup' => false]] + $r68oCfg, $r68oNow);
        unlink($r68oMarker);
        $r68oNeither = ScheduledMaintenance::enqueueIfDue($r68oMarker, ['operations' => ['scheduled_backup' => false, 'scheduled_gdpr_retention' => false]], $r68oNow);
        $r68oWorker = (string)file_get_contents($r68oApp . '/cli/worker.php');
        assert_equals([true, false, 1, true, 1, false, true, true], [$r68oFirst, $r68oAgain, $r68oBackups, $r68oOwnBackups, $r68oQueued(ScheduledMaintenance::RETENTION_JOB), $r68oNeither,
            str_contains($r68oWorker, "ScheduledMaintenance::enqueueIfDue(WorkerJobs::workerJobsDir(\$cfg) . '/scheduled-maintenance.last', \$cfg)"),
            str_contains($r68oWorker, 'ScheduledMaintenance::BACKUP_JOB => ') && str_contains($r68oWorker, 'ScheduledMaintenance::RETENTION_JOB => ')],
            'R68 schedule: every worker run (cron or the web worker) queues the backup once a day; a shop making its own backups gets the retention run alone');
        JobQueue::discardPending(JobQueue::pendingFileNames() ?? []);
    } catch (Throwable $e) { $r68oFail('schedule', $e); }

    // 2. The backup job: made (then the retention queued), not repeated the same day, and a run the web server's time
    //    limit stopped half-way is reported instead of dying the same way again.
    try {
        $r68oNow = time();
        $r68oCreated = ScheduledMaintenance::handleBackupJob([], ['id' => 'r68-backup'], $r68oOptions($r68oNow));
        $r68oNewest = BackupService::newestBackupTime($r68oCfg, $r68oApp);
        $r68oRetentionQueued = $r68oQueued(ScheduledMaintenance::RETENTION_JOB);
        $r68oFresh = ScheduledMaintenance::handleBackupJob([], ['id' => 'r68-backup-2'], $r68oOptions($r68oNow + 3600));
        assert_true($r68oCreated === 'created' && $r68oNewest !== null && abs($r68oNewest - $r68oNow) < 120 && $r68oRetentionQueued === 1 && $r68oFresh === 'fresh' && !is_file($r68oRunning),
            'R68 backup: the worker\'s job makes the day\'s backup and queues the retention run; a backup made that day (the shop\'s own cron) is not repeated ('
            . json_encode([$r68oCreated, $r68oNewest, $r68oRetentionQueued, $r68oFresh]) . ')');
        file_put_contents($r68oRunning, json_encode(['started_at' => $r68oNow, 'web' => true]));
        $r68oLater = $r68oNow + ScheduledMaintenance::FRESH_SECONDS + 600;
        $r68oStopped = ScheduledMaintenance::handleBackupJob([], ['id' => 'r68-backup-3'], $r68oOptions($r68oLater));
        assert_equals(['interrupted', 1, false], [$r68oStopped, $r68oIncidents('backup.scheduled_time_limit'), is_file($r68oRunning)],
            'R68 backup: a backup the web worker\'s time limit stopped is a critical incident (backup.scheduled_time_limit), not retried into the same limit');
        assert_equals('created', ScheduledMaintenance::handleBackupJob([], ['id' => 'r68-backup-4'], $r68oOptions($r68oLater)), 'R68 backup: the next day\'s run makes a backup again');
        // MySQL: the dump client is required (hosting without a shell often has none): named, not silently passed.
        $r68oEmptyPath = $r68oRoot . '/no-bin';
        mkdir($r68oEmptyPath);
        assert_true(BackupService::mysqlDumpProblem(['db_driver' => 'sqlite']) === null
            && str_contains((string)BackupService::mysqlDumpProblem(['db_driver' => 'mysql'], $r68oEmptyPath), 'not installed')
            && str_contains((string)BackupService::mysqlDumpProblem(['db_driver' => 'mysql', 'update_mysql_dump_binary' => $r68oEmptyPath . '/mysqldump']), 'not an executable'),
            'R68 backup: a MySQL shop without the dump client is told so');
        JobQueue::discardPending(JobQueue::pendingFileNames() ?? []);
    } catch (Throwable $e) { $r68oFail('backup job', $e); }

    // 3. The retention job applies config/data-retention.json, only after a backup of the last 26 hours (as
    //    cli/gdpr-gc.php --apply takes one first), or with operations.gdpr_retention_external_backup.
    try {
        $r68oDb->exec('DELETE FROM data_retention_runs');
        $r68oDb->exec("INSERT INTO password_reset_tokens (customer_id, token, expires_at) VALUES (968, 'r68-expired-token', '2020-01-01 00:00:00')");
        $r68oToken = static fn(): int => (int)$r68oDb->query("SELECT COUNT(*) FROM password_reset_tokens WHERE token = 'r68-expired-token'")->fetchColumn();
        $r68oNow = time();
        $r68oNoBackup = ScheduledMaintenance::handleRetentionJob([], [], $r68oOptions($r68oNow, ['backup_storage_dir' => $r68oRoot . '/no-backups']));
        assert_equals(['no_backup', 1, 1, null], [$r68oNoBackup, $r68oToken(), $r68oIncidents('gdpr.retention_no_backup'), ScheduledMaintenance::lastRetentionRun($r68oDb)],
            'R68 retention: without a recent backup no personal data is deleted, and the refusal is an incident');
        $r68oApplied = ScheduledMaintenance::handleRetentionJob([], [], $r68oOptions($r68oNow));
        $r68oLast = ScheduledMaintenance::lastRetentionRun($r68oDb);
        assert_true($r68oApplied === 'applied' && $r68oToken() === 0 && $r68oLast !== null && abs($r68oLast - $r68oNow) < 120
            && ScheduledMaintenance::handleRetentionJob([], [], $r68oOptions($r68oNow + 3600)) === 'fresh',
            'R68 retention: after the day\'s backup the worker applies the retention policies (an expired reset token is gone), once a day ('
            . json_encode([$r68oApplied, $r68oToken(), $r68oLast]) . ')');
        $r68oDb->exec('DELETE FROM data_retention_runs');
        // R73 (R71 #18 remainder): the run's log names every policy's count (was: email_log, password_reset_tokens and
        // cookie_consent_old logged as [REDACTED], Logger::redact took the policy names for secret or personal keys).
        $r68oLogConfig = new ReflectionProperty(Logger::class, 'config');
        $r68oOldLog = $r68oLogConfig->getValue();
        $r68oLogConfig->setValue(null, ['structured_log_file' => $r68oRoot . '/retention.jsonl']);
        try {
            assert_equals('applied', ScheduledMaintenance::handleRetentionJob([], [], $r68oOptions($r68oNow, ['backup_storage_dir' => $r68oRoot . '/no-backups',
                'operations' => ['gdpr_retention_external_backup' => true]])), 'R68 retention: a shop whose own backup covers it (gdpr_retention_external_backup) gets the retention without one of the shop\'s');
        } finally {
            $r68oLogConfig->setValue(null, $r68oOldLog);
        }
        $r68oApplied = array_values(array_filter(array_map(static fn(string $line): mixed => json_decode($line, true), file($r68oRoot . '/retention.jsonl') ?: []),
            static fn(mixed $entry): bool => is_array($entry) && ($entry['event'] ?? '') === 'gdpr.retention_applied'))[0] ?? [];
        $r68oCounts = array_column((array)($r68oApplied['context']['affected'] ?? []), 'count', 'policy');
        $r68oPolicies = array_keys((array)(json_decode((string)file_get_contents($r68oApp . '/config/data-retention.json'), true)['policies'] ?? []));
        assert_true($r68oPolicies !== [] && array_keys($r68oCounts) === $r68oPolicies && array_filter($r68oCounts, static fn(mixed $count): bool => !is_int($count)) === [],
            'R73 retention: the log names the count of every policy, email_log, password_reset_tokens and cookie_consent_old too (was: [REDACTED]) ('
            . json_encode($r68oApplied['context']['affected'] ?? null) . ')');
    } catch (Throwable $e) { $r68oFail('retention job', $e); }

    // 4. doctor: the newest backup's age (was: "configuration enabled" passed with no backup at all), the dump client on
    //    MySQL, the retention failing when it never ran; no cron line advised when page requests run the worker.
    try {
        $r68oNewest = (int)BackupService::newestBackupTime($r68oCfg, $r68oApp);
        $r68oNone = ScheduledMaintenance::backupCheck(['backup_storage_dir' => $r68oRoot . '/no-backups'] + $r68oCfg, $r68oApp);
        $r68oStatus = static fn(int $at): string => ScheduledMaintenance::backupCheck($r68oCfg, $r68oApp, $at)[0];
        assert_equals(['fail', 'pass', 'warn', 'fail', 'fail'], [$r68oNone[0], $r68oStatus($r68oNewest + 3600), $r68oStatus($r68oNewest + 30 * 3600), $r68oStatus($r68oNewest + 80 * 3600),
            ScheduledMaintenance::backupCheck(['db_driver' => 'mysql', 'update_mysql_dump_binary' => $r68oRoot . '/no-bin/mysqldump'] + $r68oCfg, $r68oApp)[0]],
            'R68 doctor: no backup or one older than 72 h fails, older than 26 h warns, a MySQL shop without the dump client fails');
        $r68oFreshDb = new PDO('sqlite::memory:');
        $r68oFreshDb->exec('CREATE TABLE schema_migrations (name TEXT, applied_at TEXT)');
        $r68oFreshDb->exec('CREATE TABLE data_retention_runs (run_at TEXT, mode TEXT)');
        $r68oFreshDb->prepare('INSERT INTO schema_migrations VALUES (?, ?)')->execute(['baseline', gmdate('Y-m-d H:i:s', time() - 3600)]);
        assert_equals(['warn', 'warn'], [ScheduledMaintenance::backupCheck(['backup_storage_dir' => $r68oRoot . '/no-backups'] + $r68oCfg, $r68oApp, null, $r68oFreshDb)[0],
            ScheduledMaintenance::retentionCheck($r68oFreshDb, $r68oCfg)[0]], 'R68 doctor: a shop installed an hour ago warns until the worker\'s first backup and retention run');
        assert_true(str_contains($r68oNone[2], 'no cron line is needed') && !str_contains($r68oNone[2], 'cron "'),
            'R68 doctor: with operations.web_worker the advice is the worker, not a cron line (' . $r68oNone[2] . ')');
        $r68oDb->exec('DELETE FROM data_retention_runs');
        $r68oNever = ScheduledMaintenance::retentionCheck($r68oDb, $r68oCfg);
        $r68oDb->prepare("INSERT INTO data_retention_runs (run_at, mode, policy_key, affected_rows) VALUES (?, 'apply', 'r68', 0)")->execute([gmdate('Y-m-d H:i:s', $r68oNow)]);
        assert_equals(['fail', 'pass', 'warn', 'fail'], [$r68oNever[0], ScheduledMaintenance::retentionCheck($r68oDb, $r68oCfg, $r68oNow + 3600)[0],
            ScheduledMaintenance::retentionCheck($r68oDb, $r68oCfg, $r68oNow + 3 * 86400)[0], ScheduledMaintenance::retentionCheck($r68oDb, $r68oCfg, $r68oNow + 9 * 86400)[0]],
            'R68 doctor: a GDPR retention never applied, or not for 8 days, fails (was: a warning); 2 days late warns');
        $r68oDb->exec('DELETE FROM data_retention_runs');
        $r68oChecks = [];
        $r68oDoctorCfg = array_replace(Security::config(), ['backup_storage_dir' => $r68oRoot . '/no-backups', 'operations' => ['web_worker' => true, 'worker_cron' => '']]);
        foreach (Setup::doctor($r68oDoctorCfg, $r68oApp, $r68oDb)['checks'] as $r68oCheck) $r68oChecks[$r68oCheck['name']] = $r68oCheck;
        assert_equals([['fail', 'No backup has been made yet.'], 'fail', true], [[$r68oChecks['operations.backup']['status'] ?? null, $r68oChecks['operations.backup']['message'] ?? null],
            $r68oChecks['operations.gdpr_retention_gc']['status'] ?? null, !str_contains((string)($r68oChecks['operations.gdpr_retention_gc']['action'] ?? ''), 'cron "')],
            'R68 doctor: a shop without a backup is no longer green, and its retention check fails without advising a cron line');
    } catch (Throwable $e) { $r68oFail('doctor', $e); }

    // 5. The dashboard: with operations.web_worker the worker row says page requests run it (was: "not set
    //    (operations.worker_cron in config.php)", a cron line a merchant without a shell cannot add).
    try {
        if (!function_exists('adminCodeLabel')) require_once $r68oApp . '/src/Entrypoints/Admin/Shared.php';
        if (!function_exists('pageDashboard')) require_once $r68oApp . '/src/Entrypoints/Admin/Dashboard.php';
        $r68oOps = OperationalDashboard::summary('default');
        assert_true(($r68oOps['incident_monitor']['web_worker'] ?? null) === true && $r68oOps['incident_monitor']['worker_cron'] === '', 'R68 dashboard: the monitoring summary says page requests run the worker');
        ob_start();
        try { dashboardHealth($r68oOps, 0); } finally { $r68oHtml = (string)ob_get_clean(); }
        assert_true(str_contains($r68oHtml, esc(I18n::t('admin.ops.worker_web'))) && !str_contains($r68oHtml, 'operations.worker_cron in config.php')
            && !str_contains($r68oHtml, 'operations.monitor_cron in config.php'),
            'R68 dashboard: with the web worker no cron line is asked for (' . Str::clip(strip_tags($r68oHtml), 400) . ')');
    } catch (Throwable $e) { $r68oFail('dashboard', $e); }
} finally {
    $r68oMonitorConfig->setValue(null, $r68oOldMonitor);
    $r68oJobsDir->setValue(null, $r68oOldJobs);
    BackupService::reset();
    Db::init($r68oPreviousDb, $r68oPreviousDriver);
    StoreContext::activate($r68oPreviousStore);
    $r68oDb = null;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r68oRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r68oFile) {
        $r68oFile->isDir() && !$r68oFile->isLink() ? @rmdir($r68oFile->getPathname()) : @unlink($r68oFile->getPathname());
    }
    @rmdir($r68oRoot);
}

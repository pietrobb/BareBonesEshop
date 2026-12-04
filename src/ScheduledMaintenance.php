<?php
declare(strict_types=1);

/**
 * R68 (review round 27, high H2): the daily backup and the daily GDPR retention for a shop whose worker runs from cron OR
 * from page requests (operations.web_worker). Was: only `cli/backup.php` and `cli/gdpr-gc.php --apply` from cron, so a shop
 * on hosting without a shell had no backup and kept personal data past its retention, while doctor passed on the backup
 * configuration alone. The worker queues SCHEDULE_JOB once a day; its backup then queues the retention run, which applies
 * config/data-retention.json only after a backup of the last BACKUP_WARN_AGE (as cli/gdpr-gc.php --apply takes one first).
 * A backup or retention run already made that day (a cron line of the shop's own) is not repeated.
 */
final class ScheduledMaintenance
{
    public const BACKUP_JOB = 'scheduled_backup';
    public const RETENTION_JOB = 'gdpr_retention';
    public const INTERVAL = 86400;
    /** A backup or retention run this recent (the shop's own cron line, a manual one) is not made again. */
    public const FRESH_SECONDS = 72000;
    /** doctor: a backup older than this warns, older than BACKUP_FAIL_AGE (or none) fails; the retention needs one this recent. */
    public const BACKUP_WARN_AGE = 93600;
    public const BACKUP_FAIL_AGE = 259200;
    /** doctor: the retention applied longer ago than this warns, longer than RETENTION_FAIL_AGE (or never) fails. */
    public const RETENTION_WARN_AGE = 180000;
    public const RETENTION_FAIL_AGE = 691200;
    /** File (in jobs_dir) that marks a scheduled backup in progress; left behind, the process making it was stopped. */
    public const RUNNING_FILE = 'scheduled-backup.running';

    /** operations.scheduled_backup / operations.scheduled_gdpr_retention (default on): false when the shop runs them itself. */
    public static function enabled(array $cfg, string $what): bool
    {
        return ($cfg['operations']['scheduled_' . $what] ?? true) !== false;
    }

    /**
     * Queues the day's backup job (it queues the retention run when done), or the retention run alone when the shop makes
     * its own backups. The marker is claimed under an exclusive lock, so concurrent workers queue it once.
     */
    public static function enqueueIfDue(string $markerFile, array $cfg, ?int $now = null): bool
    {
        $now ??= time();
        $backup = self::enabled($cfg, 'backup');
        if (!$backup && !self::enabled($cfg, 'gdpr_retention')) return false;
        $dir = dirname($markerFile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('ScheduledMaintenance: cannot create marker directory');
        $handle = fopen($markerFile, 'c+');
        if ($handle === false) throw new RuntimeException('ScheduledMaintenance: cannot open marker file');
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
            $last = (int)trim((string)stream_get_contents($handle));
            if ($last > 0 && $now - $last < self::INTERVAL) return false;
            JobQueue::push($backup ? self::BACKUP_JOB : self::RETENTION_JOB, [], 8);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string)$now);
            fflush($handle);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The worker's daily backup (label "scheduled", rotated by the retention GC of config/backup.json). One long step
     * (VACUUM INTO, mysqldump) that cannot heartbeat: the web worker restarts its time limit first (WebWorker::TIME_LIMIT).
     * A run that was stopped half-way (the web server's time limit, a kill) leaves RUNNING_FILE: the next attempt reports
     * it as an incident instead of dying the same way again. $options (tests): backup_config, root, running_file, now.
     * @return string created|fresh|disabled|busy|interrupted|unavailable|failed
     */
    public static function handleBackupJob(array $payload = [], array $job = [], array $options = []): string
    {
        $root = (string)($options['root'] ?? dirname(__DIR__));
        $cfg = (array)($options['config'] ?? require AppConfig::path($root));
        $now = (int)($options['now'] ?? time());
        $running = (string)($options['running_file'] ?? WorkerJobs::workerJobsDir($cfg) . '/' . self::RUNNING_FILE);
        $outcome = self::backup($cfg, $root, $running, $now, $options['backup_config'] ?? null);
        if ($outcome === 'busy') {
            // Another process is making (or restoring) a backup: looked at again in 10 minutes, the retention after it.
            JobQueue::pushDelayed(self::BACKUP_JOB, [], 600, 8);
        } elseif (self::enabled($cfg, 'gdpr_retention')) {
            // The retention run follows the backup (or the refusal to make one: it then checks for a recent one itself).
            JobQueue::push(self::RETENTION_JOB, [], 8);
        }
        return $outcome;
    }

    private static function backup(array $cfg, string $root, string $running, int $now, ?array $backupConfig): string
    {
        BackupService::init(Db::get(), $backupConfig, $root);
        if (!BackupService::isEnabled()) {
            Logger::warning('backup.scheduled_disabled');
            return 'disabled';
        }
        $newest = BackupService::latestRestorePoint();
        if ($newest !== null && $now - BackupService::rowTime($newest) < self::FRESH_SECONDS) return 'fresh';
        if (BackupService::busy()) return 'busy'; // a backup or restore is running in another process right now
        if (is_file($running)) {
            $stopped = json_decode((string)@file_get_contents($running), true);
            @unlink($running);
            $web = is_array($stopped) && !empty($stopped['web']);
            // Not made again now: in the web worker it would hit the same time limit. Tomorrow's run tries again.
            IncidentMonitor::report($web ? 'backup.scheduled_time_limit' : 'backup.scheduled_interrupted', 'backup', 'critical');
            Logger::error($web ? 'backup.scheduled_time_limit' : 'backup.scheduled_interrupted', ['started_at' => is_array($stopped) ? (int)($stopped['started_at'] ?? 0) : 0,
                'hint' => $web ? 'The backup did not finish within the web worker\'s time limit (' . WebWorker::TIME_LIMIT . ' s): run php cli/backup.php from a cron job or the hosting panel\'s scheduler, or ask the host for a longer max_execution_time.' : 'The process making the backup was stopped.']);
            return 'interrupted';
        }
        $dumpProblem = BackupService::mysqlDumpProblem($cfg);
        if ($dumpProblem !== null && $backupConfig === null) {
            IncidentMonitor::report('backup.mysql_dump_unavailable', 'backup', 'critical');
            Logger::error('backup.mysql_dump_unavailable', ['reason' => $dumpProblem]);
            return 'unavailable';
        }
        $web = defined('BBE_WEB_WORKER') && PHP_SAPI !== 'cli';
        if (!is_dir(dirname($running))) @mkdir(dirname($running), 0750, true);
        @file_put_contents($running, json_encode(['started_at' => $now, 'web' => $web, 'pid' => getmypid()]), LOCK_EX);
        JobQueue::heartbeat(true); // a fresh lease for the one long step
        if (function_exists('set_time_limit')) @set_time_limit(WebWorker::TIME_LIMIT); // restarts the count for the backup itself
        try {
            $meta = BackupService::create(['label' => 'scheduled', 'trigger' => 'auto']);
            Logger::info('backup.scheduled_created', ['remote_path' => (string)$meta['remote_path'], 'size_bytes' => (int)$meta['size_bytes']]);
            $outcome = 'created';
        } catch (Throwable $e) {
            Logger::exception('backup.scheduled_failed', $e);
            IncidentMonitor::report('backup.scheduled_failed', 'backup', 'critical', ['exception' => $e]);
            $outcome = 'failed';
        } finally {
            @unlink($running);
        }
        JobQueue::heartbeat(true);
        return $outcome;
    }

    /**
     * The daily GDPR retention (config/data-retention.json, as `cli/gdpr-gc.php --apply`): after a backup of the last
     * BACKUP_WARN_AGE, or with operations.gdpr_retention_external_backup (the shop's own backup, --skip-backup). One policy
     * at a time with a heartbeat between them. $options (tests): root, config, now.
     * @return string applied|fresh|no_backup|invalid|failed
     */
    public static function handleRetentionJob(array $payload = [], array $job = [], array $options = []): string
    {
        $root = (string)($options['root'] ?? dirname(__DIR__));
        $cfg = (array)($options['config'] ?? require AppConfig::path($root));
        $now = (int)($options['now'] ?? time());
        if (!self::enabled($cfg, 'gdpr_retention')) return 'disabled';
        $db = Db::get();
        $last = self::lastRetentionRun($db);
        if ($last !== null && $now - $last < self::FRESH_SECONDS) return 'fresh';
        $policies = json_decode((string)@file_get_contents($root . '/config/data-retention.json'), true);
        if (!is_array($policies) || !is_array($policies['policies'] ?? null)) {
            IncidentMonitor::report('gdpr.retention_config_invalid', 'gdpr', 'critical');
            return 'invalid';
        }
        $backup = BackupService::newestBackupTime($cfg, $root);
        if (($cfg['operations']['gdpr_retention_external_backup'] ?? false) !== true && ($backup === null || $now - $backup > self::BACKUP_WARN_AGE)) {
            // As cli/gdpr-gc.php --apply: personal data is deleted only with a backup to go back to.
            IncidentMonitor::report('gdpr.retention_no_backup', 'gdpr', 'error');
            Logger::warning('gdpr.retention_no_backup', ['newest_backup' => $backup]);
            return 'no_backup';
        }
        if (function_exists('set_time_limit')) @set_time_limit(WebWorker::TIME_LIMIT);
        $affected = [];
        $failed = 0;
        foreach ($policies['policies'] as $key => $policy) {
            JobQueue::heartbeat();
            try {
                $affected[(string)$key] = (int)GdprService::applyRetention((string)$key, (array)$policy, 'apply')['affected'];
            } catch (JobLeaseLost $e) {
                throw $e;
            } catch (Throwable $e) {
                $failed++;
                Logger::exception('gdpr.retention_policy_failed', $e, ['policy' => (string)$key]);
            }
        }
        // R73 (R71 #18 remainder): a policy name is not a log key, Logger::redact masks keys like "email_log" or
        // "password_reset_tokens" (was: those counts logged as [REDACTED]); one {policy, count} row per policy.
        $rows = array_map(static fn(int|string $policy, int $count): array => ['policy' => (string)$policy, 'count' => $count], array_keys($affected), $affected);
        Logger::info('gdpr.retention_applied', ['affected' => $rows, 'failed' => $failed]);
        if ($failed > 0) IncidentMonitor::report('gdpr.retention_failed', 'gdpr', 'error', ['count' => $failed]);
        return $failed > 0 ? 'failed' : 'applied';
    }

    /** When `cli/gdpr-gc.php --apply` (or the worker's run) last applied a policy (Unix time); null when never. */
    public static function lastRetentionRun(PDO $db): ?int
    {
        $last = $db->query("SELECT MAX(run_at) FROM data_retention_runs WHERE mode = 'apply'")->fetchColumn();
        if (!is_string($last) || $last === '') return null;
        $time = strtotime($last . ' UTC');
        return $time === false ? null : $time;
    }

    /**
     * doctor's operations.backup: backups switched on, possible here (the MySQL dump client), and the newest one recent.
     * Was: passed on "configuration enabled" alone.
     * @return array{0: string, 1: string, 2: string, 3?: array{key: string, vars?: array<string, int|string>}} status, message, action, translated detail
     */
    public static function backupCheck(array $config, string $root, ?int $now = null, ?PDO $db = null): array
    {
        $now ??= time();
        $backup = is_file($root . '/config/backup.json') ? json_decode((string)file_get_contents($root . '/config/backup.json'), true) : null;
        if (!is_array($backup) || empty($backup['enabled'])) return ['fail', 'Backup configuration missing or disabled.', 'Enable config/backup.json and run a restore probe.', ['key' => 'admin.doctor_detail.backup_disabled']];
        $how = self::scheduledBy($config, 'backup');
        $dumpProblem = BackupService::mysqlDumpProblem($config);
        if ($dumpProblem !== null) {
            return ['fail', $dumpProblem . ': no backup of the MySQL database can be made here.', 'Ask the host to install the MySQL client tools (mysqldump or mariadb-dump) for PHP, or set update_mysql_dump_binary to its path;'
                . ' otherwise back the database up with the hosting panel every day and set operations.scheduled_backup to false and operations.gdpr_retention_external_backup to true.'];
        }
        try {
            $newest = BackupService::newestBackupTime($config, $root);
        } catch (Throwable $e) {
            return ['fail', 'The backup storage cannot be read: ' . $e->getMessage(), 'Check backup_storage_dir in config.php (a private directory the PHP user can read and write).'];
        }
        $action = $how . ' Check the operations incidents (backup.*) and the backup log; php cli/backup.php makes one at once.';
        if ($newest === null) {
            // A shop installed in the last day gets its first backup with the worker's next run: a warning until then.
            $installed = self::installedAt($db);
            return $installed !== null && $now - $installed < self::BACKUP_WARN_AGE
                ? ['warn', 'No backup has been made yet (the shop was installed ' . intdiv(max(0, $now - $installed), 3600) . ' h ago): the worker makes the first one on its next run.', $action, ['key' => 'admin.doctor_detail.backup_first']]
                : ['fail', 'No backup has been made yet.', $action, ['key' => 'admin.doctor_detail.backup_none']];
        }
        $age = $now - $newest;
        $when = gmdate('Y-m-d H:i', $newest) . ' UTC (' . intdiv(max(0, $age), 3600) . ' h ago)';
        $stale = ['key' => 'admin.doctor_detail.backup_stale', 'vars' => ['hours' => intdiv(max(0, $age), 3600)]];
        if ($age > self::BACKUP_FAIL_AGE) return ['fail', "The newest backup is from {$when}: none for more than " . intdiv(self::BACKUP_FAIL_AGE, 3600) . ' hours.', $action, $stale];
        if ($age > self::BACKUP_WARN_AGE) return ['warn', "The newest backup is from {$when}: the daily backup did not run.", $action, $stale];
        return ['pass', "Backups enabled; the newest is from {$when}.", ''];
    }

    /**
     * doctor's operations.gdpr_retention_gc: fails when the retention was never applied or not for RETENTION_FAIL_AGE (was:
     * a warning, and its advice was a cron line a shop without a shell cannot add).
     * @return array{0: string, 1: string, 2: string} status, message, action
     */
    public static function retentionCheck(PDO $db, array $config, ?int $now = null): array
    {
        $now ??= time();
        $last = self::lastRetentionRun($db);
        $age = $last === null ? null : $now - $last;
        $when = $last === null ? '' : gmdate('Y-m-d H:i', $last) . ' UTC';
        $action = self::scheduledBy($config, 'gdpr_retention') . ' It applies config/data-retention.json after a backup of the last ' . intdiv(self::BACKUP_WARN_AGE, 3600)
            . ' hours (or with operations.gdpr_retention_external_backup = true when your own backup covers it); check the operations incidents (gdpr.retention_*).';
        if ($age === null) {
            $installed = self::installedAt($db);
            return $installed !== null && $now - $installed < self::RETENTION_WARN_AGE
                ? ['warn', 'GDPR retention GC has not been applied yet (the shop was installed ' . intdiv(max(0, $now - $installed), 3600) . ' h ago): the worker applies it after the first backup.', $action]
                : ['fail', 'GDPR retention GC has never been applied: personal data outlives its retention period.', $action];
        }
        if ($age > self::RETENTION_FAIL_AGE) return ['fail', "GDPR retention GC last applied {$when}, more than " . intdiv(self::RETENTION_FAIL_AGE, 86400) . ' days ago: personal data outlives its retention period.', $action];
        if ($age > self::RETENTION_WARN_AGE) return ['warn', "GDPR retention GC last applied {$when}: the daily run did not run since.", $action];
        return ['pass', "GDPR retention GC last applied {$when}.", ''];
    }

    /** When the shop was installed (its first migration, Unix time); null when unknown. */
    private static function installedAt(?PDO $db): ?int
    {
        if ($db === null) return null;
        try {
            $first = $db->query('SELECT MIN(applied_at) FROM schema_migrations')->fetchColumn();
        } catch (Throwable $e) {
            Logger::exception('doctor.installed_at_unknown', $e);
            return null;
        }
        $time = is_string($first) && $first !== '' ? strtotime($first . ' UTC') : false;
        return $time === false ? null : $time;
    }

    /** Who runs the daily job, as the doctor's advice says it: no cron line for a shop whose page requests run the worker. */
    private static function scheduledBy(array $config, string $what): string
    {
        $script = $what === 'backup' ? 'php cli/backup.php' : 'php cli/gdpr-gc.php --apply';
        if (!self::enabled($config, $what)) return "operations.scheduled_{$what} is off: run \"{$script}\" daily from your own scheduler (or switch it back on).";
        if (WebWorker::enabled($config)) return 'Page requests run the worker (operations.web_worker), which runs it once a day: no cron line is needed.';
        return 'The worker (cli/worker.php from cron, operations.worker_cron) runs it once a day: check that the worker runs.';
    }
}

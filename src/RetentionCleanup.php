<?php
/**
 * Daily housekeeping of bookkeeping tables that otherwise grow without bound:
 * processed webhook events, replayable API responses, delivered outbox events (with their
 * delivery attempts), completed queue jobs (database rows, Redis index entries, job files),
 * CSP violation reports (7 days) and failed (dead-lettered) jobs after `failed_jobs_days` (90), long
 * enough for the operator to inspect and retry them. Dead outbox events stay for the operator.
 */
final class RetentionCleanup
{
    public const INTERVAL_SECONDS = 86400;

    /**
     * Queue one `cleanup` job when the last one was queued more than a day ago. The marker is
     * claimed under an exclusive lock, so concurrent workers queue it once.
     */
    public static function enqueueIfDue(string $markerFile, ?int $now = null): bool
    {
        $now ??= time();
        $dir = dirname($markerFile);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('RetentionCleanup: cannot create marker directory');
        }
        $handle = fopen($markerFile, 'c+');
        if ($handle === false) {
            throw new RuntimeException('RetentionCleanup: cannot open marker file');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return false;
            $last = (int)trim((string)stream_get_contents($handle));
            if ($last > 0 && $now - $last < self::INTERVAL_SECONDS) return false;
            JobQueue::push('cleanup', [], 9);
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

    /** @return array<string,int> deleted rows/files per kind */
    public static function run(array $cfg = [], ?int $now = null): array
    {
        $now ??= time();
        $db = Db::get();
        $cutoff = static fn(int $days): string => gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $deleted = [
            'processed_events' => Idempotency::cleanup((int)($cfg['processed_events_days'] ?? 7)),
            'api_idempotency'  => ApiAuth::cleanupIdempotency((int)($cfg['api_idempotency_days'] ?? 30)),
        ];

        // In batches (Db::writeInBatches): one statement over millions of rows held the SQLite write lock for
        // half a minute and checkouts failed after busy_timeout.
        $outboxCutoff = $cutoff((int)($cfg['outbox_delivered_days'] ?? 30));
        Db::writeInBatches('webhook_deliveries', 'DELETE FROM webhook_deliveries', "event_id IN
            (SELECT id FROM event_outbox WHERE status = 'delivered' AND updated_at < :cutoff)", [':cutoff' => $outboxCutoff]);
        $deleted['event_outbox'] = Db::writeInBatches('event_outbox', 'DELETE FROM event_outbox',
            "status = 'delivered' AND updated_at < :cutoff", [':cutoff' => $outboxCutoff]);
        // Only the counter value matters; the newest row is kept (MySQL/MariaDB restart the counter from the max row).
        $lastSequence = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM event_sequence')->fetchColumn();
        Db::writeInBatches('event_sequence', 'DELETE FROM event_sequence', 'id < :last', [':last' => $lastSequence]);

        $deleted['queue_jobs'] = Db::writeInBatches('queue_jobs', 'DELETE FROM queue_jobs', "state = 'completed' AND completed_at < :cutoff",
            [':cutoff' => $cutoff((int)($cfg['completed_jobs_days'] ?? 7))]);
        $failedDays = max(1, (int)($cfg['failed_jobs_days'] ?? 90));
        $deleted['failed_jobs'] = Db::writeInBatches('queue_jobs', 'DELETE FROM queue_jobs', "state = 'failed' AND updated_at < :cutoff",
            [':cutoff' => $cutoff($failedDays)]);

        // R23: lapsed payment/account links and old confirmation tokens (the table only grew).
        $deleted['checkout_sessions'] = Db::tableExists('checkout_sessions', $db)
            ? CheckoutSession::cleanup((int)($cfg['checkout_confirmation_days'] ?? 90), $now) : 0;
        // R23: back-in-stock requests ran their cleanup only on a restock; a product that never returns kept them.
        $deleted['back_in_stock'] = Db::tableExists('back_in_stock_requests', $db) ? BackInStock::cleanup($now) : 0;

        // CSP reports are purged on ingest too, but a quiet site would otherwise keep old ones forever.
        $deleted['csp_violations'] = Db::tableExists('csp_violations', $db) ? CspReports::purge($db, $now) : 0;
        // R73 (review round 31, low 12): the IBAN an erasure kept on a withdrawal statement, once its order owes nothing.
        $deleted['erased_statement_ibans'] = Db::tableExists('withdrawal_requests', $db) ? GdprService::forgetSettledStatementIbans() : 0;

        // R66: operational incidents and idle alert states (incident_alerts.retention_days, 90) only grew.
        $deleted['incidents'] = Db::tableExists('operational_incidents', $db)
            ? IncidentMonitor::purge($now, isset($cfg['incident_days']) ? (int)$cfg['incident_days'] : null) : 0;

        // R64: post-deploy smoke orders (closed at once) are deleted after a day; one that took money or became business
        // is kept and listed by `php cli/synthetic-orders.php`.
        $deleted['synthetic_orders'] = count(SyntheticCheckout::purge(max(3600, (int)($cfg['synthetic_order_seconds'] ?? 86400)), false, $now)['deleted']);

        // Redis keeps completed jobs outside the database: hashes expire on completion, the index is trimmed here.
        $backend = JobQueue::activeBackend();
        $deleted['redis_jobs'] = $backend instanceof RedisQueue
            ? $backend->trimCompleted((int)($cfg['completed_jobs_days'] ?? 7) * 86400, $now)
                + $backend->trimFailed($failedDays * 86400, $now)
            : 0;

        $deleted['job_files'] = 0;
        foreach (['completed' => (int)($cfg['completed_jobs_days'] ?? 7), 'failed' => $failedDays] as $state => $days) {
            $stateDir = (string)($cfg['jobs_dir'] ?? '') . '/' . $state;
            if (($cfg['jobs_dir'] ?? '') === '' || !is_dir($stateDir)) continue;
            $fileCutoff = $now - $days * 86400;
            foreach (glob(PathPattern::quote($stateDir) . '/*.json') ?: [] as $file) {
                if (filemtime($file) < $fileCutoff && @unlink($file)) $deleted['job_files']++;
            }
        }
        return $deleted;
    }
}

<?php
declare(strict_types=1);

/**
 * R66 (review round 26, medium 10): the operations a merchant without a command line could not run — the staging copy
 * (cli/staging-clone.php and its daily --maintain) and the Packeta pick-up point feed (cli/packeta-pickup-points.php
 * from cron). Admin → Alerts & integrations queues them; the worker (cron or operations.web_worker) runs them and
 * keeps their last outcome in operations.json (OperationsSettings) for the page to show.
 */
final class OperationsTasks
{
    public const STAGING_JOB = 'staging_clone';
    /** Packeta asks for 1–4 refreshes a day. */
    public const PACKETA_INTERVAL = 21600;
    /** Lines of a run's log kept for the admin page. */
    private const LOG_LINES = 40;

    /**
     * Checks the staging request as cli/staging-clone.php would (StagingClone::plan()) and queues the clone. The password
     * is hashed here. A copy already in the target is refreshed.
     * R68 (review round 27, low L6): the hash waits in live's private staging-copies/ directory for the worker, not in the
     * job (jobs/completed/ kept it for a week). R68 (low L3): refused while a clone is queued or running.
     * @return string|null the refusal shown to the admin, or null when queued
     */
    public static function queueStaging(array $input, ?array $live = null, string $root = ''): ?string
    {
        $root = $root !== '' ? $root : dirname(__DIR__);
        $live ??= Security::config();
        // R69 (review round 28, low): the refusals in the admin's language (StagingClone::localized()). Was: English.
        if (isset($live['staging'])) return I18n::t('admin.staging.msg.is_staging');
        $state = self::stagingState();
        if (in_array($state['status'] ?? '', ['queued', 'running'], true)) {
            return $state['status'] === 'running' ? I18n::format('admin.staging.msg.busy_running', ['since' => (string)($state['started_at'] ?? '?')])
                : I18n::format('admin.staging.msg.busy_queued', ['since' => (string)($state['queued_at'] ?? '?')]);
        }
        $text = static fn(string $key): string => trim((string)(is_scalar($input[$key] ?? null) ? $input[$key] : ''));
        $password = (string)(is_string($input['staging_password'] ?? null) ? $input['staging_password'] : '');
        if ($password !== '' && strlen($password) < 12) return I18n::t('admin.staging.msg.password_short');
        $opts = ['target' => $text('staging_target'), 'url' => $text('staging_url'), 'mysql_database' => $text('staging_mysql_database'),
            'retention_days' => (int)($text('staging_retention_days') ?: StagingClone::RETENTION_DAYS)];
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : '';
        try {
            $plan = StagingClone::localized(static fn(): array => StagingClone::plan($root, $live, (array)(require $root . '/config.example.php'),
                $opts + ['refresh' => $opts['target'] !== '' && StagingClone::marker($opts['target']) !== null] + ($hash !== '' ? ['password_hash' => $hash] : [])));
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $opts['target'] = $plan['target'];
        try {
            if ($hash !== '') StagingRegistry::stashPasswordHash($plan['live_private'], $plan['target'], $hash);
        } catch (RuntimeException $e) {
            return I18n::format('admin.staging.msg.password_store_failed', ['error' => $e->getMessage()]);
        }
        JobQueue::push(self::STAGING_JOB, $opts, 3);
        $error = OperationsSettings::save(['staging' => ['target' => $plan['target'], 'url' => $plan['url'], 'mysql_database' => $opts['mysql_database'],
            'retention_days' => $opts['retention_days'], 'status' => 'queued', 'queued_at' => gmdate('c'), 'store_id' => StoreContext::current()->id(),
            'warnings' => $plan['warnings'], 'log' => []]]);
        return $error === null ? null : I18n::format('admin.staging.msg.state_failed', ['error' => $error]);
    }

    /** A queued or running clone whose job is gone for longer than this reads as failed (a backend that cannot list jobs). */
    private const STAGING_STALE_SECONDS = 86400;

    /**
     * The last staging request as the admin page shows it. R68 (review round 27, medium M3): a request whose job is gone
     * (killed by the web worker's time limit until its attempts ran out, or discarded) is recorded as failed; it stayed
     * "queued" for good and nothing could be requested again.
     */
    public static function stagingState(): array
    {
        $state = (array)(OperationsSettings::raw()['staging'] ?? []);
        if (!in_array($state['status'] ?? '', ['queued', 'running'], true)) return $state;
        $open = (string)($state['store_id'] ?? 'default') === StoreContext::current()->id() ? JobQueue::openJobs(self::STAGING_JOB) : null;
        $since = strtotime((string)($state['started_at'] ?? $state['queued_at'] ?? '')) ?: 0;
        if ($open !== null ? $open !== [] : $since > time() - self::STAGING_STALE_SECONDS) return $state;
        $state = array_replace($state, ['status' => 'failed', 'finished_at' => gmdate('c'),
            'error' => I18n::t('admin.staging.msg.job_stale')]);
        OperationsSettings::save(['staging' => $state]);
        return $state;
    }

    /** The worker's 'staging_clone' job: the clone itself, its outcome recorded for the admin page. */
    public static function handleStagingJob(array $payload, array $job = [], ?array $live = null, string $root = ''): void
    {
        $root = $root !== '' ? $root : dirname(__DIR__);
        $live ??= require AppConfig::path($root);
        $lines = [];
        $state = array_replace((array)(OperationsSettings::raw()['staging'] ?? []), ['status' => 'running', 'started_at' => gmdate('c')]);
        OperationsSettings::save(['staging' => $state]);
        $livePrivate = (string)($live['private_runtime_dir'] ?? '');
        $target = (string)($payload['target'] ?? '');
        try {
            // R68 (review round 27, low L6): the new password's hash from live's private directory (a job queued before
            // R68 still carries it).
            $stashed = $livePrivate !== '' && $target !== '' ? StagingRegistry::stashedPasswordHash($livePrivate, $target) : '';
            if ($stashed !== '') $payload['password_hash'] = $stashed;
            $payload['refresh'] = StagingClone::marker($target) !== null;
            $plan = StagingClone::localized(static fn(): array => StagingClone::plan($root, (array)$live, (array)(require $root . '/config.example.php'), $payload));
            JobQueue::heartbeat(true);
            StagingClone::localized(static function () use ($plan, &$lines): void {
                StagingClone::run($plan, static function (string $line) use (&$lines): void {
                    $lines[] = $line;
                    JobQueue::heartbeat();
                });
            });
            $state = array_replace($state, ['status' => 'done', 'finished_at' => gmdate('c'), 'error' => '', 'warnings' => $plan['warnings'],
                'expires_at' => (string)$plan['config']['staging']['expires_at']]);
        } catch (JobLeaseLost $e) {
            throw $e; // another worker runs it now
        } catch (Throwable $e) {
            // Not retried: a half-made copy is refreshed by the next request from the admin, not by a loop of the worker.
            Logger::exception('staging.clone_failed', $e);
            $state = array_replace($state, ['status' => 'failed', 'finished_at' => gmdate('c'), 'error' => Str::clip($e->getMessage(), 500)]);
        }
        if ($livePrivate !== '' && $target !== '') StagingRegistry::dropPasswordHash($livePrivate, $target);
        $state['log'] = array_slice($lines, -self::LOG_LINES);
        OperationsSettings::save(['staging' => $state]);
    }

    /**
     * The daily maintenance of the staging copies (from the cleanup job): live's GDPR erasures applied there, their
     * personal data deleted once expired. R68 (review round 27, medium M3): every copy live recorded (StagingRegistry),
     * made in the admin or on the command line, whatever the last request's status; the admin's last copy from before
     * R68 is recorded first. Was: only the admin's last copy, and only while its last request was 'done'.
     * @param null|callable(string): int $probe HTTP status of a URL (tests); null: a real GET (StagingClone::httpStatus())
     * @return list<string>
     */
    public static function maintainStaging(?array $live = null, string $root = '', ?PDO $db = null, ?callable $probe = null): array
    {
        $root = $root !== '' ? $root : dirname(__DIR__);
        $live ??= require AppConfig::path($root);
        $livePrivate = (string)($live['private_runtime_dir'] ?? '');
        if (isset($live['staging']) || $livePrivate === '') return [];
        $state = (array)(OperationsSettings::raw()['staging'] ?? []);
        $legacy = (string)($state['target'] ?? '');
        $adopt = $legacy !== '' && StagingRegistry::find($livePrivate, $legacy) === null && StagingClone::marker($legacy) !== null ? [$legacy] : [];
        if ($adopt === [] && StagingRegistry::all($livePrivate) === []) return [];
        $lines = [];
        $errors = [];
        try {
            $results = StagingClone::localized(static fn(): array => StagingClone::maintainAll($root, $live, $db ?? Db::get(), $adopt,
                $probe ?? static fn(string $url): int => StagingClone::httpStatus($url)));
            foreach ($results as $target => $result) {
                foreach ($result['lines'] as $line) $lines[] = "{$target}: {$line}";
                if ($result['error'] !== '') $errors[] = "{$target}: {$result['error']}";
            }
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
        if ($errors !== []) {
            $failure = new RuntimeException(implode('; ', $errors));
            Logger::exception('staging.maintain_failed', $failure);
            IncidentMonitor::report('staging.maintain_failed', 'operations', 'error', ['exception' => $failure]);
        }
        $state = (array)(OperationsSettings::raw()['staging'] ?? []);
        $state['maintenance_error'] = Str::clip(implode('; ', $errors), 500);
        $state['maintained_at'] = gmdate('c');
        $state['maintenance'] = array_slice($lines, -self::LOG_LINES);
        OperationsSettings::save(['staging' => $state]);
        return $lines;
    }

    /** Countries an active Packeta method is priced for (in any store): its pick-up points are needed there. */
    public static function packetaCountries(PDO $db): array
    {
        if (!Db::tableExists('shipping_methods', $db) || !Db::tableExists('shipping_rates', $db)) return [];
        return array_map('strval', $db->query("SELECT DISTINCT UPPER(r.country) FROM shipping_rates r JOIN shipping_methods m ON m.code = r.method_code AND m.store_id = r.store_id
            WHERE m.carrier = 'packeta' AND m.active = 1 AND r.country IS NOT NULL AND r.country <> '' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Refreshes the pick-up points of every Packeta country when an API key is set (SHIP_PACKETA_API_KEY or the saved
     * one): from each worker run once PACKETA_INTERVAL has passed, or at once ($force, the admin's button). Was: only
     * cli/packeta-pickup-points.php from cron, so without a command line checkout refused every Packeta delivery.
     * @return array<string, int|string>|null points per country (or its error); null when not due or nothing to do
     */
    public static function refreshPickupPoints(bool $force = false, ?int $now = null, ?PDO $db = null): ?array
    {
        $now ??= time();
        if (PacketaSettings::apiKey() === '') return null;
        $raw = OperationsSettings::raw();
        if (!$force && (int)($raw['packeta_synced_at'] ?? 0) > $now - self::PACKETA_INTERVAL) return null;
        $db ??= Db::get();
        $countries = self::packetaCountries($db);
        $home = self::packetaHomeActive($db);
        if ($countries === [] && !$home) return null;
        // Claimed before the download: a failing feed is retried after the interval, not on every worker run.
        OperationsSettings::save(['packeta_synced_at' => $now]);
        $adapter = Adapters::provider('shipping', 'packeta');
        $result = [];
        foreach ($countries as $country) {
            try {
                $result[$country] = $adapter->syncPickupPoints($country);
            } catch (Throwable $e) {
                Logger::exception('packeta.pickup_points_failed', $e, ['country' => $country]);
                $result[$country] = Str::clip($e->getMessage(), 300);
            }
        }
        // Home delivery checks each parcel against Packeta's carrier list (weight limit, cash on delivery).
        if ($home) {
            try {
                $result['carriers'] = $adapter->syncCarriers();
            } catch (Throwable $e) {
                Logger::exception('packeta.carriers_failed', $e);
                $result['carriers'] = Str::clip($e->getMessage(), 300);
            }
        }
        OperationsSettings::save(['packeta_result' => $result]);
        // R71 (review round 30, low 16): a feed that failed is alerted (IncidentMonitor alerts every Packeta code at once):
        // checkout offers no point of a country without one. Was: only logged.
        $failed = count(array_filter($result, 'is_string'));
        if ($failed > 0) IncidentMonitor::report('shipping.packeta_feed_failed', 'shipping', 'warning', ['count' => $failed]);
        return $result;
    }

    /** Worker job of the pick-up point refresh queued by enqueuePickupPointsIfDue(). */
    public const PACKETA_POINTS_JOB = 'packeta_pickup_points';

    /**
     * R71 (review round 30, low 16): the worker queues the pick-up point refresh once due instead of downloading the feeds
     * itself, so a slow or unreachable Packeta holds up that job only. Was: inline in every worker run once due, and with
     * Packeta down each feed waited for its timeout before the run's queued jobs (mails, payments) were processed.
     * Claimed like refreshPickupPoints() (packeta_synced_at): a failing feed is retried after the interval.
     */
    public static function enqueuePickupPointsIfDue(?int $now = null): bool
    {
        $now ??= time();
        if (PacketaSettings::apiKey() === '') return false;
        if ((int)(OperationsSettings::raw()['packeta_synced_at'] ?? 0) > $now - self::PACKETA_INTERVAL) return false;
        OperationsSettings::save(['packeta_synced_at' => $now]);
        JobQueue::push(self::PACKETA_POINTS_JOB, [], 8);
        return true;
    }

    /** @return array<string, int|string>|null */
    public static function handlePickupPointsJob(array $payload = [], array $job = []): ?array
    {
        return self::refreshPickupPoints(true);
    }

    /** An active Packeta home-delivery method (in any store). */
    public static function packetaHomeActive(PDO $db): bool
    {
        if (!Db::tableExists('shipping_methods', $db)) return false;
        return $db->query("SELECT 1 FROM shipping_methods WHERE carrier = 'packeta_home' AND active = 1 LIMIT 1")->fetchColumn() !== false;
    }
}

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
     * is hashed here: the queued job carries the hash only. A copy already in the target is refreshed.
     * @return string|null the refusal shown to the admin, or null when queued
     */
    public static function queueStaging(array $input, ?array $live = null, string $root = ''): ?string
    {
        $root = $root !== '' ? $root : dirname(__DIR__);
        $live ??= Security::config();
        if (isset($live['staging'])) return 'This shop is itself a staging copy: create the copy in the live shop';
        $text = static fn(string $key): string => trim((string)(is_scalar($input[$key] ?? null) ? $input[$key] : ''));
        $password = (string)(is_string($input['staging_password'] ?? null) ? $input['staging_password'] : '');
        if ($password !== '' && strlen($password) < 12) return 'The staging password must have at least 12 characters';
        $opts = ['target' => $text('staging_target'), 'url' => $text('staging_url'), 'mysql_database' => $text('staging_mysql_database'),
            'retention_days' => (int)($text('staging_retention_days') ?: StagingClone::RETENTION_DAYS)];
        if ($password !== '') $opts['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        $opts['refresh'] = $opts['target'] !== '' && StagingClone::marker($opts['target']) !== null;
        try {
            $plan = StagingClone::plan($root, $live, (array)(require $root . '/config.example.php'), $opts);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        // A refresh without a new password keeps the copy's own; plan() read it from there.
        $opts['password_hash'] ??= (string)$plan['config']['staging']['password_hash'];
        unset($opts['refresh']);
        JobQueue::push(self::STAGING_JOB, $opts, 3);
        $error = OperationsSettings::save(['staging' => ['target' => $plan['target'], 'url' => $plan['url'], 'mysql_database' => $opts['mysql_database'],
            'retention_days' => $opts['retention_days'], 'status' => 'queued', 'queued_at' => gmdate('c'), 'warnings' => $plan['warnings'], 'log' => []]]);
        return $error === null ? null : 'The staging state could not be saved (' . $error . ')';
    }

    /** The worker's 'staging_clone' job: the clone itself, its outcome recorded for the admin page. */
    public static function handleStagingJob(array $payload, array $job = [], ?array $live = null, string $root = ''): void
    {
        $root = $root !== '' ? $root : dirname(__DIR__);
        $live ??= require AppConfig::path($root);
        $lines = [];
        $state = (array)(OperationsSettings::raw()['staging'] ?? []);
        try {
            $payload['refresh'] = StagingClone::marker((string)($payload['target'] ?? '')) !== null;
            $plan = StagingClone::plan($root, (array)$live, (array)(require $root . '/config.example.php'), $payload);
            JobQueue::heartbeat(true);
            StagingClone::run($plan, static function (string $line) use (&$lines): void {
                $lines[] = $line;
                JobQueue::heartbeat();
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
        $state['log'] = array_slice($lines, -self::LOG_LINES);
        OperationsSettings::save(['staging' => $state]);
    }

    /**
     * The daily --maintain of a copy made from the admin (from the cleanup job): live's GDPR erasures applied there,
     * its personal data deleted once expired. A copy made on the command line keeps its own cron.
     * @return list<string>
     */
    public static function maintainStaging(?array $live = null, string $root = '', ?PDO $db = null): array
    {
        $state = (array)(OperationsSettings::raw()['staging'] ?? []);
        $target = (string)($state['target'] ?? '');
        if ($target === '' || ($state['status'] ?? '') !== 'done' || StagingClone::marker($target) === null) return [];
        $root = $root !== '' ? $root : dirname(__DIR__);
        try {
            $lines = StagingClone::maintain($root, $target, $live ?? require AppConfig::path($root), $db ?? Db::get());
            $state['maintenance_error'] = '';
        } catch (Throwable $e) {
            Logger::exception('staging.maintain_failed', $e);
            IncidentMonitor::report('staging.maintain_failed', 'operations', 'error', ['exception' => $e]);
            $lines = [];
            $state['maintenance_error'] = Str::clip($e->getMessage(), 500);
        }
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
        return $result;
    }

    /** An active Packeta home-delivery method (in any store). */
    public static function packetaHomeActive(PDO $db): bool
    {
        if (!Db::tableExists('shipping_methods', $db)) return false;
        return $db->query("SELECT 1 FROM shipping_methods WHERE carrier = 'packeta_home' AND active = 1 LIMIT 1")->fetchColumn() !== false;
    }
}

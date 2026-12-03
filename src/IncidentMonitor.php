<?php
/** Technical incidents only. Validation must never call this notifier. */
class IncidentMonitor {
    private static ?array $config = null;
    /** Channels the current notify() call itself got accepted ('mail', 'telegram'); read by deliverNow(). */
    private static array $sentNow = [];

    public static function report(string $code, string $phase, string $severity = 'error', array $context = []): void {
        try {
            if (!preg_match('/^[a-z][a-z0-9_.-]{1,79}$/D', $code) || !preg_match('/^[a-z][a-z0-9_.-]{1,39}$/D', $phase)) return;
            if (!in_array($severity, ['warning', 'error', 'critical'], true)) return;
            $safe = [];
            foreach (['order_id', 'attempts', 'http_status', 'count'] as $key) {
                if (isset($context[$key]) && is_int($context[$key])) $safe[$key] = $context[$key];
            }
            // R38 (medium 6): the order number the merchant looks up (a shop-generated reference, no personal data).
            if (isset($context['order_number']) && is_string($context['order_number']) && preg_match('/^[A-Za-z0-9._\/-]{1,64}$/D', $context['order_number'])) $safe['order_number'] = $context['order_number'];
            // R71 (review round 30, low 16): the parcel number (a carrier reference) the merchant looks the parcel up by.
            if (isset($context['awb']) && is_string($context['awb']) && preg_match('/^[A-Za-z0-9-]{1,40}$/D', $context['awb'])) $safe['awb'] = $context['awb'];
            // R64: a browser error's script and line (a shop asset file name, never the message or the page URL).
            if (isset($context['location']) && is_string($context['location']) && preg_match('/^[A-Za-z0-9._-]{1,80}:\d{1,7}$/D', $context['location'])) $safe['location'] = $context['location'];
            if (($context['exception'] ?? null) instanceof Throwable) {
                $safe['exception_type'] = get_debug_type($context['exception']);
                // R52: where it was thrown (a code location, never the message, which may carry customer data). Was: the
                // type alone, so an intermittent checkout.failed could not be traced to its cause.
                $safe['exception_at'] = basename($context['exception']->getFile()) . ':' . $context['exception']->getLine();
            }
            Logger::safeWrite($severity, $code, ['phase' => $phase] + $safe);
            $db = Db::get();
            $store = StoreContext::current()->id();
            $now = time();
            $stmt = $db->prepare('INSERT INTO operational_incidents (id, store_id, code, phase, severity, correlation_id, occurred_at, context_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([bin2hex(random_bytes(16)), $store, $code, $phase, $severity, Logger::correlationId(), $now, json_encode($safe, JSON_THROW_ON_ERROR)]);
            $cfg = self::settings();
            if (!$cfg['enabled']) return;
            $fingerprint = hash('sha256', $store . '|' . $code . '|' . $phase);
            $db->prepare(Db::insertIgnore() . " INTO operational_alert_state (fingerprint, store_id, code, phase, severity, correlation_id, window_started_at, notification_status, delivered_hashes) VALUES (?, ?, ?, ?, ?, ?, ?, 'idle', '[]')")
                ->execute([$fingerprint, $store, $code, $phase, $severity, Logger::correlationId(), $now]);
            // R58 (review round 23, low): a critical not alerted yet (held back by the cooldown) starts the new window with
            // its occurrences still pending, so the update below keeps it critical and the sweep alerts it. Was: the
            // window rolled over (severity from this report, counts reset), and a warning of the code reported before
            // the next cron sweep dropped the pending critical: it was never e-mailed. MySQL assigns left to right:
            // occurrences reads the notified count before it is reset.
            $db->prepare("UPDATE operational_alert_state SET occurrences = occurrences - notified_count, notified_count = 0, window_started_at = :now
                WHERE fingerprint = :fingerprint AND severity = 'critical' AND occurrences > notified_count AND window_started_at <= :since")
                ->execute([':now' => $now, ':fingerprint' => $fingerprint, ':since' => $now - $cfg['window_seconds']]);
            // Set the window start LAST: MySQL evaluates SET assignments left-to-right. The severity FIRST, from the old
            // counts: R57 (review round 22, low) a critical stays only while it is in this window and not alerted yet.
            // Was: critical for good, so every later warning of the code (a refund the provider declined after the
            // money went back another way) was alerted as critical.
            $db->prepare("UPDATE operational_alert_state SET
                severity = CASE WHEN :severity_new = 'critical' THEN 'critical'
                    WHEN severity = 'critical' AND window_started_at > :since_severity AND occurrences > notified_count THEN 'critical'
                    ELSE :severity END,
                occurrences = CASE WHEN window_started_at <= :since_count THEN 1 ELSE occurrences + 1 END,
                notified_count = CASE WHEN window_started_at <= :since_notified THEN 0 ELSE notified_count END,
                correlation_id = :correlation,
                window_started_at = CASE WHEN window_started_at <= :since_window THEN :now ELSE window_started_at END
                WHERE fingerprint = :fingerprint")
                ->execute([':severity_new' => $severity, ':since_severity' => $now - $cfg['window_seconds'], ':since_count' => $now - $cfg['window_seconds'], ':since_notified' => $now - $cfg['window_seconds'], ':since_window' => $now - $cfg['window_seconds'], ':now' => $now, ':severity' => $severity, ':correlation' => Logger::correlationId(), ':fingerprint' => $fingerprint]);
            self::sweep();
        } catch (Throwable $e) {
            // Missing migrations, database outages and broken queues cannot fail a purchase.
            Logger::safeWrite('error', 'monitoring.persistence_failed', ['phase' => 'monitoring']);
        }
    }

    /**
     * True when $code was already recorded for $orderId in this store within $seconds. A sweep that keeps failing
     * on the same order (every cron run) reports it once a day instead of a critical incident per run.
     */
    public static function reportedForOrder(string $code, int $orderId, int $seconds = 86400): bool {
        try {
            // report() writes the safe context with order_id as its first key.
            $stmt = Db::get()->prepare('SELECT 1 FROM operational_incidents WHERE store_id = ? AND code = ? AND occurred_at > ?
                AND (context_json = ? OR context_json LIKE ?) LIMIT 1');
            $stmt->execute([StoreContext::current()->id(), $code, time() - $seconds, '{"order_id":' . $orderId . '}', '{"order_id":' . $orderId . ',%']);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * R64 (capability review): deliver a just-reported incident now instead of through the worker, and say on which
     * channels it really went out ('mail', 'telegram'; [] when it was not persisted, not queued, held back by the
     * cooldown, only simulated or a channel failed). cli/monitor.php --scenarios-failed: after an upgrade the database,
     * the queue or the cron may be exactly what broke, so the caller must not assume report() alerted anyone.
     * Capability review run 706: only the channels THIS call sent count. Was: the stored status of the last alert of
     * the code, so a second failed run inside the cooldown, or one whose incident was never recorded, was reported as
     * delivered by the earlier alert. Every failed run is an alert of its own: an incident report() recorded and not
     * notified yet is claimed here regardless of the cooldown.
     */
    public static function deliverNow(string $code, string $phase): array {
        self::$sentNow = [];
        try {
            $store = StoreContext::current()->id();
            $fingerprint = hash('sha256', $store . '|' . $code . '|' . $phase);
            $now = time();
            Db::get()->prepare("UPDATE operational_alert_state SET notification_status = 'queued', last_queued_at = :now, processing_until = :lease, delivered_hashes = '[]'
                WHERE fingerprint = :id AND store_id = :store AND occurrences > notified_count AND notification_status NOT IN ('queued', 'processing')")
                ->execute([':now' => $now, ':lease' => $now + self::settings()['lease_seconds'], ':id' => $fingerprint, ':store' => $store]);
            self::notify($fingerprint);
        } catch (Throwable $e) {
            // A channel that failed is not in the list; the ones that accepted before it are.
            Logger::safeWrite('error', 'monitoring.delivery_failed', ['phase' => 'notification']);
        }
        return array_values(array_unique(self::$sentNow));
    }

    public static function sweep(): int {
        try {
            $cfg = self::settings();
            if (!$cfg['enabled']) return 0;
            $db = Db::get();
            $stmt = $db->prepare('SELECT * FROM operational_alert_state WHERE store_id = ? ORDER BY last_queued_at LIMIT 100');
            $stmt->execute([StoreContext::current()->id()]);
            $queued = 0;
            $now = time();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $pending = (int)$row['occurrences'] - (int)$row['notified_count'];
                $critical = $row['severity'] === 'critical';
                $threshold = self::digestThreshold($row['code'], $cfg);
                $digest = $threshold !== null && (int)$row['occurrences'] >= $threshold;
                if (!$critical && !$digest) continue;
                if ($pending <= 0 || (int)$row['last_queued_at'] > $now - self::cooldown($row['code'], $cfg)) continue;
                if (in_array($row['notification_status'], ['queued', 'processing'], true) && (int)$row['processing_until'] > $now) continue;
                $claim = $db->prepare("UPDATE operational_alert_state SET notification_status = 'queued', last_queued_at = :now, processing_until = :lease, delivered_hashes = '[]'
                    WHERE fingerprint = :id AND last_queued_at = :previous AND notification_status = :status");
                $claim->execute([':now' => $now, ':lease' => $now + $cfg['lease_seconds'], ':id' => $row['fingerprint'], ':previous' => $row['last_queued_at'], ':status' => $row['notification_status']]);
                if ($claim->rowCount() !== 1) continue;
                try {
                    JobQueue::push('incident_notify', ['fingerprint' => $row['fingerprint'], '_store_id' => $row['store_id']], 2);
                    $queued++;
                } catch (Throwable $e) {
                    $db->prepare("UPDATE operational_alert_state SET notification_status = 'failed', processing_until = 0 WHERE fingerprint = ? AND notification_status = 'queued'")->execute([$row['fingerprint']]);
                    Logger::safeWrite('error', 'monitoring.notification_enqueue_failed', ['phase' => 'notification']);
                }
            }
            return $queued;
        } catch (Throwable $e) {
            Logger::safeWrite('error', 'monitoring.sweep_failed', ['phase' => 'monitoring']);
            return 0;
        }
    }

    public static function notify(string $fingerprint): int {
        if (!preg_match('/^[a-f0-9]{64}$/D', $fingerprint)) throw new RuntimeException('Invalid incident fingerprint');
        $cfg = self::settings();
        self::$sentNow = [];
        if (!$cfg['enabled']) return 0;
        $db = Db::get();
        $now = time();
        $claim = $db->prepare("UPDATE operational_alert_state SET notification_status = 'processing', processing_until = :lease
            WHERE fingerprint = :id AND store_id = :store AND (notification_status IN ('queued', 'failed') OR (notification_status = 'processing' AND processing_until <= :now))");
        $claim->execute([':lease' => $now + $cfg['lease_seconds'], ':id' => $fingerprint, ':store' => StoreContext::current()->id(), ':now' => $now]);
        if ($claim->rowCount() !== 1) return 0;
        $stmt = $db->prepare('SELECT * FROM operational_alert_state WHERE fingerprint = ? AND store_id = ?');
        $stmt->execute([$fingerprint, StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $delivered = json_decode($row['delivered_hashes'], true, 512, JSON_THROW_ON_ERROR);
        $sent = 0;
        $incident = [
            'code' => $row['code'], 'phase' => $row['phase'], 'severity' => $row['severity'],
            'store_id' => $row['store_id'], 'correlation_id' => $row['correlation_id'],
            'count' => max(1, (int)$row['occurrences'] - (int)$row['notified_count']),
            'occurred_at' => gmdate('c', (int)$row['window_started_at']),
            'hint' => self::hint((string)$row['code'], (string)$cfg['locale']),
        ] + self::latestReference((string)$row['store_id'], (string)$row['code']);
        $remember = static function (string $hash) use (&$delivered, $db, $fingerprint): void {
            $delivered[] = $hash;
            $db->prepare('UPDATE operational_alert_state SET delivered_hashes = ? WHERE fingerprint = ?')->execute([json_encode($delivered, JSON_THROW_ON_ERROR), $fingerprint]);
        };
        try {
            $recipients = MerchantNotifier::recipients(self::config(), $cfg['recipients']);
            $telegram = TelegramNotifier::target($cfg);
            if (!$recipients && $telegram === null) throw new RuntimeException('Incident notification has no recipient');
            // R64: every channel is tried on its own (a failing mail server must not hold back the Telegram alert, nor a
            // failing Telegram the e-mail); a retry repeats only the channels that have not accepted it yet.
            $failed = false;
            $simulated = MailService::adapter()->adapterId() === 'log';
            foreach ($recipients as $recipient) {
                $recipientHash = hash('sha256', strtolower($recipient));
                if (in_array($recipientHash, $delivered, true)) continue;
                try {
                    $result = MailService::send('merchant_incident', $recipient, $cfg['locale'], $incident);
                    if (($result['status'] ?? '') !== 'sent') throw new RuntimeException('Incident notification adapter failed');
                } catch (Throwable $e) {
                    $failed = true;
                    self::heartbeat('mail', 'failed');
                    Logger::safeWrite('error', 'monitoring.mail_channel_failed', ['phase' => 'notification']);
                    continue;
                }
                $remember($recipientHash);
                $sent++;
                if (!$simulated) self::$sentNow[] = 'mail';
            }
            if ($recipients && !$failed) self::heartbeat('mail', $simulated ? 'simulated' : 'adapter_accepted');
            $chatHash = null;
            if ($telegram !== null) {
                $chatHash = 'telegram:' . hash('sha256', $telegram['chat_id']);
                if (!in_array($chatHash, $delivered, true)) {
                    try {
                        TelegramNotifier::send($telegram, TelegramNotifier::incidentText($incident, self::shopHost()));
                        $remember($chatHash);
                        $sent++;
                        self::$sentNow[] = 'telegram';
                        self::heartbeat('telegram', 'accepted');
                    } catch (Throwable $e) {
                        $failed = true;
                        self::heartbeat('telegram', 'failed');
                        Logger::safeWrite('error', 'monitoring.telegram_channel_failed', ['phase' => 'notification']);
                    }
                }
            }
            if ($failed) throw new RuntimeException('Incident notification channel failed');
            // Simulated only when no channel really delivered (mail 'log' adapter and no Telegram).
            $simulated = $simulated && ($chatHash === null || !in_array($chatHash, $delivered, true));
            $db->prepare('UPDATE operational_alert_state SET notification_status = ?, notified_count = ?, last_notification_at = ?, processing_until = 0 WHERE fingerprint = ?')
                ->execute([$simulated ? 'simulated' : 'accepted', (int)$row['occurrences'], $simulated ? 0 : $now, $fingerprint]);
            return $sent;
        } catch (Throwable $e) {
            $db->prepare("UPDATE operational_alert_state SET notification_status = 'failed', processing_until = 0 WHERE fingerprint = ?")->execute([$fingerprint]);
            if (!isset($failed)) self::heartbeat('mail', 'failed');
            Logger::safeWrite('error', 'monitoring.notification_failed', ['phase' => 'notification']);
            // Stable retry error only; no recipient, exception message or recursive incident.
            throw new RuntimeException('Incident notification failed', 0, $e);
        }
    }

    /**
     * R68 (review round 27, low L5): Admin → Alerts & integrations "Send test alert". A test incident goes out at once on
     * every configured channel (each alert e-mail recipient, the Telegram chat), alerts switched on or not; nothing is
     * recorded. Was: only `php cli/monitor.php --probe-alerts`, which a shop without a command line cannot run.
     * @return array{mail: array<string, string>, telegram: ?string} per recipient sent|logged|failed; Telegram
     *   accepted|failed|invalid, null when no chat is set
     */
    public static function sendTest(): array {
        $cfg = self::settings();
        $incident = ['code' => 'monitoring.test_alert', 'phase' => 'monitoring', 'severity' => 'warning', 'store_id' => StoreContext::current()->id(),
            'correlation_id' => Logger::correlationId(), 'count' => 1, 'occurred_at' => gmdate('c')];
        $result = ['mail' => [], 'telegram' => null];
        $logged = MailService::adapter()->adapterId() === 'log';
        foreach (MerchantNotifier::recipients(self::config(), $cfg['recipients']) as $recipient) {
            $result['mail'][$recipient] = 'failed';
            try {
                $sent = MailService::send('merchant_incident', $recipient, $cfg['locale'], $incident);
                if (($sent['status'] ?? '') === 'sent') $result['mail'][$recipient] = $logged ? 'logged' : 'sent';
            } catch (Throwable $e) {
                Logger::safeWrite('error', 'monitoring.test_alert_mail_failed', ['phase' => 'notification']);
            }
        }
        $telegram = (array)($cfg['telegram'] ?? []);
        if (trim((string)($telegram['bot_token'] ?? '')) !== '' || trim((string)($telegram['chat_id'] ?? '')) !== '') {
            $target = TelegramNotifier::target($cfg);
            $result['telegram'] = $target === null ? 'invalid' : 'failed';
            try {
                if ($target !== null) {
                    TelegramNotifier::send($target, TelegramNotifier::incidentText($incident, self::shopHost()));
                    $result['telegram'] = 'accepted';
                }
            } catch (Throwable $e) {
                Logger::safeWrite('error', 'monitoring.test_alert_telegram_failed', ['phase' => 'notification']);
            }
        }
        return $result;
    }

    /**
     * R71 (review round 30, low 16): the order and parcel number of the code's latest incident, for the alert. Was: the
     * alert named the code only, so a parcel coming back had to be looked up on the dashboard first.
     * @return array{order_number?: string, awb?: string}
     */
    private static function latestReference(string $store, string $code): array {
        $stmt = Db::get()->prepare('SELECT context_json FROM operational_incidents WHERE store_id = ? AND code = ? ORDER BY occurred_at DESC LIMIT 1');
        $stmt->execute([$store, $code]);
        $context = json_decode((string)$stmt->fetchColumn(), true);
        return is_array($context) ? array_map('strval', array_intersect_key($context, ['order_number' => true, 'awb' => true])) : [];
    }

    /**
     * R69 (review round 28, low): what the merchant does about an incident (incident.hint.<code>), '' for a code without
     * one. Was: a backup stopped by the web worker's time limit raised an incident that only named its code.
     */
    public static function hint(string $code, ?string $locale = null): string {
        $key = 'incident.hint.' . str_replace('.', '_', $code);
        $text = $locale === null ? I18n::t($key) : I18n::tIn($key, $locale);
        return $text === $key ? '' : $text;
    }

    public static function heartbeat(string $probe, string $status = 'ok'): void {
        try {
            $db = Db::get();
            $db->prepare(Db::insertIgnore() . ' INTO operational_monitor_state (store_id, probe, status, checked_at) VALUES (?, ?, ?, ?)')->execute([StoreContext::current()->id(), $probe, $status, time()]);
            $db->prepare('UPDATE operational_monitor_state SET status = ?, checked_at = ? WHERE store_id = ? AND probe = ?')->execute([$status, time(), StoreContext::current()->id(), $probe]);
        } catch (Throwable $e) {
            // The probe reports missing evidence, never interrupts the worker or checkout.
        }
    }

    public static function probeLog(): bool {
        $written = Logger::safeWrite('info', 'monitoring.log_probe', ['phase' => 'monitoring']);
        self::heartbeat('log', $written ? 'written' : 'failed');
        return $written;
    }

    public static function snapshot(?string $storeId = null): array {
        $storeId ??= StoreContext::current()->id();
        $cfg = self::settings();
        $result = ['available' => false, 'enabled' => $cfg['enabled'], 'incidents' => [], 'notifications' => [], 'probes' => [], 'worker_cron' => (string)(self::config()['operations']['worker_cron'] ?? ''), 'monitor_cron' => (string)(self::config()['operations']['monitor_cron'] ?? ''),
            // R68 (review round 27, high H2): page requests run the worker: the dashboard asks for no cron line.
            'web_worker' => WebWorker::enabled(self::config())];
        try {
            $db = Db::get();
            foreach (['incidents' => 'SELECT * FROM operational_incidents WHERE store_id = ? ORDER BY occurred_at DESC LIMIT 20', 'notifications' => 'SELECT code, phase, occurrences, correlation_id, notification_status, last_notification_at FROM operational_alert_state WHERE store_id = ? ORDER BY last_queued_at DESC LIMIT 20', 'probes' => 'SELECT probe, status, checked_at FROM operational_monitor_state WHERE store_id = ?'] as $key => $sql) {
                $stmt = $db->prepare($sql);
                $stmt->execute([$storeId]);
                $result[$key] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($result['probes'] as &$probe) {
                $probe['age_seconds'] = max(0, time() - (int)$probe['checked_at']);
                $probe['stale'] = $probe['age_seconds'] > $cfg['heartbeat_max_age_seconds'];
            }
            unset($probe);
            $result['available'] = true;
        } catch (Throwable $e) {
            $result['available'] = false;
        }
        return $result;
    }

    private static function config(): array {
        return self::$config ??= require AppConfig::path(dirname(__DIR__));
    }

    /**
     * Occurrences in one window after which a non-critical code is alerted as a digest; null = never (only criticals).
     * R64: browser errors join checkout failures — one is noise (an old browser, an add-on), several are a broken page.
     * R70 (review round 29, medium 7): a parcel Packeta reports coming back, returned, refused, cancelled or not collected
     * (PacketaTracking::FLAGGED) is alerted at once: the goods and often the cash on delivery are coming back. Was: a
     * warning on the dashboard only, never alerted.
     * R71 (review round 30, low 16): so is Packeta tracking or the pick-up point feed failing (every Packeta code): without
     * the feed checkout offers no point, without tracking no parcel is followed. Was: only on the dashboard.
     */
    private static function digestThreshold(string $code, array $cfg): ?int {
        if (str_starts_with($code, 'shipping.packeta_')) return 1;
        return match ($code) {
            'checkout.failed' => $cfg['checkout_failures'],
            'storefront.js_error' => $cfg['browser_errors'],
            default => null,
        };
    }

    /**
     * R66 (review round 26, medium 8): browser errors come from a public endpoint anyone can post to, so their digest
     * is alerted at most once per browser_cooldown_seconds (6 h): a shop script that stays broken is still reported
     * four times a day, but forged reports cannot send the merchant an e-mail and a Telegram message every 15 minutes.
     */
    private static function cooldown(string $code, array $cfg): int {
        return $code === 'storefront.js_error' ? max($cfg['cooldown_seconds'], $cfg['browser_cooldown_seconds']) : $cfg['cooldown_seconds'];
    }

    /** The digest window (incident_alerts.window_seconds); ClientErrorReports counts each reporter once per window. */
    public static function windowSeconds(): int {
        return self::settings()['window_seconds'];
    }

    /**
     * R66 (review round 26, medium 8): incidents older than incident_alerts.retention_days (90) and alert states idle
     * as long are deleted (daily by RetentionCleanup). Was: never, so the table grew for good, by every forged browser
     * error too. Per store, over the (store_id, occurred_at) index; a state still queued or being sent is kept.
     */
    public static function purge(?int $now = null, ?int $days = null): int {
        $now ??= time();
        $cutoff = $now - max(1, $days ?? (int)(self::config()['incident_alerts']['retention_days'] ?? 90)) * 86400;
        $db = Db::get();
        $deleted = 0;
        foreach ($db->query('SELECT DISTINCT store_id FROM operational_incidents')->fetchAll(PDO::FETCH_COLUMN) as $store) {
            $deleted += Db::writeInBatches('operational_incidents', 'DELETE FROM operational_incidents', 'store_id = :store AND occurred_at < :cutoff',
                [':store' => (string)$store, ':cutoff' => $cutoff], [], 'id', 1000, $db);
        }
        $db->prepare("DELETE FROM operational_alert_state WHERE window_started_at < :cutoff AND last_queued_at < :queued
            AND (notification_status NOT IN ('queued', 'processing') OR processing_until < :now)")
            ->execute([':cutoff' => $cutoff, ':queued' => $cutoff, ':now' => $now]);
        return $deleted;
    }

    /** The shop's host (app_url) that names it in a Telegram alert. */
    private static function shopHost(): string {
        return (string)(parse_url((string)(self::config()['app_url'] ?? ''), PHP_URL_HOST) ?: '');
    }

    private static function settings(): array {
        $cfg = array_replace(['enabled' => false, 'recipients' => [], 'locale' => '', 'window_seconds' => 900, 'checkout_failures' => 3, 'browser_errors' => 5, 'cooldown_seconds' => 900, 'browser_cooldown_seconds' => 21600, 'lease_seconds' => 300, 'heartbeat_max_age_seconds' => 300, 'telegram' => []], (array)(self::config()['incident_alerts'] ?? []),
            // R66: switched on and the Telegram chat saved in Admin → Alerts & integrations (OperationsSettings).
            OperationsSettings::incidentAlerts(), (array)(StoreContext::current()->config()['incident_alerts'] ?? []));
        foreach (['window_seconds', 'checkout_failures', 'browser_errors', 'cooldown_seconds', 'browser_cooldown_seconds', 'lease_seconds', 'heartbeat_max_age_seconds'] as $key) $cfg[$key] = max(1, (int)$cfg[$key]);
        return $cfg;
    }
}

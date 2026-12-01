<?php
declare(strict_types=1);

/**
 * R66 (review round 26, medium 10): what a merchant without a command line could not set — the address the shop's
 * notifications and alerts go to, the Telegram chat for alerts, the Packeta API key for the pick-up point feed and
 * the staging copy (Admin → Alerts & integrations). Before, only config.php, environment variables and cron could.
 *
 * Stored in operations.json in the private data directory (mode 0600), like mail.json. The Telegram bot token and the
 * Packeta API key are encrypted there with a key derived from admin_identity_key and never shown again. What config.php
 * or the environment sets still counts where nothing is saved here: SHIP_PACKETA_API_KEY always wins; a store's own
 * incident_alerts in stores.json win over the saved Telegram chat. A staging copy starts with an empty file (R68,
 * review round 27, high H1: StagingClone did copy live's, and the copy alerted live's Telegram chat with live's token).
 */
final class OperationsSettings
{
    public const FILE = 'operations.json';
    public const MAX_RECIPIENTS = 5;

    public static function path(?array $config = null): ?string
    {
        $dir = DataOverrides::dir($config);
        return $dir === null ? null : $dir . '/' . self::FILE;
    }

    /** The saved file as stored (secrets still encrypted); [] when nothing was saved. */
    public static function raw(?array $config = null): array
    {
        $path = self::path($config);
        if ($path === null || !file_exists($path)) return [];
        $data = json_decode((string)PrivateOwner::run(static fn(): ?string => DataOverrides::readRegularFile($path)), true);
        return is_array($data) ? $data : [];
    }

    /** @return list<string> the saved notification addresses */
    public static function recipients(?array $config = null): array
    {
        return array_values(array_filter(array_map('strval', (array)(self::raw($config)['recipients'] ?? [])),
            static fn(string $email): bool => (bool)filter_var($email, FILTER_VALIDATE_EMAIL)));
    }

    /**
     * The saved part of incident_alerts (IncidentMonitor merges it over config.php's): 'enabled' once alerts were
     * switched here, 'recipients' once addresses were saved, 'telegram' once a chat was saved.
     */
    public static function incidentAlerts(?array $config = null): array
    {
        $raw = self::raw($config);
        $out = [];
        if (array_key_exists('alerts_enabled', $raw)) $out['enabled'] = $raw['alerts_enabled'] === true;
        $recipients = self::recipients($config);
        if ($recipients !== []) $out['recipients'] = $recipients;
        $chat = trim((string)($raw['telegram_chat_id'] ?? ''));
        $token = self::secret($raw, 'telegram_bot_token', $config);
        if ($chat !== '' && $token !== null && $token !== '') $out['telegram'] = ['bot_token' => $token, 'chat_id' => $chat];
        return $out;
    }

    /** The saved Packeta API key, or '' (SHIP_PACKETA_API_KEY wins: PacketaShipping). */
    public static function packetaApiKey(?array $config = null): string
    {
        return (string)(self::secret(self::raw($config), 'packeta_api_key', $config) ?? '');
    }

    /** True when a secret is saved but this admin_identity_key cannot decrypt it (config.php regenerated). */
    public static function secretUnreadable(string $field, ?array $config = null): bool
    {
        $raw = self::raw($config);
        return (string)($raw[$field] ?? '') !== '' && self::secret($raw, $field, $config) === null;
    }

    /**
     * Checks the posted section ('notifications', 'telegram' or 'packeta'). An empty secret keeps the saved one unless
     * clear_* is ticked.
     * @return array{0: array<string, mixed>, 1: list<string>} [values to merge, error keys]
     */
    public static function validate(string $section, array $input): array
    {
        $text = static fn(string $key): string => trim((string)(is_scalar($input[$key] ?? null) ? $input[$key] : ''));
        $errors = [];
        $values = [];
        if ($section === 'notifications') {
            $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', strtolower($text('recipients'))) ?: []), static fn(string $email): bool => $email !== '')));
            foreach ($list as $email) if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $errors[] = 'recipient';
            if (count($list) > self::MAX_RECIPIENTS) $errors[] = 'recipients_count';
            $values = ['recipients' => $list, 'alerts_enabled' => !empty($input['alerts_enabled'])];
        } elseif ($section === 'telegram') {
            $chat = $text('telegram_chat_id');
            $token = $text('telegram_bot_token');
            if ($chat !== '' && !preg_match('/^(?:-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/D', $chat)) $errors[] = 'telegram_chat';
            if ($token !== '' && !preg_match('/^\d{3,20}:[A-Za-z0-9_-]{20,80}$/D', $token)) $errors[] = 'telegram_token';
            $values = ['telegram_chat_id' => $chat, 'telegram_bot_token' => $token, 'clear_telegram_bot_token' => !empty($input['clear_telegram_bot_token']) || $chat === ''];
        } elseif ($section === 'packeta') {
            $key = $text('packeta_api_key');
            if ($key !== '' && !preg_match('/^[A-Za-z0-9]{8,64}$/D', $key)) $errors[] = 'packeta_key';
            $values = ['packeta_api_key' => $key, 'clear_packeta_api_key' => !empty($input['clear_packeta_api_key'])];
        } else {
            $errors[] = 'section';
        }
        return [$values, array_values(array_unique($errors))];
    }

    /**
     * Merges validated values into the file (secrets encrypted; an empty one keeps the saved value). Also records
     * other plain fields (the staging state). Returns null, or the error key ('no_data_dir', 'no_key', 'write').
     */
    public static function save(array $values, ?array $config = null, string $actor = ''): ?string
    {
        $path = self::path($config);
        if ($path === null) return 'no_data_dir';
        // R68 (review round 27, low L3): one read-modify-write at a time (the worker's staging outcome and an admin's save
        // each wrote back the file as they had read it, and one undid the other).
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return 'no_data_dir';
        $lockFile = $path . '.lock';
        // flock() needs no write access: a lock file another account made (root's step) is opened for reading.
        $lock = is_link($lockFile) ? false : (@fopen($lockFile, 'c') ?: @fopen($lockFile, 'r'));
        if ($lock === false) return 'write';
        try {
            if (!flock($lock, LOCK_EX)) return 'write';
            return self::saveLocked($path, $values, $config, $actor);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function saveLocked(string $path, array $values, ?array $config, string $actor): ?string
    {
        $old = self::raw($config);
        $data = $old;
        foreach ($values as $field => $value) {
            if (str_starts_with($field, 'clear_')) continue;
            if (in_array($field, ['telegram_bot_token', 'packeta_api_key'], true)) {
                if (!empty($values['clear_' . $field])) $data[$field] = '';
                if ($value === '') continue;
                $key = self::key($config);
                if ($key === null) return 'no_key';
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $data[$field] = 'v1:' . base64_encode($nonce . sodium_crypto_secretbox((string)$value, $nonce, $key));
                continue;
            }
            $data[$field] = $value;
        }
        $data['updated_at'] = gmdate('Y-m-d H:i:s');
        if ($actor !== '') $data['updated_by'] = $actor;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return 'no_data_dir';
        if (!is_file($path)) {
            // Created 0600 before the first byte is written: the encrypted secrets are never world-readable either.
            if (@touch($path) === false) return 'write';
            @chmod($path, 0600);
        }
        if (!DataOverrides::atomicWrite($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n")) return 'write';
        @chmod($path, 0600);
        if ($actor !== '' && class_exists('AuditLog') && Db::tableExists('audit_log')) {
            $public = static fn(array $d): array => array_map(static fn($v) => is_string($v) && str_starts_with($v, 'v1:') ? 'set' : $v,
                array_diff_key($d, ['updated_at' => 1, 'updated_by' => 1, 'staging' => 1, 'packeta_synced_at' => 1, 'packeta_result' => 1]));
            AuditLog::log('operations_settings', 0, $old === [] ? null : $public($old), $public($data), 'Alerts and integrations changed');
        }
        return null;
    }

    private static function secret(array $raw, string $field, ?array $config): ?string
    {
        $encoded = (string)($raw[$field] ?? '');
        if ($encoded === '') return '';
        $key = self::key($config);
        if ($key === null || !str_starts_with($encoded, 'v1:')) return null;
        $bytes = base64_decode(substr($encoded, 3), true);
        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        $plain = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        return $plain === false ? null : $plain;
    }

    /** A key of its own, derived from the deployment secret admin_identity_key (BBE_ADMIN_IDENTITY_KEY wins), or null. */
    private static function key(?array $config): ?string
    {
        if (!function_exists('sodium_crypto_secretbox')) return null;
        $config ??= Security::config();
        $value = trim((string)(getenv('BBE_ADMIN_IDENTITY_KEY') ?: ($config['admin_identity_key'] ?? '')));
        $secret = preg_match('/^[a-f0-9]{64}$/i', $value) ? hex2bin($value) : base64_decode($value, true);
        if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return null;
        return hash_hmac('sha256', 'bareboneseshop operations settings v1', $secret, true);
    }
}

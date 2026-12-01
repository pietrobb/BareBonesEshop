<?php
declare(strict_types=1);

/**
 * Packeta settings: API key, API password, sender ("eshop" indication), label format, default parcel weight, the
 * checkout widget and parcel tracking. Saved in Admin → Shipping → Packeta into packeta.json in the private data
 * directory (DataOverrides::dir(), mode 0600), like mail.json: the API password is encrypted there with a key derived
 * from admin_identity_key and never shown again (the form only replaces it).
 *
 * An environment variable always wins over the saved value: SHIP_PACKETA_API_KEY (kept from earlier versions, also
 * used by cli/packeta-pickup-points.php), SHIP_PACKETA_API_PASSWORD and SHIP_PACKETA_SENDER.
 * Nothing is on by default: without an API key and password labels stay unavailable (or mock labels with
 * SHIP_MOCK_LABELS=1), the widget and tracking stay off.
 */
final class PacketaSettings
{
    public const FILE = 'packeta.json';
    /** Saved field => the environment variable that overrides it. */
    public const ENV = ['api_key' => 'SHIP_PACKETA_API_KEY', 'api_password' => 'SHIP_PACKETA_API_PASSWORD', 'sender' => 'SHIP_PACKETA_SENDER'];
    public const DEFAULT_LABEL_FORMAT = 'A6 on A4';
    public const DEFAULT_WEIGHT_G = 1000;
    /** The widget library and its frame (docs: pudo-delivery/widget). Other hosts it may need are UNVERIFIED. */
    public const WIDGET_ORIGIN = 'https://widget.packeta.com';
    public const WIDGET_LIBRARY = 'https://widget.packeta.com/v6/www/js/library.js';
    /**
     * Home delivery by default: Packeta's own address delivery where it has one (SK Packeta Home 131, CZ Zásilkovna domů
     * 106, and "Doručení na adresu" 4159 HU, 4162 PL, 4161 RO, 13613 DE, which route to a local carrier), Austrian Post
     * (80) for AT. SK, CZ, AT and HU were created, labelled and cancelled live on 2026-11-30.
     */
    public const HOME_CARRIER_DEFAULTS = ['AT' => '80', 'CZ' => '106', 'DE' => '13613', 'HU' => '4159', 'PL' => '4162', 'RO' => '4161', 'SK' => '131'];

    /** @var array<string, array> decoded file per path, for one request */
    private static array $cache = [];

    /** Forget the files read in this process (after a save, or a test switching data directories). */
    public static function forget(): void
    {
        self::$cache = [];
    }

    public static function path(?array $config = null): ?string
    {
        $dir = DataOverrides::dir($config);
        return $dir === null ? null : $dir . '/' . self::FILE;
    }

    /** The saved file as stored (password still encrypted); [] when nothing was saved or it cannot be read. */
    public static function raw(?array $config = null): array
    {
        $path = self::path($config);
        if ($path === null) return [];
        if (array_key_exists($path, self::$cache)) return self::$cache[$path];
        if (!file_exists($path)) return self::$cache[$path] = [];
        $data = json_decode((string)PrivateOwner::run(static fn(): ?string => DataOverrides::readRegularFile($path)), true);
        return self::$cache[$path] = is_array($data) ? $data : [];
    }

    /** An environment variable ($_ENV first, as the adapter always read it), trimmed; '' when unset or on a staging copy (Env). */
    public static function env(string $name): string
    {
        return trim((string)Env::get($name));
    }

    /** @return array<string, string> saved field => environment variable that currently overrides it */
    public static function environmentOverrides(): array
    {
        $out = [];
        foreach (self::ENV as $field => $name) {
            if (self::env($name) !== '') $out[$field] = $name;
        }
        return $out;
    }

    public static function apiKey(?array $config = null): string
    {
        // Else the key saved in Admin → Alerts & integrations (R66, pick-up point feed): one key for the whole Packeta.
        return self::env(self::ENV['api_key']) ?: (trim((string)(self::raw($config)['api_key'] ?? '')) ?: OperationsSettings::packetaApiKey($config));
    }

    /** The API key in the documented form (letters and digits; 16 characters at Packeta), else ''. */
    public static function validApiKey(?array $config = null): string
    {
        $key = self::apiKey($config);
        return preg_match('/^[A-Za-z0-9]{8,64}$/', $key) ? $key : '';
    }

    /** The API password (environment, else the saved one decrypted); '' when none or it cannot be decrypted. */
    public static function apiPassword(?array $config = null): string
    {
        $env = self::env(self::ENV['api_password']);
        if ($env !== '') return $env;
        return self::decrypt((string)(self::raw($config)['api_password'] ?? ''), $config) ?? '';
    }

    /** True when a password is saved but this admin_identity_key cannot decrypt it (config.php regenerated). */
    public static function passwordUnreadable(?array $config = null): bool
    {
        $saved = (string)(self::raw($config)['api_password'] ?? '');
        return self::env(self::ENV['api_password']) === '' && $saved !== '' && self::decrypt($saved, $config) === null;
    }

    /** The sender indication ("eshop") of the Packeta client section → Senders; '' = the account's only sender. */
    public static function sender(?array $config = null): string
    {
        return self::env(self::ENV['sender']) ?: trim((string)(self::raw($config)['sender'] ?? ''));
    }

    public static function labelFormat(?array $config = null): string
    {
        $format = (string)(self::raw($config)['label_format'] ?? '');
        return in_array($format, PacketaApi::LABEL_FORMATS, true) ? $format : self::DEFAULT_LABEL_FORMAT;
    }

    /** Weight of a parcel whose goods have no weight, in grams. */
    public static function defaultWeightG(?array $config = null): int
    {
        $grams = (int)(self::raw($config)['default_weight_g'] ?? 0);
        return $grams > 0 && $grams <= 50000 ? $grams : self::DEFAULT_WEIGHT_G;
    }

    /** The Packet API can be called: an API key and an API password. */
    public static function configured(?array $config = null): bool
    {
        return self::apiKey($config) !== '' && self::apiPassword($config) !== '';
    }

    /** The checkout offers the Packeta map widget: switched on and a valid API key (the widget never sees the password). */
    public static function widgetEnabled(?array $config = null): bool
    {
        return !empty(self::raw($config)['widget']) && self::validApiKey($config) !== '';
    }

    /** The worker polls Packeta for the status of shipped parcels: switched on and the API connected. */
    public static function trackingEnabled(?array $config = null): bool
    {
        return !empty(self::raw($config)['tracking']) && self::configured($config);
    }

    /**
     * Cash on delivery can go to this pick-up point. A Z-BOX (group "zbox" in the widget validate answer) takes it only
     * when switched on: whether a sender may send COD to a Z-BOX is a setting of the sender at Packeta, and a sender
     * without it gets "COD cannot be entered for this pick-up point due to your sender's settings" (live, 2026-11-30).
     * R68 (review round 27, medium 4): a point whose kind the validate answer did not name ("unknown", or a group other
     * than "zbox") takes no cash on delivery either; a point of the stored branch feed has no group and is a branch.
     */
    public static function codAllowedAt(array $point, ?array $config = null): bool
    {
        $group = (string)($point['group'] ?? '');
        if ($group === 'zbox') return !empty(self::raw($config)['cod_zbox']);
        return $group === '';
    }

    /**
     * The home-delivery carrier (Packeta carrier id, the packet's addressId) per destination country: the saved choice
     * (Admin → Shipping → Packeta), else HOME_CARRIER_DEFAULTS. A country saved as '' gets no home delivery.
     * @return array<string, string> country => carrier id
     */
    public static function homeCarriers(?array $config = null): array
    {
        $saved = self::raw($config)['home_carriers'] ?? null;
        $map = self::HOME_CARRIER_DEFAULTS;
        if (is_array($saved)) {
            foreach ($saved as $country => $id) {
                if (preg_match('/^[A-Z]{2}$/', (string)$country) && preg_match('/^\d{0,9}$/', (string)$id)) $map[(string)$country] = (string)$id;
            }
        }
        ksort($map);
        return array_filter($map, static fn(string $id): bool => $id !== '');
    }

    /** The home-delivery carrier id for $country, '' when the country gets no home delivery. */
    public static function homeCarrier(string $country, ?array $config = null): string
    {
        return self::homeCarriers($config)[strtoupper(trim($country))] ?? '';
    }

    /**
     * Content-Security-Policy sources the checkout widget needs, only while it is enabled (Security::contentSecurityPolicy()).
     * @return array{script: list<string>, frame: list<string>, connect: list<string>}
     */
    public static function cspSources(): array
    {
        try {
            $on = self::widgetEnabled();
        } catch (Throwable $e) {
            Logger::warning('packeta.settings_unreadable', ['exception_type' => get_class($e)]);
            $on = false;
        }
        return $on ? ['script' => [self::WIDGET_ORIGIN], 'frame' => [self::WIDGET_ORIGIN], 'connect' => [self::WIDGET_ORIGIN]]
            : ['script' => [], 'frame' => [], 'connect' => []];
    }

    /**
     * R68 (review round 27, low): the Permissions-Policy geolocation allowlist (Security::headers()). While the widget is
     * on, Packeta's frame may ask for the location ("find my location" on the map, docs: allow="geolocation"); the shop's
     * own pages never may. Otherwise none.
     */
    public static function geolocationPolicy(): string
    {
        return self::cspSources()['frame'] === [] ? '()' : '("' . self::WIDGET_ORIGIN . '")';
    }

    /**
     * Checks the admin form. An empty password keeps the saved one unless clear_password is ticked.
     * @return array{0: array<string, mixed>, 1: array<string, string>} [values to save, field => error key]
     */
    public static function validate(array $input): array
    {
        $text = static fn(string $key): string => trim((string)(is_scalar($input[$key] ?? null) ? $input[$key] : ''));
        $weight = str_replace(',', '.', $text('default_weight_kg'));
        $v = [
            'api_key' => $text('api_key'),
            'api_password' => trim((string)(is_scalar($input['api_password'] ?? null) ? $input['api_password'] : '')),
            'clear_password' => !empty($input['clear_password']),
            'sender' => $text('sender'),
            'label_format' => $text('label_format') ?: self::DEFAULT_LABEL_FORMAT,
            'default_weight_g' => $weight === '' ? self::DEFAULT_WEIGHT_G : (is_numeric($weight) ? (int)round((float)$weight * 1000) : -1),
            'widget' => !empty($input['widget']),
            'tracking' => !empty($input['tracking']),
            'cod_zbox' => !empty($input['cod_zbox']),
            // null = the form had no home-delivery table: the saved choice is kept.
            'home_carriers' => is_array($input['home_carriers'] ?? null) ? [] : null,
        ];
        $errors = [];
        foreach (is_array($input['home_carriers'] ?? null) ? $input['home_carriers'] : [] as $country => $id) {
            $country = strtoupper(trim((string)$country));
            $id = trim(is_scalar($id) ? (string)$id : '');
            if (!preg_match('/^[A-Z]{2}$/', $country) || !preg_match('/^\d{0,9}$/', $id)) {
                $errors['home_carriers'] = 'home_carriers';
                continue;
            }
            $v['home_carriers'][$country] = $id;
        }
        if ($v['api_key'] !== '' && !preg_match('/^[A-Za-z0-9]{8,64}$/', $v['api_key'])) $errors['api_key'] = 'api_key';
        if ($v['api_password'] !== '' && !preg_match('/^[A-Za-z0-9]{8,64}$/', $v['api_password'])) $errors['api_password'] = 'api_password';
        // The sender indication as named in the client section (letters, digits, - _ . and spaces).
        if ($v['sender'] !== '' && !preg_match('/^[\p{L}\p{N} ._-]{1,64}$/u', $v['sender'])) $errors['sender'] = 'sender';
        if (!in_array($v['label_format'], PacketaApi::LABEL_FORMATS, true)) $errors['label_format'] = 'label_format';
        if ($v['default_weight_g'] <= 0 || $v['default_weight_g'] > 50000) $errors['default_weight_kg'] = 'default_weight';
        return [$v, $errors];
    }

    /**
     * Saves validated values. The password is encrypted (a new one, or the saved one kept as it is). Returns null, or
     * the error key when the file cannot be written or no admin_identity_key is configured to encrypt a password with.
     * The audit log records the change without the key or the password (only whether they are set).
     */
    public static function save(array $v, ?array $config = null, string $actor = ''): ?string
    {
        $path = self::path($config);
        if ($path === null) return 'no_data_dir';
        self::forget();
        $old = self::raw($config);
        $encrypted = (string)($old['api_password'] ?? '');
        if (!empty($v['clear_password'])) $encrypted = '';
        if ((string)($v['api_password'] ?? '') !== '') {
            $encrypted = self::encrypt((string)$v['api_password'], $config);
            if ($encrypted === null) return 'no_key';
        }
        $data = [
            'api_key' => (string)$v['api_key'], 'api_password' => $encrypted, 'sender' => (string)$v['sender'],
            'label_format' => (string)$v['label_format'], 'default_weight_g' => (int)$v['default_weight_g'],
            'widget' => (bool)$v['widget'], 'tracking' => (bool)$v['tracking'], 'cod_zbox' => !empty($v['cod_zbox']),
            'home_carriers' => is_array($v['home_carriers'] ?? null) ? $v['home_carriers'] : ($old['home_carriers'] ?? []),
            'updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => $actor,
        ];
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) return 'no_data_dir';
        if (!is_file($path)) {
            // Created 0600 before the first byte is written: the encrypted password is never world-readable either.
            if (@touch($path) === false) return 'write';
            @chmod($path, 0600);
        }
        if (!DataOverrides::atomicWrite($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n")) return 'write';
        @chmod($path, 0600);
        self::forget();
        if (class_exists('AuditLog') && Db::tableExists('audit_log')) {
            AuditLog::log('packeta_settings', 0, $old === [] ? null : self::auditView($old), self::auditView($data), 'Packeta settings changed');
        }
        return null;
    }

    /** What the audit log keeps: the settings, the key and the password only as "set" or "". */
    public static function auditView(array $data): array
    {
        $set = static fn(string $field): string => (string)($data[$field] ?? '') !== '' ? 'set' : '';
        return ['api_key' => $set('api_key'), 'api_password' => $set('api_password')]
            + array_intersect_key($data, array_flip(['sender', 'label_format', 'default_weight_g', 'widget', 'tracking', 'cod_zbox', 'home_carriers']));
    }

    private static function encrypt(string $plain, ?array $config): ?string
    {
        $key = self::key($config);
        if ($key === null) return null;
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }

    private static function decrypt(string $encoded, ?array $config): ?string
    {
        if ($encoded === '') return '';
        $key = self::key($config);
        if ($key === null || !str_starts_with($encoded, 'v1:')) return null;
        $bytes = base64_decode(substr($encoded, 3), true);
        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        $plain = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
        return $plain === false ? null : $plain;
    }

    /** A key of its own, derived from the deployment secret admin_identity_key (BBE_ADMIN_IDENTITY_KEY wins), as MailSettings. */
    private static function key(?array $config): ?string
    {
        if (!function_exists('sodium_crypto_secretbox')) return null;
        $config ??= Security::config();
        $value = trim((string)(getenv('BBE_ADMIN_IDENTITY_KEY') ?: ($config['admin_identity_key'] ?? '')));
        $secret = preg_match('/^[a-f0-9]{64}$/i', $value) ? hex2bin($value) : base64_decode($value, true);
        if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) return null;
        return hash_hmac('sha256', 'bareboneseshop packeta settings v1', $secret, true);
    }
}

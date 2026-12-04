<?php
declare(strict_types=1);

/**
 * R64: a staging copy of a live shop on the same server (cli/staging-clone.php). The same code, themes, extensions,
 * store settings and uploads, and the live data in its OWN database (a SQLite copy or a second MySQL database) and its
 * own private directory: nothing the staging writes ever reaches the live shop. Its config takes out everything that
 * leaves the server (mail goes to the log sink, no outbound webhooks, ERP, carrier or custom mail providers, no live
 * payment credentials — test-mode ones are kept), needs a password and is noindex (StagingGuard). An upgrade is tried
 * there first; the same verified package then goes to live, whose own database migrates itself.
 */
final class StagingClone
{
    /** Top-level directories of a shop that are copied; anything else in the root (other sites, tools) is not. */
    public const CODE_DIRS = ['adapters', 'api', 'assets', 'blocks', 'cli', 'config', 'deploy', 'demo', 'docs', 'extensions', 'forms',
        'import', 'lang', 'migrations', 'src', 'storage', 'templates', 'themes', 'uploads', 'vendor'];
    /** Top-level files: scripts, data and web-server files (never config.php or .env, which hold live secrets). */
    private const CODE_FILE = '/^(?:[A-Za-z0-9._-]+\.(?:php|json|txt|md|html?|xml|ico|png|svg|webmanifest)|\.htaccess|\.user\.ini|LICENSE)$/D';
    /**
     * R68 (review round 27, low): a top-level script or data file (*.php, *.json, *.txt) is copied only when the shop ships
     * it (its git-tracked root files; stores.json is the shop's own and is cleared of outbound settings on the copy).
     * Was: any such name that did not look secret, so auth.json, api_keys.php, keys.php, local-config.php,
     * settings.local.php, oauth-token.json or an adminer.php of live went to the copy. A robots.txt is not copied either:
     * the copy's robots.php disallows everything.
     */
    public const SHIPPED_ROOT_FILES = ['account.php', 'admin.php', 'config.example.php', 'download.php', 'feed.php', 'health.php', 'index.php',
        'install.php', 'page.php', 'product.php', 'redirect.php', 'robots.php', 'router.php', 'sitemap.php', 'wishlist.php',
        'catalog.json', 'layouts.json', 'pricing.json', 'shipping.json', 'stores.example.json', 'stores.json', '.barebones-version.json'];
    private const NEVER_COPIED = ['config.php', '.env', '.maintenance', '.maintenance.lock', '.maintenance.lock.held'];
    /**
     * R66 (review 26, low): top-level files a code-file name does not make safe — a local config or its copy
     * (config.local.php, config-old.php), an .env variant, a backup, dump or credentials file. config.example.php ships
     * with the code and is copied.
     */
    private const SECRET_FILE = '/^(?:config(?!\.example\.php$).*|\.env(?!\.example$).*|.*(?:secret|credential|passw|backup|dump|private).*|.*\.(?:bak|old|orig|save|swp|sql)(?:\.\w+)?)$/iD';
    /** Free space left over on top of the copy's size (+10 %) on its filesystem. */
    private const SPACE_MARGIN = 100 * 1048576;
    /** Private runtime data rebuilt or not wanted on staging (its own database, queue, logs, backups and updates). */
    // mail.json: SMTP saved in Admin → E-mail delivery wins over provider_defaults.mail; run() writes a log-only one instead.
    // packeta.json: the Packeta API login; a staging copy must not create, cancel or track real packets.
    // R68 (review round 27, high H1): operations.json held live's Telegram bot token and chat, the alert and notification
    // addresses and the Packeta API key (encrypted with admin_identity_key, which the copy keeps for its admins' TOTP), so
    // the copy alerted live's Telegram chat and mailed live's recipients. The copy starts without one. staging-copies/ is
    // live's own record of its copies (StagingRegistry).
    private const PRIVATE_SKIPPED = ['db', 'backups', 'updates', 'jobs', 'logs', 'cache', 'restore-recovery', MailSettings::FILE, PacketaSettings::FILE,
        OperationsSettings::FILE, OperationsSettings::FILE . '.lock', StagingRegistry::DIR];
    public const MARKER = '.bbe-staging.json';
    private const REDIS_PREFIX = 'staging-';
    /**
     * R66 (review 26, medium 7): the copy holds live's customers. It is served (and its database kept) at most this
     * many days after the clone or refresh; --maintain (daily cron in the live shop) applies live's GDPR erasures to it
     * and deletes its database once it has expired.
     */
    public const RETENTION_DAYS = 30;
    /** R69 (review round 28, low): set by localized() — the admin and its worker job show the texts in the admin's language. */
    private static bool $localized = false;
    /** The table that marks a MySQL database as this staging copy's: a refresh replaces no other database. */
    public const DB_MARKER_TABLE = 'bbe_staging_copy';
    /** R71 (review round 30, high 2): tests only — called between a path's check and its use (point, path). */
    private static ?Closure $raceHook = null;

    public static function setRaceHook(?Closure $hook): void
    {
        self::$raceHook = $hook;
    }

    private static function race(string $point, string $path): void
    {
        if (self::$raceHook !== null) (self::$raceHook)($point, $path);
    }

    /**
     * R71 (review round 30, high 2): why another account could swap entries of $dir (for a link to live's directory) while
     * this process deletes or opens files there by path; null when none can. $dir (when it exists) must be a real directory
     * of this process's account that neither its group nor others may write; every directory above it root's or this
     * account's, writable by others only with the sticky bit. Was: the path was checked, then used — the staging account,
     * owner of the copy's private directory, swapped db/ for a link in between, and live's database was deleted or
     * detached. Without POSIX (Windows) nothing is checked.
     */
    public static function foreignWritable(string $dir): ?string
    {
        if (!function_exists('posix_geteuid')) return null;
        $euid = posix_geteuid();
        $own = true;
        for ($path = self::normal($dir); ; $path = dirname($path)) {
            clearstatcache(true, $path);
            $s = @lstat($path);
            if (is_array($s)) {
                $mode = (int)$s['mode'];
                if (($mode & 0170000) !== 0040000) return self::say('foreign_link', '{path} is not a real directory (a symbolic link?): refused', ['path' => $path]);
                $foreign = $own ? (int)$s['uid'] !== $euid || ($mode & 0022) !== 0
                    : !in_array((int)$s['uid'], [0, $euid], true) || (($mode & 0022) !== 0 && ($mode & 01000) === 0);
                if ($foreign) {
                    return self::say('foreign_writable', '{path} (owner {owner}, mode {mode}) can be changed by another account than this one (uid {uid}): refused.'
                        . ' Run it as the account that owns the staging directories, and let only that account write them (chmod go-w)',
                        ['path' => $path, 'owner' => (int)$s['uid'], 'mode' => sprintf('%04o', $mode & 07777), 'uid' => $euid]);
                }
            }
            $own = false;
            if (dirname($path) === $path) return null;
        }
    }

    /** Throws when foreignWritable() refuses one of $dirs. */
    private static function assertOwnDirs(string ...$dirs): void
    {
        foreach ($dirs as $dir) {
            if (($why = self::foreignWritable($dir)) !== null) throw new RuntimeException($why);
        }
    }

    /**
     * R71 (review round 30, high 2): removes the entry $name of $parent (a directory this account alone may write) without
     * following a link put there after it was checked: the entry is first renamed (which moves a link, never its target),
     * and only what was renamed is looked at. Returns false when it was a link (removed as a link).
     */
    private static function discard(string $parent, string $name): bool
    {
        $path = $parent . '/' . $name;
        self::race('discard', $path);
        if (!is_link($path) && !file_exists($path)) return true;
        $moved = $parent . '/.staging-discard-' . bin2hex(random_bytes(8));
        if (!rename($path, $moved)) throw new RuntimeException("Cannot remove {$path}");
        clearstatcache(true, $moved);
        if (is_link($moved) || !is_dir($moved)) {
            $link = is_link($moved);
            unlink($moved);
            return !$link;
        }
        self::assertOwnDirs($moved);
        foreach ((array)scandir($moved) as $entry) {
            if ($entry !== '.' && $entry !== '..') self::discard($moved, (string)$entry);
        }
        rmdir($moved);
        return true;
    }

    /**
     * Gateway settings kept only when they are test-mode ones (staging never charges real money). R66 (review 26,
     * medium 7): only an explicit test setting counts, and only when the server's environment (PAY_*_ENV, which the
     * live adapters read first) does not say production — a GoPay or ThePay config without gopay_env/thepay_env (live on
     * PAY_GOPAY_ENV=production) was taken for a test one and its production keys were copied into the staging config.
     * @return array<string, array{keys: list<string>, test: callable(array): bool}>
     */
    private static function paymentGroups(): array
    {
        $env = static fn(string $name): string => strtolower(trim((string)(getenv($name) ?: '')));
        $explicit = static fn(array $c, string $key, string $test, string $envName): bool
            => strtolower(trim((string)($c[$key] ?? ''))) === $test && in_array($env($envName), ['', $test], true);
        return [
            'stripe' => ['keys' => ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'],
                'test' => static fn(array $c): bool => str_starts_with((string)($c['stripe_secret_key'] ?? ''), 'sk_test_')],
            'gopay' => ['keys' => ['gopay_goid', 'gopay_client_id', 'gopay_client_secret', 'gopay_env'],
                'test' => static fn(array $c): bool => $explicit($c, 'gopay_env', 'sandbox', 'PAY_GOPAY_ENV')],
            'comgate' => ['keys' => ['comgate_merchant', 'comgate_secret', 'comgate_test'],
                'test' => static fn(array $c): bool => ($c['comgate_test'] ?? false) === true
                    && ($env('PAY_COMGATE_TEST') === '' || filter_var($env('PAY_COMGATE_TEST'), FILTER_VALIDATE_BOOLEAN))],
            'thepay' => ['keys' => ['thepay_merchant_id', 'thepay_project_id', 'thepay_password', 'thepay_env'],
                'test' => static fn(array $c): bool => $explicit($c, 'thepay_env', 'demo', 'PAY_THEPAY_ENV')],
            'payu' => ['keys' => ['payu_client_id', 'payu_client_secret', 'payu_second_key', 'payu_pos_id', 'payu_env', 'payu_signature_algorithm'],
                'test' => static fn(array $c): bool => $explicit($c, 'payu_env', 'sandbox', 'PAY_PAYU_ENV')],
        ];
    }

    /** Outbound settings reset to config.example.php (as the test suite's config, but the extensions stay: they are the shop). */
    private const RESET = ['outbound_webhooks', 'providers', 'integrations', 'merchant_notifications', 'incident_alerts', 'drift_guard',
        'stock_alerts', 'cart_reminder', 'shipping_webhook_secrets', 'allow_mock_webhook', 'mock_webhook_secret'];

    /**
     * R69 (review round 28, low): runs $fn with the texts a merchant reads in Admin → Alerts & integrations (refusals,
     * warnings, the clone's and the maintenance's lines) in the admin's language. The command line and the default stay
     * English: they name the command-line options. Was: English on the admin page too.
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function localized(callable $fn): mixed
    {
        $previous = self::$localized;
        self::$localized = true;
        try {
            return $fn();
        } finally {
            self::$localized = $previous;
        }
    }

    /** The English text, or under localized() the admin's 'admin.staging.msg.<key>'; {name} placeholders from $vars. */
    private static function say(string $key, string $english, array $vars = []): string
    {
        $pairs = [];
        foreach ($vars as $name => $value) $pairs['{' . $name . '}'] = (string)$value;
        return strtr(self::$localized ? I18n::t('admin.staging.msg.' . $key) : $english, $pairs);
    }

    /**
     * Validates the request and works out every path and the staging config. Nothing is written.
     * @param array{target: string, url: string, private_dir?: string, mysql_database?: string, password?: string, password_hash?: string, refresh?: bool, retention_days?: int} $opts
     * @return array{root: string, target: string, private: string, live_private: string, url: string, driver: string,
     *     live_sqlite: string, mysql_database: string, config: array, warnings: list<string>, refresh: bool}
     */
    public static function plan(string $root, array $live, array $example, array $opts): array
    {
        $root = self::normal((string)(realpath($root) ?: $root));
        $target = self::absolute($opts['target'], 'target');
        $url = rtrim($opts['url'], '/');
        if (!preg_match('#^https?://[^/?\#\s]+(/[^?\#\s]*)?$#i', $url)) throw new InvalidArgumentException(self::say('url_invalid', '--url must be the absolute staging URL (https://shop.example/test)'));
        if (strcasecmp(rtrim((string)($live['app_url'] ?? ''), '/'), $url) === 0) throw new InvalidArgumentException(self::say('url_live', '--url is the live shop\'s app_url'));
        if ($target === $root || str_starts_with($root . '/', $target . '/')) throw new InvalidArgumentException(self::say('target_live', 'The target is the live shop or one of its parent directories'));
        if (str_starts_with($target, $root . '/')) {
            $first = explode('/', substr($target, strlen($root) + 1))[0];
            if (in_array($first, self::CODE_DIRS, true) || preg_match(self::CODE_FILE, $first)) throw new InvalidArgumentException(self::say('target_inside', 'The target is inside the live shop\'s {dir}', ['dir' => $first]));
        }
        $livePrivate = self::normal((string)($live['private_runtime_dir'] ?? ''));
        if ($livePrivate === '') throw new InvalidArgumentException(self::say('no_private', 'The live config has no private_runtime_dir'));
        $private = isset($opts['private_dir']) && $opts['private_dir'] !== '' ? self::absolute((string)$opts['private_dir'], '--private-dir')
            : dirname($livePrivate) . '/' . basename($livePrivate) . '-staging';
        if (is_link($private)) throw new InvalidArgumentException(self::say('private_link', 'The staging private directory {dir} is a symbolic link: give the real directory', ['dir' => $private]));
        // R68 (review round 27, medium M1): none of live's own paths (its database, backups, jobs … anywhere) either.
        if (($taken = self::liveOverlap($private, $root, $live)) !== null) throw new InvalidArgumentException(self::say('private_overlap', 'The staging private directory {dir} overlaps the live {taken}', ['dir' => $private, 'taken' => $taken]));
        if ($private === $target || str_starts_with($private . '/', $target . '/')) throw new InvalidArgumentException(self::say('private_inside', 'The staging private directory must be outside the staging web root'));

        $refresh = ($opts['refresh'] ?? false) === true;
        $marker = $target . '/' . self::MARKER;
        $existing = null;
        $record = StagingRegistry::find($livePrivate, $target);
        if (is_dir($target) && (array_diff((array)scandir($target), ['.', '..']) !== [])) {
            if (is_file($marker)) {
                if (!$refresh) throw new InvalidArgumentException(self::say('target_is_copy', 'The target {dir} is a staging copy already: refresh it with --refresh', ['dir' => $target]));
                $markerData = json_decode((string)file_get_contents($marker), true);
                if (!is_array($markerData) || self::normal((string)($markerData['source'] ?? '')) !== $root || self::normal((string)($markerData['private'] ?? '')) !== $private) {
                    throw new InvalidArgumentException(self::say('copy_foreign', 'The staging copy was made from another shop or with another private directory'));
                }
            } elseif ($record === null) {
                throw new InvalidArgumentException(self::say('target_occupied', 'The target {dir} is not empty and is no staging copy: refused (a live shop may be there)', ['dir' => $target]));
            } else {
                // R68 (review round 27, medium M3): a clone of this shop that did not finish (live recorded it): made again.
                $refresh = true;
            }
            if ($record !== null && self::normal((string)($record['private'] ?? '')) !== $private) {
                throw new InvalidArgumentException(self::say('copy_other_private', 'The staging copy was made with another private directory ({dir})', ['dir' => (string)($record['private'] ?? '?')]));
            }
            // R68 (review round 27, medium M2): the copy's config.php is read as data, never run with live's rights.
            $existing = StagingRegistry::configData($target . '/config.php');
        }

        $driver = (string)($live['db_driver'] ?? 'sqlite');
        $mysqlDatabase = (string)($opts['mysql_database'] ?? '');
        if ($driver === 'mysql') {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $mysqlDatabase)) throw new InvalidArgumentException(self::say('mysql_needed', 'A MySQL shop needs --mysql-database=<the second database for staging>'));
            if (strcasecmp($mysqlDatabase, (string)($live['db_name'] ?? '')) === 0) throw new InvalidArgumentException(self::say('mysql_live', '--mysql-database is the live database'));
            // R66 (review 26, medium 7): a refresh drops and refills the database; it is only ever the one this copy made
            // (--refresh --mysql-database=<another shop's> dropped that shop's database).
            $own = (string)($record['mysql_database'] ?? (is_array($existing) ? ($existing['db_name'] ?? '') : ''));
            if ($own !== '' && strcasecmp($own, $mysqlDatabase) !== 0) {
                throw new InvalidArgumentException(self::say('mysql_not_own', '--mysql-database is not the database of this staging copy ({db}): a refresh replaces only its own', ['db' => $own]));
            }
        } elseif ($driver !== 'sqlite') {
            throw new InvalidArgumentException(self::say('driver_unknown', 'Unknown db_driver {driver}', ['driver' => $driver]));
        }
        $retention = (int)($opts['retention_days'] ?? self::RETENTION_DAYS);
        if ($retention < 1 || $retention > self::RETENTION_DAYS) throw new InvalidArgumentException(self::say('retention', '--retention-days must be 1 to {max}', ['max' => self::RETENTION_DAYS]));

        $password = (string)($opts['password'] ?? '');
        // R66: Admin → Alerts & integrations queues the clone with the hash only (never the password in a queued job).
        $given = (string)($opts['password_hash'] ?? '');
        if ($given !== '' && (password_get_info($given)['algo'] ?? null) === null) throw new InvalidArgumentException(self::say('hash_invalid', 'The staging password hash is not a password hash'));
        $kept = (string)($existing['staging']['password_hash'] ?? '');
        if ($kept === '' || (password_get_info($kept)['algo'] ?? null) === null) $kept = (string)($record['password_hash'] ?? '');
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : ($given !== '' ? $given : $kept);
        if ($password !== '' && strlen($password) < 12) throw new InvalidArgumentException(self::say('password_short', 'The staging password must have at least 12 characters'));
        if ($hash === '') throw new InvalidArgumentException(self::say('password_missing', 'Set the staging password in STAGING_PASSWORD (at least 12 characters)'));

        $warnings = [];
        $outside = [];
        $config = self::config($root, $target, $livePrivate, $private, $url, $live, $example, is_array($existing) ? $existing : null, $warnings, $outside);
        if ($driver === 'mysql') $config['db_name'] = $mysqlDatabase;
        $config['staging'] = ['enabled' => true, 'user' => (string)($existing['staging']['user'] ?? 'staging'), 'password_hash' => $hash,
            'source' => $root, 'cloned_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + $retention * 86400)];
        if (strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)parse_url((string)($live['app_url'] ?? ''), PHP_URL_HOST)) === 0) {
            $warnings[] = self::say('url_same_host', 'The staging URL is on the live host: its pages (a theme or extension under test) run with live\'s origin. Its session is'
                . ' its own, but prefer a subdomain (https://staging.shop.example)');
        }
        // R66 (review 26, medium 7): the staging copy reads these as unset (Env::get()); put test ones into its config.php.
        foreach (Env::outboundNames() as $name) {
            $warnings[] = self::say('env_ignored', 'Environment variable {name} is set on this server: the staging copy ignores it (set a test value in its config.php if it needs one)', ['name' => $name]);
        }
        return ['root' => $root, 'target' => $target, 'private' => $private, 'live_private' => $livePrivate, 'url' => $url, 'driver' => $driver,
            'live_sqlite' => self::normal((string)($live['db_sqlite_path'] ?? '')), 'mysql_database' => $mysqlDatabase,
            'config' => $config, 'warnings' => $warnings, 'refresh' => $refresh, 'live_uploads' => (string)($outside['uploads'] ?? ''),
            'live_db' => array_intersect_key($live, array_flip(['db_host', 'db_port', 'db_name', 'db_user', 'db_password', 'db_charset', 'update_mysql_dump_binary', 'update_mysql_client_binary']))];
    }

    /** The staging config: live paths moved to the staging tree, outbound settings reset, test payments only. */
    private static function config(string $root, string $target, string $livePrivate, string $private, string $url, array $live, array $example, ?array $existing, array &$warnings, array &$outside): array
    {
        $map = static function (mixed $value) use (&$map, $root, $target, $livePrivate, $private): mixed {
            if (is_array($value)) return array_map($map, $value);
            if (!is_string($value)) return $value;
            $path = str_replace('\\', '/', $value);
            foreach ([$livePrivate => $private, $root => $target] as $from => $to) {
                if ($path === $from || str_starts_with($path, $from . '/')) return $to . substr($path, strlen($from));
            }
            return $value;
        };
        $config = AppConfig::suiteConfigForTesting($map($live), $example, $private);
        // suiteConfigForTesting() resets the extensions with the rest; a staging copy runs the shop's own.
        $config['extensions'] = $live['extensions'] ?? [];
        foreach (self::RESET as $key) {
            if (array_key_exists($key, $example)) $config[$key] = $example[$key];
            else unset($config[$key]);
        }
        $config['provider_defaults']['mail'] = 'log';
        // R66 (review 26, high 1): the same Redis server under a prefix of its own (the file and database queues already
        // move with jobs_dir and the database). On live's prefix each side ran the other's jobs: a staging payment_refund,
        // email_send or invoice_issue for order 123 ran on live's order 123, and staging consumed live's mail and refunds.
        if (is_array($config['queue']['redis'] ?? null) || strtolower((string)($config['queue']['backend'] ?? '')) === 'redis') {
            $config['queue']['redis'] = ['prefix' => self::redisPrefix($target)] + (is_array($config['queue']['redis'] ?? null) ? $config['queue']['redis'] : []);
        }
        $config['app_url'] = $url;
        // Root-relative public URLs move under the staging path (/uploads -> /test/uploads).
        $livePath = rtrim((string)parse_url((string)($live['app_url'] ?? ''), PHP_URL_PATH), '/');
        $stagingPath = rtrim((string)parse_url($url, PHP_URL_PATH), '/');
        foreach (['uploads_url'] as $key) {
            $value = (string)($config[$key] ?? '');
            if ($value !== '' && str_starts_with($value, '/') && ($livePath === '' || str_starts_with($value, $livePath . '/'))) {
                $config[$key] = $stagingPath . substr($value, strlen($livePath));
            }
        }
        // R66 (review 26, medium 7): a directory live keeps outside its root and private directory (uploads_dir on a
        // shared disk, cache_dir in /var/cache) was not moved, so staging wrote its uploads and cache into live's.
        foreach ($config as $key => $value) {
            if (!is_string($value) || !preg_match('/_(?:dir|file|path)$/D', (string)$key) || !preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $value)) continue;
            $path = self::normal($value);
            if ($path === $target || str_starts_with($path, $target . '/') || $path === $private || str_starts_with($path, $private . '/')) continue;
            $config[$key] = match ((string)$key) { 'uploads_dir' => $target . '/uploads', 'cache_dir' => $target . '/cache', default => $private . '/moved/' . $key };
            if ($key === 'uploads_dir') {
                $outside['uploads'] = $path;
                $config['uploads_url'] = $stagingPath . '/uploads';
            }
            $warnings[] = self::say('outside_dir', '{key} of live ({path}) is outside its root and private directory: the staging copy uses {to}', ['key' => $key, 'path' => $path, 'to' => $config[$key]]);
        }
        foreach (self::paymentGroups() as $provider => $group) {
            $source = $existing !== null && ($group['test'])($existing) ? $existing : (($group['test'])($live) ? $live : null);
            foreach ($group['keys'] as $key) {
                if ($source !== null && array_key_exists($key, $source)) $config[$key] = $source[$key];
            }
            $configured = array_filter($group['keys'], static fn(string $k): bool => !in_array($live[$k] ?? '', ['', false, null, 'sandbox', 'demo', 'production'], true));
            if ($source === null && $configured !== []) $warnings[] = self::say('payment_production', 'Live {provider} credentials are production ones: not copied (put {provider} test credentials into the staging config.php to pay there)', ['provider' => $provider]);
        }
        return $config;
    }

    /**
     * Makes (or refreshes) the copy. $log gets one line per step.
     * @param callable(string): void $log
     */
    public static function run(array $plan, callable $log): void
    {
        // R68 (review round 27, low L3): one clone or maintenance of this shop's copies at a time.
        StagingRegistry::withLock($plan['live_private'], static function () use ($plan, $log): void {
            self::runLocked($plan, $log);
        });
    }

    /** @param callable(string): void $log */
    private static function runLocked(array $plan, callable $log): void
    {
        ['root' => $root, 'target' => $target, 'private' => $private] = $plan;
        if (($short = self::spaceRefusal($plan, null, self::liveDatabaseBytes($plan))) !== null) throw new RuntimeException($short);
        // R68 (review round 27, medium M1/M2/M3): live records the copy before anything is copied (a clone killed half way
        // is still maintained and deleted once expired), in its own private directory, while the process still runs as
        // live's user (notAsRootThere() may hand it to the staging directories' owner). Live's erasures up to now are in
        // the snapshot taken after this; one made meanwhile is handed over again and skipped there.
        $prefix = rtrim((string)parse_url($plan['url'], PHP_URL_PATH), '/');
        $record = ['target' => $target, 'private' => $private, 'url' => $plan['url'], 'driver' => $plan['driver'],
            'db_sqlite_path' => $plan['driver'] === 'sqlite' ? self::normal((string)$plan['config']['db_sqlite_path']) : '',
            'mysql_database' => $plan['mysql_database'], 'cloned_at' => gmdate('c'), 'expires_at' => (string)$plan['config']['staging']['expires_at'],
            'erasures_after_id' => self::liveErasureCursor($plan), 'password_hash' => (string)$plan['config']['staging']['password_hash'],
            'nginx_prefix' => $prefix, 'status' => 'cloning'];
        StagingRegistry::save($plan['live_private'], $record, $plan['config']);
        self::notAsRootThere($plan, $log);
        // R71 (review round 30, high 2): this process deletes, writes and opens there by path — only where no other account
        // can swap an entry for a link meanwhile (the copy's directories this account's alone).
        self::assertOwnDirs($target, $private);
        $within = [$target, $private];
        self::ensureDir($target, 0755, [$target]);
        self::ensureDir($private, 0700, [$private]);
        @chmod($private, 0700);
        // A refresh starts from the live tree again: files live no longer has do not linger on staging.
        if ($plan['refresh']) foreach (self::CODE_DIRS as $dir) self::removeTree($target . '/' . $dir);
        $copied = 0;
        foreach (self::liveCodeEntries($root, $target) as $entry) {
            $copied += self::mirror($root . '/' . $entry, $target . '/' . $entry, [$target, $private, $plan['live_private']], $within);
        }
        if (($plan['live_uploads'] ?? '') !== '' && is_dir($plan['live_uploads'])) {
            $copied += self::mirror($plan['live_uploads'], $target . '/uploads', [$target, $private, $plan['live_private']], $within);
        }
        foreach (['cache'] as $dir) self::ensureDir($target . '/' . $dir, 0755, $within);
        $log(self::say('log_code', 'code, themes, extensions and uploads: {count} files', ['count' => $copied]));

        $privateCopied = 0;
        if (is_dir($plan['live_private'])) {
            foreach ((array)scandir($plan['live_private']) as $entry) {
                $entry = (string)$entry;
                if ($entry === '.' || $entry === '..' || in_array($entry, self::PRIVATE_SKIPPED, true)) continue;
                $source = $plan['live_private'] . '/' . $entry;
                if (is_link($source) || $source === $private) continue;
                $privateCopied += self::mirror($source, $private . '/' . $entry, [$target, $private], $within);
            }
        }
        foreach (['db', 'jobs', 'logs', 'cache', 'backups', 'updates', 'invoices', 'downloads', 'secrets'] as $dir) {
            self::ensureDir($private . '/' . $dir, 0700, $within);
        }
        self::writeFile($private . '/' . MailSettings::FILE, "{\"mode\":\"log\"}\n", 0600, $within);
        // R68 (review round 27, high H1): a copy made before R68 got live's operations.json; a refresh takes it out.
        $operations = $private . '/' . OperationsSettings::FILE;
        if ($plan['refresh'] && (is_link($operations) || is_file($operations))) {
            unlink($operations);
            $log(self::say('log_operations_removed', 'removed {file} from the copy (one made before R68 held live\'s alerts, recipients and Packeta key there)', ['file' => OperationsSettings::FILE]));
        }
        $log(self::say('log_private', 'store settings, legal texts, invoices, downloads and secrets: {count} files', ['count' => $privateCopied]));
        foreach ([$private . '/stores.json', $target . '/stores.json'] as $stores) {
            $removed = self::detachStores($stores, $within);
            if ($removed !== []) $log(self::say('log_stores_cleared', 'cleared in {file}: {list}', ['file' => basename(dirname($stores)) . '/stores.json', 'list' => implode(', ', $removed)]));
        }

        $config = $plan['config'];
        $fresh = '';
        // R73 (review round 31, low 13): a restore that stops (openOwnSqlite() refuses, detach() fails, no rename) deletes
        // its snapshot of live's database (was: the whole copy stayed as .<db>.<random>.staging-new).
        try {
            if ($plan['driver'] === 'sqlite') {
                $db = (string)$config['db_sqlite_path'];
                if (!str_starts_with(self::normal($db), $private . '/')) throw new RuntimeException('The staging SQLite database is not inside the staging private directory');
                // R71 (review round 30, high 2): the old database goes with its directory (discardSqlite()); the snapshot is
                // written under a new random name, opened without being created, checked to be that file, and only then
                // renamed to the database's name. A directory swapped for a link to live's meanwhile has no such file: no
                // open, no detach() on live's database (was: unlink()/VACUUM INTO/open, each by path).
                self::discardSqlite(self::normal($db), $private);
                self::ensureDir(dirname($db), 0700, $within);
                $fresh = dirname($db) . '/.' . basename($db) . '.' . bin2hex(random_bytes(8)) . '.staging-new';
                $liveDb = new PDO('sqlite:' . $plan['live_sqlite'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                // One consistent snapshot of the live database while the shop keeps running.
                $liveDb->exec('VACUUM INTO ' . $liveDb->quote($fresh));
                $liveDb = null;
                @chmod($fresh, 0600);
                self::race('open', $fresh);
                $staging = self::openOwnSqlite($fresh, $private, (string)$plan['live_sqlite']);
            } else {
                $live = $plan['live_db'];
                $mysql = new MysqlUpdateDatabaseBackup((string)$live['db_host'], (int)($live['db_port'] ?? 3306), (string)$live['db_name'], (string)$live['db_user'],
                    (string)($live['db_password'] ?? ''), (string)($live['db_charset'] ?? 'utf8mb4'), $plan['mysql_database'] . '_update_probe',
                    BackupService::mysqlBinary((string)($live['update_mysql_dump_binary'] ?? 'mysqldump'), 'mysqldump', 'mariadb-dump'),
                    BackupService::mysqlBinary((string)($live['update_mysql_client_binary'] ?? 'mysql'), 'mysql', 'mariadb'));
                $mysql->copyInto($plan['mysql_database'], $private, $plan['refresh'], static function (PDO $server, string $database) use ($target): void {
                    self::assertOwnDatabase($server, $database, $target);
                });
                $staging = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $live['db_host'], (int)($live['db_port'] ?? 3306), $plan['mysql_database'], $live['db_charset'] ?? 'utf8mb4'),
                    (string)$live['db_user'], (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $staging->exec('CREATE TABLE ' . self::DB_MARKER_TABLE . ' (target VARCHAR(1024) NOT NULL, cloned_at VARCHAR(40) NOT NULL)');
                $staging->prepare('INSERT INTO ' . self::DB_MARKER_TABLE . ' (target, cloned_at) VALUES (?, ?)')->execute([$target, gmdate('c')]);
            }
            $log($plan['driver'] === 'sqlite' ? self::say('log_db_sqlite', 'database: SQLite copy {path}', ['path' => $config['db_sqlite_path']])
                : self::say('log_db_mysql', 'database: MySQL database {db}', ['db' => $plan['mysql_database']]));
            $log(self::say('log_detached', 'cleared on staging: {list}', ['list' => implode(', ', self::detach($staging))]));
            $erasureCursor = (int)$record['erasures_after_id'];
            $staging = null;
            if ($plan['driver'] === 'sqlite') {
                // Only a file of that random name moves: in a directory swapped for a link meanwhile there is none to move.
                $db = (string)$config['db_sqlite_path'];
                self::race('rename', $fresh);
                if (!rename($fresh, $db)) throw new RuntimeException("Cannot move the staging database to {$db}");
            }
        } finally {
            $staging = null;
            try {
                if ($fresh !== '') self::discard(dirname($fresh), basename($fresh));
            } catch (Throwable $e) {
                // Left for discardSqlite() of the next refresh or purge; the restore's own outcome stands.
                Logger::exception('staging.snapshot_discard_failed', $e, ['path' => $fresh]);
            }
        }

        $configFile = $target . '/config.php';
        self::writeFile($configFile, "<?php\n// Staging copy of {$root} (cli/staging-clone.php, " . gmdate('c') . "). Never point it at the live database.\nreturn "
            . var_export($config, true) . ";\n", 0640, $within);
        self::writeMarker($target, ['source' => $root, 'private' => $private, 'url' => $plan['url'], 'driver' => $plan['driver'],
            'mysql_database' => $plan['mysql_database'], 'cloned_at' => gmdate('c'), 'expires_at' => (string)$config['staging']['expires_at'],
            'erasures_after_id' => $erasureCursor]);
        $log(self::say('log_config', 'config: {file} (password-protected, noindex, mail to the log, no outbound integrations)', ['file' => $configFile]));
        // R68 (review round 27, low L9): the live shop's daily cleanup job maintains every copy it recorded (was: "add
        // --maintain to cron", though the cleanup job already did it for a copy made in the admin).
        $log(self::say('log_retention', 'personal data: kept until {until}; the live shop\'s worker (its daily cleanup job) applies live\'s'
            . ' GDPR erasures to the copy and deletes its database once expired. Without a worker run php cli/staging-clone.php --maintain daily from cron',
            ['until' => $config['staging']['expires_at']]));
        $nginx = $root . '/deploy/nginx.conf';
        if ($prefix !== '' && is_file($nginx)) {
            self::writeFile($private . '/nginx-staging.conf', self::nginxSnippet((string)file_get_contents($nginx), $prefix), 0644, $within);
            // R68 (review round 27, low): the include is added by hand; until a request for the copy's vendor/ is refused,
            // Admin → Alerts & integrations and the doctor warn (exposureProbe()).
            $log(self::say('log_nginx', 'nginx: include {private}/nginx-staging.conf as the FIRST line of live\'s server block (live\'s rules match only the root, '
                . 'so {prefix}/vendor, {prefix}/cli, {prefix}/src and {prefix}/uploads/*.php are open until then); Apache uses the copied .htaccess.'
                . ' Until {url}/vendor/… is refused the admin and the doctor warn', ['private' => $private, 'prefix' => $prefix, 'url' => $plan['url']]));
        }
        $record = ['status' => 'ready', 'completed_at' => gmdate('c'), 'nginx_include' => $prefix !== '' && is_file($nginx) ? $private . '/nginx-staging.conf' : ''] + $record;
        try {
            StagingRegistry::save($plan['live_private'], $record);
        } catch (RuntimeException $e) {
            $log(self::say('log_record_failed', 'NOTICE: the live shop\'s record of the copy could not be marked complete ({error}); it is maintained all the same', ['error' => $e->getMessage()]));
        }
    }

    /** Live's last GDPR event id now (the copy's erasure cursor); 0 when it cannot be read (every erasure is handed over). */
    private static function liveErasureCursor(array $plan): int
    {
        try {
            if ($plan['driver'] === 'sqlite') {
                $db = new PDO('sqlite:' . $plan['live_sqlite'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            } else {
                $live = $plan['live_db'];
                $db = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $live['db_host'], (int)($live['db_port'] ?? 3306), $live['db_name'], $live['db_charset'] ?? 'utf8mb4'),
                    (string)$live['db_user'], (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            }
            return StagingErasures::lastId($db);
        } catch (PDOException $e) {
            Logger::exception('staging.erasure_cursor_failed', $e);
            return 0;
        }
    }

    /**
     * R68 (review round 27, low): the size of live's MySQL database, whose dump is written to the copy's private
     * directory before it is loaded; 0 for SQLite (counted as its file) or when it cannot be read.
     */
    private static function liveDatabaseBytes(array $plan): int
    {
        if ($plan['driver'] !== 'mysql') return 0;
        try {
            $live = $plan['live_db'];
            $db = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', $live['db_host'], (int)($live['db_port'] ?? 3306), $live['db_charset'] ?? 'utf8mb4'),
                (string)$live['db_user'], (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            $stmt = $db->prepare('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = ?');
            $stmt->execute([(string)$live['db_name']]);
            return (int)$stmt->fetchColumn();
        } catch (PDOException $e) {
            Logger::exception('staging.database_size_failed', $e);
            return 0;
        }
    }

    /**
     * What the staging copy must not carry over: queued jobs and undelivered events of live (they would run again),
     * live's admin sessions and alert state. Tables that are not there (an older schema) are skipped.
     * R70 (review round 29, low): each item named in the admin's language (say()). Was: table names and "feeds disabled
     * (3)", "(not on this schema: HY000)" in English inside the translated "cleared on staging" line.
     * @return list<string>
     */
    public static function detach(PDO $db): array
    {
        $cleared = [];
        $names = ['queue_jobs' => 'queued jobs', 'event_outbox' => 'undelivered events', 'webhook_deliveries' => 'webhook deliveries',
            'admin_sessions' => 'admin sign-ins', 'operational_alert_state' => 'alert state', 'operational_incidents' => 'incidents'];
        $missing = static fn(string $what, PDOException $e): string => self::say('detach_missing', '{what} (not on this schema: {code})', ['what' => $what, 'code' => $e->getCode()]);
        foreach ($names as $table => $english) {
            $what = self::say('detach_' . $table, $english);
            try {
                $cleared[] = $what . ' (' . $db->exec('DELETE FROM ' . $table) . ')';
            } catch (PDOException $e) {
                $cleared[] = $missing($what, $e);
            }
        }
        // Supplier feeds are not fetched from staging (their URLs may carry the supplier's credentials and rate limits).
        $what = self::say('detach_feeds', 'supplier feeds disabled');
        try {
            $cleared[] = $what . ' (' . $db->exec('UPDATE feeds SET enabled = 0 WHERE enabled <> 0') . ')';
        } catch (PDOException $e) {
            $cleared[] = $missing($what, $e);
        }
        return $cleared;
    }

    /**
     * R66 (review 26, medium 7): a store's own settings in stores.json override config.php (IncidentMonitor merges the
     * store's incident_alerts over the global one), so the reset config still alerted live's Telegram chat and mailed
     * live's merchant from staging. The same outbound keys are removed from every store and from the file's root.
     * @return list<string> what was removed ("store.key")
     */
    private static function detachStores(string $file, array $within): array
    {
        if (is_link($file) || !is_file($file)) return [];
        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data)) return [];
        $keys = array_merge(self::RESET, ['telegram'], ...array_map(static fn(array $g): array => $g['keys'], array_values(self::paymentGroups())));
        $removed = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                unset($data[$key]);
                $removed[] = $key;
            }
        }
        foreach (is_array($data['stores'] ?? null) ? array_keys($data['stores']) : [] as $id) {
            if (!is_array($data['stores'][$id])) continue;
            foreach ($keys as $key) {
                if (array_key_exists($key, $data['stores'][$id])) {
                    unset($data['stores'][$id][$key]);
                    $removed[] = "{$id}.{$key}";
                }
            }
        }
        if ($removed !== []) {
            self::writeFile($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", fileperms($file) & 0777, $within);
        }
        return $removed;
    }

    /**
     * A refresh replaces the MySQL database only when it is this copy's: it holds DB_MARKER_TABLE naming $target. A
     * database without it (another shop's, or a copy made before R66) is left alone with the reason.
     */
    public static function assertOwnDatabase(PDO $server, string $database, string $target): void
    {
        $quoted = '`' . str_replace('`', '``', $database) . '`';
        $unmarked = "MySQL database {$database} is not marked as a staging copy (" . self::DB_MARKER_TABLE . '): refused to replace it.'
            . ' If it really is this staging copy (made before R66), drop it yourself and run --refresh again';
        try {
            $owner = $server->query('SELECT target FROM ' . $quoted . '.' . self::DB_MARKER_TABLE . ' LIMIT 1')->fetchColumn();
        } catch (PDOException $e) {
            throw new RuntimeException($unmarked, 0, $e);
        }
        if ($owner === false) throw new RuntimeException($unmarked);
        if (self::normal((string)$owner) !== self::normal($target)) {
            throw new RuntimeException("MySQL database {$database} is the staging copy in {$owner}, not in {$target}: refused to replace it");
        }
    }

    /**
     * R66 (review 26, medium 7): the live shop's daily duty to its staging copy in $target (cli/staging-clone.php
     * --maintain): live's GDPR erasures since the copy's cursor are applied there (StagingErasures); once the copy is
     * past its retention its database and the personal data in its private directory are deleted instead.
     * R68 (review round 27, medium M1/M2): everything is taken from live's own record of the copy (StagingRegistry), never
     * from the copy's marker or config.php, which the staging site can write; a copy made before R68 is recorded once from
     * its marker only when it sits in the default private directory (StagingClone::adopt()).
     * @param null|callable(list<array>): array $applyOnCopy applies the erasures on the copy (default: live's own
     *     cli/staging-erasures.php on the copy's database; tests pass their own)
     * @return list<string>
     */
    public static function maintain(string $root, string $target, array $live, PDO $liveDb, ?callable $applyOnCopy = null, ?int $now = null): array
    {
        $root = self::normal((string)(realpath($root) ?: $root));
        $target = self::absolute($target, '--target');
        $livePrivate = self::normal((string)($live['private_runtime_dir'] ?? ''));
        if ($livePrivate === '') throw new InvalidArgumentException(self::say('no_private', 'The live config has no private_runtime_dir'));
        return StagingRegistry::withLock($livePrivate, static function () use ($root, $target, $live, $livePrivate, $liveDb, $applyOnCopy, $now): array {
            $record = StagingRegistry::find($livePrivate, $target) ?? self::adopt($root, $target, $live, $livePrivate);
            return self::maintainRecord($root, $record, $live, $livePrivate, $liveDb, $applyOnCopy, $now);
        });
    }

    /**
     * R68 (review round 27, medium M3): every copy live recorded, whatever became of the last request in the admin (a
     * failed refresh, a job the web worker's time limit killed, a new target or database left the old copy unmaintained
     * for good). $adopt: targets of copies made before R68 to record first (the admin's last one). A copy under a URL
     * path is also probed (exposureProbe()) for the nginx include.
     * @param list<string> $adopt
     * @param null|callable(string): int $probe HTTP status of a GET of a URL (0: no answer); null: not probed
     * @return array<string, array{lines: list<string>, error: string}> per copy (its target)
     */
    public static function maintainAll(string $root, array $live, PDO $liveDb, array $adopt = [], ?callable $probe = null, ?callable $applyOnCopy = null, ?int $now = null): array
    {
        $root = self::normal((string)(realpath($root) ?: $root));
        $livePrivate = self::normal((string)($live['private_runtime_dir'] ?? ''));
        if ($livePrivate === '') return [];
        return StagingRegistry::withLock($livePrivate, static function () use ($root, $live, $livePrivate, $liveDb, $adopt, $probe, $applyOnCopy, $now): array {
            $results = [];
            foreach ($adopt as $target) {
                try {
                    $target = self::absolute($target, 'target');
                    if (StagingRegistry::find($livePrivate, $target) === null && self::marker($target) !== null) self::adopt($root, $target, $live, $livePrivate);
                } catch (Throwable $e) {
                    $results[$target] = ['lines' => [], 'error' => Str::clip($e->getMessage(), 500)];
                }
            }
            foreach (StagingRegistry::all($livePrivate) as $record) {
                $target = (string)$record['target'];
                if (($record['purged_at'] ?? '') !== '') continue;
                try {
                    $results[$target] = ['lines' => self::maintainRecord($root, $record, $live, $livePrivate, $liveDb, $applyOnCopy, $now), 'error' => ''];
                    $record = StagingRegistry::find($livePrivate, $target) ?? $record;
                    if ($probe !== null && ($record['purged_at'] ?? '') === '' && (string)($record['nginx_prefix'] ?? '') !== '') {
                        $record = ['exposed' => self::exposureProbe($record, $probe), 'probed_at' => gmdate('c')] + $record;
                        StagingRegistry::save($livePrivate, $record);
                    }
                } catch (Throwable $e) {
                    $results[$target] = ['lines' => [], 'error' => Str::clip($e->getMessage(), 500)];
                    StagingRegistry::save($livePrivate, ['maintenance_error' => Str::clip($e->getMessage(), 500), 'maintained_at' => gmdate('c')] + $record);
                }
            }
            return $results;
        });
    }

    /** @return list<string> */
    private static function maintainRecord(string $root, array $record, array $live, string $livePrivate, PDO $liveDb, ?callable $applyOnCopy, ?int $now): array
    {
        $target = (string)$record['target'];
        if (($record['purged_at'] ?? '') !== '') return [self::say('m_expired', 'expired: the staging copy\'s personal data was deleted on {date}; refresh it to use it again', ['date' => $record['purged_at']])];
        // The copy may have shortened its own retention (its config, read as data); it never lengthens live's.
        $expires = strtotime((string)($record['expires_at'] ?? '')) ?: 0;
        $own = StagingRegistry::configData($target . '/config.php');
        $ownExpires = is_array($own) ? strtotime((string)($own['staging']['expires_at'] ?? '')) : false;
        if ($ownExpires !== false && $ownExpires < $expires) $expires = $ownExpires;
        if (($now ?? time()) >= $expires) return self::purge($root, $record, $live, $livePrivate);
        $done = static function (array $lines) use ($livePrivate, &$record): array {
            StagingRegistry::save($livePrivate, ['maintenance_error' => '', 'maintained_at' => gmdate('c')] + $record);
            return $lines;
        };
        $kept = self::say('m_kept', 'personal data kept until {until}', ['until' => gmdate('c', $expires)]);
        if ($record['driver'] === 'sqlite' && !is_file((string)$record['db_sqlite_path'])) return $done([self::say('m_no_db', 'the copy has no database (its clone did not finish); {kept}', ['kept' => $kept])]);
        $erasures = StagingErasures::since($liveDb, (int)($record['erasures_after_id'] ?? 0));
        if ($erasures === []) return $done([self::say('m_no_erasures', 'no live erasures since the last run; {kept}', ['kept' => $kept])]);
        $result = ($applyOnCopy ?? static fn(array $e): array => self::runErasures($root, $livePrivate, $target, $e))($erasures);
        $record['erasures_after_id'] = max(array_column($erasures, 'id'));
        $lines = [self::say('m_applied', 'live erasures applied on staging: {accounts} accounts, {guests} guests, {skipped} not on the copy',
            ['accounts' => (int)($result['customers'] ?? 0), 'guests' => (int)($result['guests'] ?? 0), 'skipped' => (int)($result['skipped'] ?? 0)])];
        // The copy's marker shows its cursor too (informational; live never reads it back).
        $marker = self::marker($target);
        if ($marker !== null) {
            try {
                self::writeMarker($target, ['erasures_after_id' => $record['erasures_after_id']] + $marker);
            } catch (RuntimeException $e) {
                Logger::exception('staging.marker_write_failed', $e);
            }
        }
        // A guest is found on the copy by live's salted hash: a salt live made after the clone is not the copy's.
        $salt = static function (array $c): string {
            if ((string)($c['gdpr_hash_salt'] ?? '') !== '') return 'config:' . $c['gdpr_hash_salt'];
            $file = (string)($c['gdpr_salt_file'] ?? '');
            return 'file:' . ($file !== '' && is_file($file) && !is_link($file) ? trim((string)DataOverrides::readRegularFile($file)) : '');
        };
        $copy = StagingRegistry::configData(StagingRegistry::configFile($livePrivate, $target)) ?? [];
        if (in_array(null, array_column($erasures, 'customer_id'), true) && !hash_equals($salt($live), $salt($copy))) {
            $lines[] = self::say('m_salt', 'WARNING: the copy has another GDPR salt than live (live made its salt after the clone), so erased guests cannot be found on'
                . ' it: refresh the copy');
        }
        return $done($lines);
    }

    /**
     * R68 (review round 27, medium M1): a copy made before R68 has no record on live's side. It is recorded once from its
     * marker (data), and only when its private directory is the default one next to live's (what Admin → Alerts &
     * integrations always used): any other path is the copy's word alone, and live would delete there. Its config, as
     * live records it, is made again from live's config, as the clone made it.
     */
    private static function adopt(string $root, string $target, array $live, string $livePrivate): array
    {
        $marker = self::marker($target);
        if ($marker === null || self::normal((string)($marker['source'] ?? '')) !== $root) throw new InvalidArgumentException("{$target} is no staging copy of this shop");
        $private = self::normal((string)($marker['private'] ?? ''));
        $default = dirname($livePrivate) . '/' . basename($livePrivate) . '-staging';
        if ($private !== $default) {
            throw new RuntimeException("The staging copy in {$target} was made before R68 with the private directory {$private}: the live shop has no record of it"
                . ' and does not take a path to delete from the copy itself. Refresh it once (php cli/staging-clone.php --refresh --target=' . $target
                . " --private-dir={$private} …) so the live shop records it");
        }
        $driver = in_array($marker['driver'] ?? '', ['sqlite', 'mysql'], true) ? (string)$marker['driver'] : (string)($live['db_driver'] ?? 'sqlite');
        $database = (string)($marker['mysql_database'] ?? '');
        if ($driver === 'mysql' && !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database)) throw new RuntimeException("The staging copy in {$target} names no valid MySQL database");
        $url = (string)($marker['url'] ?? '');
        if (!preg_match('#^https?://[^/?\#\s]+(/[^?\#\s]*)?$#i', $url)) $url = rtrim((string)($live['app_url'] ?? 'https://staging.invalid'), '/') . '/staging';
        $limit = time() + self::RETENTION_DAYS * 86400;
        $expires = strtotime((string)($marker['expires_at'] ?? '')) ?: (($cloned = strtotime((string)($marker['cloned_at'] ?? ''))) !== false ? $cloned + self::RETENTION_DAYS * 86400 : time());
        $warnings = $outside = [];
        $config = self::config($root, $target, $livePrivate, $private, $url, $live, (array)(require $root . '/config.example.php'), null, $warnings, $outside);
        if ($driver === 'mysql') $config['db_name'] = $database;
        $config['staging'] = ['enabled' => true, 'user' => 'staging', 'password_hash' => '', 'source' => $root, 'cloned_at' => (string)($marker['cloned_at'] ?? ''),
            'expires_at' => gmdate('c', min($expires, $limit))];
        $record = ['target' => $target, 'private' => $private, 'url' => $url, 'driver' => $driver,
            'db_sqlite_path' => $driver === 'sqlite' ? $private . '/db/shop.sqlite' : '', 'mysql_database' => $driver === 'mysql' ? $database : '',
            'cloned_at' => (string)($marker['cloned_at'] ?? ''), 'expires_at' => $config['staging']['expires_at'],
            'erasures_after_id' => (int)($marker['erasures_after_id'] ?? 0), 'password_hash' => '', 'nginx_prefix' => rtrim((string)parse_url($url, PHP_URL_PATH), '/'),
            'status' => 'adopted', 'adopted_at' => gmdate('c')];
        StagingRegistry::save($livePrivate, $record, $config);
        return $record;
    }

    /**
     * R68 (review round 27, medium M2): live's own cli/staging-erasures.php (not the copy's, which the staging site can
     * change) on the copy's database and private directory, through the copy's config as live recorded it, with an
     * environment of its own: none of live's variables (credentials, BBE_ADMIN_IDENTITY_KEY) reach it.
     * @return array{customers: int, guests: int, skipped: int}
     */
    private static function runErasures(string $root, string $livePrivate, string $target, array $erasures): array
    {
        $configFile = StagingRegistry::configFile($livePrivate, $target);
        if (is_link($configFile) || !is_file($configFile)) throw new RuntimeException('The live shop has no recorded config of the staging copy: refresh it');
        if (!function_exists('proc_open')) throw new RuntimeException('proc_open is disabled on this server: the staging copy cannot take live\'s erasures (it is still deleted when it expires)');
        [$command, $env] = self::erasureCommand($root, $configFile);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        if (!is_resource($process)) throw new RuntimeException('Cannot run cli/staging-erasures.php');
        fwrite($pipes[0], (string)json_encode($erasures));
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $result = json_decode(trim($out), true);
        if ($code !== 0 || !is_array($result)) throw new RuntimeException('Applying live\'s erasures on staging failed (' . $code . '): ' . trim($err !== '' ? $err : $out));
        return $result;
    }

    /**
     * The command that applies live's erasures on a copy, and its whole environment (only what PHP needs to start).
     * @return array{0: list<string>, 1: array<string, string>}
     */
    public static function erasureCommand(string $root, string $configFile): array
    {
        // R66: from the web worker (operations.web_worker) PHP_BINARY is php-fpm or the web server, not the PHP command line.
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php');
        $env = [];
        foreach (['PATH', 'LANG', 'LC_ALL', 'TMPDIR', 'SYSTEMROOT'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') $env[$name] = $value;
        }
        $env['PATH'] ??= '/usr/local/bin:/usr/bin:/bin';
        return [[$php, self::normal($root) . '/cli/staging-erasures.php', '--config=' . $configFile], $env];
    }

    /**
     * R68 (review round 27, medium M1): deletes the copy's database and personal data at the paths live recorded, and
     * only when none of them is live's (purgeRefusal()). Was: paths from the copy's marker and config.php, checked only
     * against each other — a copy that named live's private directory had live's database and backups deleted.
     * @return list<string>
     */
    private static function purge(string $root, array $record, array $live, string $livePrivate): array
    {
        if (($why = self::purgeRefusal($root, $record, $live)) !== null) throw new RuntimeException($why);
        $target = (string)$record['target'];
        $private = self::normal((string)$record['private']);
        $lines = [];
        if ($record['driver'] === 'mysql') {
            $database = (string)$record['mysql_database'];
            $server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', (string)($live['db_host'] ?? ''), (int)($live['db_port'] ?? 3306)),
                (string)($live['db_user'] ?? ''), (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $exists->execute([$database]);
            if ((int)$exists->fetchColumn() > 0) {
                self::assertOwnDatabase($server, $database, $target);
                $server->exec('DROP DATABASE `' . $database . '`');
                $lines[] = self::say('m_mysql_deleted', 'MySQL database {db} deleted', ['db' => $database]);
            }
        } else {
            $db = self::normal((string)$record['db_sqlite_path']);
            if (self::discardSqlite($db, $private)) $lines[] = self::say('m_sqlite_deleted', 'SQLite copy {path} deleted', ['path' => $db]);
        }
        // Invoices, mails in the log sink, queued jobs and sessions name customers too.
        foreach (['invoices', 'logs', 'jobs', 'sessions', 'cache', 'backups', 'updates', 'restore-recovery'] as $dir) {
            if (is_dir($private . '/' . $dir) && !is_link($private . '/' . $dir)) {
                self::removeTree($private . '/' . $dir);
                $lines[] = self::say('m_dir_deleted', '{dir}/ deleted', ['dir' => $dir]);
            }
        }
        StagingRegistry::save($livePrivate, ['purged_at' => gmdate('c'), 'maintenance_error' => '', 'maintained_at' => gmdate('c')] + $record);
        return ['expired: past its retention, the staging copy\'s personal data was deleted (' . ($lines !== [] ? implode(', ', $lines) : 'nothing left') . '); refresh it to use it again'];
    }

    /** Why the recorded paths of a copy must not be deleted (null = they may): one of them is, holds or is inside live's. */
    public static function purgeRefusal(string $root, array $record, array $live): ?string
    {
        $private = self::normal((string)($record['private'] ?? ''));
        if (!preg_match('#^(?:/|[A-Za-z]:/)#', $private) || preg_match('#(?:^|/)\.\.?(?:/|$)#', $private) || $private === '/') return "The staging private directory {$private} is not an absolute path: nothing deleted";
        if (is_link($private) || (file_exists($private) && self::normal((string)realpath($private)) !== $private)) return "The staging private directory {$private} is or passes a symbolic link: nothing deleted";
        if (($taken = self::liveOverlap($private, self::normal((string)(realpath($root) ?: $root)), $live)) !== null) {
            return "The staging private directory {$private} overlaps the live shop's {$taken}: nothing deleted";
        }
        if (($record['driver'] ?? '') === 'mysql') {
            $database = (string)($record['mysql_database'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) || strcasecmp($database, (string)($live['db_name'] ?? '')) === 0) return 'The staging database name is the live one or invalid: nothing deleted';
            return null;
        }
        $db = self::normal((string)($record['db_sqlite_path'] ?? ''));
        $liveDb = self::normal((string)($live['db_sqlite_path'] ?? ''));
        if (!str_starts_with($db, $private . '/') || $db === $liveDb || ($liveDb !== '' && self::normal((string)realpath($liveDb)) === self::normal((string)realpath($db)))) {
            return 'The staging SQLite database is not inside its private directory, or is live\'s: nothing deleted';
        }
        // The staging account owns its private directory: a db/ it swapped for a link would take the delete elsewhere.
        $dir = dirname($db);
        if (is_link($dir) || (file_exists($dir) && self::normal((string)realpath($dir)) !== $dir)) return "The staging database directory {$dir} is or passes a symbolic link: nothing deleted";
        return null;
    }

    /**
     * The live path $path collides with (null: none): live's root and private directory may neither contain it, be it nor
     * lie inside it; any other directory or file live's config names (database, backups, jobs, invoices …) may not be it
     * or lie inside it.
     */
    private static function liveOverlap(string $path, string $root, array $live): ?string
    {
        $mine = array_unique(array_filter([self::normal($path), file_exists($path) ? self::normal((string)realpath($path)) : '']));
        $taken = [self::normal($root) => true, self::normal((string)($live['private_runtime_dir'] ?? '')) => true];
        foreach ($live as $key => $value) {
            if (is_string($value) && preg_match('/_(?:dir|path|file)$/D', (string)$key) && preg_match('#^(?:/|[A-Za-z]:[\\\\/])#', $value)) $taken[self::normal($value)] ??= false;
        }
        foreach ($taken as $livePath => $both) {
            $livePath = (string)$livePath;
            if ($livePath === '') continue;
            foreach (array_unique(array_filter([$livePath, file_exists($livePath) ? self::normal((string)realpath($livePath)) : ''])) as $own) {
                foreach ($mine as $candidate) {
                    if ($candidate === $own || $candidate === '/' || str_starts_with($own . '/', $candidate . '/')) return $livePath;
                    if ($both && str_starts_with($candidate . '/', $own . '/')) return $livePath;
                }
            }
        }
        return null;
    }

    /**
     * R68 (review round 27, low): whether the copy under a URL path serves its code (true), refuses it (false) or is
     * not known (null). live's nginx rules match only the root, and nginx-staging.conf is included by hand: until then
     * /<path>/vendor, /cli and /src were open. A file of the copy's vendor/bbf other than its browser assets is asked
     * for: 403/404 (or 401) is refused.
     * @param callable(string): int $status HTTP status of a GET of a URL (0: no answer)
     */
    public static function exposureProbe(array $record, callable $status): ?bool
    {
        $target = (string)($record['target'] ?? '');
        foreach (['README.md', 'LICENSE', 'CHANGELOG.md'] as $file) {
            if (!is_file($target . '/vendor/bbf/' . $file)) continue;
            $code = $status(rtrim((string)$record['url'], '/') . '/vendor/bbf/' . $file);
            if ($code >= 200 && $code < 300) return true;
            return in_array($code, [401, 403, 404], true) ? false : null;
        }
        return null;
    }

    /** The default probe: a GET without redirects or proxies, 5 seconds at most. */
    public static function httpStatus(string $url): int
    {
        if (!function_exists('curl_init') || !preg_match('#^https?://#i', $url)) return 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_NOBODY => false, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROXY => '', CURLOPT_RANGE => '0-0', CURLOPT_USERAGENT => 'BareBonesEshop-StagingProbe/1']);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    /**
     * Warnings about the copies live recorded, for the admin page and the doctor: one served under a URL path whose code
     * is open (or not yet known to be closed: the nginx include), and one whose daily maintenance failed.
     * @return list<array{status: string, name: string, message: string, action: string, vars: array<string, string>}>
     */
    public static function warnings(array $live, bool $nginx = false): array
    {
        $livePrivate = self::normal((string)($live['private_runtime_dir'] ?? ''));
        if ($livePrivate === '' || isset($live['staging'])) return [];
        $out = [];
        foreach (StagingRegistry::all($livePrivate) as $record) {
            if (($record['purged_at'] ?? '') !== '') continue;
            $exposed = $record['exposed'] ?? null;
            $url = (string)($record['url'] ?? '');
            if ((string)($record['nginx_prefix'] ?? '') !== '' && ($exposed === true || ($exposed === null && $nginx))) {
                $include = (string)($record['nginx_include'] ?? '') !== '' ? (string)$record['nginx_include'] : $record['private'] . '/nginx-staging.conf';
                $out[] = ['status' => 'warn', 'name' => 'staging_exposed', 'vars' => ['url' => $url, 'file' => $include],
                    'message' => "The staging copy {$url} " . ($exposed === true ? 'serves' : 'may serve') . ' its code (vendor/, cli/, src/, uploads/*.php) to anyone:'
                        . ' on nginx live\'s rules match only the root.',
                    'action' => "Include {$include} as the first line of live's server block and reload nginx. This warning stays until a request to"
                        . " {$url}/vendor/… is refused (the worker checks daily)."];
            }
            if ((string)($record['maintenance_error'] ?? '') !== '') {
                $out[] = ['status' => 'warn', 'name' => 'staging_maintenance_failed', 'vars' => ['url' => $url, 'error' => (string)$record['maintenance_error']],
                    'message' => "The daily maintenance of the staging copy {$url} failed: {$record['maintenance_error']}",
                    'action' => 'Fix the cause or refresh the copy: until then live\'s GDPR erasures do not reach it (it is still deleted when it expires).'];
            }
        }
        return $out;
    }

    /** The marker of the staging copy in $target (null: none, or not one). */
    public static function marker(string $target): ?array
    {
        $file = self::normal($target) . '/' . self::MARKER;
        if (is_link($file) || !is_file($file)) return null;
        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public static function writeMarker(string $target, array $data): void
    {
        $target = self::normal($target);
        self::writeFile($target . '/' . self::MARKER, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0644, [$target]);
    }

    /**
     * R66 (review 26, medium 7): live's nginx server block (deploy/nginx.conf) anchors every rule at the root, so a copy
     * under /test got none of them: /test/vendor, /test/cli, /test/src, /test/stores.json were served and a PHP file in
     * /test/uploads ran. This is the same block for the prefix (denies, uploads sandbox, rewrites, PHP, staging's own
     * redirect.php), to include as the first line of live's server block: its regex locations then match first.
     */
    public static function nginxSnippet(string $nginxConf, string $prefix): string
    {
        if (!preg_match('#^(?:/[A-Za-z0-9_-]+)+$#D', $prefix)) throw new InvalidArgumentException("Unsupported staging URL path {$prefix}");
        if (!preg_match('/^server\s*\{\s*$(.*)^\}\s*$/ms', $nginxConf, $m)) throw new RuntimeException('deploy/nginx.conf has no server block');
        $out = ["# Staging copy under {$prefix}/ (cli/staging-clone.php, " . gmdate('c') . ").", "# include this file as the FIRST line inside live's server { } block."];
        $depth = 0;
        foreach (explode("\n", $m[1]) as $line) {
            $line = rtrim($line);
            $trimmed = ltrim($line);
            if ($depth === 0 && preg_match('/^(?:listen|server_name|root|index|autoindex|client_max_body_size)\b/', $trimmed)) continue;
            if ($depth === 0) {
                $line = preg_replace([
                    '/^(\s*location\s+~\*?\s+)\^\//',            // ^/x          -> ^/test/x
                    '/^(\s*location\s+~\*?\s+)\(\?:\^\|\/\)/',   // (?:^|/)x     -> ^/test/(?:.*/)?x
                    '/^(\s*location\s+~\*?\s+)(\\\\\.)/',        // \.ext$       -> ^/test/.*\.ext$
                    '#^(\s*location\s+\^~\s+)/#',
                    '#^(\s*location\s+=\s+)/(\s)#',
                    '#^(\s*location\s+)/(\s*\{)#',
                    '#(rewrite\s+\^\s+)/index\.php#',
                ], [
                    '${1}^' . $prefix . '/',
                    '${1}^' . $prefix . '/(?:.*/)?',
                    '${1}^' . $prefix . '/.*${2}',
                    '${1}' . $prefix . '/',
                    '${1}' . $prefix . '/${2}',
                    '${1}' . $prefix . '/${2}',
                    '${1}' . $prefix . '/index.php',
                ], $line);
                if (preg_match('#^\s*location\s+=\s+' . preg_quote($prefix, '#') . '/\s#', (string)$line)) $out[] = "    location = {$prefix} { return 301 {$prefix}/; }";
            }
            // Rewrites at any depth (the redirect location's own sends the path to staging's redirect.php).
            $line = preg_replace('#^(\s*rewrite\s+)\^/(\S*\s+)/#', '${1}^' . $prefix . '/${2}' . $prefix . '/', (string)$line);
            $line = str_replace('@redirect', '@bbe_staging_redirect', (string)$line);
            $depth += substr_count($trimmed, '{') - substr_count($trimmed, '}');
            $out[] = $line;
        }
        return implode("\n", $out) . "\n";
    }

    /** The Redis queue prefix of the staging copy in $target: its own, and another one for each copy. */
    public static function redisPrefix(string $target): string
    {
        return self::REDIS_PREFIX . substr(hash('sha256', self::normal($target)), 0, 12) . ':queue:';
    }

    /**
     * Why a staging config must not open its Redis queue (null = it may): one whose prefix is not a staging one shares
     * live's queue (a copy made before R66, or a prefix edited back by hand). Checked before every connection.
     */
    public static function sharedQueueRefusal(array $cfg): ?string
    {
        if (($cfg['staging']['enabled'] ?? false) !== true) return null;
        $prefix = (string)($cfg['queue']['redis']['prefix'] ?? 'bbe:queue:');
        if (str_starts_with($prefix, self::REDIS_PREFIX)) return null;
        return "This staging copy uses the Redis queue prefix {$prefix}, which the live shop may share: refused, so neither runs "
            . "the other's jobs. Run php cli/staging-clone.php --refresh (or set queue.redis.prefix to a " . self::REDIS_PREFIX . '… one).';
    }

    /** Copies a file or a tree (no links, nothing inside $skip); returns the number of files. */
    /** The top-level entries of the live root the copy takes: code directories and code files, never a config or secret. */
    public static function liveCodeEntries(string $root, string $target): array
    {
        $entries = [];
        foreach ((array)scandir($root) as $entry) {
            $entry = (string)$entry;
            if ($entry === '.' || $entry === '..' || in_array($entry, self::NEVER_COPIED, true)) continue;
            $source = $root . '/' . $entry;
            if (is_link($source)) continue;
            if (is_dir($source) ? !in_array($entry, self::CODE_DIRS, true) : (!preg_match(self::CODE_FILE, $entry) || preg_match(self::SECRET_FILE, $entry)
                || (preg_match('/\.(?:php|json|txt)$/iD', $entry) && !in_array($entry, self::SHIPPED_ROOT_FILES, true)))) continue;
            if ($source === $target || str_starts_with($target . '/', $source . '/')) continue;
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * R66 (review 26, low): why the disk cannot take the copy (null = it can). The code, uploads, private files and the
     * SQLite database are counted against the free space where the staging web root and private directory are (both on one
     * filesystem: together), with SPACE_MARGIN to spare. Was: a full disk was found by a copy failing half way, or by the
     * live shop on the same disk failing to write.
     * @param (callable(string): (float|false))|null $free free bytes of the filesystem holding a directory (disk_free_space)
     */
    public static function spaceRefusal(array $plan, ?callable $free = null, int $databaseBytes = 0): ?string
    {
        $free ??= static fn(string $dir): float|false => @disk_free_space($dir);
        $code = 0;
        foreach (self::liveCodeEntries($plan['root'], $plan['target']) as $entry) $code += self::treeBytes($plan['root'] . '/' . $entry);
        if (($plan['live_uploads'] ?? '') !== '') $code += self::treeBytes((string)$plan['live_uploads']);
        $private = 0;
        if (is_dir($plan['live_private'])) {
            foreach ((array)scandir($plan['live_private']) as $entry) {
                if ($entry === '.' || $entry === '..' || in_array($entry, self::PRIVATE_SKIPPED, true)) continue;
                $private += self::treeBytes($plan['live_private'] . '/' . $entry);
            }
        }
        if ($plan['driver'] === 'sqlite' && is_file((string)($plan['live_sqlite'] ?? ''))) $private += (int)filesize((string)$plan['live_sqlite']);
        // R68 (review round 27, low): a MySQL shop's dump goes to the private directory first.
        $private += max(0, $databaseBytes);
        $needs = [];
        foreach ([[$plan['target'], $code], [$plan['private'], $private]] as [$dir, $bytes]) {
            $existing = $dir;
            while (!is_dir($existing) && dirname($existing) !== $existing) $existing = dirname($existing);
            $stat = @stat($existing);
            $device = is_array($stat) ? (string)$stat['dev'] : $existing;
            $needs[$device] = ['dir' => $existing, 'bytes' => ($needs[$device]['bytes'] ?? 0) + $bytes];
        }
        foreach ($needs as ['dir' => $dir, 'bytes' => $bytes]) {
            $available = $free($dir);
            $wanted = (int)ceil($bytes * 1.1) + self::SPACE_MARGIN;
            if ($available !== false && $available < $wanted) {
                return self::say('space', 'Not enough free disk space for the staging copy in {dir}: it needs about {needs} MB, {free} MB are free',
                    ['dir' => $dir, 'needs' => (int)ceil($wanted / 1048576), 'free' => (int)floor($available / 1048576)]);
            }
        }
        return null;
    }

    private static function treeBytes(string $path): int
    {
        if (is_link($path)) return 0;
        if (is_file($path)) return (int)filesize($path);
        if (!is_dir($path)) return 0;
        $bytes = 0;
        foreach ((array)scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') $bytes += self::treeBytes($path . '/' . $entry);
        }
        return $bytes;
    }

    private static function mirror(string $source, string $destination, array $skip, array $within): int
    {
        if (in_array(self::normal($source), $skip, true)) return 0;
        if (is_file($source)) {
            self::ensureDir(dirname($destination), 0755, $within);
            $tmp = self::tempBeside($destination);
            if (!copy($source, $tmp)) {
                @unlink($tmp);
                throw new RuntimeException("Cannot copy {$source}");
            }
            @chmod($tmp, fileperms($source) & 0777);
            self::replace($tmp, $destination, $within);
            return 1;
        }
        if (!is_dir($source)) return 0;
        self::ensureDir($destination, 0755, $within);
        $files = 0;
        foreach ((array)scandir($source) as $entry) {
            $entry = (string)$entry;
            if ($entry === '.' || $entry === '..' || is_link($source . '/' . $entry)) continue;
            $files += self::mirror($source . '/' . $entry, $destination . '/' . $entry, $skip, $within);
        }
        return $files;
    }

    /**
     * R66 (review 26, high 3): the staging tree is one the web user can write (the staging site must), so nothing written
     * there follows a link it planted (copy(), file_put_contents() and rename() did: root wrote the web user's content to
     * /root/.ssh/authorized_keys). A directory is created or must be a real one inside $within; a file is written under a
     * random new name (exclusive create: no link can be there) and renamed over the destination, which replaces a link
     * instead of writing through it.
     */
    private static function ensureDir(string $dir, int $mode, array $within): void
    {
        $dir = self::normal($dir);
        $base = null;
        foreach ($within as $root) {
            $root = self::normal($root);
            if ($dir === $root || str_starts_with($dir, $root . '/')) $base = $root;
        }
        if ($base === null) throw new RuntimeException("{$dir} is outside the staging directories");
        if (is_link($base)) throw new RuntimeException("{$base} is a symbolic link: refused (the staging copy never writes through a link)");
        if (!is_dir($base) && !@mkdir($base, $mode, true) && !is_dir($base)) throw new RuntimeException("Cannot create {$base}");
        $path = $base;
        foreach ($dir === $base ? [] : explode('/', substr($dir, strlen($base) + 1)) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) throw new RuntimeException("{$path} is a symbolic link: refused (the staging copy never writes through a link)");
            if (!is_dir($path) && !@mkdir($path, $mode) && !is_dir($path)) throw new RuntimeException("Cannot create {$path}");
            clearstatcache(true, $path);
            if (is_link($path) || !is_dir($path)) throw new RuntimeException("{$path} is not a directory");
        }
    }

    private static function writeFile(string $path, string $content, int $mode, array $within): void
    {
        self::ensureDir(dirname($path), 0755, $within);
        $tmp = self::tempBeside($path);
        $handle = @fopen($tmp, 'xb');
        if ($handle === false) throw new RuntimeException("Cannot write {$path}");
        $ok = fwrite($handle, $content) === strlen($content) && fflush($handle);
        fclose($handle);
        if (!$ok) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write {$path}");
        }
        @chmod($tmp, $mode);
        self::replace($tmp, $path, $within);
    }

    private static function tempBeside(string $path): string
    {
        return dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(8)) . '.staging-tmp';
    }

    /** Renames $tmp over $path once its directory still resolves inside $within (a directory swapped meanwhile is refused). */
    private static function replace(string $tmp, string $path, array $within): void
    {
        $real = self::normal((string)realpath(dirname($tmp)));
        $inside = false;
        foreach ($within as $root) {
            $root = self::normal((string)(realpath($root) ?: $root));
            if ($real === $root || str_starts_with($real, $root . '/')) $inside = true;
        }
        if (!$inside || is_link($tmp) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write {$path}" . ($inside ? '' : ': its directory left the staging directories'));
        }
    }

    /**
     * Root makes the copy only where no other account can change anything (cli_not_root_only()); otherwise as the owner of
     * the staging directories, which also leaves a copy the staging site can use (all root's before).
     */
    private static function notAsRootThere(array $plan, callable $log): void
    {
        $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($euid !== 0) return;
        foreach ([$plan['private'], $plan['target']] as $dir) {
            if (is_link($dir)) throw new RuntimeException("{$dir} is a symbolic link: refused");
            $stat = @lstat($dir);
            if (!is_array($stat) || (int)$stat['uid'] === 0) continue;
            $user = posix_getpwuid((int)$stat['uid']);
            $gid = (int)$stat['gid'] !== 0 ? (int)$stat['gid'] : (is_array($user) ? (int)$user['gid'] : 0);
            if (!is_array($user) || $gid === 0 || !function_exists('cli_switch_to')) {
                throw new RuntimeException("Running as root: run the clone as the owner of {$dir} (sudo -u <owner> php cli/staging-clone.php …)");
            }
            cli_switch_to((int)$stat['uid'], $gid, (string)$user['name'], (string)$user['dir'], "the owner of the staging directory {$dir}",
                static function (string $why): never {
                    throw new RuntimeException("Running as root and {$why}: run the clone as the account the staging site runs as");
                });
            return;
        }
        if (!function_exists('cli_not_root_only')) throw new RuntimeException('Running as root: run the clone as the account the staging site runs as');
        foreach ([$plan['target'], $plan['private']] as $dir) {
            $probe = $dir;
            while (!file_exists($probe) && dirname($probe) !== $probe) $probe = dirname($probe);
            $why = cli_not_root_only($probe);
            if ($why !== null) {
                throw new RuntimeException("Running as root, but {$why}: root would write where another account can plant links. Run the clone as the"
                    . ' account the staging site runs as (sudo -u <user> php cli/staging-clone.php …), or give it the staging directories first');
            }
        }
        $log('NOTICE: made as root in directories only root can change: the copy is root\'s. Give the staging directory and its private'
            . ' directory to the account the web server runs as (chown -R) before you use it');
    }

    /**
     * R71 (review round 30, high 2): deletes the copy's SQLite database with its -wal/-shm/-journal. Its directory (unless it
     * is the private directory itself) goes as a whole through discard(), so a db/ swapped for a link to live's directory
     * loses only the link (was: unlink() of each file by path). Returns whether the database file was there.
     */
    private static function discardSqlite(string $db, string $private): bool
    {
        $dir = dirname($db);
        self::assertOwnDirs($private, $dir);
        $existed = is_link($db) || file_exists($db);
        if ($dir !== $private && str_starts_with($dir, $private . '/')) {
            self::assertOwnDirs(dirname($dir));
            self::discard(dirname($dir), basename($dir));
        } else {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) self::discard($dir, basename($db) . $suffix);
            // R73 (review round 31, low 13): and the snapshot a killed restore left (.<db>.<random>.staging-new[-wal…]).
            $left = '/^' . preg_quote('.' . basename($db) . '.', '/') . '[0-9a-f]{16}\.staging-new(-wal|-shm|-journal)?$/';
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
                if (preg_match($left, $name)) self::discard($dir, $name);
            }
        }
        return $existed;
    }

    /**
     * R71 (review round 30, high 2): opens the copy's SQLite file $file without creating it (a directory swapped for a link
     * meanwhile has no file of that name) and checks that what is open is a file inside the copy's private directory and
     * not live's database.
     */
    private static function openOwnSqlite(string $file, string $private, string $liveSqlite): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        // R73 (review round 31, medium 9): Pdo\Sqlite's constants where PHP has them (PDO::SQLITE_* are deprecated in 8.5).
        $sqlite = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite::' : 'PDO::SQLITE_';
        if (defined($sqlite . 'ATTR_OPEN_FLAGS')) $options[constant($sqlite . 'ATTR_OPEN_FLAGS')] = constant($sqlite . 'OPEN_READWRITE');
        $db = new PDO('sqlite:' . $file, null, null, $options);
        $opened = '';
        foreach ($db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (($row['name'] ?? '') === 'main') $opened = (string)$row['file'];
        }
        $real = self::normal((string)realpath($opened));
        $home = self::normal((string)realpath($private));
        $a = $opened !== '' ? @stat($opened) : false;
        $b = $liveSqlite !== '' ? @stat($liveSqlite) : false;
        $isLive = is_array($a) && is_array($b) && (int)$a['ino'] !== 0 && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
        if ($opened === '' || $home === '' || !str_starts_with($real, $home . '/') || $isLive) {
            $db = null;
            throw new RuntimeException(self::say('opened_foreign', 'The staging database {path} opened as {opened}, which is not the copy\'s: refused, nothing was changed there',
                ['path' => $file, 'opened' => $opened]));
        }
        return $db;
    }

    /** R71 (review round 30, high 2): through discard() in a parent only this account may write (was: is_link(), then scandir() by path). */
    private static function removeTree(string $path): void
    {
        self::assertOwnDirs(dirname($path));
        self::discard(dirname($path), basename($path));
    }

    private static function absolute(string $path, string $name): string
    {
        $path = self::normal($path);
        if (!preg_match('#^(?:/|[A-Za-z]:/)#', $path) || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path) || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException(self::say('path_relative', '{name} must be an absolute path without . or .. segments', ['name' => $name]));
        }
        // R66 (review 26, high 3): a link there would take the copy (root's, before) to wherever it points.
        if (is_link($path)) throw new InvalidArgumentException(self::say('path_link', '{name} {path} is a symbolic link: give the real directory', ['name' => $name, 'path' => $path]));
        $real = realpath($path);
        return $real !== false ? self::normal($real) : $path;
    }

    private static function normal(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return $path === '/' ? $path : rtrim($path, '/');
    }
}

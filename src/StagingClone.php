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
    private const PRIVATE_SKIPPED = ['db', 'backups', 'updates', 'jobs', 'logs', 'cache', 'restore-recovery', MailSettings::FILE, PacketaSettings::FILE];
    public const MARKER = '.bbe-staging.json';
    private const REDIS_PREFIX = 'staging-';
    /**
     * R66 (review 26, medium 7): the copy holds live's customers. It is served (and its database kept) at most this
     * many days after the clone or refresh; --maintain (daily cron in the live shop) applies live's GDPR erasures to it
     * and deletes its database once it has expired.
     */
    public const RETENTION_DAYS = 30;
    /** The table that marks a MySQL database as this staging copy's: a refresh replaces no other database. */
    public const DB_MARKER_TABLE = 'bbe_staging_copy';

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
        if (!preg_match('#^https?://[^/?\#\s]+(/[^?\#\s]*)?$#i', $url)) throw new InvalidArgumentException('--url must be the absolute staging URL (https://shop.example/test)');
        if (strcasecmp(rtrim((string)($live['app_url'] ?? ''), '/'), $url) === 0) throw new InvalidArgumentException('--url is the live shop\'s app_url');
        if ($target === $root || str_starts_with($root . '/', $target . '/')) throw new InvalidArgumentException('The target is the live shop or one of its parent directories');
        if (str_starts_with($target, $root . '/')) {
            $first = explode('/', substr($target, strlen($root) + 1))[0];
            if (in_array($first, self::CODE_DIRS, true) || preg_match(self::CODE_FILE, $first)) throw new InvalidArgumentException("The target is inside the live shop's {$first}");
        }
        $livePrivate = self::normal((string)($live['private_runtime_dir'] ?? ''));
        if ($livePrivate === '') throw new InvalidArgumentException('The live config has no private_runtime_dir');
        $private = isset($opts['private_dir']) && $opts['private_dir'] !== '' ? self::absolute((string)$opts['private_dir'], '--private-dir')
            : dirname($livePrivate) . '/' . basename($livePrivate) . '-staging';
        if (is_link($private)) throw new InvalidArgumentException("The staging private directory {$private} is a symbolic link: give the real directory");
        foreach ([$livePrivate, $root] as $taken) {
            if ($private === $taken || str_starts_with($private . '/', $taken . '/') || str_starts_with($taken . '/', $private . '/')) {
                throw new InvalidArgumentException("The staging private directory {$private} overlaps the live {$taken}");
            }
        }
        if ($private === $target || str_starts_with($private . '/', $target . '/')) throw new InvalidArgumentException('The staging private directory must be outside the staging web root');

        $refresh = ($opts['refresh'] ?? false) === true;
        $marker = $target . '/' . self::MARKER;
        $existing = null;
        if (is_dir($target) && (array_diff((array)scandir($target), ['.', '..']) !== [])) {
            if (!is_file($marker)) throw new InvalidArgumentException("The target {$target} is not empty and is no staging copy: refused (a live shop may be there)");
            if (!$refresh) throw new InvalidArgumentException("The target {$target} is a staging copy already: refresh it with --refresh");
            $markerData = json_decode((string)file_get_contents($marker), true);
            if (!is_array($markerData) || self::normal((string)($markerData['source'] ?? '')) !== $root || self::normal((string)($markerData['private'] ?? '')) !== $private) {
                throw new InvalidArgumentException('The staging copy was made from another shop or with another private directory');
            }
            $existingFile = AppConfig::path($target);
            $existing = is_file($existingFile) ? (static fn(string $f): mixed => require $f)($existingFile) : null;
        }

        $driver = (string)($live['db_driver'] ?? 'sqlite');
        $mysqlDatabase = (string)($opts['mysql_database'] ?? '');
        if ($driver === 'mysql') {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $mysqlDatabase)) throw new InvalidArgumentException('A MySQL shop needs --mysql-database=<the second database for staging>');
            if (strcasecmp($mysqlDatabase, (string)($live['db_name'] ?? '')) === 0) throw new InvalidArgumentException('--mysql-database is the live database');
            // R66 (review 26, medium 7): a refresh drops and refills the database; it is only ever the one this copy made
            // (--refresh --mysql-database=<another shop's> dropped that shop's database).
            if (is_array($existing) && strcasecmp((string)($existing['db_name'] ?? ''), $mysqlDatabase) !== 0) {
                throw new InvalidArgumentException('--mysql-database is not the database of this staging copy (' . (string)($existing['db_name'] ?? '?') . '): a refresh replaces only its own');
            }
        } elseif ($driver !== 'sqlite') {
            throw new InvalidArgumentException("Unknown db_driver {$driver}");
        }
        $retention = (int)($opts['retention_days'] ?? self::RETENTION_DAYS);
        if ($retention < 1 || $retention > self::RETENTION_DAYS) throw new InvalidArgumentException('--retention-days must be 1 to ' . self::RETENTION_DAYS);

        $password = (string)($opts['password'] ?? '');
        // R66: Admin → Alerts & integrations queues the clone with the hash only (never the password in a queued job).
        $given = (string)($opts['password_hash'] ?? '');
        if ($given !== '' && (password_get_info($given)['algo'] ?? null) === null) throw new InvalidArgumentException('The staging password hash is not a password hash');
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : ($given !== '' ? $given : (string)($existing['staging']['password_hash'] ?? ''));
        if ($password !== '' && strlen($password) < 12) throw new InvalidArgumentException('The staging password must have at least 12 characters');
        if ($hash === '') throw new InvalidArgumentException('Set the staging password in STAGING_PASSWORD (at least 12 characters)');

        $warnings = [];
        $outside = [];
        $config = self::config($root, $target, $livePrivate, $private, $url, $live, $example, is_array($existing) ? $existing : null, $warnings, $outside);
        if ($driver === 'mysql') $config['db_name'] = $mysqlDatabase;
        $config['staging'] = ['enabled' => true, 'user' => (string)($existing['staging']['user'] ?? 'staging'), 'password_hash' => $hash,
            'source' => $root, 'cloned_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + $retention * 86400)];
        if (strcasecmp((string)parse_url($url, PHP_URL_HOST), (string)parse_url((string)($live['app_url'] ?? ''), PHP_URL_HOST)) === 0) {
            $warnings[] = 'The staging URL is on the live host: its pages (a theme or extension under test) run with live\'s origin. Its session is'
                . ' its own, but prefer a subdomain (https://staging.shop.example)';
        }
        // R66 (review 26, medium 7): the staging copy reads these as unset (Env::get()); put test ones into its config.php.
        foreach (Env::outboundNames() as $name) {
            $warnings[] = "Environment variable {$name} is set on this server: the staging copy ignores it (set a test value in its config.php if it needs one)";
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
            $warnings[] = "{$key} of live ({$path}) is outside its root and private directory: the staging copy uses {$config[$key]}";
        }
        foreach (self::paymentGroups() as $provider => $group) {
            $source = $existing !== null && ($group['test'])($existing) ? $existing : (($group['test'])($live) ? $live : null);
            foreach ($group['keys'] as $key) {
                if ($source !== null && array_key_exists($key, $source)) $config[$key] = $source[$key];
            }
            $configured = array_filter($group['keys'], static fn(string $k): bool => !in_array($live[$k] ?? '', ['', false, null, 'sandbox', 'demo', 'production'], true));
            if ($source === null && $configured !== []) $warnings[] = "Live {$provider} credentials are production ones: not copied (put {$provider} test credentials into the staging config.php to pay there)";
        }
        return $config;
    }

    /**
     * Makes (or refreshes) the copy. $log gets one line per step.
     * @param callable(string): void $log
     */
    public static function run(array $plan, callable $log): void
    {
        ['root' => $root, 'target' => $target, 'private' => $private] = $plan;
        self::notAsRootThere($plan, $log);
        $within = [$target, $private];
        self::ensureDir($target, 0755, [$target]);
        self::ensureDir($private, 0700, [$private]);
        @chmod($private, 0700);
        // A refresh starts from the live tree again: files live no longer has do not linger on staging.
        if (($short = self::spaceRefusal($plan)) !== null) throw new RuntimeException($short);
        if ($plan['refresh']) foreach (self::CODE_DIRS as $dir) self::removeTree($target . '/' . $dir);
        $copied = 0;
        foreach (self::liveCodeEntries($root, $target) as $entry) {
            $copied += self::mirror($root . '/' . $entry, $target . '/' . $entry, [$target, $private, $plan['live_private']], $within);
        }
        if (($plan['live_uploads'] ?? '') !== '' && is_dir($plan['live_uploads'])) {
            $copied += self::mirror($plan['live_uploads'], $target . '/uploads', [$target, $private, $plan['live_private']], $within);
        }
        foreach (['cache'] as $dir) self::ensureDir($target . '/' . $dir, 0755, $within);
        $log("code, themes, extensions and uploads: {$copied} files");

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
        $log("store settings, legal texts, invoices, downloads and secrets: {$privateCopied} files");
        foreach ([$private . '/stores.json', $target . '/stores.json'] as $stores) {
            $removed = self::detachStores($stores, $within);
            if ($removed !== []) $log('cleared in ' . basename(dirname($stores)) . '/stores.json: ' . implode(', ', $removed));
        }

        $config = $plan['config'];
        if ($plan['driver'] === 'sqlite') {
            $db = (string)$config['db_sqlite_path'];
            if (!str_starts_with(self::normal($db), $private . '/')) throw new RuntimeException('The staging SQLite database is not inside the staging private directory');
            self::ensureDir(dirname($db), 0700, $within);
            // is_file() follows a link: a dangling one left there made VACUUM INTO write wherever it pointed.
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) if (is_link($db . $suffix) || file_exists($db . $suffix)) unlink($db . $suffix);
            $liveDb = new PDO('sqlite:' . $plan['live_sqlite'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            // One consistent snapshot of the live database while the shop keeps running.
            $liveDb->exec('VACUUM INTO ' . $liveDb->quote($db));
            $liveDb = null;
            @chmod($db, 0600);
            $staging = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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
        $log('database: ' . ($plan['driver'] === 'sqlite' ? 'SQLite copy ' . $config['db_sqlite_path'] : "MySQL database {$plan['mysql_database']}"));
        $log('cleared on staging: ' . implode(', ', self::detach($staging)));
        $erasureCursor = StagingErasures::lastId($staging);
        $staging = null;

        $configFile = $target . '/config.php';
        self::writeFile($configFile, "<?php\n// Staging copy of {$root} (cli/staging-clone.php, " . gmdate('c') . "). Never point it at the live database.\nreturn "
            . var_export($config, true) . ";\n", 0640, $within);
        self::writeMarker($target, ['source' => $root, 'private' => $private, 'url' => $plan['url'], 'driver' => $plan['driver'],
            'mysql_database' => $plan['mysql_database'], 'cloned_at' => gmdate('c'), 'expires_at' => (string)$config['staging']['expires_at'],
            'erasures_after_id' => $erasureCursor]);
        $log("config: {$configFile} (password-protected, noindex, mail to the log, no outbound integrations)");
        $log('personal data: kept until ' . $config['staging']['expires_at'] . '; run php cli/staging-clone.php --maintain --target=' . $target
            . ' daily from the live shop\'s cron (applies live\'s GDPR erasures, deletes the database once expired)');
        $prefix = rtrim((string)parse_url($plan['url'], PHP_URL_PATH), '/');
        $nginx = $root . '/deploy/nginx.conf';
        if ($prefix !== '' && is_file($nginx)) {
            self::writeFile($private . '/nginx-staging.conf', self::nginxSnippet((string)file_get_contents($nginx), $prefix), 0644, $within);
            $log("nginx: include {$private}/nginx-staging.conf as the FIRST line of live's server block (live's rules match only the root, "
                . "so {$prefix}/vendor, {$prefix}/cli, {$prefix}/src and {$prefix}/uploads/*.php were open); Apache uses the copied .htaccess");
        }
    }

    /**
     * What the staging copy must not carry over: queued jobs and undelivered events of live (they would run again),
     * live's admin sessions and alert state. Tables that are not there (an older schema) are skipped.
     * @return list<string>
     */
    public static function detach(PDO $db): array
    {
        $cleared = [];
        foreach (['queue_jobs', 'event_outbox', 'webhook_deliveries', 'admin_sessions', 'operational_alert_state', 'operational_incidents'] as $table) {
            try {
                $count = $db->exec('DELETE FROM ' . $table);
                $cleared[] = "{$table} ({$count})";
            } catch (PDOException $e) {
                $cleared[] = "{$table} (not on this schema: " . $e->getCode() . ')';
            }
        }
        // Supplier feeds are not fetched from staging (their URLs may carry the supplier's credentials and rate limits).
        try {
            $count = $db->exec('UPDATE feeds SET enabled = 0 WHERE enabled <> 0');
            $cleared[] = "feeds disabled ({$count})";
        } catch (PDOException $e) {
            $cleared[] = 'feeds (not on this schema: ' . $e->getCode() . ')';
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
     * @param null|callable(list<array>): array $applyOnCopy runs the copy's cli/staging-erasures.php (tests pass their own)
     * @return list<string>
     */
    public static function maintain(string $root, string $target, array $live, PDO $liveDb, ?callable $applyOnCopy = null, ?int $now = null): array
    {
        $root = self::normal((string)(realpath($root) ?: $root));
        $target = self::absolute($target, '--target');
        $marker = self::marker($target);
        if ($marker === null || self::normal((string)($marker['source'] ?? '')) !== $root) throw new InvalidArgumentException("{$target} is no staging copy of this shop");
        $configFile = AppConfig::path($target);
        $cfg = is_file($configFile) ? (static fn(string $f): mixed => require $f)($configFile) : null;
        $settings = is_array($cfg) ? StagingGuard::settings($cfg) : null;
        if ($settings === null) throw new InvalidArgumentException("{$target} has no staging config");
        if (StagingGuard::expiredRefusal($settings, $now) !== null) return self::purge($target, $marker, $cfg, $live);
        $erasures = StagingErasures::since($liveDb, (int)($marker['erasures_after_id'] ?? 0));
        if ($erasures === []) return ['no live erasures since the last run; personal data kept until ' . ($settings['expires_at'] ?: '?')];
        $result = ($applyOnCopy ?? static fn(array $e): array => self::runOnCopy($target, $e))($erasures);
        $marker['erasures_after_id'] = max(array_column($erasures, 'id'));
        self::writeMarker($target, $marker);
        $lines = [sprintf('live erasures applied on staging: %d accounts, %d guests, %d not on the copy',
            (int)($result['customers'] ?? 0), (int)($result['guests'] ?? 0), (int)($result['skipped'] ?? 0))];
        // A guest is found on the copy by live's salted hash: a salt live made after the clone is not the copy's.
        $salt = static function (array $c): string {
            if ((string)($c['gdpr_hash_salt'] ?? '') !== '') return 'config:' . $c['gdpr_hash_salt'];
            $file = (string)($c['gdpr_salt_file'] ?? '');
            return 'file:' . ($file !== '' && is_file($file) ? trim((string)file_get_contents($file)) : '');
        };
        if (in_array(null, array_column($erasures, 'customer_id'), true) && !hash_equals($salt($live), $salt($cfg))) {
            $lines[] = 'WARNING: the copy has another GDPR salt than live (live made its salt after the clone), so erased guests cannot be found on'
                . ' it: refresh the copy';
        }
        return $lines;
    }

    /** @return array{customers: int, guests: int, skipped: int} */
    private static function runOnCopy(string $target, array $erasures): array
    {
        $script = $target . '/cli/staging-erasures.php';
        if (!is_file($script)) throw new RuntimeException('The staging copy cannot take live\'s erasures (made before R66): refresh it');
        // R66: from the web worker (operations.web_worker) PHP_BINARY is php-fpm or the web server, not the PHP command line.
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php');
        if (!function_exists('proc_open')) throw new RuntimeException('proc_open is disabled on this server: the staging copy cannot take live\'s erasures (it is still deleted when it expires)');
        $process = proc_open([$php, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $target);
        if (!is_resource($process)) throw new RuntimeException('Cannot run the staging copy\'s cli/staging-erasures.php');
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

    /** @return list<string> */
    private static function purge(string $target, array $marker, array $cfg, array $live): array
    {
        $private = self::normal((string)($marker['private'] ?? ''));
        if ($private === '' || self::normal((string)($cfg['private_runtime_dir'] ?? '')) !== $private) throw new RuntimeException('The staging config and its marker name different private directories');
        $lines = [];
        if (($cfg['db_driver'] ?? 'sqlite') === 'mysql') {
            $database = (string)($cfg['db_name'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) || strcasecmp($database, (string)($live['db_name'] ?? '')) === 0) throw new RuntimeException('The staging database name is the live one or invalid');
            $server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', (string)($live['db_host'] ?? ''), (int)($live['db_port'] ?? 3306)),
                (string)($live['db_user'] ?? ''), (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $exists->execute([$database]);
            if ((int)$exists->fetchColumn() > 0) {
                self::assertOwnDatabase($server, $database, $target);
                $server->exec('DROP DATABASE `' . $database . '`');
                $lines[] = "MySQL database {$database} deleted";
            }
        } else {
            $db = self::normal((string)($cfg['db_sqlite_path'] ?? ''));
            if (!str_starts_with($db, $private . '/')) throw new RuntimeException('The staging SQLite database is not inside its private directory');
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                if (is_link($db . $suffix) || file_exists($db . $suffix)) {
                    unlink($db . $suffix);
                    if ($suffix === '') $lines[] = "SQLite copy {$db} deleted";
                }
            }
        }
        // Invoices, mails in the log sink, queued jobs and sessions name customers too.
        foreach (['invoices', 'logs', 'jobs', 'sessions', 'cache', 'backups', 'updates', 'restore-recovery'] as $dir) {
            if (is_dir($private . '/' . $dir) && !is_link($private . '/' . $dir)) {
                self::removeTree($private . '/' . $dir);
                $lines[] = "{$dir}/ deleted";
            }
        }
        return ['expired: past its retention, the staging copy\'s personal data was deleted (' . ($lines !== [] ? implode(', ', $lines) : 'nothing left') . '); refresh it to use it again'];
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
            if (is_dir($source) ? !in_array($entry, self::CODE_DIRS, true) : (!preg_match(self::CODE_FILE, $entry) || preg_match(self::SECRET_FILE, $entry))) continue;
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
    public static function spaceRefusal(array $plan, ?callable $free = null): ?string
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
                return sprintf('Not enough free disk space for the staging copy in %s: it needs about %d MB, %d MB are free', $dir,
                    (int)ceil($wanted / 1048576), (int)floor($available / 1048576));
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

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) return;
        foreach ((array)scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    private static function absolute(string $path, string $name): string
    {
        $path = self::normal($path);
        if (!preg_match('#^(?:/|[A-Za-z]:/)#', $path) || preg_match('#(?:^|/)\.\.?(?:/|$)#', $path) || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException("{$name} must be an absolute path without . or .. segments");
        }
        // R66 (review 26, high 3): a link there would take the copy (root's, before) to wherever it points.
        if (is_link($path)) throw new InvalidArgumentException("{$name} {$path} is a symbolic link: give the real directory");
        $real = realpath($path);
        return $real !== false ? self::normal($real) : $path;
    }

    private static function normal(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        return $path === '/' ? $path : rtrim($path, '/');
    }
}

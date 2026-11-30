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
    /** Private runtime data rebuilt or not wanted on staging (its own database, queue, logs, backups and updates). */
    // mail.json: SMTP saved in Admin → E-mail delivery wins over provider_defaults.mail; run() writes a log-only one instead.
    private const PRIVATE_SKIPPED = ['db', 'backups', 'updates', 'jobs', 'logs', 'cache', 'restore-recovery', MailSettings::FILE];
    public const MARKER = '.bbe-staging.json';
    private const REDIS_PREFIX = 'staging-';

    /**
     * Gateway settings kept only when they are test-mode ones (staging never charges real money).
     * @return array<string, array{keys: list<string>, test: callable(array): bool}>
     */
    private static function paymentGroups(): array
    {
        return [
            'stripe' => ['keys' => ['stripe_secret_key', 'stripe_publishable_key', 'stripe_webhook_secret'],
                'test' => static fn(array $c): bool => str_starts_with((string)($c['stripe_secret_key'] ?? ''), 'sk_test_')],
            'gopay' => ['keys' => ['gopay_goid', 'gopay_client_id', 'gopay_client_secret', 'gopay_env'],
                'test' => static fn(array $c): bool => ($c['gopay_env'] ?? 'sandbox') !== 'production'],
            'comgate' => ['keys' => ['comgate_merchant', 'comgate_secret', 'comgate_test'],
                'test' => static fn(array $c): bool => ($c['comgate_test'] ?? false) === true],
            'thepay' => ['keys' => ['thepay_merchant_id', 'thepay_project_id', 'thepay_password', 'thepay_env'],
                'test' => static fn(array $c): bool => ($c['thepay_env'] ?? 'demo') !== 'production'],
            'payu' => ['keys' => ['payu_client_id', 'payu_client_secret', 'payu_second_key', 'payu_pos_id', 'payu_env', 'payu_signature_algorithm'],
                'test' => static fn(array $c): bool => ($c['payu_env'] ?? 'sandbox') !== 'production'],
        ];
    }

    /** Outbound settings reset to config.example.php (as the test suite's config, but the extensions stay: they are the shop). */
    private const RESET = ['outbound_webhooks', 'providers', 'integrations', 'merchant_notifications', 'incident_alerts', 'drift_guard',
        'stock_alerts', 'cart_reminder', 'shipping_webhook_secrets', 'allow_mock_webhook', 'mock_webhook_secret'];

    /**
     * Validates the request and works out every path and the staging config. Nothing is written.
     * @param array{target: string, url: string, private_dir?: string, mysql_database?: string, password?: string, refresh?: bool} $opts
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
        } elseif ($driver !== 'sqlite') {
            throw new InvalidArgumentException("Unknown db_driver {$driver}");
        }

        $password = (string)($opts['password'] ?? '');
        $hash = $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : (string)($existing['staging']['password_hash'] ?? '');
        if ($password !== '' && strlen($password) < 12) throw new InvalidArgumentException('The staging password must have at least 12 characters');
        if ($hash === '') throw new InvalidArgumentException('Set the staging password in STAGING_PASSWORD (at least 12 characters)');

        $warnings = [];
        $config = self::config($root, $target, $livePrivate, $private, $url, $live, $example, is_array($existing) ? $existing : null, $warnings);
        if ($driver === 'mysql') $config['db_name'] = $mysqlDatabase;
        $config['staging'] = ['enabled' => true, 'user' => (string)($existing['staging']['user'] ?? 'staging'), 'password_hash' => $hash,
            'source' => $root, 'cloned_at' => gmdate('c')];
        foreach (array_keys(getenv()) as $name) {
            if (preg_match('/^(?:PAY_|STRIPE_|SHIP_|SMTP_|SES_|MAIL_|ERP_)/', (string)$name)) {
                $warnings[] = "Environment variable {$name} is set on this server: the staging copy reads it too (live credentials?)";
            }
        }
        return ['root' => $root, 'target' => $target, 'private' => $private, 'live_private' => $livePrivate, 'url' => $url, 'driver' => $driver,
            'live_sqlite' => self::normal((string)($live['db_sqlite_path'] ?? '')), 'mysql_database' => $mysqlDatabase,
            'config' => $config, 'warnings' => $warnings, 'refresh' => $refresh,
            'live_db' => array_intersect_key($live, array_flip(['db_host', 'db_port', 'db_name', 'db_user', 'db_password', 'db_charset', 'update_mysql_dump_binary', 'update_mysql_client_binary']))];
    }

    /** The staging config: live paths moved to the staging tree, outbound settings reset, test payments only. */
    private static function config(string $root, string $target, string $livePrivate, string $private, string $url, array $live, array $example, ?array $existing, array &$warnings): array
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
        if ($plan['refresh']) foreach (self::CODE_DIRS as $dir) self::removeTree($target . '/' . $dir);
        $copied = 0;
        foreach ((array)scandir($root) as $entry) {
            $entry = (string)$entry;
            if ($entry === '.' || $entry === '..' || in_array($entry, self::NEVER_COPIED, true)) continue;
            $source = $root . '/' . $entry;
            if (is_link($source)) continue;
            if (is_dir($source) ? !in_array($entry, self::CODE_DIRS, true) : !preg_match(self::CODE_FILE, $entry)) continue;
            if ($source === $target || str_starts_with($target . '/', $source . '/')) continue;
            $copied += self::mirror($source, $target . '/' . $entry, [$target, $private, $plan['live_private']], $within);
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
            $mysql->copyInto($plan['mysql_database'], $private, $plan['refresh']);
            $staging = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $live['db_host'], (int)($live['db_port'] ?? 3306), $plan['mysql_database'], $live['db_charset'] ?? 'utf8mb4'),
                (string)$live['db_user'], (string)($live['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $log('database: ' . ($plan['driver'] === 'sqlite' ? 'SQLite copy ' . $config['db_sqlite_path'] : "MySQL database {$plan['mysql_database']}"));
        $log('cleared on staging: ' . implode(', ', self::detach($staging)));
        $staging = null;

        $configFile = $target . '/config.php';
        self::writeFile($configFile, "<?php\n// Staging copy of {$root} (cli/staging-clone.php, " . gmdate('c') . "). Never point it at the live database.\nreturn "
            . var_export($config, true) . ";\n", 0640, $within);
        self::writeFile($target . '/' . self::MARKER, json_encode(['source' => $root, 'private' => $private, 'url' => $plan['url'],
            'driver' => $plan['driver'], 'cloned_at' => gmdate('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0644, $within);
        $log("config: {$configFile} (password-protected, noindex, mail to the log, no outbound integrations)");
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

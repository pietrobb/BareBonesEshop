<?php
/** Idempotent merchant onboarding checks and safe runtime-directory application. */
class Setup
{
    public const SCHEMA_VERSION = 1;
    public const SUBMODULE_ACTION = 'Run git submodule update --init (or clone with --recurse-submodules).';
    // Hosting document roots (cPanel, Plesk, XAMPP, IIS, Apache, Wedos, Websupport). /var/www itself is not served.
    private const WEB_ROOT_NAMES = ['public_html', 'httpdocs', 'htdocs', 'wwwroot', 'html', 'www', 'web'];

    /**
     * The served directory above the application (installed into a subdirectory such as public_html/shop),
     * or null when the application root is the document root. operations.document_root overrides the guess.
     */
    public static function enclosingWebRoot(string $root, array $config = []): ?string
    {
        $normalize = static fn(string $path): string => rtrim(str_replace('\\', '/', $path), '/');
        $app = $normalize($root);
        $declared = trim((string)($config['operations']['document_root'] ?? ''));
        if ($declared !== '') {
            $declared = $normalize($declared);
            return strtolower($declared) !== strtolower($app) && str_starts_with(strtolower($app), strtolower($declared) . '/') ? $declared : null;
        }
        for ($dir = $normalize(dirname($app)); $dir !== $normalize(dirname($dir)) && $dir !== ''; $dir = $normalize(dirname($dir))) {
            if (in_array(strtolower(basename($dir)), self::WEB_ROOT_NAMES, true) && strtolower($dir) !== '/var/www') return $dir;
        }
        return null;
    }

    public static function bundledFormsPresent(string $root): bool
    {
        return is_file($root . '/vendor/bbf/bbf_render.php');
    }

    /**
     * Creates config.php from config.example.php with a fresh admin_identity_key.
     * An existing config.php is never touched.
     * @param array<string,string> $database install switches driver/host/port/name/user (+ password from BBE_DB_PASSWORD)
     * @param string $privateParent absolute directory that holds bareboneseshop-private/ instead of the default (web installer)
     * @param array<string,string|bool> $values further template entries to fill in (e.g. stripe_secret_key, web_worker)
     */
    public static function createConfig(?string $root = null, string $appUrl = '', string $adminEmail = '', array $database = [], string $privateParent = '', array $values = []): array
    {
        $root ??= dirname(__DIR__);
        $target = $root . '/config.php';
        if (is_file($target)) return ['path' => 'config.php', 'action' => 'unchanged'];
        if ($appUrl !== '' && (!filter_var($appUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($appUrl, PHP_URL_SCHEME)), ['http', 'https'], true))) {
            throw new InvalidArgumentException('--app-url must be an absolute http(s) URL');
        }
        if ($adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('--admin-email must be an e-mail address');
        }
        $dbValues = self::databaseValues($database);
        $template = @file_get_contents($root . '/config.example.php');
        if (!is_string($template)) throw new RuntimeException('config.example.php is missing');
        $config = $template;
        // In a subdirectory of a web root the template's ../bareboneseshop-private would be served: keep it above the web root.
        $webRoot = self::enclosingWebRoot($root);
        $privateBase = $webRoot === null ? null : dirname($webRoot) . '/bareboneseshop-data/' . basename(str_replace('\\', '/', $root));
        if ($privateParent !== '') $privateBase = rtrim(str_replace('\\', '/', $privateParent), '/');
        if ($privateBase !== null) $config = str_replace('dirname(__DIR__)', var_export($privateBase, true), $config);
        foreach (['admin_identity_key' => base64_encode(random_bytes(32)), 'app_url' => rtrim($appUrl, '/'), 'admin_email' => $adminEmail] + $dbValues + $values as $key => $value) {
            if ($value === '') continue;
            $count = 0;
            // A callback, not a replacement string: '$1' or '\1' inside the value must stay literal.
            $config = preg_replace_callback("/('" . $key . "'\s*=>\s*)(?:'[^'\\\\]*'|\d+|true|false)/", static fn(array $m): string => $m[1] . var_export($value, true), (string)$config, 1, $count);
            if (!is_string($config) || $count !== 1) throw new RuntimeException("config.example.php has no {$key} entry");
        }
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        // The temporary file holds the identity key: it never outlives a failure (a ParseError included).
        try {
            if (file_put_contents($tmp, $config, LOCK_EX) === false) throw new RuntimeException('Cannot write config.php');
            @chmod($tmp, 0640);
            $generated = require $tmp;
            if (!is_array($generated)) throw new RuntimeException('Generated config.php does not return an array');
            if (!@rename($tmp, $target)) throw new RuntimeException('Cannot write config.php');
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
        $reused = self::existingPrivateData($generated);
        return ['path' => 'config.php', 'action' => 'created', 'generated' => ['admin_identity_key'], 'app_url' => rtrim($appUrl, '/'), 'admin_email' => $adminEmail,
                'db_driver' => (string)($generated['db_driver'] ?? 'sqlite')]
            + ($privateBase !== null ? ['private_base' => $privateBase, 'web_root' => $webRoot] : [])
            + ($reused !== [] ? ['warnings' => ['The private directory already holds data from an earlier install, and this install reuses it: ' . implode(', ', $reused)
                . '. For a new, empty shop stop here, move that directory away and run install again.']] : []);
    }

    /**
     * config.php values of the install switches --db-driver/--db-host/--db-port/--db-name/--db-user (and the password
     * from BBE_DB_PASSWORD, never an argument). Any MySQL switch implies --db-driver=mysql. Nothing given: [].
     * @param array<string,string> $database
     * @return array<string,string|int>
     */
    public static function databaseValues(array $database): array
    {
        $given = array_filter(array_map(static fn($v): string => trim((string)$v), $database), static fn(string $v): bool => $v !== '');
        $mysqlSwitches = array_diff_key($given, ['driver' => 1, 'password' => 1]);
        $driver = strtolower($given['driver'] ?? ($mysqlSwitches !== [] ? 'mysql' : ''));
        if ($driver === '') return [];
        if (!in_array($driver, ['sqlite', 'mysql'], true)) throw new InvalidArgumentException('--db-driver must be sqlite or mysql');
        if ($driver === 'sqlite') {
            if ($mysqlSwitches !== []) throw new InvalidArgumentException('--db-host, --db-port, --db-name and --db-user need --db-driver=mysql');
            return ['db_driver' => 'sqlite'];
        }
        $values = ['db_driver' => 'mysql'];
        $rules = [
            'host' => ['db_host', '/^[A-Za-z0-9._\-:\[\]]{1,255}$/', '--db-host must be a host name or IP address'],
            'name' => ['db_name', '/^[A-Za-z0-9_$]{1,64}$/', '--db-name may hold letters, digits, _ and $ (at most 64)'],
            'user' => ['db_user', '/^[^\s\x00-\x1f]{1,80}$/', '--db-user must be 1-80 characters without spaces'],
        ];
        foreach ($rules as $switch => [$key, $pattern, $message]) {
            if (!isset($given[$switch])) continue;
            if (!preg_match($pattern, $given[$switch])) throw new InvalidArgumentException($message);
            $values[$key] = $given[$switch];
        }
        if (isset($given['port'])) {
            $port = filter_var($given['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) throw new InvalidArgumentException('--db-port must be a number from 1 to 65535');
            $values['db_port'] = $port;
        }
        if (isset($database['password']) && (string)$database['password'] !== '') $values['db_password'] = (string)$database['password'];
        return $values;
    }

    /** Null when the MySQL server of a config (or install switches applied to the template) accepts the login, else why not. */
    public static function mysqlProblem(array $config): ?string
    {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) return 'PHP extension pdo_mysql is not loaded';
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string)($config['db_host'] ?? '127.0.0.1'), (int)($config['db_port'] ?? 3306), (string)($config['db_name'] ?? ''));
        try {
            new PDO($dsn, (string)($config['db_user'] ?? ''), (string)($config['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            return null;
        } catch (PDOException $e) {
            return 'Cannot connect to MySQL ' . ($config['db_user'] ?? '') . '@' . ($config['db_host'] ?? '') . ':' . ($config['db_port'] ?? '') . '/' . ($config['db_name'] ?? '') . ': ' . $e->getMessage();
        }
    }

    /** @return list<string> data an earlier install left where a new config.php points (a fresh config reuses it) */
    public static function existingPrivateData(array $config): array
    {
        $found = [];
        $sqlite = (string)($config['db_sqlite_path'] ?? '');
        if (($config['db_driver'] ?? 'sqlite') === 'sqlite' && $sqlite !== '' && is_file($sqlite) && (int)filesize($sqlite) > 0) $found[] = $sqlite;
        $runtime = rtrim((string)($config['private_runtime_dir'] ?? ''), '/\\');
        if ($runtime !== '' && is_file($runtime . '/setup-state.json')) $found[] = $runtime . '/setup-state.json';
        return $found;
    }

    /**
     * The text as a QR code for a terminal: two modules per character cell, black on white whatever the terminal's
     * colours, with the 4-module quiet zone scanners need.
     */
    public static function terminalQr(string $text): string
    {
        require_once __DIR__ . '/QrCode.php';
        $matrix = QrCode::matrix($text);
        $size = count($matrix) + 8;
        $dark = static fn(int $x, int $y): bool => (bool)($matrix[$y - 4][$x - 4] ?? false);
        $out = '';
        for ($y = 0; $y < $size; $y += 2) {
            $line = '';
            for ($x = 0; $x < $size; $x++) {
                $line .= match ([$dark($x, $y), $dark($x, $y + 1)]) {
                    [true, true] => '█', [true, false] => '▀', [false, true] => '▄', default => ' ',
                };
            }
            $out .= "\033[30;107m" . $line . "\033[0m\n";
        }
        return $out;
    }

    /** A database without applied migrations is a new shop (install may then switch keyless online payments off). */
    public static function databaseFresh(PDO $db): bool
    {
        return !Db::tableExists('schema_migrations', $db) || (int)$db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 0;
    }

    /** @return list<string> where to open the shop after install: the public URL when set, else the development server */
    public static function nextSteps(array $config): array
    {
        $url = rtrim((string)($config['app_url'] ?? ''), '/');
        if ($url !== '') return ["Shop: {$url}/", "Administration: {$url}/admin.php"];
        return [
            'Development server: php -S localhost:8080 router.php',
            'Then open http://localhost:8080/ (shop) and http://localhost:8080/admin.php (administration).',
            "No public address yet: set app_url in config.php (e-mail, payment and feed links need it).",
        ];
    }

    public static function doctor(?array $config = null, ?string $root = null, ?PDO $db = null, bool $ossCache = false): array
    {
        $root ??= dirname(__DIR__);
        $config ??= require AppConfig::path($root);
        $checks = [];
        // R72 (review round 31, low 16): $detail = ['key' => i18n key, 'vars' => [...]], the finding and remedy in the admin's
        // language for the installer and the dashboard (SetupChecklist::detail()); the English message stays the technical text.
        $add = static function (string $status, string $name, string $message, string $action = '', ?array $detail = null) use (&$checks): void {
            $checks[] = compact('status', 'name', 'message', 'action') + ($detail !== null ? ['detail' => $detail] : []);
        };

        $add(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'pass' : 'fail', 'runtime.php', 'PHP ' . PHP_VERSION, 'Install PHP 8.1 or newer.');
        $bbf = self::bundledFormsPresent($root);
        $add($bbf ? 'pass' : 'fail', 'runtime.vendor_bbf', 'BareBonesForms submodule ' . ($bbf ? 'present' : 'missing'), self::SUBMODULE_ACTION);
        foreach (['pdo', 'json'] as $extension) {
            $add(extension_loaded($extension) ? 'pass' : 'fail', 'runtime.extension.' . $extension, $extension . (extension_loaded($extension) ? ' loaded' : ' missing'), "Enable PHP extension {$extension}.");
        }

        $schemaPath = $root . '/config/config.schema.json';
        $schema = is_file($schemaPath) ? json_decode((string)file_get_contents($schemaPath), true) : null;
        $add(is_array($schema) && ($schema['properties']['db_driver']['enum'] ?? null) === ['sqlite', 'mysql'] ? 'pass' : 'fail', 'config.schema', 'Machine-readable config schema ' . (is_array($schema) ? 'loaded' : 'missing or invalid'), 'Restore config/config.schema.json from the release.');
        $driver = strtolower((string)($config['db_driver'] ?? ''));
        $add(in_array($driver, ['sqlite', 'mysql'], true) ? 'pass' : 'fail', 'config.db_driver', $driver !== '' ? "Database driver: {$driver}" : 'Database driver missing', 'Set db_driver to sqlite or mysql.');
        $appUrl = (string)($config['app_url'] ?? '');
        $add($appUrl !== '' ? 'pass' : 'warn', 'config.app_url', $appUrl !== '' ? 'Public base URL configured.' : 'app_url is empty: sitemap, password reset and e-mail links are unavailable.', $appUrl !== '' ? '' : "Set app_url in config.php (php cli/setup.php install --app-url=URL sets it on a new install).");

        $storesPath = DataOverrides::storesPath($root, $config);
        $stores = DataOverrides::readStoresFile($storesPath);
        $storesTooLarge = DataOverrides::storesTooLarge($storesPath);
        $defaultStore = is_array($stores) ? (string)($stores['default_store'] ?? '') : '';
        $storeOk = is_array($stores) && isset($stores['stores'][$defaultStore]);
        $legacyStores = is_array($stores) && DataOverrides::upgradeLegacyStores($stores) !== null;
        $add($storeOk ? 'pass' : 'fail', 'stores.default', $storeOk ? "Default store: {$defaultStore}"
            : ($legacyStores ? 'stores.json is in the v1.x format (no default_store)'
                : ($storesTooLarge ? 'stores.json is larger than ' . (DataOverrides::STORES_MAX_BYTES >> 20) . ' MB: the shop reads it as no stores'
                    : 'stores.json has no valid default store')),
            $legacyStores ? 'Run php cli/setup.php apply: it writes the upgraded copy to private_runtime_dir/stores.json (the main store becomes "default").'
                : 'Define default_store and its store record.');
        $onExample = basename($storesPath) === DataOverrides::STORES_EXAMPLE;
        // R62 (review round 27, finding 9): after a restore onto a new server the backup's stores.json is set aside; apply
        // would start the shop on the example stores instead.
        $storesAside = $onExample ? (RestoreRecovery::missingLive(RestoreRecovery::directory($config, $root),
            BackupService::defaultFileSources($config, $root))['stores'] ?? null) : null;
        $add($onExample ? 'warn' : 'pass', 'stores.file', $onExample ? 'The shop runs on the shipped stores.example.json.' : "Stores file: {$storesPath}",
            match (true) {
                $storesAside !== null => "A restore set the backup's stores.json aside: check it, then move it into place (mv {$storesAside['copy']} {$storesAside['live']}); php cli/setup.php apply would copy the example instead.",
                $onExample => 'Run php cli/setup.php apply: it copies the example into private_runtime_dir/stores.json, the file the admin edits (git tracks only the example).',
                default => '',
            });
        // Invoice / credit-note series that would issue the same numbers are refused at issue time: report them now.
        $numbering = is_array($stores) ? InvoiceService::numberingConflicts($stores) : [];
        $add($numbering === [] ? 'pass' : 'fail', 'stores.invoice_numbering', $numbering === []
            ? 'Every seller has its own invoice and credit-note number series.'
            : 'Invoice numbering conflicts (these series are refused): ' . implode(' | ', array_map(static fn(string $series, string $message): string => "{$series}: {$message}", array_keys($numbering), $numbering)),
            'Give each store with its own legal block its own legal.invoice_prefix / legal.credit_note_prefix, or set legal.seller to the store whose series a storefront of the same company shares.');
        // R59 (review round 24, finding 4): a store sharing a seller cannot change the seller's tax identity; such fields
        // in stores.json are ignored (SellerLegal::effective()), which the merchant who wrote them must know.
        foreach (is_array($stores) ? array_keys((array)($stores['stores'] ?? [])) : [] as $storeId) {
            $ignored = SellerLegal::identityOverrides($stores, (string)$storeId);
            if ($ignored === []) continue;
            $seller = (string)($stores['stores'][$storeId]['legal']['seller'] ?? '');
            $add('warn', 'stores.legal_identity.' . $storeId, "Store {$storeId} sets " . implode(', ', array_map(
                static fn(string $field, array $values): string => $field . '=' . json_encode($values[0], JSON_UNESCAPED_UNICODE),
                array_keys($ignored), $ignored)) . " in its legal block, but it invoices as store {$seller}: these fields are ignored and its documents carry {$seller}'s identity (name, tax IDs, registered address, register entry).",
                "Remove them from stores.{$storeId}.legal, or give the store a legal block of its own (no legal.seller) if it is a different company or VAT registration.");
        }
        // The shipped stores.json is an example: invoices, the imprint and transfer instructions would name its company.
        foreach (is_array($stores) ? ($stores['stores'] ?? []) : [] as $storeId => $store) {
            $legal = is_array($store['legal'] ?? null) ? $store['legal'] : null;
            if ($legal === null || isset($legal['seller'])) continue;
            $problems = self::legalIdentityProblems($legal);
            // A store that is not public has no storefront yet: its sample seller is a to-do, not a fault.
            $public = !is_array($store) || StoreContext::isPublicConfig($store);
            $add($problems === [] ? 'pass' : ($public ? 'fail' : 'warn'), 'stores.legal.' . $storeId, $problems === []
                ? "Seller identity of store {$storeId} is set."
                : "Store {$storeId}" . ($public ? '' : ' (not public)') . " still has example seller data: " . implode('; ', $problems),
                "Enter the real company, address, IDs, IBAN and e-mail in Admin → Stores and seller (stores.json stores.{$storeId}.legal), or remove the store if you do not sell there.");
        }
        // R65 (review round 25, low): a country that is not an ISO 3166-1 code ("UK", "XX") matches no VAT rate, shipping
        // zone or document country; Admin → Stores refuses it, a hand-edited stores.json is reported here.
        foreach (is_array($stores) ? ($stores['stores'] ?? []) : [] as $storeId => $store) {
            if (!is_array($store)) continue;
            $bad = [];
            foreach (['legal.country' => $store['legal']['country'] ?? '', 'country' => $store['country'] ?? ''] as $field => $value) {
                $code = strtoupper(trim(is_string($value) ? $value : ''));
                if ($code !== '' && !CountryCodes::isAssigned($code)) $bad[] = $field . '=' . json_encode($code);
            }
            if ($bad !== []) {
                $add('fail', 'stores.country.' . $storeId, "Store {$storeId} sets a country that is not an ISO 3166-1 code: " . implode(', ', $bad) . '.',
                    "Use the two-letter ISO code in stores.json stores.{$storeId} (the United Kingdom is GB, Greece GR), or Admin → Stores.");
            }
        }
        // A store under a path the shop routes itself (/api, /product, …) would take those URLs over; it is never routed.
        foreach (is_array($stores) ? ($stores['stores'] ?? []) : [] as $storeId => $store) {
            $prefix = is_array($store) ? (string)($store['url_prefix'] ?? '') : '';
            if ($prefix !== '' && StoreContext::isReservedPrefix($prefix)) {
                $add('fail', 'stores.url_prefix.' . $storeId, "Store {$storeId} uses the reserved URL prefix {$prefix}: its storefront is not reachable.",
                    'Give the store another url_prefix in stores.json (not ' . implode(', ', array_map(static fn(string $p): string => '/' . $p, StoreContext::RESERVED_PREFIXES)) . ').');
            }
        }
        // Invoice dates and number years, the VAT rate in force and consumer deadlines follow the store's wall clock.
        foreach (is_array($stores) ? ($stores['stores'] ?? []) : [] as $storeId => $store) {
            if (is_array($store)) $add(...array_values(self::storeTimezoneCheck((string)$storeId, $store)));
            if (is_array($store) && ($vat = self::storeVatCheck((string)$storeId, $store)) !== null) $add(...array_values($vat));
        }
        $adminEmail = trim((string)($config['admin_email'] ?? ''));
        $add(filter_var($adminEmail, FILTER_VALIDATE_EMAIL) ? 'pass' : 'warn', 'config.admin_email', $adminEmail !== ''
            ? (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) ? 'Merchant notifications go to admin_email.' : 'admin_email is not a valid address: order notifications are not delivered.')
            : 'admin_email is empty: nobody is told about new orders, payments or incidents.',
            filter_var($adminEmail, FILTER_VALIDATE_EMAIL) ? '' : 'Set admin_email in config.php (php cli/setup.php install --admin-email=ADDRESS sets it on a new install).');

        $webRoot = self::enclosingWebRoot($root, $config);
        foreach (self::runtimePaths($config) as $name => $path) {
            $target = str_ends_with($name, '_file') ? dirname($path) : $path;
            if ($webRoot !== null && self::isPrivateAbsolutePath($target, $root) && !self::isPrivateAbsolutePath($target, $webRoot)) {
                $add('fail', 'runtime.' . $name, "Private path inside the web root {$webRoot} (downloadable over HTTP): {$name}", "Move {$name} above {$webRoot} in config.php (or set operations.document_root if {$webRoot} is not served).");
                continue;
            }
            // apply refuses these too: only a config.php change helps (v1.x kept db/ and jobs/ inside the shop).
            if (!self::isPrivateAbsolutePath($target, $root)) {
                $add('fail', 'runtime.' . $name, $path === '' ? "Private path not configured: {$name}" : "Private path relative or inside the application root (refused at runtime): {$name}",
                    'Set ' . ($name === 'db_dir' ? 'db_sqlite_path' : $name) . " in config.php to an absolute path outside {$root} (as in config.example.php: dirname(__DIR__) . '/bareboneseshop-private/...') and move the existing files there with writers stopped.");
                continue;
            }
            $ready = is_dir($target) && is_writable($target);
            $add($ready ? 'pass' : 'fail', 'runtime.' . $name, $ready ? "Writable private path configured: {$name}" : "Private path missing, unsafe, or not writable: {$name}", 'Run php cli/setup.php apply, then set ownership for the PHP user.');
        }
        // Optional private paths (schema x-private-path): checked only when configured, but never allowed under the web root.
        foreach (['digital_assets_base_dir', 'metrics_log_file', 'gdpr_salt_file', 'update_storage_dir', 'backup_recovery_dir'] as $name) {
            $path = (string)($config[$name] ?? '');
            if ($path === '') continue;
            $served = $webRoot ?? $root;
            $target = str_ends_with($name, '_file') ? dirname($path) : $path;
            $leaks = !self::isPrivateAbsolutePath($target, $served);
            $add($leaks ? 'fail' : 'pass', 'runtime.' . $name, $leaks ? "Private path relative or inside the web root {$served} (downloadable over HTTP): {$name}" : "Private path outside the web root: {$name}",
                "Move {$name} to an absolute path above {$served} in config.php (or set operations.document_root if {$served} is not served).");
        }
        foreach (['cache_dir' => $root . '/cache', 'uploads_dir' => $root . '/uploads'] as $name => $default) {
            $dir = (string)($config[$name] ?? $default);
            $add(is_dir($dir) && is_writable($dir) ? 'pass' : 'fail', 'runtime.' . $name, (is_dir($dir) && is_writable($dir) ? 'Writable: ' : 'Missing or not writable by the PHP user: ') . $name, "Create {$dir} and make it writable by the PHP user.");
        }

        // R42 (low 5): 0.0.0.0/0 or ::/0 trusts every client's X-Forwarded-For/-Proto and IP country header; such a range
        // is never matched (Security::isTrustedProxy()), and named here.
        $wideProxies = Security::tooWideTrustedProxies($config);
        if ($wideProxies !== []) {
            $add('fail', 'config.trusted_proxies', 'trusted_proxies ranges ' . implode(', ', $wideProxies) . ' would trust any client to name its own IP address and country; they are ignored.',
                'List only the addresses or published ranges of your proxy or CDN in trusted_proxies of config.php: a public range at most IPv4 /16 or IPv6 /32 (list a wider one as several, e.g. 104.16.0.0/13 as 104.16.0.0/16 … 104.23.0.0/16); private networks (10.0.0.0/8, fc00::/7) may be listed whole.');
        }
        foreach (is_array($stores) ? (array)($stores['stores'] ?? []) : [] as $storeId => $store) {
            if (is_array($store) && ($check = self::ipCountryHeaderCheck($config, (string)$storeId, $store)) !== null) $add(...array_values($check));
            if (is_array($store) && ($check = self::seoProductCheck((string)$storeId, $store)) !== null) $add(...array_values($check));
        }
        try {
            $probe = $db ?? Db::get();
            $probe->query('SELECT 1')->fetchColumn();
            $add('pass', 'database.connection', 'Database connection succeeds.');
            try {
                $probe->query('SELECT 1 FROM orders LIMIT 1');
                $add('pass', 'database.schema', 'Commerce schema is available.');
                $writable = Db::writable($probe);
                $add($writable ? 'pass' : 'fail', 'database.writable', $writable ? 'Database accepts writes.' : 'Database is read-only: orders, carts and sessions cannot be saved.',
                    $writable ? '' : 'Give the PHP user write access to the SQLite file and its directory, or a MySQL user with write grants on a server that is not read_only.');
            } catch (Throwable $e) {
                $add('fail', 'database.schema', 'Commerce schema is not ready.', 'Run php cli/migrate.php.');
            }
            // R49 (low): the ordinary doctor audits the totals the threshold decides on; --oss-cache the whole history.
            $add(...array_values(OssThresholdCache::doctorCheck($probe, !$ossCache))); self::retentionCheck($probe, $config, $add);
            self::adminChecks($config, $add);
            self::storeCurrencyChecks($probe, is_array($stores) ? (array)($stores['stores'] ?? []) : [], $add);
            foreach (is_array($stores) ? (array)($stores['stores'] ?? []) : [] as $storeId => $store) {
                if (is_array($store)) $add(...array_values(self::ossThresholdCheck($probe, (string)$storeId, $store, (array)$stores['stores'])));
            }
            $add(...array_values(self::catalogProductsCheck($probe)));
            $add(...array_values(self::digitalFilesCheck($probe)));
            $add(...array_values(self::digitalBundlesCheck($probe)));
            $add(...array_values(self::refundCreditNotesCheck($probe)));
            if (($feed = self::pickupFeedCheck($probe)) !== null) $add(...array_values($feed));
            $pricingFile = $root . '/pricing.json';
            $pricing = is_file($pricingFile) ? (array)json_decode((string)file_get_contents($pricingFile), true) : [];
            $add(...array_values(self::legacyPricingCheck($pricing)));
            $add(...array_values(self::pricingCartRulesCheck($pricing, is_array($stores) ? (array)($stores['stores'] ?? []) : [])));
            foreach (PaymentReadiness::checks($probe, $config, is_array($stores) ? (array)($stores['stores'] ?? []) : null) as [$status, $name, $message, $remediation]) $add($status, $name, $message, $remediation);
        } catch (Throwable $e) {
            $add('fail', 'database.connection', 'Database connection failed.', 'Verify database credentials/path and run migrations.');
        }

        self::providerChecks($config, $add);
        self::operationsChecks($config, $root, $add, $probe ?? null);

        // R50 (setup): 'info' is something optional or worth confirming (an integration not connected, the VAT regime):
        // it neither blocks "ready" nor keeps the admin checklist from turning green.
        $counts = ['pass' => 0, 'info' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($checks as $check) $counts[$check['status']]++;
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'status' => $counts['fail'] === 0 ? 'ready' : 'needs_attention',
            'counts' => $counts,
            'checks' => $checks,
            'next_command' => $counts['fail'] === 0 ? 'php cli/setup.php doctor --json --strict' : 'php cli/setup.php apply --json',
        ];
    }

    /** What in a store's legal block is still the shipped example or unusable ([] = looks like a real seller). */
    /**
     * R41 (low 8): the IP country header (vat_ip_country_header, an item of evidence where e-book buyers live) is read
     * only from a request of trusted_proxies (CheckoutService::ipCountry()); without them, or with entries that are no
     * address or CIDR range, it was dropped silently. Null when the store reads no such header.
     * @return ?array{status: string, name: string, message: string, action: string}
     */
    public static function ipCountryHeaderCheck(array $config, string $storeId, array $store): ?array {
        $header = trim((string)($store['vat_ip_country_header'] ?? ''));
        if ($header === '') return null;
        $name = 'stores.ip_country_header.' . $storeId;
        $invalid = Security::invalidTrustedProxies($config);
        $wide = Security::tooWideTrustedProxies($config);
        $trusted = array_diff(array_map(static fn($e): string => trim((string)$e), (array)($config['trusted_proxies'] ?? [])), $invalid, $wide);
        if ($trusted === [] && $wide !== []) {
            return ['status' => 'fail', 'name' => $name,
                'message' => "Store {$storeId} reads the buyer's IP country from {$header}, but trusted_proxies holds only ranges that would trust any client (" . implode(', ', $wide) . '); they are ignored, so is the header.',
                'action' => 'List the addresses or CIDR ranges of your proxy or CDN (e.g. Cloudflare\'s published ranges) in trusted_proxies of config.php.'];
        }
        if ($trusted === []) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$storeId} reads the buyer's IP country from {$header}, but trusted_proxies " . ($invalid === [] ? 'is empty' : 'holds no IP address or CIDR range (' . implode(', ', $invalid) . ')') . ': the header is ignored, so e-book buyers have one item of evidence less.',
                'action' => 'List the addresses or CIDR ranges of your proxy or CDN (e.g. Cloudflare\'s published ranges) in trusted_proxies of config.php.'];
        }
        if ($invalid !== []) {
            return ['status' => 'warn', 'name' => $name,
                'message' => 'trusted_proxies entries ' . implode(', ', $invalid) . " are neither an IP address nor a CIDR range and never match; requests through them carry no {$header} the shop reads.",
                'action' => 'Correct them in trusted_proxies of config.php (e.g. 173.245.48.0/20).'];
        }
        return ['status' => 'pass', 'name' => $name, 'message' => "Store {$storeId} reads the buyer's IP country from {$header} of its trusted proxies.", 'action' => ''];
    }

    /**
     * The store's seo.product (merchant-listing fields of the Product JSON-LD, MerchantListingJsonLd): a part that is not
     * valid is left out of every product page, so it is named here. Null when the store sets none.
     * @return ?array{status: string, name: string, message: string, action: string}
     */
    public static function seoProductCheck(string $storeId, array $store): ?array {
        if (!array_key_exists('seo', $store)) return null;
        $seo = $store['seo'];
        $problems = is_array($seo) && ($seo === [] || !array_is_list($seo)) ? MerchantListingJsonLd::problems($seo['product'] ?? null) : ['seo must be an object'];
        if (is_array($seo) && !isset($seo['product']) && $problems === []) return null;
        $name = 'stores.seo_product.' . $storeId;
        if ($problems !== []) {
            return ['status' => 'warn', 'name' => $name, 'message' => "Store {$storeId}: " . implode('; ', $problems) . '. Product pages describe the rest only.',
                'action' => 'Correct seo.product of the store in stores.json (README: Product structured data for merchant listings).'];
        }
        return ['status' => 'pass', 'name' => $name, 'message' => "Store {$storeId} describes its products for merchant listings (seo.product).", 'action' => ''];
    }

    public static function legalIdentityProblems(array $legal): array
    {
        $english = ['name' => 'company name', 'email' => 'e-mail', 'iban' => 'IBAN', 'address' => 'address'];
        return array_map(static fn(array $issue): string => $english[$issue['field']] . match (true) {
            $issue['value'] === null => ' missing',
            $issue['field'] === 'iban' => " {$issue['value']} (check digits invalid)",
            $issue['field'] === 'name' => " \"{$issue['value']}\"",
            default => " {$issue['value']}",
        }, self::legalIdentityIssues($legal));
    }

    /**
     * The seller-identity fields still empty or on the shipped example; value null = missing. R48 (review round 18,
     * low 7): the admin names them in its own language (legalIdentityProblems() is the doctor's English).
     * @return list<array{field: 'name'|'email'|'iban'|'address', value: ?string}>
     */
    public static function legalIdentityIssues(array $legal): array
    {
        $issues = [];
        $name = trim((string)($legal['name'] ?? ''));
        if ($name === '' || stripos($name, 'woodle') !== false) $issues[] = ['field' => 'name', 'value' => $name === '' ? null : $name];
        $email = strtolower(trim((string)($legal['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/@(.+\.)?example\.[a-z]+$/', $email)) $issues[] = ['field' => 'email', 'value' => $email === '' ? null : $email];
        $iban = strtoupper((string)preg_replace('/\s+/', '', (string)($legal['iban'] ?? '')));
        if ($iban !== '' && !BankTransferInstructions::validIban($iban)) $issues[] = ['field' => 'iban', 'value' => (string)$legal['iban']];
        if (trim((string)($legal['street'] ?? '')) === '' || trim((string)($legal['city'] ?? '')) === '') $issues[] = ['field' => 'address', 'value' => null];
        return $issues;
    }

    /** @return array{status: string, name: string, message: string, action: string} */
    public static function storeTimezoneCheck(string $storeId, array $store): array {
        $raw = trim((string)($store['timezone'] ?? ''));
        $zone = StoreContext::timezoneFor($store);
        $name = 'stores.timezone.' . $storeId;
        if ($raw !== '' && StoreContext::configuredTimezone($store) === null) {
            return ['status' => 'fail', 'name' => $name, 'message' => "Store {$storeId} has an unknown timezone \"{$raw}\"; it runs on {$zone} instead.",
                'action' => "Set stores.{$storeId}.timezone in stores.json to an IANA zone such as Europe/Bratislava."];
        }
        if ($raw === '') {
            return ['status' => 'warn', 'name' => $name, 'message' => "Store {$storeId} sets no timezone and runs on {$zone} (invoice dates and numbers, VAT changes, deadlines).",
                'action' => "Set stores.{$storeId}.timezone in stores.json (e.g. \"{$zone}\") so the shop's calendar does not depend on a guess."];
        }
        return ['status' => 'pass', 'name' => $name, 'message' => "Store {$storeId} runs on {$zone} (independent of php.ini and the container).", 'action' => ''];
    }

    /**
     * R50 (setup): the VAT regime the checkout applies to a store's seller and the rates it charges — a warning when the
     * store never said whether its seller is a VAT payer (checkout then charges VAT), a failure when a VAT payer in the
     * EU has no rates (checkout would charge 0 %), otherwise an info line naming the regime and the domestic rates.
     * Null for a store that shares another store's seller (legal.seller) or has no legal block.
     * @return ?array{status: string, name: string, message: string, action: string}
     */
    public static function storeVatCheck(string $storeId, array $store): ?array {
        $legal = is_array($store['legal'] ?? null) ? $store['legal'] : null;
        if ($legal === null || isset($legal['seller'])) return null;
        $name = 'stores.vat.' . $storeId;
        $country = strtoupper(trim((string)($legal['country'] ?? '')));
        $fix = "In Admin → Stores and seller, tick or untick \"VAT registered\" for store {$storeId} and save (stores.json stores.{$storeId}.legal.vat_registered).";
        if (!array_key_exists('vat_registered', $legal)) {
            return ['status' => 'warn', 'name' => $name, 'message' => "Store {$storeId} does not say whether its seller is a VAT payer: checkout charges VAT as for a payer.", 'action' => $fix];
        }
        if (!StoreSettings::vatRegistered($legal)) {
            return ['status' => 'info', 'name' => $name, 'message' => "Store {$storeId}: the seller is not a VAT payer, prices carry no VAT and documents say so.", 'action' => $fix];
        }
        $rates = (array)(VatService::config()['rates'][$country] ?? []);
        if ($rates === []) {
            $eu = VatService::isEuCountry($country);
            return ['status' => $eu ? 'fail' : 'info', 'name' => $name, 'message' => "Store {$storeId}: VAT payer in " . ($country !== '' ? $country : '(no country)') . ", but config/vat-rates.json has no rates for it: checkout charges 0 % VAT.",
                'action' => $eu ? "Add the rates of {$country} to config/vat-rates.json, or correct the seller's country in Admin → Stores and seller." : $fix];
        }
        $band = static fn(string $class): string => rtrim(rtrim(number_format(VatService::rate($country, $class), 2, '.', ''), '0'), '.') . ' %';
        return ['status' => 'info', 'name' => $name, 'message' => "Store {$storeId}: VAT payer in {$country}, standard rate {$band('standard')}, reduced {$band('reduced')} / {$band('reduced2')}"
            . ' (a product\'s VAT class in the catalog picks the rate).', 'action' => ''];
    }

    /** A store sells only what has a price in its currency: list what the shared catalog leaves unpriced there. */
    private static function storeCurrencyChecks(PDO $db, array $stores, callable $add): void {
        foreach ($stores as $storeId => $store) {
            if (!is_array($store)) continue;
            $add(...array_values(self::storeCurrencyCheck($db, (string)$storeId, $store)));
            if (($prices = self::providerPricesCheck($db, (string)$storeId, $store)) !== null) $add(...array_values($prices));
        }
    }

    /**
     * R53 (review round 53, medium 3): a shop installed in CZK kept shipping rates in euro cents (GLS 2.99 Kč) and nothing
     * said so. Warns when the median paid shipping rate of the store's provider scope is below 0.50 € or above 100 € at
     * the EUR rate of the store's currency: entered for another currency. Null without paid rates or a rate.
     * @return ?array{status: string, name: string, message: string, action: string}
     */
    public static function providerPricesCheck(PDO $db, string $storeId, array $store): ?array {
        if (!Db::tableExists('shipping_rates', $db)) return null;
        $currency = strtolower((string)($store['currency'] ?? 'eur'));
        $rate = $currency === 'eur' ? 1.0 : (EurRates::current()['rates'][$currency] ?? null);
        if ($rate === null) return null;
        $scope = (string)($store['provider_scope'] ?? $storeId);
        $stmt = $db->prepare('SELECT r.price FROM shipping_rates r JOIN shipping_methods m ON m.store_id = r.store_id AND m.code = r.method_code
            WHERE r.store_id = ? AND r.price > 0 AND m.active = 1 ORDER BY r.price');
        $stmt->execute([$scope]);
        $prices = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($prices === []) return null;
        $median = $prices[intdiv(count($prices), 2)];
        $euro = $median / 100 * $rate;
        $code = strtoupper($currency);
        $shown = rtrim(rtrim(number_format($median / 100, 2, '.', ''), '0'), '.') . " {$code}";
        $fits = $euro >= 0.5 && $euro <= 100;
        return ['status' => $fits ? 'pass' : 'warn', 'name' => 'stores.provider_prices.' . $storeId, 'message' => $fits
            ? "Store {$storeId}'s shipping rates fit {$code} (median {$shown})."
            : "Store {$storeId} sells in {$code}, but its median shipping rate is {$shown} (" . number_format($euro, 2, '.', '') . ' €): the shipping and payment prices look entered for another currency.',
            'action' => $fits ? '' : "Re-enter the shipping rates, free-shipping thresholds, cash-on-delivery and payment fees in {$code} (Admin → Shipping, Admin → Payments) for provider scope {$scope}."];
    }

    /** @return array{status: string, name: string, message: string, action: string} */
    public static function storeCurrencyCheck(PDO $db, string $storeId, array $store): array {
        $gap = StoreCurrencyCoverage::unpriced($db, $storeId, $store);
        $currency = strtoupper((string)($store['currency'] ?? ''));
        return ['status' => $gap['count'] === 0 ? 'pass' : 'warn', 'name' => 'stores.currency_prices.' . $storeId, 'message' => $gap['count'] === 0
            ? "Store {$storeId} has a {$currency} price for everything it offers."
            : "Store {$storeId} sells in {$currency}, but {$gap['count']} active product(s)/variant(s) have no {$currency} price and are not for sale there (e.g. " . implode(', ', $gap['skus']) . ').',
            'action' => $gap['count'] === 0 ? '' : "Price them in a {$currency} price list of store {$storeId} (Admin → Price lists; a variant with a surcharge needs its own row), or set the store's currency to the catalog's."];
    }

    /** EU-wide threshold of cross-border B2C sales (goods dispatched, e-services) above which OSS VAT applies (art. 59c). */
    public const OSS_THRESHOLD_EUR_CENTS = OssThreshold::EUR_CENTS;
    /** R38 (low): conversion rates older than this (a quarter) make the OSS threshold check warn. */
    public const OSS_RATES_MAX_AGE_DAYS = 92;

    /**
     * R34 (low): with OSS off, a consumer in another member state pays the seller's VAT only while the seller's EU
     * cross-border B2C sales stay under 10 000 € in the current and the previous calendar year (OssThreshold: every
     * store of the same seller, other currencies converted, e-books billed abroad next to goods supplied at home). R35:
     * above it the checkout already charges the buyer's country's VAT; the store must register for OSS and switch it on.
     * A currency sold in without a conversion rate warns.
     * @param array<string, mixed> $stores every store (stores.json), for the stores sharing the seller
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function ossThresholdCheck(PDO $db, string $storeId, array $store, array $stores): array {
        $name = 'stores.oss_threshold.' . $storeId;
        // R36 (low): the store by the name the merchant gave it ("default" told nothing).
        $label = trim((string)($store['name'] ?? '')) !== '' ? '"' . trim((string)$store['name']) . '"' : $storeId;
        if (!empty($store['oss_enabled'])) {
            return ['status' => 'pass', 'name' => $name, 'message' => "Store {$label} charges consumers in other EU states their own VAT (OSS).", 'action' => ''];
        }
        // R39 (low): OSS is the VAT payer's registration; another store of the same IČ DPH has it on, so this one charges
        // OSS VAT too (OssThreshold::sellerOssEnabled()) — its own switch says otherwise.
        if (OssThreshold::sellerOssEnabled($storeId, $store, $stores)) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} has OSS off, but another store of the same VAT ID has it on; OSS covers every sale of the VAT payer, so checkout charges consumers in other EU states their own VAT here too.",
                'action' => "Turn on \"OSS\" in Admin → Stores ({$label}) so its settings match the registration."];
        }
        ['sum' => $sum, 'year' => $y, 'unconverted' => $unconverted, 'converted' => $converted] = OssThreshold::worstYear($db, $storeId, $store, $stores);
        $amount = number_format($sum / 100, 2, '.', ' ') . ' EUR';
        // R36: every distance sale counts, whatever VAT it was invoiced with; above the threshold (art. 59c) the VAT of the
        // consumer's state applies for the rest of that year and the whole next one.
        if ($sum > self::OSS_THRESHOLD_EUR_CENTS) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} sold {$amount} net to consumers in other EU states in {$y}; above 10 000 EUR their own country's VAT applies (OSS) for the rest of that year and the next, and checkout now charges it.",
                'action' => "Register for OSS and turn on \"OSS\" in Admin → Stores ({$label}); the OSS report lists these sales from then on."];
        }
        if (OssThreshold::activated($db, $storeId, $store, (int)ShopTime::date('Y'), true, $stores)) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} previously crossed 10 000 EUR this year or last year (counted at its own VAT); OSS still applies despite later credits. Recorded net turnover in {$y}: {$amount}.",
                'action' => "Register for OSS and turn on \"OSS\" in Admin → Stores ({$label})."];
        }
        if ($unconverted !== []) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} sold to consumers in other EU states in " . implode(', ', $unconverted) . ', which the 10 000 EUR OSS threshold cannot convert to EUR; counted so far: ' . $amount . '.',
                'action' => 'Add the EUR rate of ' . implode(', ', $unconverted) . ' to eur_exchange_rates in config/vat-rates.json.'];
        }
        // R40 (low): rates dated after today (an earlier version stored the feed's date unchecked) are not used; said so.
        $future = EurRates::futureDated();
        if ($converted !== [] && $future !== null) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} counts sales in " . implode(', ', $converted) . " against the 10 000 EUR OSS threshold, but EUR rates are dated {$future}, after today; they are not used.",
                'action' => 'Run "php cli/eur-rates.php" (it replaces stored ECB rates), or correct eur_exchange_rates_as_of in config/vat-rates.json.'];
        }
        // R38 (low): the sales in another currency are counted at fixed rates; stale ones under- or overstate the threshold.
        $age = OssThreshold::ratesAge();
        if ($converted !== [] && ($age === null || $age > self::OSS_RATES_MAX_AGE_DAYS)) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "Store {$label} sold to consumers in other EU states in " . implode(', ', $converted) . ', counted against the 10 000 EUR OSS threshold at EUR rates'
                    . ($age === null ? ' without a date (eur_exchange_rates_as_of of config/vat-rates.json is not set)' : " of {$age} days ago") . '; counted so far: ' . $amount . '.',
                // R39 (low): the ECB rates are fetched (cli/eur-rates.php, EurRates); the configured ones are the fallback.
                'action' => 'Add the daily cron line "php cli/eur-rates.php" (ECB reference rates), or update eur_exchange_rates in config/vat-rates.json to the rates your accountant uses and set eur_exchange_rates_as_of to their date (YYYY-MM-DD).'];
        }
        // R41 (medium 3): documents still without the ECB rate of their day are counted at today's rate meanwhile.
        $pending = OssThreshold::pendingOfSeller($db, $storeId, $store, $stores);
        $window = gmdate('Y-m-d', ShopTime::now() - EurRates::ISSUE_WINDOW_DAYS * 86400);
        if ($pending['oldest'] !== null && strcmp($pending['oldest'], $window) < 0) {
            return ['status' => 'warn', 'name' => $name,
                'message' => "{$pending['pending']} invoices or credit notes in " . implode(', ', $pending['currencies']) . " supplied or issued since {$pending['oldest']} are counted against the 10 000 EUR OSS threshold at today's EUR rate: the ECB rate of their day is not stored; counted so far: {$amount}.",
                'action' => 'Run "php cli/eur-rates.php" (it converts them at the ECB rate of their day, from the ECB history, even when it refuses today\'s feed) and keep it as a daily cron line; if it reports "ECB rates not updated", check the feed with the ECB and run it with --force.'];
        }
        return ['status' => 'pass', 'name' => $name, 'message' => "Store {$label} sold {$amount} net to consumers in other EU states in {$y}, under the 10 000 EUR OSS threshold.", 'action' => ''];
    }

    /**
     * R72 (review round 31, low 16): a shop without an active product sells nothing (a fresh install: the storefront had
     * empty "Categories" and "Latest products" headings and the checklist did not say so).
     * @return array{status: string, name: string, message: string, action: string, detail?: array{key: string}}
     */
    public static function catalogProductsCheck(PDO $db): array {
        $any = Db::tableExists('products', $db) && $db->query("SELECT 1 FROM products WHERE status = 'active' LIMIT 1")->fetchColumn() !== false;
        return $any ? ['status' => 'pass', 'name' => 'catalog.products', 'message' => 'The catalog has active products.', 'action' => '']
            : ['status' => 'warn', 'name' => 'catalog.products', 'message' => 'The catalog has no active product: the storefront sells nothing.',
                'action' => 'Add a product in Admin → Products or import a CSV in Admin → Import (import/test-products.csv is a sample).', 'detail' => ['key' => 'admin.doctor_detail.catalog_products']];
    }

    /**
     * Downloads (variants, or digital products by their own SKU) of active products without an active file (digital_assets by SKU): not for sale
     * (VariantAvailability::hasDownload), so the shop silently lacks them.
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function digitalFilesCheck(PDO $db): array {
        $digitalType = "LOWER(COALESCE(p.product_type, '')) IN ('digital', 'downloadable')";
        $noFile = static fn(string $sku): string => "NOT EXISTS (SELECT 1 FROM digital_assets da WHERE da.sku = {$sku} AND da.active = 1)";
        $missing = Db::tableExists('digital_assets', $db) ? array_merge(
            $db->query("SELECT v.sku FROM variants v JOIN products p ON p.id = v.product_id
                WHERE (" . (Db::hasColumn('variants', 'digital', $db) ? 'v.digital = 1 OR ' : '') . "{$digitalType}) AND p.status = 'active'
                  AND " . $noFile('v.sku') . ' ORDER BY v.sku')->fetchAll(PDO::FETCH_COLUMN),
            // A digital product without variants is sold under its own SKU.
            $db->query("SELECT p.sku FROM products p WHERE {$digitalType} AND p.status = 'active'
                  AND NOT EXISTS (SELECT 1 FROM variants v WHERE v.product_id = p.id) AND " . $noFile('p.sku') . ' ORDER BY p.sku')->fetchAll(PDO::FETCH_COLUMN)
        ) : [];
        return ['status' => $missing === [] ? 'pass' : 'warn', 'name' => 'catalog.digital_files', 'message' => $missing === []
            ? 'Every download has its file.'
            : count($missing) . ' download(s) have no active file and are not for sale (e.g. ' . implode(', ', array_slice($missing, 0, 5)) . ').',
            'action' => $missing === [] ? '' : 'Add the file for each SKU in Admin → Digital files (or untick Download on the variant).'];
    }

    /**
     * R65 (review round 25, medium 9): an active Packeta method priced for a country whose pick-up point feed was never
     * stored. Checkout refuses its deliveries there (no point can be chosen); null when no Packeta method is active.
     * @return array{status: string, name: string, message: string, action: string}|null
     */
    public static function pickupFeedCheck(PDO $db): ?array {
        $countries = OperationsTasks::packetaCountries($db);
        if ($countries === []) return null;
        $packeta = Adapters::provider('shipping', 'packeta');
        // R68 (review round 27, low): the stored feed itself. With the checkout widget on, a country without it is served
        // by the map only, and a shopper without JavaScript (or when the widget cannot load) cannot choose a point; the
        // warning stays (was: hidden by the widget, pickupPointsListed()).
        $stored = method_exists($packeta, 'pickupFeedStored') ? [$packeta, 'pickupFeedStored'] : (method_exists($packeta, 'pickupPointsListed') ? [$packeta, 'pickupPointsListed'] : null);
        $missing = array_values(array_filter($countries, static fn($country): bool => $stored !== null && !$stored((string)$country)));
        $widget = method_exists($packeta, 'pickupWidgetEnabled') && $packeta->pickupWidgetEnabled() === true;
        return ['status' => $missing === [] ? 'pass' : 'warn', 'name' => 'shipping.pickup_points', 'message' => $missing === []
            ? 'Packeta has its pick-up points for ' . implode(', ', $countries) . '.'
            : ($widget ? 'Packeta has no stored pick-up points for ' . implode(', ', $missing) . ': points there are chosen on the map widget only, a shopper without JavaScript (or when the widget cannot load) cannot order.'
                : 'Packeta has no pick-up points for ' . implode(', ', $missing) . ': checkout refuses its deliveries there.'),
            'action' => $missing === [] ? '' : 'Save the Packeta API key in Admin → Alerts & integrations (or set SHIP_PACKETA_API_KEY): the worker then refreshes the points 4 times a day'
                . ' (or run php cli/packeta-pickup-points.php ' . implode(' ', $missing) . ' from cron). Or switch the Packeta method off.'];
    }

    /**
     * R44 (low 5): refunds booked on invoiced orders more than two days ago (their credit note job retries for about a day
     * at most) still without a credit note: a failed queue push lost the job, so the invoice was never corrected.
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function refundCreditNotesCheck(PDO $db, ?int $now = null): array {
        $missing = InvoiceService::uncreditedBookedRefunds($db, null, gmdate('Y-m-d H:i:s', ($now ?? time()) - 2 * 86400));
        $orders = array_values(array_unique(array_map(static fn(array $refund): string => $refund['order_number'], $missing)));
        return ['status' => $missing === [] ? 'pass' : 'warn', 'name' => 'invoices.refund_credit_notes', 'message' => $missing === []
            ? 'Every refund booked on an invoiced order has its credit note.'
            : count($missing) . ' refund(s) booked on invoiced orders have no credit note (orders ' . implode(', ', array_slice($orders, 0, 5)) . ').',
            'action' => $missing === [] ? '' : 'Run php cli/invoices-backfill.php to queue their credit notes again and keep the worker running; a refund that still gets none is reported in Admin → Monitoring.'];
    }

    /**
     * pricing.json catalog_rules and customer group discounts: no shop price applies them (they only fed a price map
     * nothing read), so a merchant who configured a sale there would wait for it in vain.
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function legacyPricingCheck(array $pricing): array {
        $rules = array_filter((array)($pricing['catalog_rules'] ?? []), static fn($rule): bool => is_array($rule) && !empty($rule['active']));
        $groups = array_filter((array)($pricing['customer_groups'] ?? []), static fn($group): bool => is_array($group) && (float)($group['discount'] ?? 0) > 0);
        $unused = array_merge(array_map(static fn($rule): string => (string)($rule['name'] ?? 'catalog rule'), $rules),
            array_map(static fn($key): string => "customer group {$key}", array_keys($groups)));
        return ['status' => $unused === [] ? 'pass' : 'warn', 'name' => 'pricing.legacy_rules', 'message' => $unused === []
            ? 'pricing.json configures no catalog rule or customer group discount (they are not applied).'
            : 'pricing.json discounts are not applied to any price: ' . implode(', ', array_slice($unused, 0, 5)) . '.',
            'action' => $unused === [] ? '' : 'Set catalog discounts up as promotions (Admin → Promotions) or price lists, then remove catalog_rules and the group discounts from pricing.json.'];
    }

    /**
     * R50 (high 1): pricing.json cart rules (coupons, automatic free shipping) apply in checkout of every store that does
     * not define its own, yet Admin → Promotions does not hold them. The shipped sample gave every new shop a public 10 %
     * coupon and free shipping on every method; a rule still configured there is named so the merchant knows it applies.
     * @param array<string, mixed> $stores stores.json "stores" (a store's "pricing" block replaces the shared one)
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function pricingCartRulesCheck(array $pricing, array $stores): array {
        $applied = [];
        foreach (Pricing::activeCartRules($pricing) as $rule) $applied[] = self::cartRuleLabel($rule, '');
        foreach ($stores as $storeId => $store) {
            if (!is_array($store) || !is_array($store['pricing']['cart_rules'] ?? null)) continue;
            foreach (Pricing::activeCartRules(['cart_rules' => $store['pricing']['cart_rules']]) as $rule) $applied[] = self::cartRuleLabel($rule, (string)$storeId);
        }
        return ['status' => $applied === [] ? 'pass' : 'warn', 'name' => 'pricing.cart_rules', 'message' => $applied === []
            ? 'pricing.json applies no coupon or automatic cart rule.'
            : 'pricing.json cart rules apply in checkout but are not listed as promotions: ' . implode('; ', array_slice($applied, 0, 5)) . '.',
            'action' => $applied === [] ? '' : 'Keep them only if every store should give them; otherwise set them up in Admin → Promotions and remove cart_rules from pricing.json (or the store\'s pricing block in stores.json).'];
    }

    /** @param array{name: string, type: string, code: string, effect: string} $rule */
    private static function cartRuleLabel(array $rule, string $storeId): string {
        return ($rule['code'] !== '' ? 'coupon ' . $rule['code'] : $rule['name']) . ' (' . $rule['effect'] . ')' . ($storeId !== '' ? " in store {$storeId}" : '');
    }

    /**
     * Active bundles with a digital component (VariantAvailability::digitalComponentSql): not for sale, since the
     * download would never be delivered.
     * @return array{status: string, name: string, message: string, action: string}
     */
    public static function digitalBundlesCheck(PDO $db): array {
        $bundles = Db::tableExists('bundle_components', $db)
            ? $db->query("SELECT p.sku FROM products p WHERE p.status = 'active' AND " . VariantAvailability::digitalComponentSql('p.id', $db) . ' ORDER BY p.sku')->fetchAll(PDO::FETCH_COLUMN)
            : [];
        return ['status' => $bundles === [] ? 'pass' : 'warn', 'name' => 'catalog.digital_bundles', 'message' => $bundles === []
            ? 'No bundle contains a download.'
            : count($bundles) . ' bundle(s) contain a download and are not for sale (e.g. ' . implode(', ', array_slice($bundles, 0, 5)) . ').',
            'action' => $bundles === [] ? '' : 'Sell the download as its own product (or as a format of the book), not as a bundle component.'];
    }

    /**
     * Retention deadlines are only met when the retention is applied. R68 (review round 27, high H2): the worker applies it
     * daily (ScheduledMaintenance), with cron or the web worker; the check fails when it never ran or stopped (was: a
     * warning whose advice was a cron line).
     */
    private static function retentionCheck(PDO $db, array $config, callable $add): void {
        try {
            [$status, $message, $action] = ScheduledMaintenance::retentionCheck($db, $config);
        } catch (Throwable) {
            return;
        }
        $add($status, 'operations.gdpr_retention_gc', $message, $action);
    }

    public static function apply(?array $config = null, ?string $root = null): array
    {
        $root ??= dirname(__DIR__);
        $config ??= require AppConfig::path($root);
        $changes = [];
        // Same rule as doctor: nothing private is created where the web server serves it (install stops here,
        // before the database exists).
        $webRoot = self::enclosingWebRoot($root, $config);
        $paths = self::runtimePaths($config);
        // The digital-products directory is optional: created when it is private, otherwise left to doctor's failure.
        $digital = (string)($config['digital_assets_base_dir'] ?? '');
        if ($digital !== '' && self::isPrivateAbsolutePath($digital, $webRoot ?? $root)) $paths['digital_assets_base_dir'] = $digital;
        foreach ($paths as $name => $path) {
            $target = str_ends_with($name, '_file') ? dirname($path) : $path;
            if (!self::isPrivateAbsolutePath($target, $root)) {
                throw new RuntimeException("Refusing unsafe runtime path: {$name}");
            }
            if ($webRoot !== null && !self::isPrivateAbsolutePath($target, $webRoot)) {
                throw new RuntimeException("Refusing runtime path inside the web root {$webRoot} (downloadable over HTTP): {$name}. Move it above {$webRoot} in config.php (or set operations.document_root if {$webRoot} is not served).");
            }
            if (!is_dir($target)) {
                if (!mkdir($target, 0750, true) && !is_dir($target)) throw new RuntimeException("Cannot create runtime path: {$name}");
                $changes[] = ['path' => $name, 'action' => 'created'];
            } else {
                $changes[] = ['path' => $name, 'action' => 'unchanged'];
            }
        }
        // uploads/ is served to visitors (0755); cache/ only to PHP.
        foreach (['cache_dir' => [$root . '/cache', 0750], 'uploads_dir' => [$root . '/uploads', 0755]] as $name => [$default, $mode]) {
            $dir = (string)($config[$name] ?? $default);
            if (!is_dir($dir) && !@mkdir($dir, $mode, true) && !is_dir($dir)) throw new RuntimeException("Cannot create runtime path: {$name}");
        }
        $stores = DataOverrides::seedStores($root, $config);
        if ($stores !== null) $changes[] = ['path' => 'stores.json', 'action' => $stores['action'], 'file' => $stores['path']];
        $storesData = DataOverrides::readStores($root, $config);
        $legalSplit = DataOverrides::splitLegacyLegal((array)(is_array($storesData) ? ($storesData['stores'] ?? []) : []), $config);
        if ($legalSplit === null) throw new RuntimeException('Cannot copy the legal texts into the stores of the private runtime directory');
        if ($legalSplit !== []) $changes[] = ['path' => 'legal', 'action' => 'split per store (' . count($legalSplit) . ' files): review each store\'s texts'];
        $stateDir = (string)($config['private_runtime_dir'] ?? '');
        $statePath = rtrim($stateDir, '/\\') . '/setup-state.json';
        $existingState = is_file($statePath) ? json_decode((string)file_get_contents($statePath), true) : null;
        $stateCurrent = is_array($existingState)
            && ($existingState['schema_version'] ?? null) === self::SCHEMA_VERSION
            && ($existingState['application'] ?? null) === 'BareBonesEshop';
        if (!$stateCurrent) {
            $state = ['schema_version' => self::SCHEMA_VERSION, 'applied_at' => gmdate('c'), 'application' => 'BareBonesEshop'];
            if (file_put_contents($statePath, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX) === false) {
                throw new RuntimeException('Cannot write private setup state');
            }
            @chmod($statePath, 0640);
        }
        return ['status' => 'applied', 'changes' => $changes, 'state_file' => $statePath, 'state_action' => $stateCurrent ? 'unchanged' : 'created'];
    }

    private static function providerChecks(array $config, callable $add): void
    {
        $mail = self::mailProvider($config);
        $add($mail === 'log' ? 'warn' : 'pass', 'provider.mail', "Mail provider selected: {$mail}", $mail === 'log' ? 'Enter the SMTP server in Admin → E-mail delivery (or set MAIL_ADAPTER=smtp/ses) and send a test e-mail before launch.' : '',
            $mail === 'log' ? ['key' => 'admin.doctor_detail.mail_log'] : null);
        [$senderLevel, $senderMessage] = UpgradeChecks::mailSender();
        $add($senderLevel === 'ok' ? 'pass' : $senderLevel, 'provider.mail_from', $senderMessage,
            $senderLevel === 'ok' ? '' : 'Enter a sender on the shop\'s own domain in Admin → E-mail delivery or MAIL_FROM (with SPF/DKIM for it).');
        $webhooks = array_filter((array)($config['outbound_webhooks'] ?? []), static fn($endpoint): bool => is_array($endpoint) && ($endpoint['active'] ?? true));
        // R50 (setup): webhooks, the carrier lifecycle, carrier labels and the ERP are optional integrations: 'info'.
        $add($webhooks === [] ? 'info' : 'pass', 'provider.webhook', $webhooks === [] ? 'No active outbound webhook configured (optional).' : count($webhooks) . ' active outbound webhook endpoint(s).', 'Configure one signed staging endpoint and verify a delivery audit row.');
        $invalidWebhooks = Webhook::invalidEndpoints($config);
        $add($invalidWebhooks === [] ? 'pass' : 'fail', 'provider.webhook_config', $invalidWebhooks === []
            ? 'Outbound webhook endpoints are valid.'
            : 'Invalid outbound webhook endpoints: ' . implode('; ', array_map(static fn(string $code, string $problem): string => "{$code}: {$problem}", array_keys($invalidWebhooks), $invalidWebhooks)),
            'Use https URLs (allow_insecure_http only for a local receiver), secrets of 32+ bytes and codes of a-z, 0-9, "_" and "-".');
        self::upgradeChecks($config, $add);
        Extensions::boot($config);
        $extensionErrors = Extensions::errors();
        $add($extensionErrors === [] ? 'pass' : 'fail', 'extensions', $extensionErrors === []
            ? count(Extensions::loaded()) . ' extension(s) loaded.'
            : 'Extensions not loaded: ' . implode('; ', array_map(static fn($code, string $error): string => "{$code}: {$error}", array_keys($extensionErrors), $extensionErrors)),
            'Fix or disable the listed extensions (config "extensions", directory extensions/<code>/).');

        $shipping = (array)($config['integrations']['http_shipping'] ?? []);
        $shippingReady = self::integrationReady($shipping);
        $add($shippingReady ? 'pass' : 'info', 'provider.shipping_lifecycle', $shippingReady ? 'HTTP carrier lifecycle configured.' : 'HTTP carrier lifecycle not configured (optional).', 'Configure integrations.http_shipping and run fixture/live sandbox smoke.');
        // R59 (review round 24, low): an unreadable Admin → Shipping settings file keeps Standard and Express off.
        if (!empty(DataOverrides::shippingMethods($config)['invalid'])) {
            $add('warn', 'shipping.methods_file', DataOverrides::SHIPPING_METHODS . ' in the data directory is not valid JSON: Standard and Express delivery are not offered until it is.',
                'Fix the file, or delete it and set Standard and Express again in Admin → Shipping.');
        }
        // Carrier labels: a carrier whose API is not connected never invents a tracking number; say so before launch.
        try {
            $unavailable = array_filter(ShippingService::labelCarriers(), static fn(?string $reason): bool => $reason !== null);
            $add($unavailable === [] ? 'pass' : 'info', 'provider.shipping_labels', $unavailable === []
                ? 'Carrier labels can be created for every enabled carrier.'
                : 'Carrier labels not available: ' . implode(' ', array_map(static fn(string $carrier, string $reason): string => "{$carrier}: {$reason}", array_keys($unavailable), $unavailable)),
                'Book these parcels in the carrier portal and enter the tracking number when shipping, or connect the carrier through integrations.http_shipping.');
        } catch (\Throwable $e) {
            $add('warn', 'provider.shipping_labels', 'Carrier label readiness could not be checked: ' . $e->getMessage(), 'Run the doctor against the installed database.');
        }
        foreach (self::packetaChecks($config) as $check) $add(...array_values($check));
        $erp = (array)($config['integrations']['http_erp'] ?? []);
        $erpReady = self::integrationReady($erp);
        $add($erpReady ? 'pass' : 'info', 'provider.erp', $erpReady ? 'HTTP ERP contract configured.' : 'HTTP ERP contract not configured (optional).', 'Configure integrations.http_erp and verify create/status update in staging.');
    }

    /**
     * Packeta (docs/PACKETA.md): whether the Packet API is connected (API key and password), the sender of a connected
     * account, a saved password the admin_identity_key cannot open, and a checkout widget switched on without an API key.
     * @return list<array{status: string, name: string, message: string, action: string}>
     */
    public static function packetaChecks(?array $config = null): array
    {
        $settings = PacketaSettings::raw($config);
        $key = PacketaSettings::apiKey($config);
        $checks = [];
        if (PacketaSettings::passwordUnreadable($config)) {
            $checks[] = ['status' => 'warn', 'name' => 'provider.packeta', 'message' => 'The saved Packeta API password cannot be decrypted (admin_identity_key changed): Packeta labels are not available.',
                'action' => 'Enter the API password again in Admin → Shipping → Packeta.', 'detail' => ['key' => 'admin.doctor_detail.packeta_password']];
        } elseif (PacketaSettings::configured($config)) {
            $checks[] = ['status' => 'pass', 'name' => 'provider.packeta', 'message' => 'Packeta API connected (labels, cancellation' . (PacketaSettings::trackingEnabled($config) ? ', tracking' : '') . ').', 'action' => ''];
            if (PacketaSettings::sender($config) === '') {
                $checks[] = ['status' => 'warn', 'name' => 'provider.packeta_sender', 'message' => 'Packeta sender ("eshop") is not set: an account with more than one sender refuses every packet.',
                    'action' => 'Enter the sender indication of the Packeta client section (Senders) in Admin → Shipping → Packeta or SHIP_PACKETA_SENDER.', 'detail' => ['key' => 'admin.doctor_detail.packeta_sender']];
            }
        } else {
            $checks[] = ['status' => 'info', 'name' => 'provider.packeta', 'message' => $key !== ''
                ? 'Packeta API key set without the API password: pick-up points work, labels are booked in the Packeta portal.'
                : 'Packeta API not configured (optional).',
                'action' => 'Enter the API key and API password of the Packeta client section in Admin → Shipping → Packeta (see docs/PACKETA.md).'];
        }
        if (!empty($settings['widget']) && PacketaSettings::validApiKey($config) === '') {
            $checks[] = ['status' => 'warn', 'name' => 'provider.packeta_widget', 'message' => 'The Packeta checkout widget is switched on but no valid API key is set: checkout shows the stored point list instead.',
                'action' => 'Enter the API key in Admin → Shipping → Packeta, or switch the widget off.', 'detail' => ['key' => 'admin.doctor_detail.packeta_widget']];
        }
        return $checks;
    }

    /** Settings that silently change behaviour after the upgrade (UpgradeChecks, CHANGELOG upgrade notes). */
    private static function upgradeChecks(array $config, callable $add): void
    {
        $insecure = UpgradeChecks::insecureHttpWebhooks($config);
        $add($insecure === [] ? 'pass' : 'warn', 'upgrade.webhook_http', $insecure === []
            ? 'No outbound webhook relies on plain http.'
            : 'Outbound webhooks over plain http are no longer delivered: ' . implode(', ', array_keys($insecure)),
            'Switch the endpoint to https, or set allow_insecure_http => true only for a receiver on a trusted local network.');
        $reminderBroken = UpgradeChecks::cartReminderWithoutConsent($config);
        $add($reminderBroken ? 'warn' : 'pass', 'upgrade.cart_reminder_consent', $reminderBroken
            ? 'cart_reminder is enabled but checkout_consents has no active cart_reminder consent: no reminder is stored or sent.'
            : 'Cart reminder consent configuration is consistent.',
            "Add checkout_consents['cart_reminder'] (version, text, required => false) or disable cart_reminder.");
        $nginx = UpgradeChecks::nginxPhpFallback($config);
        if ($nginx !== null) {
            $add($nginx ? 'pass' : 'warn', 'upgrade.nginx_php_fallback', $nginx
                ? 'nginx sends missing .php scripts to @redirect (store-prefixed scripts work).'
                : 'nginx PHP location has no "try_files $uri @redirect;": store-prefixed scripts (/cs/account.php, /cs/wishlist.php) answer 404.',
                'Copy the location ~ \.php$ block from deploy/nginx.conf into ' . (string)($config['operations']['nginx_config'] ?? 'the nginx site config') . ' and reload nginx.');
        }
        $missingDenies = UpgradeChecks::nginxMissingDenies($config, dirname(__DIR__));
        if ($missingDenies !== null) {
            $add($missingDenies === [] ? 'pass' : 'warn', 'upgrade.nginx_denies', $missingDenies === []
                ? 'nginx has every deny rule of deploy/nginx.conf.'
                : 'nginx lacks ' . count($missingDenies) . ' deny rule(s) of deploy/nginx.conf, so those files are served: ' . implode(' | ', $missingDenies),
                'Copy the missing "location … { return 403; }" lines from deploy/nginx.conf into ' . (string)($config['operations']['nginx_config'] ?? 'the nginx site config') . ' and reload nginx.');
        }
        $bodyOnly = UpgradeChecks::carrierWebhooksTimestampDefault($config);
        $add($bodyOnly === [] ? 'pass' : 'warn', 'upgrade.shipping_webhook_timestamp', $bodyOnly === []
            ? 'Carrier webhook signing: shipping_webhook_require_timestamp is set or no carrier webhook is configured.'
            : 'shipping_webhook_require_timestamp is not set, so it defaults to true: webhooks of ' . implode(', ', $bodyOnly) . ' without a signed X-Shipping-Timestamp are refused.',
            'Check that the carrier signs "<timestamp>.<body>" with X-Shipping-Timestamp, then set shipping_webhook_require_timestamp => true in config.php; set false only for a carrier that can sign nothing but the body.');
    }

    /** The provider MailService really uses: MAIL_ADAPTER, then Admin → E-mail delivery, then provider_defaults.mail. */
    public static function mailProvider(array $config): string
    {
        return MailSettings::providerCode($config);
    }

    /** Somebody can sign in to the back-office: an active account (or the legacy hash) and an MFA key that opens its secret. */
    private static function adminChecks(array $config, callable $add): void
    {
        if (!AdminIdentity::available()) return;
        $total = AdminIdentity::accountCount();
        $active = AdminIdentity::activeCount();
        $canSignIn = $total === 0 ? (string)($config['admin_password'] ?? '') !== '' : $active > 0;
        $add($canSignIn ? 'pass' : 'fail', 'admin.accounts', $canSignIn ? "{$active} active admin account(s)." : ($total === 0 ? 'No admin account: nobody can sign in to the back-office.' : 'Every admin account is disabled.'),
            $canSignIn ? '' : 'BBE_ADMIN_PASSWORD=... php cli/admin-user.php create --username=NAME --role=owner (or status --status=active).');
        $locked = AdminIdentity::undecryptableMfaAccounts();
        $add($locked === [] ? 'pass' : 'fail', 'admin.mfa_key', $locked === []
            ? 'admin_identity_key opens the MFA secret of every active admin.'
            : 'admin_identity_key cannot decrypt the MFA secret of ' . implode(', ', $locked) . ': they cannot sign in (config.php regenerated or key changed).',
            $locked === [] ? '' : 'Restore admin_identity_key from the previous config.php (or BBE_ADMIN_IDENTITY_KEY); if it is lost, re-enrol each account: php cli/admin-user.php mfa-enroll --username=NAME.');
    }

    private static function integrationReady(array $integration): bool
    {
        $url = (string)($integration['base_url'] ?? '');
        return filter_var($url, FILTER_VALIDATE_URL)
            && strtolower((string)parse_url($url, PHP_URL_SCHEME)) === 'https'
            && strlen((string)($integration['api_key'] ?? '')) >= 16;
    }

    /**
     * R55 (review round 20, low): operations.worker_cron is a schedule (five fields or @hourly…) with valid fields, alone
     * or followed by a command that runs cli/worker.php. Was: any five words passed ("a b c d e"), and so did a line
     * running another script.
     * R56 (review round 21, low): a schedule that never runs (0 0 31 2 *: no 31 February) is not valid, nor a command that
     * only names worker.php without running it through PHP (echo worker.php).
     */
    private static function workerCronValid(string $cron, bool &$never = false): bool
    {
        return self::workerCronSets($cron, $never) !== null;
    }

    /** R56 (review round 21, low): whether a valid operations.worker_cron runs the worker every minute (@daily did not). */
    private static function workerCronEveryMinute(string $cron): bool
    {
        $sets = self::workerCronSets($cron);
        return $sets !== null && $sets !== [] && count($sets[0]) === 60 && count($sets[1]) === 24 && count($sets[2]) === 31
            && count($sets[3]) === 12 && count(array_unique(array_map(static fn(int $d): int => $d % 7, $sets[4]))) === 7;
    }

    /**
     * The minutes, hours, days, months and weekdays a valid operations.worker_cron runs on ([] for @hourly and the other
     * macros), null when it is not valid (workerCronValid()); $never: not valid because the schedule never runs.
     * R57 (review round 22, low): the PHP binary and the worker's path may be quoted ("/var/www/my shop/cli/worker.php").
     * @return list<list<int>>|null
     */
    private static function workerCronSets(string $cron, bool &$never = false): ?array
    {
        $never = false;
        $runsWorker = static fn(?string $command): bool => $command === null
            || preg_match('~(?:^|[\s;&|(/"\'])php[0-9.]*["\']?\s(?:[^;&|]*\s)?["\']?(?:\S*/)?worker\.php["\']?(?:\s|$)~', $command) === 1;
        if (preg_match('/^@(?:yearly|annually|monthly|weekly|daily|hourly)(?:\s+(.+))?$/', $cron, $m)) {
            return $runsWorker($m[1] ?? null) ? [] : null;
        }
        $parts = preg_split('/\s+/', $cron, 6) ?: [];
        if (count($parts) < 5 || !$runsWorker($parts[5] ?? null)) return null;
        $names = [explode('|', 'jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec'), explode('|', 'sun|mon|tue|wed|thu|fri|sat')];
        $ranges = [[0, 59, []], [0, 23, []], [1, 31, []], [1, 12, $names[0]], [0, 7, $names[1]]];
        $sets = [];
        foreach ($ranges as $i => [$min, $max, $words]) {
            $value = $words === [] ? '\d+' : '(?:\d+|' . implode('|', $words) . ')';
            $number = static fn(string $v): int => ctype_digit($v) ? (int)$v : (int)array_search(strtolower($v), $words, true) + ($i === 3 ? 1 : 0);
            $set = [];
            foreach (explode(',', $parts[$i]) as $item) {
                if (!preg_match('/^(\*|(' . $value . ')(?:-(' . $value . '))?)(?:\/(\d+))?$/iD', $item, $f)) return null;
                $step = isset($f[4]) ? (int)$f[4] : 1;
                if ($step < 1) return null;
                [$from, $to] = $f[1] === '*' ? [$min, $max] : [$number($f[2]), isset($f[3]) && $f[3] !== '' ? $number($f[3]) : (isset($f[4]) ? $max : $number($f[2]))];
                if ($from < $min || $to > $max || $from > $to) return null;
                for ($n = $from; $n <= $to; $n += $step) $set[$n] = $n;
            }
            $sets[$i] = array_values($set);
        }
        // A day of the month no listed month has (and no weekday instead): the schedule never runs.
        if ($parts[2] !== '*' && $parts[4] === '*') {
            $longest = [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
            $runs = false;
            $firstDay = min([31, ...$sets[2]]);
            foreach ($sets[3] as $month) $runs = $runs || $firstDay <= $longest[$month - 1];
            $never = !$runs;
            if (!$runs) return null;
        }
        return $sets;
    }

    private static function operationsChecks(array $config, string $root, callable $add, ?PDO $db = null): void
    {
        // R60 (review round 25, medium 3): a hand-edited shipping.json stops every update that changes it, and restoring
        // the shipped file to get past that brought back Standard 3.99 € / Express 7.99 € without a word.
        if (Shipping::fileEdited($root . '/shipping.json')) {
            $add('warn', 'shipping.file_edited', 'shipping.json was edited by hand: the updater refuses packages that change it, and restoring the shipped file drops the edit.',
                'Copy it aside (cp shipping.json ../shipping.json.edited), restore the shipped file (git checkout shipping.json, or take it from the release), then run php cli/setup.php shipping-import --from=../shipping.json.edited: Admin → Shipping then holds its Standard and Express settings.');
        }
        $add(is_file($root . '/cli/worker.php') ? 'pass' : 'fail', 'operations.worker', 'Worker entry point ' . (is_file($root . '/cli/worker.php') ? 'present' : 'missing'), 'Restore cli/worker.php.');
        $cron = trim((string)($config['operations']['worker_cron'] ?? ''));
        $webWorker = WebWorker::enabled($config);
        // R54 (review round 19, UX): the schedule alone or the whole crontab line README asks to record (was: only the
        // five fields passed, and a line that failed was still reported as "configured").
        $never = false;
        $cronValid = self::workerCronValid($cron, $never);
        // R56 (review round 21, low): the worker runs every minute (e-mails, refunds, reports wait for it); a valid schedule
        // that runs it less often warns.
        $everyMinute = $cronValid && self::workerCronEveryMinute($cron);
        // R57 (review round 22, low): a recorded schedule that is not valid warns with web_worker on too (was: passed as
        // "no cron"), and one that never runs says so (0 0 31 2 * was "neither a cron schedule nor a crontab line").
        $add($everyMinute || ($webWorker && ($cron === '' || $cronValid)) ? 'pass' : 'warn', 'operations.cron', match (true) {
            $everyMinute => 'Worker cron declaration recorded.',
            $never => 'operations.worker_cron never runs: none of its months has that day of the month (0 0 31 2 *: no 31 February).',
            $cron !== '' && !$cronValid => 'operations.worker_cron is neither a cron schedule nor a crontab line.',
            $webWorker => 'No cron: page requests run the worker (operations.web_worker).',
            $cronValid => 'operations.worker_cron runs the worker less often than every minute: e-mails, refunds and reports wait for it.',
            default => 'Worker cron declaration not recorded.',
        }, 'Set operations.worker_cron to the worker\'s crontab line (or its schedule) and install that entry in the scheduler.');
        // R61 (review round 26, low): a killed or failed restore's rollback dump (the whole database) or replacement copy
        // stayed in the private directories and nothing said so.
        // R62 (review round 27, finding 11): also in the default recovery directory (backup_recovery_dir empty, as
        // BackupService uses it), the live database a killed SQLite restore moved aside and a MySQL scratch database.
        $recoveryDir = RestoreRecovery::directory($config, $root);
        $asideMissing = RestoreRecovery::missingLive($recoveryDir, BackupService::defaultFileSources($config, $root));
        // R65 (review round 25, low): with gdpr_hash_salt configured no salt file is read, so a salt set aside stops nothing.
        // Was: backup.set_aside failed on it.
        if (trim((string)($config['gdpr_hash_salt'] ?? '')) !== '') unset($asideMissing['gdpr_salt']);
        $leftovers = BackupService::restoreLeftovers($recoveryDir,
            ($config['db_driver'] ?? 'sqlite') === 'mysql' ? '' : (string)($config['db_sqlite_path'] ?? ''));
        if ($leftovers !== []) {
            $add('warn', 'backup.restore_leftovers', 'A restore that did not finish left ' . count($leftovers) . ' copy(ies) of a database: '
                . implode(', ', array_slice($leftovers, 0, 3)) . (count($leftovers) > 3 ? ', ...' : '') . '.',
                'Once the shop runs on the database you want and no restore is running, delete the files and drop a MySQL scratch database'
                . ' (DROP DATABASE, then delete its marker; the next restore also drops it): they hold customers\' personal data.');
        }
        // R62 (review round 27, finding 9): a restore onto a new server set the backup's stores.json, GDPR salt, shipping
        // or e-mail settings aside and the shop has none of its own; nothing said so, and the shop ran on the example stores.
        // R63 (review round 28, findings 2, 3 and 11): a fail naming what each missing copy stops (was: a warning), also the
        // salt of a restore run as another user (its .pending note, or a recovery directory this user cannot list) and the
        // legal texts and jobs set aside (was: one-file sources only).
        $saltLive = (string)(BackupService::defaultFileSources($config, $root)['gdpr_salt'] ?? '');
        if ($saltLive !== '' && !isset($asideMissing['gdpr_salt']) && trim((string)($config['gdpr_hash_salt'] ?? '')) === ''
            && !file_exists($saltLive) && !is_link($saltLive)) {
            $saltCopy = RestoreRecovery::pendingCopy($saltLive);
            $closed = $saltCopy === null ? RestoreRecovery::unlistable($recoveryDir) : null;
            if ($saltCopy !== null || $closed !== null) $asideMissing['gdpr_salt'] = ['copy' => $saltCopy ?? $closed . '/...', 'live' => $saltLive];
        }
        if ($asideMissing !== []) {
            $impact = [
                'gdpr_salt' => 'GDPR salt: consents and the GDPR audit trail are recorded without their hash and erasures are refused',
                'stores' => 'stores.json: the shop runs on the example stores (seller, IBAN, legal data)',
                'shipping' => 'shipping settings: Admin → Shipping shows the defaults',
                'mail' => 'e-mail settings: e-mails are logged, not sent',
                'legal' => 'legal texts: the shop shows the template terms and privacy policy',
                'jobs' => 'jobs: their e-mails, invoices and refunds are not run',
            ];
            $add('fail', 'backup.set_aside', 'A restore set aside ' . count($asideMissing) . ' item(s) of the backup the shop does not have: '
                . implode(', ', array_map(static fn(array $c): string => $c['copy'] . (isset($c['files']) ? ' (' . $c['files'] . ' file(s))' : '') . ' -> ' . $c['live'], $asideMissing))
                . '. Until they are moved in: ' . implode('; ', array_intersect_key($impact, $asideMissing)) . '.',
                'Check where the backup came from, then move each copy you recognise into place, readable by the web server user (mv <copy>'
                . ' <live path>; a directory\'s files into the live directory, a job only if it has not run since), delete each copy'
                . ' you do not move in (this check lists it until then), and delete'
                . ' <live path>.pending if a restore left one. The shop does not start a new GDPR salt meanwhile: it would not match the restored records.');
        }
        // R68 (review round 27, high H2): the age of the newest backup and, on MySQL, the dump client (was: passed on the
        // configuration alone, while a shop without cron never had a backup).
        $backup = ScheduledMaintenance::backupCheck($config, $root, null, $db);
        $add($backup[0], 'operations.backup', $backup[1], $backup[2], $backup[3] ?? null);
        $add(is_file($root . '/health.php') ? 'pass' : 'fail', 'operations.health', 'Health/readiness endpoint ' . (is_file($root . '/health.php') ? 'present' : 'missing'), 'Restore health.php.');
        // R68 (review round 27, low): a staging copy whose code is served (the nginx include is added by hand), or whose
        // daily maintenance failed. The command line does not know the web server: not yet known to be refused warns too.
        foreach (StagingClone::warnings($config, true) as $warning) $add($warning['status'], 'operations.' . $warning['name'], $warning['message'], $warning['action']);
    }

    private static function runtimePaths(array $config): array
    {
        $paths = [
            'private_runtime_dir' => (string)($config['private_runtime_dir'] ?? ''),
            'private_cache_dir' => (string)($config['private_cache_dir'] ?? ''),
            'jobs_dir' => (string)($config['jobs_dir'] ?? ''),
            'invoice_storage_dir' => (string)($config['invoice_storage_dir'] ?? ''),
            'backup_storage_dir' => (string)($config['backup_storage_dir'] ?? ''),
            'backup_log_file' => (string)($config['backup_log_file'] ?? ''),
            'structured_log_file' => (string)($config['structured_log_file'] ?? rtrim((string)($config['private_runtime_dir'] ?? ''), '/\\') . '/logs/application.jsonl'),
        ];
        if (($config['db_driver'] ?? 'sqlite') === 'sqlite') {
            $paths = ['db_dir' => dirname((string)($config['db_sqlite_path'] ?? ''))] + $paths;
        }
        return $paths;
    }

    private static function isPrivateAbsolutePath(string $path, string $root): bool
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path)) return false;
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path);
        if (!$absolute) return false;
        $normalized = strtolower(rtrim(str_replace('\\', '/', $path), '/'));
        $app = strtolower(rtrim(str_replace('\\', '/', $root), '/'));
        return $normalized !== $app && !str_starts_with($normalized, $app . '/');
    }
}

<?php

define('TEST_CLI_DIR', dirname(__DIR__));

require_once TEST_CLI_DIR . '/../src/autoload.php';
require_once __DIR__ . '/ServerProcess.php';

// R16: after `setup.php install` the shop's stores.json and legal texts live in private_runtime_dir; the suite runs on
// its own copy of the shipped stores.example.json there instead (and never writes into the installed shop's data).
define('TEST_DATA_DIR', sys_get_temp_dir() . '/' . AppConfig::SUITE_DIR_PREFIX . getmypid() . '-' . bin2hex(random_bytes(4)));
mkdir(TEST_DATA_DIR, 0700, true);
// R65 (review 25, low): the directory (~135 MB per run) is removed when the run ends, also after an abort or a fatal
// error; registered from a shutdown function so it runs after every other one (servers stopped, scenarios done).
// Only by the process that created it: a forked child shares the definition but not the ownership. A shutdown
// function that exits stops the later ones, so cli/TestSuite.php's abort report calls it before exiting.
define('TEST_DATA_OWNER', getmypid());
function suite_remove_data_dir(): void {
    if (getmypid() === TEST_DATA_OWNER && is_dir(TEST_DATA_DIR)) FileSystem::removeTree(TEST_DATA_DIR);
}
register_shutdown_function(static fn() => register_shutdown_function('suite_remove_data_dir'));
// R65 (capability review): a run ended by a signal (`timeout`, Ctrl-C, a cancelled CI job) ran no shutdown function and
// left its directory; the signal now ends the run with exit(128 + signal), so the cleanup above runs.
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $suiteSignal) pcntl_signal($suiteSignal, static function (int $signal): void { exit(128 + $signal); });
} elseif (function_exists('sapi_windows_set_ctrl_handler') && PHP_SAPI === 'cli') {
    sapi_windows_set_ctrl_handler(static function (int $event): void { exit(130); });
}
// A run killed outright (SIGKILL, out of memory) cleans nothing: the next run removes the directories whose process is gone.
if (function_exists('posix_kill')) {
    foreach (glob(sys_get_temp_dir() . '/' . AppConfig::SUITE_DIR_PREFIX . '*', GLOB_ONLYDIR) ?: [] as $suiteStale) {
        if (preg_match('/^' . preg_quote(AppConfig::SUITE_DIR_PREFIX, '/') . '(\d+)-[0-9a-f]{8}$/', basename($suiteStale), $m) !== 1) continue;
        if ((int)$m[1] === getmypid() || @posix_kill((int)$m[1], 0) || posix_get_last_error() !== 3) continue; // alive, or EPERM: not ours to judge
        FileSystem::removeTree($suiteStale);
    }
}
copy(dirname(TEST_CLI_DIR) . '/' . DataOverrides::STORES_EXAMPLE, TEST_DATA_DIR . '/stores.json');
// The suite's checkouts predate the phone required for physical goods (2026-12-20): its stores ask for one only where the
// carrier needs it; ShippedTrackingPhoneRegression covers the default.
(static function (): void {
    $stores = json_decode((string)file_get_contents(TEST_DATA_DIR . '/stores.json'), true);
    foreach (array_keys($stores['stores'] ?? []) as $id) $stores['stores'][$id]['checkout_phone'] = 'carrier';
    file_put_contents(TEST_DATA_DIR . '/stores.json', json_encode($stores, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
})();
DataOverrides::isolateSuiteForTesting(TEST_DATA_DIR);
// R17: the suite and every process it starts read this copy of config.php (AppConfig::path), with the developer's
// extensions, outbound webhooks, mail/ERP/carrier providers and gateway keys taken out: an enabled extension broke
// core tests, and the suite posted signed events to the developer's real webhook. R18: its private directories and logs
// are the suite's own too (TEST_DATA_DIR/private), not the developer's jobs, invoices and logs.
// R19: the SQLite database too (TEST_DATA_DIR/private/db/shop.sqlite is the suite's database).
(static function (): void {
    $root = dirname(TEST_CLI_DIR);
    $example = require $root . '/config.example.php';
    $developer = require $root . '/config.php';
    mkdir(TEST_DATA_DIR . '/private/db', 0700, true);
    file_put_contents(TEST_DATA_DIR . '/' . AppConfig::SUITE_FILE,
        '<?php return ' . var_export(AppConfig::suiteConfigForTesting(is_array($developer) ? $developer : [], $example, TEST_DATA_DIR . '/private'), true) . ";\n");
    // R65: a Packeta point feed as cli/packeta-pickup-points.php stores it (private_cache_dir/packeta). Without one Packeta
    // offers no point and its deliveries are refused (ShippingService::pickupOptions()); a scenario about that uses its own.
    mkdir(TEST_DATA_DIR . '/private/cache/packeta', 0700, true);
    foreach (['SK' => ['9101', '81101', 'Bratislava'], 'CZ' => ['9102', '11000', 'Praha'], 'HU' => ['9103', '1051', 'Budapest'], 'PL' => ['9104', '00-950', 'Warszawa']] as $country => [$id, $zip, $city]) {
        file_put_contents(TEST_DATA_DIR . '/private/cache/packeta/branch-' . $country . '.json', json_encode([
            ['id' => $id, 'name' => "Suite Packeta {$city}", 'street' => 'Suite 1', 'city' => $city, 'zip' => $zip],
        ]));
    }
})();

function entrypointSource(string $entrypoint): string {
    $root = dirname(TEST_CLI_DIR);
    $implementations = [
        'admin.php' => [
            'src/Entrypoints/Admin.php', 'src/Entrypoints/Admin/Shared.php', 'src/Entrypoints/Admin/LayoutScript.php',
            'src/Entrypoints/Admin/Catalog.php', 'src/Entrypoints/Admin/Orders.php',
            'src/Entrypoints/Admin/Customers.php', 'src/Entrypoints/Admin/Operations.php', 'src/Entrypoints/Admin/Dashboard.php',
            'src/Entrypoints/Admin/Request.php',
        ],
        'api/v1/index.php' => ['src/Entrypoints/Api.php', 'src/ApiRoute.php', 'src/Http/ApiHandlers.php', 'src/Entrypoints/ApiExternal.php'],
        'account.php' => ['src/Entrypoints/Storefront/Account.php', 'src/Entrypoints/Storefront/Layout.php'],
        'wishlist.php' => ['src/Entrypoints/Storefront/Layout.php'],
        'page.php' => ['src/Entrypoints/Storefront/Layout.php'],
        'index.php' => [
            'src/Entrypoints/Storefront.php', 'src/Entrypoints/Storefront/Layout.php',
            'src/Entrypoints/Storefront/CatalogPages.php', 'src/Entrypoints/Storefront/CheckoutPages.php',
        ],
    ];
    $source = (string)file_get_contents($root . '/' . $entrypoint);
    foreach ($implementations[$entrypoint] ?? [] as $implementation) {
        $source .= "\n" . (string)file_get_contents($root . '/' . $implementation);
    }
    return $source;
}

$tests = 0;
$passed = 0;
$failed = 0;
$errors = [];

function assert_true(bool $condition, string $message): void {
    global $tests, $passed, $failed, $errors;
    $tests++;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$message}\n";
        return;
    }
    suite_record_failure($message);
}

function assert_equals($expected, $actual, string $message): void {
    global $tests, $passed, $failed, $errors;
    $tests++;
    if ($expected === $actual) {
        $passed++;
        echo "  [PASS] {$message}\n";
        return;
    }
    suite_record_failure("{$message} (expected: " . var_export($expected, true) . ', got: ' . var_export($actual, true) . ')');
}

// Live progress: stdout stays buffered until the summary (scenarios send headers and start sessions), so every failure
// and one line per finished test file also go straight to STDERR — a failure shows minutes into a run, not at its end.
// --stop-on-fail ends the run at the first failure (exit 1; its fixtures, temp files and database stay for inspection).
define('TEST_STOP_ON_FAIL', in_array('--stop-on-fail', $_SERVER['argv'] ?? [], true));
$suiteProgressStream = STDERR;

function suite_progress_write(string $line): void {
    global $suiteProgressStream;
    fwrite($suiteProgressStream, '[progress ' . gmdate('H:i:s') . '] ' . $line . "\n");
}

function suite_record_failure(string $detail): void {
    global $tests, $failed, $errors;
    $failed++;
    $errors[] = $detail;
    echo "  [FAIL] {$detail}\n";
    suite_progress_write("FAILED #{$failed} (assertion {$tests}): {$detail}");
    if (!TEST_STOP_ON_FAIL) return;
    while (ob_get_level() > 0) ob_end_flush();
    fwrite(STDERR, "\nTEST SUITE STOPPED at the first failure (--stop-on-fail): {$detail}\n");
    define('TEST_SUITE_COMPLETED', true); // reported above; the runner's shutdown check would call it an abort
    exit(1);
}

/**
 * R52 (idea 25): true on Linux when this process has $dbPath open (an SQLite connection) but holds no POSIX lock on it.
 * A WAL connection keeps a shared lock on the database file while it is open; closing any other descriptor of the same
 * file in this process (PHP's copy(), fopen()/fclose()) releases it. A child process closing the database then gets
 * the exclusive lock, takes itself for the last connection and deletes the -wal: the suite writes on into the unlinked
 * file and later children no longer see its rows (was: wal_checkpoint workarounds before such children).
 */
function suite_sqlite_lock_lost(string $dbPath): bool {
    if (PHP_OS_FAMILY !== 'Linux' || !is_dir('/proc/self/fd') || !is_dir('/proc/self/fdinfo')) return false;
    $real = realpath($dbPath);
    if ($real === false) return false;
    // R63 (review round 28, finding 12): the "lock:" lines of /proc/self/fdinfo/<fd> are this process's locks set through
    // that descriptor (was: /proc/locks, whose PID column is that of the namespace /proc was mounted in and which a busy
    // machine can change between reads: "closed a descriptor" was reported with the lock in place).
    $open = false;
    foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
        if (@readlink($fd) !== $real) continue;
        $info = @file_get_contents('/proc/self/fdinfo/' . basename($fd));
        if (!is_string($info)) return false;
        if (preg_match('/^lock:\s/m', $info) === 1) return false;
        $open = true;
    }
    return $open;
}

/** One STDERR line per finished scenario/regression file: where the run is, how many assertions ran and failed. */
function suite_progress(string $phase, int $index, int $count, string $file): void {
    global $tests, $failed, $testDbPath;
    static $lockLost = false;
    if (!$lockLost && is_string($testDbPath ?? null) && suite_sqlite_lock_lost($testDbPath)) {
        $lockLost = true;
        assert_true(false, 'Suite database: ' . basename($file) . ' closed a descriptor of the suite database outside SQLite (copy(), fopen(), '
            . 'file_get_contents() ...), which drops the SQLite locks of this process; the next child process to close the database then '
            . 'deletes its -wal under the suite. Copy it with VACUUM INTO or read it through PDO.');
    }
    $minutes = (microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) / 60;
    suite_progress_write(sprintf('%s %d/%d %s done: %d assertions, %d failed, %.1f min', $phase, $index, $count, basename($file), $tests, $failed, $minutes));
}

/**
 * --tier=critical: the everyday check. All thematic scenarios run as in the full suite, then only the *Regression.php
 * files listed in cli/tests/critical-tier.txt (one per line, # comments; in the suite's usual order), and none of the
 * updater/theme extras. The full suite runs before a release and for changes to the database layer, migrations, the
 * updater or the installer (CONTRIBUTING.md). Returns null without --tier; an unknown tier or a missing file is an error.
 */
function suite_tier_regressions(): ?array {
    static $files = false;
    if ($files !== false) return $files;
    $tier = getopt('', ['tier:'])['tier'] ?? null;
    if ($tier === null) return $files = null;
    if ($tier !== 'critical') throw new InvalidArgumentException('Unknown --tier=' . (is_string($tier) ? $tier : '?') . ' (known: critical)');
    $lines = file(__DIR__ . '/critical-tier.txt', FILE_IGNORE_NEW_LINES) ?: [];
    $listed = array_values(array_filter(array_map(static fn(string $line): string => trim(explode('#', $line, 2)[0]), $lines), 'strlen'));
    foreach ($listed as $file) {
        if (basename($file) !== $file || !str_ends_with($file, 'Regression.php') || !is_file(__DIR__ . '/scenarios/' . $file)) {
            throw new InvalidArgumentException('cli/tests/critical-tier.txt lists no regression file: ' . $file);
        }
    }
    return $files = array_values(array_unique($listed));
}

function assert_greater(int $actual, int $than, string $message): void {
    assert_true($actual > $than, "{$message} ({$actual} > {$than})");
}

function fail_on_php_error(int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
}

function expect_php_error(int $severity, string $message, callable $callback): bool {
    $captured = false;
    set_error_handler(static function (int $actualSeverity, string $actualMessage, string $file, int $line) use ($severity, $message, &$captured): bool {
        if ($actualSeverity === $severity && str_contains($actualMessage, $message)) {
            $captured = true;
            return true;
        }
        throw new ErrorException($actualMessage, 0, $actualSeverity, $file, $line);
    });
    try {
        $callback();
    } finally {
        restore_error_handler();
    }
    return $captured;
}

function with_expected_structured_log(string $event, callable $callback): mixed {
    $path = test_fixture_path('expected-log') . '.jsonl';
    @unlink($path);
    $config = new ReflectionProperty(Logger::class, 'config');
    $previous = $config->getValue();
    $config->setValue(null, ['structured_log_file' => $path]);
    try {
        $result = $callback();
    } finally {
        $config->setValue(null, $previous);
    }
    $log = is_file($path) ? (string)file_get_contents($path) : '';
    @unlink($path);
    if (!str_contains($log, '"event":"' . $event . '"')) {
        throw new RuntimeException("Expected structured log event was not emitted: {$event}");
    }
    return $result;
}

function with_expected_error_log(string $message, callable $callback): mixed {
    $path = test_fixture_path('expected-error') . '.log';
    @unlink($path);
    $previous = (string)ini_get('error_log');
    ini_set('error_log', $path);
    try {
        $result = $callback();
    } finally {
        ini_set('error_log', $previous);
    }
    $log = is_file($path) ? (string)file_get_contents($path) : '';
    @unlink($path);
    if (!str_contains($log, $message)) {
        throw new RuntimeException("Expected error log was not emitted: {$message}");
    }
    return $result;
}

function test_fixture_path(string $name): string {
    return sys_get_temp_dir() . '/barebones-' . $name . '-' . getmypid() . '-' . bin2hex(random_bytes(4));
}

/** Minimal migrated shop for a regression run without any preceding scenario. */
function test_commerce_fixture(): PDO {
    $db = new ShopPDO('sqlite:' . TEST_DATA_DIR . '/private/db/shop.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    Db::init($db, 'sqlite');
    (new Migrator($db, dirname(TEST_CLI_DIR) . '/migrations', test_fixture_path('commerce-migrate') . '.lock'))->apply();
    $db->exec("INSERT INTO categories (id, store_id, slug, name, path, depth) VALUES (1, 'default', 'regression', 'Regression', 'regression', 0)");
    $db->exec("INSERT INTO products (id, store_id, category_id, sku, slug, name, price, stock, status, weight_g) VALUES (1, 'default', 1, 'REGRESSION-PRODUCT', 'regression-product', 'Regression product', 1230, 100, 'active', 500)");
    $db->exec("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, reserved) SELECT 'default', id, 'REGRESSION-PRODUCT', 100, 0 FROM warehouses WHERE store_id = 'default' AND is_default = 1 ORDER BY id LIMIT 1");
    $stores = Bootstrap::stores();
    $stores['stores']['default']['legal']['iban'] = 'SK31 1200 0000 1987 4263 7541';
    (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
    Bootstrap::initStoreContext('/', '', 'default');
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    Security::sessionStart();
    return $db;
}

/**
 * A mail provider that delivers, for tests that need mail to count as sent: R26 reports mail the log provider only
 * wrote down as not sent (MailService::logged()). It captures like LogMail (LogMail::captured()) under its own id.
 */
function capture_mail(array $cfg = []): LogMail {
    return new class($cfg) extends LogMail {
        public function adapterId(): string { return 'capture'; }
    };
}

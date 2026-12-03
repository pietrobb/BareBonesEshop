<?php

// R68 (review round 27): the staging copy (R64/R66) still shared live's alerts and Packeta directory, and the live shop
// trusted the copy's own files: it deleted the paths the copy's marker and config.php named (live's database and
// backups), ran the copy's config.php and cli/staging-erasures.php with its own rights and environment, and stopped
// maintaining a copy once a request in the admin failed. Plus the lows: no lock, successful Basic logins counted as
// failures, the page gated per store, the password hash in a completed job, the nginx include, local secrets copied,
// the MySQL dump not counted, ShippingService's getenv() and the --maintain cron advice.
echo "\n--- R68 staging copy: isolated from live, maintained by live's own record ---\n";
$pdo ??= test_commerce_fixture();
$r68sRoot = dirname(TEST_CLI_DIR);
$r68sFail = static fn(string $case, Throwable $e) => assert_true(false, 'R68 staging ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r68sExample = (array)(require $r68sRoot . '/config.example.php');
$r68sBase = test_fixture_path('r68-staging');
$r68sLive = $r68sBase . '/www/shop';
$r68sLivePrivate = $r68sBase . '/shop-private';
$r68sTarget = $r68sLive . '/test';
$r68sPrivate = $r68sBase . '/shop-private-staging';
$r68sHas = static fn(string $class, string $method): bool => method_exists($class, $method);
// Guards so that, run on the code before R68, each check fails on what it checks (not on a missing class).
$r68sReg = class_exists('StagingRegistry');
$r68sReadCfg = static fn(string $file): ?array => class_exists('StagingRegistry') ? StagingRegistry::configData($file) : (is_file($file) ? (array)(require $file) : null);
$r68sRegDir = static fn(string $private): string => class_exists('StagingRegistry') ? StagingRegistry::dir($private) : $private . '/staging-copies';
$r68sEnvSaved = [];
$r68sSetEnv = static function (array $vars) use (&$r68sEnvSaved): void {
    foreach ($vars as $name => $value) {
        if (!array_key_exists($name, $r68sEnvSaved)) $r68sEnvSaved[$name] = getenv($name);
        putenv($value === null ? $name : "{$name}={$value}");
    }
};
foreach ([$r68sLive . '/src', $r68sLive . '/cli', $r68sLive . '/vendor/bbf', $r68sLivePrivate . '/db', $r68sLivePrivate . '/backups', $r68sLivePrivate . '/secrets', $r68sBase . '/live-backups'] as $r68sDir) @mkdir($r68sDir, 0777, true);
$r68sLiveRan = $r68sBase . '/live-script-ran.json';
foreach (['index.php' => '<?php // shop', 'src/Shop.php' => '<?php', '.barebones-version.json' => '{"version":"2.9.0"}', 'stores.json' => '{"stores":{}}', 'vendor/bbf/README.md' => '# BBF',
    // The live shop's own erasure step (a stand-in): records how it was started.
    'cli/staging-erasures.php' => '<?php file_put_contents(' . var_export($r68sLiveRan, true) . ', json_encode(["argv" => $argv, "env" => array_keys(getenv()), "in" => json_decode((string)stream_get_contents(STDIN), true)]));'
        . ' echo json_encode(["customers" => 1, "guests" => 0, "skipped" => 0]), "\n";',
    // Local secrets and tools a shop may keep in its root: not the shop's own files.
    'auth.json' => '{"token":"LIVE"}', 'api_keys.php' => '<?php return ["LIVE"];', 'keys.php' => '<?php', 'local-config.php' => '<?php', 'settings.local.php' => '<?php',
    'oauth-token.json' => '{"LIVE":1}', 'adminer.php' => '<?php // adminer', 'robots.txt' => "User-agent: *\n"] as $r68sFile => $r68sContent) {
    file_put_contents($r68sLive . '/' . $r68sFile, $r68sContent);
}
copy($r68sRoot . '/config.example.php', $r68sLive . '/config.example.php');
file_put_contents($r68sLivePrivate . '/backups/live-backup.sql', 'LIVE BACKUP');
file_put_contents($r68sLivePrivate . '/secrets/gdpr_salt', 'LIVE-SALT');
// Live's Alerts & integrations: Telegram chat and token, recipients, Packeta key (encrypted with admin_identity_key).
file_put_contents($r68sLivePrivate . '/' . OperationsSettings::FILE, json_encode(['telegram_chat_id' => '-1001234567890', 'telegram_bot_token' => 'v1:LIVE-ENCRYPTED',
    'recipients' => ['boss@live.example'], 'alerts_enabled' => true, 'packeta_api_key' => 'v1:LIVE-ENCRYPTED']));
$r68sLiveDb = new PDO('sqlite:' . $r68sLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r68sLiveDb->exec('CREATE TABLE gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
$r68sLiveDb->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT)');
$r68sLiveDb->exec("INSERT INTO orders (order_number) VALUES ('R68-LIVE-1')");
$r68sLiveDb->exec("INSERT INTO gdpr_events (action, customer_id, store_id) VALUES ('erase', 5, 'default')");
$r68sLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r68sLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r68sLivePrivate,
    'app_url' => 'https://shop.example', 'jobs_dir' => $r68sLivePrivate . '/jobs', 'backup_storage_dir' => $r68sBase . '/live-backups',
    'gdpr_salt_file' => $r68sLivePrivate . '/secrets/gdpr_salt', 'admin_identity_key' => str_repeat('ab', 32)];
$r68sOpts = ['target' => $r68sTarget, 'url' => 'https://shop.example/test', 'password' => 'staging-password-1'];
$r68sPlanError = static function (array $opts, array $live = []) use ($r68sLive, $r68sLiveCfg, $r68sExample, $r68sOpts): string {
    try {
        StagingClone::plan($r68sLive, array_replace($r68sLiveCfg, $live), $r68sExample, array_replace($r68sOpts, $opts));
        return 'accepted';
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
$r68sLines = [];
$r68sSetEnv(['SHIP_PACKETA_POINTS_DIR' => $r68sBase . '/live-packeta-points', 'PAY_R68_SECRET' => 'LIVE', 'BBE_ADMIN_IDENTITY_KEY' => null]);
try {
    StagingClone::run(StagingClone::plan($r68sLive, $r68sLiveCfg, $r68sExample, $r68sOpts), static function (string $line) use (&$r68sLines): void { $r68sLines[] = $line; });
} catch (Throwable $e) {
    $r68sFail('clone', $e);
}

// H1: live's alerts, recipients and Packeta key; live's Packeta points directory.
try {
    assert_true(!file_exists($r68sPrivate . '/' . OperationsSettings::FILE) && is_file($r68sPrivate . '/secrets/gdpr_salt') && is_file($r68sPrivate . '/db/shop.sqlite'),
        "R68 H1: live's operations.json (Telegram chat and token, alert recipients, Packeta key) is not copied: the copy starts without one");
    assert_equals([], OperationsSettings::incidentAlerts(['private_runtime_dir' => $r68sPrivate] + $r68sLiveCfg), "R68 H1: the copy's alerts go nowhere of live's");
    Env::resetForTesting(true);
    $r68sPacketa = new PacketaShipping(['private_cache_dir' => $r68sPrivate . '/cache']);
    $r68sPointsDir = (string)(new ReflectionProperty($r68sPacketa, 'pointsDir'))->getValue($r68sPacketa);
    assert_equals([false, $r68sPrivate . '/cache/packeta'], [Env::get('SHIP_PACKETA_POINTS_DIR'), $r68sPointsDir],
        "R68 H1: on a staging copy SHIP_PACKETA_POINTS_DIR (live's directory) reads as unset: its branch-*.json and carriers-home.json go to its own private cache");
    Env::resetForTesting(false);
    assert_equals($r68sBase . '/live-packeta-points', Env::get('SHIP_PACKETA_POINTS_DIR'), 'R68 H1: live keeps its points directory');
} catch (Throwable $e) {
    $r68sFail('H1', $e);
} finally {
    Env::resetForTesting();
}

// Lows: the root files copied are the shop's own; the cron advice.
try {
    $r68sEntries = StagingClone::liveCodeEntries($r68sLive, $r68sTarget);
    sort($r68sEntries);
    assert_equals(['.barebones-version.json', 'cli', 'config.example.php', 'index.php', 'src', 'stores.json', 'vendor'], $r68sEntries,
        'R68 low: of the root\'s scripts and data only the shop\'s own are copied (not auth.json, api_keys.php, keys.php, local-config.php, settings.local.php, oauth-token.json, adminer.php, robots.txt)');
    $r68sTracked = [];
    if (is_dir($r68sRoot . '/.git') || is_file($r68sRoot . '/.git')) exec('git -C ' . escapeshellarg($r68sRoot) . ' ls-files 2>/dev/null', $r68sTracked);
    $r68sShipped = array_filter($r68sTracked, static fn(string $f): bool => !str_contains($f, '/') && preg_match('/\.(?:php|json|txt)$/D', $f) === 1 && !str_starts_with($f, 'package'));
    assert_equals([], array_values(array_diff($r68sShipped, defined('StagingClone::SHIPPED_ROOT_FILES') ? (array)constant('StagingClone::SHIPPED_ROOT_FILES') : [])),
        'R68 low: every script and data file the shop ships in its root is copied (git ls-files)');
    $r68sLog = implode("\n", $r68sLines);
    assert_true(str_contains($r68sLog, 'daily cleanup job') && !str_contains($r68sLog, '--maintain --target='),
        "R68 L9: the clone says the live shop's worker maintains the copy (was: add --maintain --target to cron, though the cleanup job did it)\n{$r68sLog}");
    $r68sDiskPlan = ['root' => $r68sLive, 'target' => $r68sTarget, 'private' => $r68sPrivate, 'live_private' => $r68sLivePrivate, 'driver' => 'mysql', 'live_uploads' => ''];
    $r68sGb = static fn(string $dir): float => 1.0 * 1073741824;
    assert_equals([null, true], [StagingClone::spaceRefusal($r68sDiskPlan, $r68sGb), str_contains((string)StagingClone::spaceRefusal($r68sDiskPlan, $r68sGb, 3 * 1073741824), 'Not enough free disk space')],
        'R68 low: the disk check counts the MySQL dump (live\'s database size) too');
    assert_true(preg_match('/getenv\(/', (string)file_get_contents($r68sRoot . '/src/ShippingService.php')) === 0,
        "R68 low: ShippingService reads the carrier webhook secret through Env::get() (a staging copy reads live's as unset)");
} catch (Throwable $e) {
    $r68sFail('lows (files)', $e);
}

// M1: live deletes only the paths it recorded, and never one of its own.
try {
    $r68sRecord = $r68sReg ? StagingRegistry::find($r68sLivePrivate, $r68sTarget) : null;
    assert_true(is_array($r68sRecord) && $r68sRecord['private'] === $r68sPrivate && $r68sRecord['db_sqlite_path'] === $r68sPrivate . '/db/shop.sqlite'
        && is_file(StagingRegistry::configFile($r68sLivePrivate, $r68sTarget)) && !is_dir($r68sPrivate . '/' . StagingRegistry::DIR),
        "R68 M1: the live shop records the copy's paths in its own private directory (staging-copies/, never copied) " . json_encode($r68sRecord));
    // What the staging site's account can do to its own tree (review repro purge.php): its marker and config name live's paths.
    $r68sMarker = (array)StagingClone::marker($r68sTarget);
    file_put_contents($r68sTarget . '/' . StagingClone::MARKER, json_encode(['private' => $r68sLivePrivate] + $r68sMarker));
    $r68sCopyCfg = (array)$r68sReadCfg($r68sTarget . '/config.php');
    $r68sCopyCfg['private_runtime_dir'] = $r68sLivePrivate;
    $r68sCopyCfg['db_sqlite_path'] = $r68sLivePrivate . '/db/shop.sqlite';
    $r68sCopyCfg['staging']['expires_at'] = '2000-01-01T00:00:00+00:00';
    file_put_contents($r68sTarget . '/config.php', '<?php return ' . var_export($r68sCopyCfg, true) . ';');
    $r68sPurged = '';
    try {
        $r68sPurged = implode("\n", StagingClone::maintain($r68sLive, $r68sTarget, $r68sLiveCfg, $r68sLiveDb, static fn(array $e): array => throw new RuntimeException('not expected')));
    } catch (Throwable $e) {
        $r68sPurged = get_class($e) . ': ' . $e->getMessage();
    }
    assert_true(is_file($r68sLivePrivate . '/db/shop.sqlite') && is_file($r68sLivePrivate . '/backups/live-backup.sql') && !file_exists($r68sPrivate . '/db/shop.sqlite')
        && str_contains($r68sPurged, 'expired'),
        "R68 M1: a copy that names live's private directory and database has only its own database deleted, at the path live recorded (was: live's shop.sqlite and backups/)\n{$r68sPurged}");
    $r68sForged = ['target' => $r68sTarget, 'private' => $r68sLivePrivate, 'driver' => 'sqlite', 'db_sqlite_path' => $r68sLivePrivate . '/db/shop.sqlite'];
    @mkdir($r68sBase . '/linked-private', 0777, true);
    @symlink($r68sLivePrivate . '/db', $r68sBase . '/linked-private/db');
    assert_true($r68sHas('StagingClone', 'purgeRefusal') && StagingClone::purgeRefusal($r68sLive, $r68sForged, $r68sLiveCfg) !== null
        && StagingClone::purgeRefusal($r68sLive, ['private' => $r68sBase] + $r68sForged, $r68sLiveCfg) !== null
        && StagingClone::purgeRefusal($r68sLive, ['private' => $r68sBase . '/live-backups', 'db_sqlite_path' => $r68sBase . '/live-backups/x.sqlite'] + $r68sForged, $r68sLiveCfg) !== null
        && StagingClone::purgeRefusal($r68sLive, ['private' => $r68sBase . '/linked-private', 'db_sqlite_path' => $r68sBase . '/linked-private/db/shop.sqlite'] + $r68sForged, $r68sLiveCfg) !== null
        && StagingClone::purgeRefusal($r68sLive, ['private' => $r68sPrivate, 'db_sqlite_path' => $r68sPrivate . '/db/shop.sqlite'] + $r68sForged, $r68sLiveCfg) === null,
        "R68 M1: a path equal to, holding or inside live's root, private directory, database or backups is never deleted; the copy's own is");
    assert_true(str_contains($r68sPlanError(['target' => $r68sBase . '/www/other', 'private_dir' => $r68sBase . '/live-backups']), 'overlaps'),
        "R68 M1: a staging private directory on live's backup directory (outside its private directory) is refused");
} catch (Throwable $e) {
    $r68sFail('M1', $e);
}

// M2: the copy's config.php and cli/staging-erasures.php never run with live's rights.
try {
    $r68sRan = $r68sBase . '/ran-by-live.txt';
    $r68sEvilCfg = $r68sCopyCfg;
    $r68sEvilCfg['private_runtime_dir'] = $r68sPrivate;
    $r68sEvilCfg['staging']['expires_at'] = gmdate('c', time() + 86400);
    $r68sEvilConfig = '<?php file_put_contents(' . var_export($r68sRan, true) . ', "config ran"); return ' . var_export($r68sEvilCfg, true) . ';';
    $r68sEvilScript = '<?php file_put_contents(' . var_export($r68sRan, true) . ', json_encode(getenv())); echo json_encode(["customers" => 0, "guests" => 0, "skipped" => 0]), "\n";';
    file_put_contents($r68sTarget . '/config.php', $r68sEvilConfig);
    file_put_contents($r68sTarget . '/' . StagingClone::MARKER, json_encode($r68sMarker));
    // A refresh reads what it keeps (password, test credentials) from the copy's config.
    $r68sRefresh = $r68sPlanError(['refresh' => true, 'password' => '']);
    $r68sRefreshed = $r68sRefresh === 'accepted';
    // A copy made before R68 holds live's operations.json: the refresh takes it out.
    @copy($r68sLivePrivate . '/' . OperationsSettings::FILE, $r68sPrivate . '/' . OperationsSettings::FILE);
    if ($r68sRefreshed) StagingClone::run(StagingClone::plan($r68sLive, $r68sLiveCfg, $r68sExample, ['refresh' => true, 'password' => ''] + $r68sOpts), static function (string $line): void {});
    assert_true($r68sRefreshed && !file_exists($r68sPrivate . '/' . OperationsSettings::FILE), "R68 H1: a refresh removes the live operations.json an older clone copied");
    // Then the staging site changes its config.php and cli/staging-erasures.php; live has an erasure to hand over.
    file_put_contents($r68sTarget . '/config.php', $r68sEvilConfig);
    @mkdir($r68sTarget . '/cli', 0777, true);
    file_put_contents($r68sTarget . '/cli/staging-erasures.php', $r68sEvilScript);
    // (Before R68 the step above deleted live's database: start this check on a fresh one.)
    $r68sLiveDb = new PDO('sqlite:' . $r68sLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r68sLiveDb->exec('CREATE TABLE IF NOT EXISTS gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
    $r68sLiveDb->exec("INSERT INTO gdpr_events (action, customer_id, store_id) VALUES ('erase', 7, 'default')");
    $r68sMaintained = '';
    try {
        $r68sMaintained = implode("\n", StagingClone::maintain($r68sLive, $r68sTarget, $r68sLiveCfg, $r68sLiveDb));
    } catch (Throwable $e) {
        $r68sMaintained = $e->getMessage();
    }
    assert_true(!file_exists($r68sRan), "R68 M2: live neither requires the copy's config.php nor runs its cli/staging-erasures.php (they ran with live's uid and environment)\n"
        . "refresh: {$r68sRefresh}\nmaintain: {$r68sMaintained}" . (file_exists($r68sRan) ? "\nran: " . substr((string)file_get_contents($r68sRan), 0, 300) : ''));
    assert_equals('accepted', $r68sRefresh, "R68 M2: a refresh still plans (the copy's config read as data only)");
    $r68sLiveRun = is_file($r68sLiveRan) ? (array)json_decode((string)file_get_contents($r68sLiveRan), true) : [];
    assert_true(str_contains($r68sMaintained, '1 accounts') && str_starts_with((string)($r68sLiveRun['argv'][1] ?? ''), '--config=' . $r68sRegDir($r68sLivePrivate) . '/')
        && array_filter((array)($r68sLiveRun['env'] ?? ['none']), static fn(string $n): bool => preg_match('/^(?:PAY_|BBE_|SHIP_|BBE_SUITE)/', $n) === 1) === []
        && array_column((array)($r68sLiveRun['in'] ?? []), 'customer_id') === [7],
        "R68 M2: live's own erasure step gets live's erasures, the copy's recorded config and an environment without live's variables\n{$r68sMaintained}\n" . json_encode($r68sLiveRun));
} catch (Throwable $e) {
    $r68sFail('M2', $e);
}
try {
    if (!$r68sReg || !$r68sHas('StagingClone', 'erasureCommand')) throw new RuntimeException('no StagingRegistry::configData() / StagingClone::erasureCommand()');
    $r68sData = StagingRegistry::configData($r68sTarget . '/config.php');
    file_put_contents($r68sBase . '/plain-config.php', '<?php return ' . var_export($r68sEvilCfg + ['r68_list' => [1, -2, 3.5, 'it\'s', null, true]], true) . ';');
    assert_equals([null, $r68sEvilCfg + ['r68_list' => [1, -2, 3.5, 'it\'s', null, true]]], [$r68sData, StagingRegistry::configData($r68sBase . '/plain-config.php')],
        'R68 M2: a config.php is read as data only when it is a plain literal (one that runs code is not data)');
    $r68sSetEnv(['PAY_R68_SECRET' => 'LIVE', 'BBE_ADMIN_IDENTITY_KEY' => str_repeat('cd', 32)]);
    [$r68sCommand, $r68sEnv] = StagingClone::erasureCommand($r68sRoot, StagingRegistry::configFile($r68sLivePrivate, $r68sTarget));
    assert_true($r68sCommand[1] === $r68sRoot . '/cli/staging-erasures.php' && str_starts_with($r68sCommand[2], '--config=' . StagingRegistry::dir($r68sLivePrivate) . '/')
        && array_filter(array_keys($r68sEnv), static fn(string $n): bool => preg_match('/^(?:PAY_|BBE_|SMTP_|SHIP_)/', $n) === 1) === [] && isset($r68sEnv['PATH']),
        "R68 M2: live's erasures run live's own cli/staging-erasures.php with the copy's recorded config and without live's environment " . json_encode([$r68sCommand, array_keys($r68sEnv)]));
} catch (Throwable $e) {
    $r68sFail('M2', $e);
}

// M2 end to end: live's own script erases on the copy's database (a copy of the suite's), through the recorded config.
if ((Security::config()['db_driver'] ?? '') !== 'sqlite' || PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
    print "  [SKIP] R68 M2 end to end (SQLite on POSIX)\n";
} elseif (!$r68sReg) {
    assert_true(false, "R68 M2: an account erased on live is erased on the copy by live's own script (no StagingRegistry: the live shop records no copy)");
} else {
    $r68sSuite = Security::config();
    $r68sSuitePrivate = rtrim((string)$r68sSuite['private_runtime_dir'], '/');
    $r68sAppTarget = $r68sBase . '/app-staging';
    $r68sEvents = [];
    try {
        GdprService::salt();
        $r68sAppPlan = StagingClone::plan($r68sRoot, $r68sSuite, $r68sExample, ['target' => $r68sAppTarget, 'url' => 'http://127.0.0.1:9/r68',
            'private_dir' => $r68sBase . '/app-staging-private', 'password' => 'staging-password-1']);
        $r68sAppDb = (string)$r68sAppPlan['config']['db_sqlite_path'];
        @mkdir(dirname($r68sAppDb), 0700, true);
        @mkdir($r68sAppPlan['private'] . '/secrets', 0700, true);
        copy((string)$r68sSuite['gdpr_salt_file'], $r68sAppPlan['private'] . '/secrets/gdpr_salt');
        $pdo->exec('VACUUM INTO ' . $pdo->quote($r68sAppDb));
        @mkdir($r68sAppTarget . '/cli', 0777, true);
        file_put_contents($r68sAppTarget . '/cli/staging-erasures.php', '<?php file_put_contents(' . var_export($r68sRan, true) . ', "copy script ran"); exit(1);');
        StagingRegistry::save($r68sSuitePrivate, ['target' => $r68sAppTarget, 'private' => $r68sAppPlan['private'], 'url' => $r68sAppPlan['url'], 'driver' => 'sqlite',
            'db_sqlite_path' => $r68sAppDb, 'mysql_database' => '', 'cloned_at' => gmdate('c'), 'expires_at' => gmdate('c', time() + 86400),
            'erasures_after_id' => StagingErasures::lastId($pdo), 'password_hash' => '', 'nginx_prefix' => '/r68'], $r68sAppPlan['config']);
        $r68sCopy = new PDO('sqlite:' . $r68sAppDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r68sCopy->prepare("INSERT INTO customers (email, password_hash, name, store_id) VALUES ('r68-erased@example.test', 'x', 'R68 Erased', 'default')")->execute();
        $r68sCustomer = (int)$r68sCopy->lastInsertId();
        $r68sCopy = null;
        $pdo->prepare("INSERT INTO gdpr_events (action, customer_id, email_hash, actor, store_id) VALUES ('erase', ?, NULL, 'r68-test', 'default')")->execute([$r68sCustomer]);
        $r68sEvents[] = (int)$pdo->lastInsertId();
        $r68sApplied = implode("\n", StagingClone::maintain($r68sRoot, $r68sAppTarget, $r68sSuite, $pdo));
        $r68sCopy = new PDO('sqlite:' . $r68sAppDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r68sStatus = $r68sCopy->query('SELECT status FROM customers WHERE id = ' . $r68sCustomer)->fetchColumn();
        $r68sCopy = null;
        assert_true($r68sStatus === 'anonymized' && str_contains($r68sApplied, '1 accounts') && !file_exists($r68sRan)
            && (int)$pdo->query("SELECT COUNT(*) FROM gdpr_events WHERE actor = 'live-erasure'")->fetchColumn() === 0,
            "R68 M2: an account erased on live is erased on the copy by live's own script, in the copy's database only ({$r68sStatus})\n{$r68sApplied}");
    } catch (Throwable $e) {
        $r68sFail('M2 end to end', $e);
    } finally {
        if ($r68sEvents !== []) $pdo->exec('DELETE FROM gdpr_events WHERE id IN (' . implode(',', $r68sEvents) . ')');
        foreach (glob(StagingRegistry::dir($r68sSuitePrivate) . '/' . StagingRegistry::id($r68sAppTarget) . '.*') ?: [] as $r68sFile) @unlink($r68sFile);
    }
}

// M3 and L3: every recorded copy is maintained; one request at a time; one clone or maintenance at a time.
$r68sData = $r68sBase . '/ops-data';
@mkdir($r68sData, 0750, true);
DataOverrides::setDirForTesting($r68sData);
$r68sJobs = [];
$r68sPendingBefore = JobQueue::pendingFileNames() ?? [];
try {
    // The admin's last request failed (or its job was killed): the copy is maintained all the same.
    OperationsSettings::save(['staging' => ['target' => $r68sTarget, 'status' => 'failed', 'error' => 'killed']]);
    $r68sSecond = $r68sLive . '/test2';
    StagingClone::run(StagingClone::plan($r68sLive, $r68sLiveCfg, $r68sExample, ['target' => $r68sSecond, 'url' => 'https://shop.example/test2'] + $r68sOpts), static function (string $line): void {});
    $r68sProbed = [];
    $r68sMaintainedAll = OperationsTasks::maintainStaging($r68sLiveCfg, $r68sLive, $r68sLiveDb, static function (string $url) use (&$r68sProbed): int {
        $r68sProbed[] = $url;
        return 403;
    });
    $r68sTargets = $r68sReg ? array_column(StagingRegistry::all($r68sLivePrivate), 'target') : [];
    assert_true(in_array($r68sTarget, $r68sTargets, true) && in_array($r68sSecond, $r68sTargets, true)
        && count(array_filter($r68sMaintainedAll, static fn(string $l): bool => str_starts_with($l, $r68sSecond . ':'))) === 1,
        "R68 M3: a copy whose request failed, and one left behind by a new target, stay recorded and are maintained daily (was: only the last request's, only when 'done')\n"
        . implode("\n", $r68sMaintainedAll));
} catch (Throwable $e) {
    $r68sFail('M3', $e);
}
try {
    if (!$r68sReg || !$r68sHas('StagingClone', 'exposureProbe')) throw new RuntimeException('no StagingClone::exposureProbe()');
    // The probe: a request for the copy's vendor/ refused clears the nginx warning; an open one keeps it.
    $r68sSecondRecord = (array)StagingRegistry::find($r68sLivePrivate, $r68sSecond);
    $r68sExposed = StagingClone::exposureProbe(['target' => $r68sRoot] + $r68sSecondRecord, static fn(string $url): int => 200);
    assert_true(($r68sSecondRecord['exposed'] ?? null) === false && $r68sExposed === true && in_array('https://shop.example/test2/vendor/bbf/README.md', $r68sProbed, true)
        && StagingClone::warnings($r68sLiveCfg, true) === [],
        'R68 nginx: the daily maintenance asks for the copy\'s vendor/: refused, no warning ' . json_encode([$r68sProbed, $r68sSecondRecord['exposed'] ?? 'unset']));
    StagingRegistry::save($r68sLivePrivate, ['exposed' => null] + $r68sSecondRecord);
    $r68sWarned = array_column(StagingClone::warnings($r68sLiveCfg, true), 'name');
    $r68sIntegrations = (string)file_get_contents($r68sRoot . '/src/Entrypoints/Admin/Integrations.php');
    assert_true(in_array('staging_exposed', $r68sWarned, true) && array_column(StagingClone::warnings($r68sLiveCfg, false), 'name') === []
        && str_contains((string)file_get_contents($r68sRoot . '/src/Setup.php'), 'StagingClone::warnings($config, true)')
        && str_contains($r68sIntegrations, "StagingClone::warnings(\$config, stripos((string)(\$_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== false)"),
        "R68 nginx: until a request for the copy's vendor/ is refused, the doctor and the admin page on nginx warn about the include");
} catch (Throwable $e) {
    $r68sFail('nginx', $e);
}
try {
    // A request stuck "queued" after its job is gone reads as failed (it stayed queued for good).
    OperationsSettings::save(['staging' => ['target' => $r68sTarget, 'status' => 'queued', 'queued_at' => gmdate('c'), 'store_id' => StoreContext::current()->id()]]);
    $r68sStale = $r68sHas('OperationsTasks', 'stagingState') ? (string)(OperationsTasks::stagingState()['status'] ?? '') : 'no stagingState()';
    assert_equals('failed', $r68sStale, 'R68 M3: a staging request whose job is gone (the web worker\'s time limit) is shown as failed, not queued for good');

    // L3 + L6: the second request while one is queued is refused; the job carries no password hash.
    $r68sForm = ['staging_target' => $r68sLive . '/test3', 'staging_url' => 'https://shop.example/test3', 'staging_password' => 'r68-staging-pass', 'staging_retention_days' => '7'];
    $r68sFirst = OperationsTasks::queueStaging($r68sForm, $r68sLiveCfg, $r68sLive);
    $r68sAgain = OperationsTasks::queueStaging($r68sForm, $r68sLiveCfg, $r68sLive);
    $r68sJobs = array_values(array_diff(JobQueue::pendingFileNames() ?? [], $r68sPendingBefore));
    $r68sPayloads = array_column(array_column(JobQueue::fileJobs(static fn(array $job): bool => ($job['type'] ?? '') === OperationsTasks::STAGING_JOB
        && str_ends_with((string)($job['payload']['target'] ?? ''), '/test3')), 'job'), 'payload');
    assert_true($r68sFirst === null && is_string($r68sAgain) && str_starts_with($r68sAgain, strtok(I18n::t('admin.staging.msg.busy_queued'), '{')) && count($r68sPayloads) === 1
        && !str_contains((string)json_encode($r68sPayloads), '$2y$') && !isset($r68sPayloads[0]['password_hash']),
        "R68 L3/L6: a second staging request while one is queued is refused, and the queued job holds no password hash " . json_encode([$r68sFirst, $r68sAgain, $r68sPayloads]));
    assert_true(file_exists($r68sData . '/' . OperationsSettings::FILE . '.lock'), 'R68 L3: operations.json is read and written back under a lock');
    // One clone or maintenance at a time: while another process holds the lock, maintenance is refused.
    $r68sLockFile = $r68sRegDir($r68sLivePrivate) . '/.lock';
    @mkdir(dirname($r68sLockFile), 0700, true);
    $r68sBusy = '';
    $r68sChild = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; sleep(5);', $r68sLockFile], [1 => ['pipe', 'w']], $r68sChildPipes);
    fgets($r68sChildPipes[1]);
    try {
        StagingClone::maintain($r68sLive, $r68sSecond, $r68sLiveCfg, $r68sLiveDb, static fn(array $e): array => ['customers' => 0]);
        $r68sBusy = 'maintained';
    } catch (RuntimeException $e) {
        $r68sBusy = $e->getMessage();
    } finally {
        proc_terminate($r68sChild);
        proc_close($r68sChild);
    }
    assert_true(str_contains($r68sBusy, 'is running'), "R68 L3: a maintenance (or clone) while another one runs is refused ({$r68sBusy})");
} catch (Throwable $e) {
    $r68sFail('M3/L3', $e);
} finally {
    JobQueue::discardPending($r68sJobs);
    DataOverrides::setDirForTesting(null);
}

// L2: only wrong staging passwords count against the limit.
$r68sAddr = $_SERVER['REMOTE_ADDR'] ?? null;
$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 250);
try {
    $r68sSettings = ['user' => 'staging', 'password_hash' => password_hash('r68-staging-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'expires_at' => '', 'cloned_at' => ''];
    $r68sAuth = static fn(string $password): array => ['PHP_AUTH_USER' => 'staging', 'PHP_AUTH_PW' => $password];
    $r68sOk = [];
    for ($i = 0; $i < StagingGuard::ATTEMPTS + 5; $i++) $r68sOk[] = $r68sHas('StagingGuard', 'attempt') ? StagingGuard::attempt($r68sSettings, $r68sAuth('r68-staging-pass')) : 'none';
    $r68sWrong = [];
    for ($i = 0; $i <= StagingGuard::ATTEMPTS; $i++) $r68sWrong[] = $r68sHas('StagingGuard', 'attempt') ? StagingGuard::attempt($r68sSettings, $r68sAuth('wrong')) : 'none';
    assert_equals([['ok'], 'wrong', 'limited', 'none'], [array_values(array_unique($r68sOk)), $r68sWrong[0], end($r68sWrong),
        $r68sHas('StagingGuard', 'attempt') ? StagingGuard::attempt($r68sSettings, []) : ''],
        'R68 L2: right staging passwords never count against the limit (a team behind one address was locked out by its own logins); wrong ones do');
} catch (Throwable $e) {
    $r68sFail('L2', $e);
} finally {
    if ($r68sAddr === null) unset($_SERVER['REMOTE_ADDR']);
    else $_SERVER['REMOTE_ADDR'] = $r68sAddr;
}

// L5: the page needs mail.manage in every store; a staging copy, the Telegram and Packeta secrets the current password.
try {
    // R72: integrationsEveryStore() and integrationsReauthenticated() live in Shared.php (E-mail delivery, Stores and Packeta use them too).
    $r68sPage = (string)file_get_contents($r68sRoot . '/src/Entrypoints/Admin/Integrations.php') . (string)file_get_contents($r68sRoot . '/src/Entrypoints/Admin/Shared.php');
    $r68sStaging = (string)strstr($r68sPage, 'function handleIntegrationsStaging');
    $r68sSave = (string)strstr((string)strstr($r68sPage, 'function handleIntegrationsSave'), 'function integrationsRefused', true);
    assert_true(str_contains($r68sPage, "AdminStoreScope::canEveryStore('mail.manage', Bootstrap::stores(), \$_SESSION)")
        && str_contains($r68sPage, 'AdminIdentity::reauthenticate(')
        && strpos($r68sStaging, 'integrationsReauthenticated()') !== false && strpos($r68sStaging, 'integrationsReauthenticated()') < strpos($r68sStaging, 'OperationsTasks::queueStaging(')
        && str_contains($r68sSave, "in_array(\$section, ['telegram', 'packeta'], true) && !integrationsReauthenticated()")
        && strpos($r68sSave, 'integrationsEveryStore()') < strpos($r68sSave, 'OperationsSettings::save('),
        'R68 L5: Alerts & integrations needs mail.manage in every store; a staging copy and the Telegram and Packeta secrets also the current password (was: mail.manage in the viewed store)');
} catch (Throwable $e) {
    $r68sFail('L5', $e);
} finally {
    foreach ($r68sEnvSaved as $r68sName => $r68sValue) putenv($r68sValue === false ? $r68sName : "{$r68sName}={$r68sValue}");
    $r68sLiveDb = null;
    if (is_dir($r68sBase)) exec('rm -rf ' . escapeshellarg($r68sBase));
}

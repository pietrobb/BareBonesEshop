<?php

// R66 (code review 26, medium 7): what the R64 staging copy still shared with the live shop, or kept too long.

echo "\n--- R66 medium 7: live's environment credentials are not the staging copy's ---\n";
$r66gEnvOk = class_exists('Env') && method_exists('Env', 'resetForTesting');
$r66gEnvSaved = [];
$r66gSetEnv = static function (array $vars) use (&$r66gEnvSaved): void {
    foreach ($vars as $name => $value) {
        if (!array_key_exists($name, $r66gEnvSaved)) $r66gEnvSaved[$name] = getenv($name);
        putenv($value === null ? $name : "{$name}={$value}");
    }
};
$r66gProp = static fn(object $object, string $property): mixed => (function () use ($property) { return $this->{$property}; })->call($object);
$r66gSetEnv(['PAY_GOPAY_GOID' => '8000000001', 'PAY_GOPAY_CLIENT_SECRET' => 'LIVE-SECRET', 'PAY_GOPAY_ENV' => 'production',
    'SMTP_HOST' => 'smtp.live.example', 'MAIL_ADAPTER' => 'smtp', 'SHIP_MOCK_LABELS' => '1']);
try {
    if ($r66gEnvOk) Env::resetForTesting(true);
    $r66gGopay = new GoPayPayment(['gopay_goid' => '8000000002', 'gopay_client_id' => 'test-id', 'gopay_client_secret' => 'test-secret', 'gopay_env' => 'sandbox']);
    assert_equals(['8000000002', 'test-secret', false], [(string)$r66gProp($r66gGopay, 'goid'), $r66gProp($r66gGopay, 'clientSecret'), $r66gProp($r66gGopay, 'production')],
        "R66 staging env: on a staging copy GoPay takes its config's sandbox account, not live's PAY_GOPAY_GOID / PAY_GOPAY_ENV=production (the same PHP-FPM pool charged real cards)");
    assert_true($r66gProp(new SmtpMail(['smtp_host' => 'mailpit.local']), 'host') !== 'smtp.live.example',
        "R66 staging env: SMTP does not connect to live's SMTP_HOST");
    assert_true(MailSettings::providerCode(Security::config()) !== 'smtp', "R66 staging env: MAIL_ADAPTER=smtp does not override the staging copy's log sink");
    assert_true($r66gEnvOk && Env::get('PAY_GOPAY_GOID') === false && Env::get('SHIP_MOCK_LABELS') === '1',
        'R66 staging env: credentials read as unset, the mock-label switch stays');
    $r66gErp = 'not run';
    try {
        $r66gErp = [Adapters::integration('r66-live-erp'), Adapters::pim('r66-live-pim'), Adapters::wms('r66-live-wms')];
    } catch (Throwable $e) {
        $r66gErp = $e->getMessage();
    }
    assert_equals([null, null, null], $r66gErp, "R66 staging env: no ERP, PIM or WMS provider on a staging copy (an extension's keeps its own credentials and sent staging orders to live's ERP)");
    if ($r66gEnvOk) Env::resetForTesting(false);
    assert_true($r66gEnvOk && Env::get('PAY_GOPAY_GOID') === '8000000001' && Env::get('SMTP_HOST') === 'smtp.live.example',
        'R66 staging env: the live shop reads its variables as before');
} finally {
    foreach ($r66gEnvSaved as $r66gName => $r66gValue) putenv($r66gValue === false ? $r66gName : "{$r66gName}={$r66gValue}");
    if ($r66gEnvOk) Env::resetForTesting();
}
$r66gRoot = dirname(TEST_CLI_DIR);
foreach (['adapters/contrib/ComgatePayment.php', 'adapters/contrib/GoPayPayment.php', 'adapters/contrib/PayUPayment.php', 'adapters/contrib/ThePayPayment.php',
    'adapters/contrib/SesMail.php', 'adapters/contrib/SmtpMail.php', 'adapters/contrib/PacketaShipping.php', 'adapters/contrib/GlsShipping.php'] as $r66gFile) {
    $r66gSource = (string)file_get_contents($r66gRoot . '/' . $r66gFile);
    assert_true(preg_match('/getenv\(\s*[\'"$]/', $r66gSource) === 0, "R66 staging env: {$r66gFile} reads its variables only through Env::get()");
}

echo "\n--- R66 medium 7: only explicit test gateway settings are copied ---\n";
$r66gExample = (array)(require $r66gRoot . '/config.example.php');
$r66gBase = test_fixture_path('r66-staging-gaps');
$r66gLive = $r66gBase . '/www/shop';
$r66gLivePrivate = $r66gBase . '/shop-private';
foreach ([$r66gLive . '/deploy', $r66gLivePrivate . '/db', $r66gBase . '/shared-uploads/full', $r66gBase . '/var-cache'] as $r66gDir) mkdir($r66gDir, 0777, true);
$r66gLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r66gLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r66gLivePrivate,
    'app_url' => 'https://shop.example', 'jobs_dir' => $r66gLivePrivate . '/jobs'];
$r66gOpts = ['target' => $r66gLive . '/test', 'url' => 'https://shop.example/test', 'private_dir' => $r66gBase . '/staging-private', 'password' => 'staging-password-1'];
$r66gCopied = static function (array $gateway, array $env = []) use ($r66gLive, $r66gLiveCfg, $r66gExample, $r66gOpts, $r66gSetEnv): array {
    $r66gSetEnv($env + ['PAY_GOPAY_ENV' => null, 'PAY_THEPAY_ENV' => null, 'PAY_PAYU_ENV' => null]);
    $plan = StagingClone::plan($r66gLive, $r66gLiveCfg + $gateway, $r66gExample, $r66gOpts);
    return [array_intersect_key($plan['config'], $gateway) === $gateway, implode("\n", $plan['warnings'])];
};
$r66gGopayLive = ['gopay_goid' => '8000000001', 'gopay_client_id' => 'live-id', 'gopay_client_secret' => 'LIVE-SECRET'];
$r66gThepayLive = ['thepay_merchant_id' => 'live-merchant', 'thepay_project_id' => '7', 'thepay_password' => 'LIVE-PW'];
try {
    [$r66gIn, $r66gWarn] = $r66gCopied($r66gGopayLive, ['PAY_GOPAY_ENV' => 'production']);
    assert_true(!$r66gIn && str_contains($r66gWarn, 'gopay'), "R66 staging gateways: GoPay without gopay_env (live on PAY_GOPAY_ENV=production) is not taken for a test account: its keys are not copied\n{$r66gWarn}");
    assert_true(!$r66gCopied($r66gGopayLive)[0], 'R66 staging gateways: nor without gopay_env and without the variable');
    assert_true(!$r66gCopied($r66gGopayLive + ['gopay_env' => 'sandbox'], ['PAY_GOPAY_ENV' => 'production'])[0], 'R66 staging gateways: gopay_env=sandbox overridden by PAY_GOPAY_ENV=production is production');
    assert_true($r66gCopied($r66gGopayLive + ['gopay_env' => 'sandbox'])[0], 'R66 staging gateways: an explicit sandbox account is copied');
    assert_true(!$r66gCopied($r66gThepayLive)[0] && $r66gCopied($r66gThepayLive + ['thepay_env' => 'demo'])[0], 'R66 staging gateways: ThePay likewise (only thepay_env=demo)');
    assert_true(!$r66gCopied(['payu_client_id' => 'live', 'payu_client_secret' => 'LIVE'])[0], 'R66 staging gateways: PayU likewise');
} finally {
    foreach ($r66gEnvSaved as $r66gName => $r66gValue) putenv($r66gValue === false ? $r66gName : "{$r66gName}={$r66gValue}");
}

echo "\n--- R66 medium 7: retention, outside directories, store alerts, nginx, MySQL refresh ---\n";
$r66gExpired = method_exists('StagingGuard', 'expiredRefusal');
$r66gSettings = static fn(string $expires, string $cloned): array => ['user' => 'staging', 'password_hash' => 'x', 'expires_at' => $expires, 'cloned_at' => $cloned];
assert_true($r66gExpired && StagingGuard::expiredRefusal($r66gSettings(gmdate('c', time() - 60), gmdate('c', time() - 86400))) !== null
    && StagingGuard::expiredRefusal($r66gSettings(gmdate('c', time() + 3600), gmdate('c'))) === null,
    'R66 staging retention: a copy past expires_at is refused, one before it is not');
assert_true($r66gExpired && StagingGuard::expiredRefusal($r66gSettings('', gmdate('c', time() - 40 * 86400))) !== null
    && StagingGuard::expiredRefusal($r66gSettings('', gmdate('c', time() - 5 * 86400))) === null,
    'R66 staging retention: a copy from before R66 (no expires_at) expires 30 days after its clone');
$r66gPlanError = static function (array $opts, array $live = []) use ($r66gLive, $r66gLiveCfg, $r66gExample, $r66gOpts): string {
    try {
        StagingClone::plan($r66gLive, array_replace($r66gLiveCfg, $live), $r66gExample, array_replace($r66gOpts, $opts));
        return 'accepted';
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
assert_true(str_contains($r66gPlanError(['retention_days' => 31]), 'retention'), 'R66 staging retention: at most 30 days');
$r66gPlanned = StagingClone::plan($r66gLive, $r66gLiveCfg, $r66gExample, $r66gOpts + ['retention_days' => 7]);
$r66gExpiresIn = strtotime((string)($r66gPlanned['config']['staging']['expires_at'] ?? '')) - time();
assert_true($r66gExpiresIn > 7 * 86400 - 300 && $r66gExpiresIn <= 7 * 86400, "R66 staging retention: the config holds the expiry of --retention-days ({$r66gExpiresIn}s)");
assert_true(str_contains(implode("\n", $r66gPlanned['warnings']), 'live host'), 'R66 staging: a copy on the live host is warned about (same origin; a subdomain is better)');

// A live config with its uploads and cache outside the shop root, and a store alerting to Telegram.
file_put_contents($r66gBase . '/shared-uploads/full/book.jpg', 'jpeg');
copy($r66gRoot . '/deploy/nginx.conf', $r66gLive . '/deploy/nginx.conf');
file_put_contents($r66gLive . '/index.php', '<?php // shop');
file_put_contents($r66gLivePrivate . '/stores.json', json_encode(['default_store' => 'sk', 'incident_alerts' => ['telegram' => ['bot_token' => 'LIVE:TOKEN', 'chat_id' => '1']],
    'stores' => ['sk' => ['name' => 'Live SK', 'currency' => 'eur', 'incident_alerts' => ['recipients' => ['owner@live.example'], 'telegram' => ['bot_token' => 'LIVE:SK', 'chat_id' => '2']],
        'merchant_notifications' => ['recipients' => ['orders@live.example']], 'gopay_goid' => '8000000001']]]));
$r66gLiveDb = new PDO('sqlite:' . $r66gLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r66gLiveDb->exec('CREATE TABLE gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
$r66gLiveDb->exec("INSERT INTO gdpr_events (action, customer_id, store_id) VALUES ('erase', 5, 'sk'), ('export', 6, 'sk')");
$r66gOutside = ['uploads_dir' => $r66gBase . '/shared-uploads', 'cache_dir' => $r66gBase . '/var-cache', 'uploads_url' => '/uploads'];
$r66gPlan = StagingClone::plan($r66gLive, $r66gLiveCfg + $r66gOutside, $r66gExample, $r66gOpts);
$r66gTarget = $r66gPlan['target'];
$r66gPrivate = $r66gPlan['private'];
assert_equals([$r66gTarget . '/uploads', $r66gTarget . '/cache', '/test/uploads'], [$r66gPlan['config']['uploads_dir'] ?? null, $r66gPlan['config']['cache_dir'] ?? null, $r66gPlan['config']['uploads_url'] ?? null],
    "R66 staging dirs: live's uploads_dir and cache_dir outside its root move into the copy (staging wrote its uploads and cache into live's)");
StagingClone::run($r66gPlan, static function (string $line): void {});
assert_true(is_file($r66gTarget . '/uploads/full/book.jpg') && scandir($r66gBase . '/var-cache') === ['.', '..'],
    "R66 staging dirs: live's outside uploads are copied in, live's cache directory is left alone");
$r66gStores = (string)file_get_contents($r66gPrivate . '/stores.json');
assert_true(!str_contains($r66gStores, 'LIVE:') && !str_contains($r66gStores, 'live.example') && !str_contains($r66gStores, '8000000001') && str_contains($r66gStores, 'Live SK'),
    "R66 staging stores: the stores' own incident alerts (Telegram), merchant notifications and gateway keys are removed from the copy's stores.json, the rest stays\n{$r66gStores}");
assert_true(str_contains((string)file_get_contents($r66gLivePrivate . '/stores.json'), 'LIVE:SK'), "R66 staging stores: live's stores.json is untouched");
$r66gMarker = method_exists('StagingClone', 'marker') ? StagingClone::marker($r66gTarget) : null;
assert_true(is_array($r66gMarker) && ($r66gMarker['erasures_after_id'] ?? null) === 2 && ($r66gMarker['expires_at'] ?? '') !== '',
    "R66 staging marker: the copy's GDPR cursor is live's last gdpr_events id at the clone, with its expiry");

// --maintain: live's erasures since the cursor go to the copy; past the retention its database is deleted.
$r66gLiveDb->exec("INSERT INTO gdpr_events (action, customer_id, email_hash, store_id) VALUES ('erase', 7, NULL, 'sk'), ('export', 8, NULL, 'sk'), ('erase', NULL, 'GUESTHASH', 'sk')");
$r66gHanded = null;
$r66gLines = method_exists('StagingClone', 'maintain') ? StagingClone::maintain($r66gLive, $r66gTarget, $r66gLiveCfg + ['gdpr_hash_salt' => 'made-after-the-clone'], $r66gLiveDb, static function (array $erasures) use (&$r66gHanded): array {
    $r66gHanded = $erasures;
    return ['customers' => 1, 'guests' => 1, 'skipped' => 0];
}) : [];
assert_equals([['id' => 3, 'store_id' => 'sk', 'customer_id' => 7, 'email_hash' => null], ['id' => 5, 'store_id' => 'sk', 'customer_id' => null, 'email_hash' => 'GUESTHASH']], $r66gHanded,
    'R66 staging erasures: only the erasures after the cursor are handed to the copy (ids and hashes only)');
assert_true(str_contains(implode("\n", $r66gLines), '1 accounts, 1 guests') && method_exists('StagingClone', 'marker') && (StagingClone::marker($r66gTarget)['erasures_after_id'] ?? null) === 5,
    'R66 staging erasures: and the cursor moves past them');
assert_true(str_contains(implode("\n", $r66gLines), 'another GDPR salt'), 'R66 staging erasures: a live salt the copy does not have (guests cannot be matched) is reported');
$r66gHasMaintain = method_exists('StagingClone', 'maintain');
$r66gAgain = $r66gHasMaintain ? StagingClone::maintain($r66gLive, $r66gTarget, $r66gLiveCfg, $r66gLiveDb, static fn(array $e): array => throw new RuntimeException('handed again')) : [];
assert_true(str_contains(implode("\n", $r66gAgain), 'no live erasures'), 'R66 staging erasures: nothing is handed twice');
$r66gRefused = '';
try {
    if (class_exists('StagingErasures')) StagingErasures::apply([['customer_id' => 1]]);
} catch (RuntimeException $e) {
    $r66gRefused = $e->getMessage();
}
assert_true(str_contains($r66gRefused, 'only to a staging copy'), 'R66 staging erasures: the apply step never runs on the live shop');
file_put_contents($r66gPrivate . '/invoices/2026-1.pdf', 'Customer Name');
$r66gCfgFile = $r66gTarget . '/config.php';
$r66gStagingCfg = require $r66gCfgFile;
$r66gStagingCfg['staging']['expires_at'] = gmdate('c', time() - 60);
file_put_contents($r66gCfgFile, '<?php return ' . var_export($r66gStagingCfg, true) . ';');
$r66gPurged = implode("\n", $r66gHasMaintain ? StagingClone::maintain($r66gLive, $r66gTarget, $r66gLiveCfg, $r66gLiveDb, static fn(array $e): array => throw new RuntimeException('not expected')) : []);
assert_true(!file_exists($r66gPrivate . '/db/shop.sqlite') && !file_exists($r66gPrivate . '/invoices/2026-1.pdf') && str_contains($r66gPurged, 'expired')
    && is_file($r66gLivePrivate . '/db/shop.sqlite'),
    "R66 staging retention: past it, --maintain deletes the copy's database and the personal data in its private directory (never live's)\n{$r66gPurged}");
$r66gLiveDb = null;

// nginx: live's rules are anchored at the root; the include repeats them for the staging path.
$r66gNginxConf = $r66gPrivate . '/nginx-staging.conf';
$r66gNginx = is_file($r66gNginxConf) ? (string)file_get_contents($r66gNginxConf) : '';
assert_true($r66gNginx !== '', "R66 staging nginx: the clone writes the include for the copy's path ({$r66gNginxConf})");
preg_match_all('/^ {4}location\s+(~\*?)\s+(\S+)\s+\{\s*return 403;\s*\}/m', $r66gNginx, $r66gDenies, PREG_SET_ORDER);
$r66gDenied = static function (string $uri) use ($r66gDenies): bool {
    foreach ($r66gDenies as [, $mode, $regex]) if (preg_match('#' . str_replace('#', '\#', $regex) . '#' . ($mode === '~*' ? 'i' : ''), $uri) === 1) return true;
    return false;
};
foreach (['/test/vendor/autoload.php', '/test/cli/update.php', '/test/src/Db.php', '/test/stores.json', '/test/config.php', '/test/.env', '/test/.bbe-staging.json',
    '/test/migrations/x.php', '/test/live-report/x/trace.zip', '/test/themes/aeon/x.php', '/test/x.sqlite'] as $r66gUri) {
    assert_true($r66gDenied($r66gUri), "R66 staging nginx: {$r66gUri} is denied (live's ^/ rules let it through)");
}
foreach (['/test/index.php', '/test/themes/aeon/assets/storefront.js', '/test/product/book'] as $r66gUri) assert_true(!$r66gDenied($r66gUri), "R66 staging nginx: {$r66gUri} is not denied");
foreach (['location ^~ /test/uploads/ {', 'location ~ ^/test/.*\.php$ {', 'location = /test/ { rewrite ^ /test/index.php last; }', 'location /test/ {',
    'rewrite ^/test/product/([a-z0-9-]+)/?$ /test/product.php?slug=$1 last;', 'location @bbe_staging_redirect {', 'rewrite ^/test/(.+)$ /test/redirect.php?path=/$1 last;'] as $r66gLine) {
    assert_true(str_contains($r66gNginx, $r66gLine), "R66 staging nginx: has {$r66gLine}");
}
preg_match_all('/^ {4}location\s+(?![@=^]|\/test)(\S+)\s+(\S+)/m', $r66gNginx, $r66gLoose);
assert_true(substr_count($r66gNginx, '{') === substr_count($r66gNginx, '}') && !preg_match('/^\s*(?:listen|root|server_name)\b|@redirect\b/m', $r66gNginx)
    && array_filter($r66gLoose[2], static fn(string $r): bool => !str_starts_with($r, '^/test/')) === [],
    'R66 staging nginx: balanced, no server-level directives, live\'s redirect location untouched, every top-level regex under /test/');

// MySQL: a refresh replaces only the database this copy made.
$r66gMysqlTarget = $r66gBase . '/www/mysql-test';
mkdir($r66gMysqlTarget . '/cli', 0777, true);
file_put_contents($r66gMysqlTarget . '/.bbe-staging.json', json_encode(['source' => str_replace('\\', '/', (string)realpath($r66gLive)), 'private' => $r66gBase . '/mysql-private']));
file_put_contents($r66gMysqlTarget . '/config.php', '<?php return ' . var_export(['db_name' => 'shop_staging', 'staging' => ['enabled' => true, 'password_hash' => password_hash('x', PASSWORD_DEFAULT)]], true) . ';');
$r66gMysql = ['db_driver' => 'mysql', 'db_name' => 'shop_live', 'db_host' => '127.0.0.1', 'db_user' => 'shop'];
$r66gMysqlOpts = ['target' => $r66gMysqlTarget, 'private_dir' => $r66gBase . '/mysql-private', 'refresh' => true];
assert_true(str_contains($r66gPlanError($r66gMysqlOpts + ['mysql_database' => 'other_shop'], $r66gMysql), 'not the database of this staging copy'),
    "R66 staging MySQL: --refresh --mysql-database=<another shop's> is refused (it dropped that shop's database)");
assert_equals('accepted', $r66gPlanError($r66gMysqlOpts + ['mysql_database' => 'shop_staging'], $r66gMysql), "R66 staging MySQL: a refresh of the copy's own database is planned");
$r66gGuardless = '';
try {
    (new MysqlUpdateDatabaseBackup('127.0.0.1', 1, 'shop_live', 'u', 'p', 'utf8mb4', 'shop_staging_update_probe'))->copyInto('shop_staging', $r66gBase, true);
} catch (Throwable $e) {
    $r66gGuardless = $e->getMessage();
}
assert_true(str_contains($r66gGuardless, 'needs the check'), "R66 staging MySQL: copyInto() replaces a database only with the ownership check: {$r66gGuardless}");
$r66gMarked = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r66gMarked->exec("ATTACH DATABASE '" . $r66gBase . "/other.sqlite' AS other_shop");
$r66gMarked->exec('CREATE TABLE other_shop.orders (id INTEGER)');
$r66gMarked->exec("ATTACH DATABASE '" . $r66gBase . "/own.sqlite' AS shop_staging");
$r66gMarked->exec('CREATE TABLE shop_staging.bbe_staging_copy (target TEXT, cloned_at TEXT)');
$r66gMarked->prepare('INSERT INTO shop_staging.bbe_staging_copy VALUES (?, ?)')->execute([$r66gMysqlTarget, gmdate('c')]);
$r66gOwn = static function (string $database, string $target) use ($r66gMarked): string {
    if (!method_exists('StagingClone', 'assertOwnDatabase')) return 'no StagingClone::assertOwnDatabase';
    try {
        StagingClone::assertOwnDatabase($r66gMarked, $database, $target);
        return 'own';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
};
assert_equals('own', $r66gOwn('shop_staging', $r66gMysqlTarget), "R66 staging MySQL: the copy's marked database may be replaced");
assert_true(str_contains($r66gOwn('other_shop', $r66gMysqlTarget), 'not marked'), 'R66 staging MySQL: an unmarked database (another shop) is never replaced');
assert_true(str_contains($r66gOwn('shop_staging', $r66gBase . '/www/elsewhere'), 'not in'), "R66 staging MySQL: nor another staging copy's");
$r66gMarked = null;

echo "\n--- R66 medium 7: the served copy: own session, expiry, live's erasures applied ---\n";
if ((Security::config()['db_driver'] ?? '') !== 'sqlite' || PHP_OS_FAMILY === 'Windows') {
    print "  [SKIP] R66 served staging copy (SQLite on POSIX, like R64's)\n";
} else {
    $r66gDb = Db::get();
    GdprService::salt(); // live's salt exists before the clone (the copy finds erased guests by it)
    $r66gProbe = stream_socket_server('tcp://127.0.0.1:0');
    $r66gPort = (int)substr(strrchr((string)stream_socket_get_name($r66gProbe, false), ':'), 1);
    fclose($r66gProbe);
    $r66gAppTarget = $r66gBase . '/app-staging';
    $r66gAppPrivate = $r66gBase . '/app-staging-private';
    StagingClone::run(StagingClone::plan($r66gRoot, Security::config(), $r66gExample, ['target' => $r66gAppTarget, 'url' => "http://127.0.0.1:{$r66gPort}",
        'private_dir' => $r66gAppPrivate, 'password' => 'staging-password-1']), static function (string $line): void {});
    // opcache.revalidate_freq=0: php -S runs opcache, and the test edits the copy's config.php (expiry) between requests.
    $r66gServer = test_spawn_server([PHP_BINARY, '-d', 'session.save_path=' . $r66gBase, '-d', 'opcache.revalidate_freq=0', '-S', "127.0.0.1:{$r66gPort}", 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $r66gBase . '/server.log', 'a'], 2 => ['file', $r66gBase . '/server.log', 'a']], $r66gPipes, $r66gAppTarget);
    $r66gEvents = [];
    try {
        $r66gGet = static function (string $path) use ($r66gPort): array {
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => 'Authorization: Basic ' . base64_encode('staging:staging-password-1')]]);
            $body = @file_get_contents("http://127.0.0.1:{$r66gPort}{$path}", false, $context);
            $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string)($http_response_header[0] ?? ''), $m) ? (int)$m[1] : 0;
            return [$status, (string)$body, implode("\n", $http_response_header ?? [])];
        };
        for ($i = 0; $i < 50 && $r66gGet('/robots.txt')[0] === 0; $i++) usleep(100000);
        [$r66gStatus, , $r66gHeaders] = $r66gGet('/account.php');
        $r66gSessions = glob($r66gAppPrivate . '/sessions/sess_*') ?: [];
        assert_true(str_contains($r66gHeaders, 'Set-Cookie: BBESTAGINGSID=') && !str_contains($r66gHeaders, 'PHPSESSID') && $r66gSessions !== [] && glob($r66gBase . '/sess_*') === [],
            "R66 staging session: the copy's session is its own cookie and its own files in its private directory, not live's PHPSESSID and session files ({$r66gStatus})\n{$r66gHeaders}");

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            print "  [SKIP] R66 staging erasures applied by the copy's own CLI (it drops root; run as a user)\n";
        } else {
            // The people as the copy holds them (an account, and a guest known by an abandoned cart); live erased them since.
            $r66gCopy = new PDO('sqlite:' . $r66gAppPrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $r66gStore = (string)(Bootstrap::stores()['default_store'] ?? 'default');
            $r66gCopy->prepare("INSERT INTO customers (email, password_hash, name, store_id) VALUES ('r66-erased@example.test', 'x', 'R66 Erased', ?)")->execute([$r66gStore]);
            $r66gCustomer = ['id' => (int)$r66gCopy->lastInsertId(), 'store_id' => $r66gStore];
            $r66gCopy->prepare("INSERT INTO abandoned_carts (session_id, customer_email, store_id) VALUES ('r66-guest', 'R66-Guest@Example.test', ?)")->execute([$r66gStore]);
            $r66gGuest = ['customer_email' => 'R66-Guest@Example.test', 'store_id' => $r66gStore];
            $r66gCopy = null;
            $r66gHash = GdprService::hashPii(strtolower(Str::normalizeEmail((string)$r66gGuest['customer_email'])));
            $r66gInsert = $r66gDb->prepare("INSERT INTO gdpr_events (action, customer_id, email_hash, actor, store_id) VALUES ('erase', ?, ?, 'r66-test', ?)");
            $r66gInsert->execute([(int)$r66gCustomer['id'], null, (string)$r66gCustomer['store_id']]);
            $r66gEvents[] = (int)$r66gDb->lastInsertId();
            $r66gInsert->execute([null, $r66gHash, (string)$r66gGuest['store_id']]);
            $r66gEvents[] = (int)$r66gDb->lastInsertId();
            $r66gApplied = implode("\n", $r66gHasMaintain ? StagingClone::maintain($r66gRoot, $r66gAppTarget, Security::config(), $r66gDb) : []);
            $r66gCopy = new PDO('sqlite:' . $r66gAppPrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $r66gStatusOf = static function (PDO $db) use ($r66gCustomer): string {
                $stmt = $db->prepare('SELECT status FROM customers WHERE id = ?');
                $stmt->execute([(int)$r66gCustomer['id']]);
                return (string)$stmt->fetchColumn();
            };
            // A guest's orders stay (accounting retention); the copy's own erasure records it.
            $r66gGuestErased = $r66gCopy->prepare("SELECT COUNT(*) FROM gdpr_events WHERE action = 'erase' AND actor = 'live-erasure' AND customer_id IS NULL AND email_hash = ?");
            $r66gGuestErased->execute([$r66gHash]);
            assert_true($r66gStatusOf($r66gCopy) === 'anonymized' && (int)$r66gGuestErased->fetchColumn() === 1 && str_contains($r66gApplied, '1 accounts, 1 guests'),
                "R66 staging erasures: an account and a guest erased on live are erased on the copy by --maintain\n{$r66gApplied}");
            assert_equals(0, (int)$r66gDb->query("SELECT COUNT(*) FROM gdpr_events WHERE actor = 'live-erasure'")->fetchColumn(), 'R66 staging erasures: the copy erased in its own database only');
            $r66gCopy = null;
        }

        $r66gAppCfg = require $r66gAppTarget . '/config.php';
        $r66gAppCfg['staging']['expires_at'] = gmdate('c', time() - 60);
        file_put_contents($r66gAppTarget . '/config.php', '<?php return ' . var_export($r66gAppCfg, true) . ';');
        if (function_exists('opcache_reset')) opcache_reset();
        [$r66gStatus, $r66gBody] = $r66gGet('/');
        assert_true($r66gStatus === 503 && str_contains($r66gBody, 'retention'), "R66 staging retention (served): an expired copy serves no page, even with the password ({$r66gStatus})");
    } finally {
        proc_terminate($r66gServer);
        proc_close($r66gServer);
        if ($r66gEvents !== []) $r66gDb->exec('DELETE FROM gdpr_events WHERE id IN (' . implode(',', $r66gEvents) . ')');
        // R68: the suite's own record of this copy goes too (later worker runs would maintain it).
        if (class_exists('StagingRegistry')) foreach (glob(StagingRegistry::dir((string)Security::config()['private_runtime_dir']) . '/' . StagingRegistry::id((string)realpath($r66gAppTarget)) . '.*') ?: [] as $r66gFile) @unlink($r66gFile);
    }
}

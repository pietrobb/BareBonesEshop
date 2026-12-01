<?php

// R64: a staging copy of the live shop on the same server (cli/staging-clone.php, StagingClone, StagingGuard): the
// same code, theme, extensions, settings and uploads, the live data in its own database and private directory, nothing
// that leaves the server, a password and noindex. An upgrade is tried there before the same package goes to live.

$r64gBase = test_fixture_path('r64-staging');
$r64gLive = $r64gBase . '/www/shop';
$r64gLivePrivate = $r64gBase . '/shop-private';
$r64gTarget = $r64gLive . '/test';
$r64gPrivate = $r64gBase . '/shop-private-staging';
$r64gPut = static function (string $path, string $content): void {
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0777, true);
    file_put_contents($path, $content);
};
foreach ([
    'index.php' => '<?php // shop', '.htaccess' => 'RewriteEngine On', '.barebones-version.json' => '{"version":"2.3.18"}',
    'config.php' => '<?php return ["stripe_secret_key" => "sk_live_SECRET"];', '.env' => 'PAY_GOPAY_CLIENT_SECRET=live',
    'src/Shop.php' => '<?php', 'themes/aeon/assets/storefront.js' => '// theme', 'themes/aeon/old.css' => '/* removed later */',
    'extensions/loyalty/extension.php' => '<?php', 'uploads/full/book.jpg' => 'JPEG', 'cache/stores/x.json' => '{}',
    'node_modules/x/index.js' => '', 'drums/index.php' => '<?php // another site on the same hosting', 'notes.bak' => 'x',
] as $r64gFile => $r64gContent) $r64gPut($r64gLive . '/' . $r64gFile, $r64gContent);
foreach ([
    'stores.json' => '{"stores":{}}', 'legal/terms.sk.html' => '<p>terms</p>', 'secrets/gdpr_salt' => 'SALT', 'invoices/2026/1.pdf' => 'PDF',
    'downloads/book.epub' => 'EPUB', 'backups/old.db' => 'BACKUP', 'logs/application.jsonl' => 'LOG', 'jobs/pending/1.json' => '{}',
    // Capability review 709: SMTP saved in Admin → E-mail delivery wins over config's provider_defaults.mail.
    MailSettings::FILE => '{"mode":"smtp","host":"smtp.example.test","username":"shop","from":"shop@example.test"}',
] as $r64gFile => $r64gContent) $r64gPut($r64gLivePrivate . '/' . $r64gFile, $r64gContent);
mkdir($r64gLivePrivate . '/db', 0777, true);
$r64gLiveDb = new PDO('sqlite:' . $r64gLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r64gLiveDb->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_number TEXT)');
$r64gLiveDb->exec("INSERT INTO orders (order_number) VALUES ('LIVE-1'), ('LIVE-2')");
$r64gLiveDb->exec('CREATE TABLE feeds (id INTEGER PRIMARY KEY, code TEXT, enabled INTEGER NOT NULL DEFAULT 1)');
$r64gLiveDb->exec("INSERT INTO feeds (code, enabled) VALUES ('supplier', 1), ('old', 0)");
foreach (['queue_jobs', 'event_outbox', 'admin_sessions', 'operational_incidents'] as $r64gTable) {
    $r64gLiveDb->exec("CREATE TABLE {$r64gTable} (id INTEGER PRIMARY KEY, payload TEXT)");
    $r64gLiveDb->exec("INSERT INTO {$r64gTable} (payload) VALUES ('live')");
}
$r64gLiveCfg = [
    'db_driver' => 'sqlite', 'db_sqlite_path' => $r64gLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r64gLivePrivate,
    'app_url' => 'https://shop.example', 'uploads_dir' => $r64gLive . '/uploads', 'uploads_url' => '/uploads', 'cache_dir' => $r64gLive . '/cache',
    'jobs_dir' => $r64gLivePrivate . '/jobs', 'invoice_storage_dir' => $r64gLivePrivate . '/invoices', 'gdpr_salt_file' => $r64gLivePrivate . '/secrets/gdpr_salt',
    'digital_assets_base_dir' => $r64gLivePrivate . '/downloads', 'extensions' => ['loyalty'],
    'outbound_webhooks' => ['erp' => ['url' => 'https://erp.example/hook', 'secret' => str_repeat('s', 32), 'active' => true]],
    'providers' => ['mail' => ['smtp' => ['class' => 'SmtpMail']]], 'provider_defaults' => ['payment' => 'stripe', 'mail' => 'smtp'],
    'integrations' => ['http_erp' => ['base_url' => 'https://erp.example', 'api_key' => 'LIVE-ERP-KEY']],
    'incident_alerts' => ['enabled' => true, 'telegram' => ['bot_token' => '123456:LIVE', 'chat_id' => '42']],
    'stripe_secret_key' => 'sk_live_SECRET', 'stripe_publishable_key' => 'pk_live_x', 'stripe_webhook_secret' => 'whsec_live',
    'gopay_goid' => '8', 'gopay_client_id' => 'id', 'gopay_client_secret' => 'GOPAY-LIVE', 'gopay_env' => 'production',
    'comgate_merchant' => 'cg', 'comgate_secret' => 'CG-TEST', 'comgate_test' => true,
    'monitoring' => ['synthetic_token' => str_repeat('t', 40)], 'admin_identity_key' => 'KEY',
];
$r64gExample = (array)(require dirname(TEST_CLI_DIR) . '/config.example.php');
$r64gOpts = ['target' => $r64gTarget, 'url' => 'https://shop.example/test', 'private_dir' => $r64gPrivate, 'password' => 'staging-password-1'];
$r64gRefused = static function (array $override, array $cfg = []) use ($r64gLive, $r64gLiveCfg, $r64gExample, $r64gOpts): string {
    try {
        StagingClone::plan($r64gLive, array_replace($r64gLiveCfg, $cfg), $r64gExample, array_replace($r64gOpts, $override));
        return '';
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
foreach ([
    'the live shop itself' => [['target' => $r64gLive], []],
    'a parent of the live shop' => [['target' => $r64gBase . '/www'], []],
    "inside the live shop's themes" => [['target' => $r64gLive . '/themes/staging'], []],
    'a relative target' => [['target' => 'test'], []],
    'a target with ..' => [['target' => $r64gLive . '/../x'], []],
    "the live shop's URL" => [['url' => 'https://shop.example'], []],
    'a private directory inside the live one' => [['private_dir' => $r64gLivePrivate . '/staging'], []],
    'the live private directory' => [['private_dir' => $r64gLivePrivate], []],
    'a private directory in the staging web root' => [['private_dir' => $r64gTarget . '/private'], []],
    'a short password' => [['password' => 'short'], []],
    'no password' => [['password' => ''], []],
    'MySQL without a staging database' => [[], ['db_driver' => 'mysql', 'db_name' => 'shop']],
    'MySQL into the live database' => [['mysql_database' => 'SHOP'], ['db_driver' => 'mysql', 'db_name' => 'shop']],
] as $r64gCase => [$r64gOverride, $r64gCfg]) {
    assert_true($r64gRefused($r64gOverride, $r64gCfg) !== '', "R64 staging: refused — {$r64gCase}");
}
$r64gPut($r64gBase . '/occupied/index.php', '<?php // a real shop');
assert_true(str_contains($r64gRefused(['target' => $r64gBase . '/occupied']), 'is no staging copy'), 'R64 staging: a non-empty directory that is no staging copy is never overwritten');

$r64gPlan = StagingClone::plan($r64gLive, $r64gLiveCfg, $r64gExample, $r64gOpts);
$r64gC = $r64gPlan['config'];
assert_equals(['https://shop.example/test', $r64gPrivate . '/db/shop.sqlite', $r64gPrivate, $r64gPrivate . '/jobs', $r64gPrivate . '/invoices', $r64gPrivate . '/secrets/gdpr_salt', $r64gPrivate . '/downloads'],
    [$r64gC['app_url'], $r64gC['db_sqlite_path'], $r64gC['private_runtime_dir'], $r64gC['jobs_dir'], $r64gC['invoice_storage_dir'], $r64gC['gdpr_salt_file'], $r64gC['digital_assets_base_dir']],
    'R64 staging: its own database and private directories (none shared with live)');
assert_equals([$r64gTarget . '/uploads', '/test/uploads', $r64gTarget . '/cache'], [$r64gC['uploads_dir'], $r64gC['uploads_url'], $r64gC['cache_dir']],
    'R64 staging: its own uploads and cache, served under the staging path');
assert_equals(['loyalty'], $r64gC['extensions'], 'R64 staging: the shop\'s extensions run there too');
assert_equals([$r64gExample['outbound_webhooks'], $r64gExample['integrations'], $r64gExample['providers'], 'log', false],
    [$r64gC['outbound_webhooks'], $r64gC['integrations'], $r64gC['providers'], $r64gC['provider_defaults']['mail'], $r64gC['incident_alerts']['enabled']],
    'R64 staging: no outbound webhook, ERP, carrier or mail provider, mail to the log sink, no merchant alerts');
assert_equals(['', '', '', 'CG-TEST', true],
    [$r64gC['stripe_secret_key'], $r64gC['stripe_webhook_secret'], $r64gC['gopay_client_secret'], $r64gC['comgate_secret'], $r64gC['comgate_test']],
    'R64 staging: live payment credentials are dropped, test-mode ones (Comgate test) kept');
assert_true(count(array_filter($r64gPlan['warnings'], static fn(string $w): bool => str_contains($w, 'stripe') || str_contains($w, 'gopay'))) === 2,
    "R64 staging: the dropped live credentials are named\n" . implode("\n", $r64gPlan['warnings']));
assert_equals([str_repeat('t', 40), 'KEY'], [$r64gC['monitoring']['synthetic_token'], $r64gC['admin_identity_key']],
    'R64 staging: the synthetic token and the admin key stay (scenarios and admin sign-in work)');
assert_true($r64gC['staging']['enabled'] === true && password_verify('staging-password-1', $r64gC['staging']['password_hash']) && !str_contains(var_export($r64gC, true), 'staging-password-1'),
    'R64 staging: password-protected, the password stored only as a hash');

StagingClone::run($r64gPlan, static function (string $line): void {});
foreach (['index.php', '.htaccess', '.barebones-version.json', 'src/Shop.php', 'themes/aeon/assets/storefront.js', 'extensions/loyalty/extension.php', 'uploads/full/book.jpg'] as $r64gFile) {
    assert_true(is_file($r64gTarget . '/' . $r64gFile), "R64 staging: copied {$r64gFile}");
}
foreach (['.env', 'drums/index.php', 'node_modules/x/index.js', 'cache/stores/x.json', 'notes.bak', 'test/test'] as $r64gFile) {
    assert_true(!file_exists($r64gTarget . '/' . $r64gFile), "R64 staging: not copied {$r64gFile}");
}
$r64gStagingCfg = require $r64gTarget . '/config.php';
assert_true(is_array($r64gStagingCfg) && ($r64gStagingCfg['staging']['enabled'] ?? false) === true && $r64gStagingCfg['stripe_secret_key'] === '',
    'R64 staging: its config.php is the staging config, not the live one');
foreach (['stores.json', 'legal/terms.sk.html', 'secrets/gdpr_salt', 'invoices/2026/1.pdf', 'downloads/book.epub'] as $r64gFile) {
    assert_true(is_file($r64gPrivate . '/' . $r64gFile), "R64 staging: private {$r64gFile} copied");
}
foreach (['backups/old.db', 'logs/application.jsonl', 'jobs/pending/1.json'] as $r64gFile) {
    assert_true(!file_exists($r64gPrivate . '/' . $r64gFile), "R64 staging: live {$r64gFile} not copied");
}
$r64gMailEnv = getenv('MAIL_ADAPTER');
putenv('MAIL_ADAPTER');
$r64gStagingMail = json_decode((string)@file_get_contents($r64gPrivate . '/' . MailSettings::FILE), true);
assert_equals(['smtp', 'log', 'log', []], [MailSettings::providerCode($r64gLiveCfg), MailSettings::providerCode($r64gStagingCfg),
    $r64gStagingMail['mode'] ?? null, MailSettings::smtpConfig($r64gStagingCfg)],
    "R64 staging: live's saved SMTP (mail.json) is not inherited — the staging process resolves mail to the log sink");
if ($r64gMailEnv !== false) putenv('MAIL_ADAPTER=' . $r64gMailEnv);
$r64gStagingDb = new PDO('sqlite:' . $r64gPrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
assert_equals(['LIVE-1', 'LIVE-2'], $r64gStagingDb->query('SELECT order_number FROM orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'R64 staging: the live data is in the staging database');
foreach (['queue_jobs', 'event_outbox', 'admin_sessions', 'operational_incidents'] as $r64gTable) {
    assert_equals([0, 1], [(int)$r64gStagingDb->query("SELECT COUNT(*) FROM {$r64gTable}")->fetchColumn(), (int)$r64gLiveDb->query("SELECT COUNT(*) FROM {$r64gTable}")->fetchColumn()],
        "R64 staging: live's {$r64gTable} is cleared on staging only");
}
assert_equals([0, 1], [(int)$r64gStagingDb->query('SELECT SUM(enabled) FROM feeds')->fetchColumn(), (int)$r64gLiveDb->query('SELECT SUM(enabled) FROM feeds')->fetchColumn()],
    'R64 staging: supplier feeds are disabled on staging only (never fetched from the copy)');
$r64gStagingDb->exec("INSERT INTO orders (order_number) VALUES ('STAGING-1')");
assert_equals(2, (int)$r64gLiveDb->query('SELECT COUNT(*) FROM orders')->fetchColumn(), 'R64 staging: an order on staging never reaches live');
$r64gStagingDb = null;

// A second clone into the same staging needs --refresh; a refresh takes the live tree and data again and keeps the
// staging's own test credentials and password.
assert_true(str_contains($r64gRefused([]), '--refresh'), 'R64 staging: an existing staging copy is refreshed only with --refresh');
assert_true(str_contains($r64gRefused(['refresh' => true, 'private_dir' => $r64gBase . '/elsewhere']), 'another'), 'R64 staging: a refresh with another private directory is refused');
unlink($r64gLive . '/themes/aeon/old.css');
$r64gLiveDb->exec("INSERT INTO orders (order_number) VALUES ('LIVE-3')");
$r64gEdited = $r64gStagingCfg;
$r64gEdited['stripe_secret_key'] = 'sk_test_STAGING';
$r64gEdited['stripe_publishable_key'] = 'pk_test_STAGING';
file_put_contents($r64gTarget . '/config.php', '<?php return ' . var_export($r64gEdited, true) . ';');
$r64gRefresh = StagingClone::plan($r64gLive, $r64gLiveCfg, $r64gExample, array_replace($r64gOpts, ['refresh' => true, 'password' => '']));
StagingClone::run($r64gRefresh, static function (string $line): void {});
$r64gRefreshed = require $r64gTarget . '/config.php';
assert_true(!is_file($r64gTarget . '/themes/aeon/old.css'), 'R64 staging: a refresh drops files live no longer has');
$r64gStagingDb = new PDO('sqlite:' . $r64gPrivate . '/db/shop.sqlite');
assert_equals(['LIVE-1', 'LIVE-2', 'LIVE-3'], $r64gStagingDb->query('SELECT order_number FROM orders ORDER BY id')->fetchAll(PDO::FETCH_COLUMN), 'R64 staging: a refresh copies the live data again');
$r64gStagingDb = null;
assert_equals(['sk_test_STAGING', 'pk_test_STAGING'], [$r64gRefreshed['stripe_secret_key'], $r64gRefreshed['stripe_publishable_key']], 'R64 staging: a refresh keeps the staging\'s test credentials');
assert_true(password_verify('staging-password-1', $r64gRefreshed['staging']['password_hash']), 'R64 staging: a refresh without STAGING_PASSWORD keeps the password');

// The guard: Basic credentials (mod_php or the .htaccess-passed header), noindex, robots.txt disallows everything.
$r64gSettings = StagingGuard::settings($r64gRefreshed);
assert_true(StagingGuard::settings([]) === null && StagingGuard::settings(['staging' => ['enabled' => false]]) === null, 'R64 staging guard: off unless staging.enabled');
assert_true(StagingGuard::allows($r64gSettings, ['PHP_AUTH_USER' => 'staging', 'PHP_AUTH_PW' => 'staging-password-1']), 'R64 staging guard: the staging password lets in');
assert_true(StagingGuard::allows($r64gSettings, ['REDIRECT_HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('staging:staging-password-1')]), 'R64 staging guard: also through PHP-FPM (Authorization header)');
assert_true(!StagingGuard::allows($r64gSettings, ['PHP_AUTH_USER' => 'staging', 'PHP_AUTH_PW' => 'wrong']) && !StagingGuard::allows($r64gSettings, ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'staging-password-1'])
    && !StagingGuard::allows($r64gSettings, []) && !StagingGuard::allows(['user' => 'staging', 'password_hash' => ''], ['PHP_AUTH_USER' => 'staging', 'PHP_AUTH_PW' => '']),
    'R64 staging guard: a wrong password or user, none, or no hash keeps everyone out');
$r64gRoot = dirname(TEST_CLI_DIR);
assert_true(str_contains((string)file_get_contents($r64gRoot . '/src/Security.php'), "public static function headers(): void {\n        // R64: a staging copy answers only with its password (before any worker or page work).\n        StagingGuard::enforce();"),
    'R64 staging guard: every web entrypoint (Security::headers) asks for the password first');
assert_true(str_contains((string)file_get_contents($r64gRoot . '/robots.php'), 'StagingGuard::active() ? "User-agent: *\nDisallow: /\n"') && str_contains((string)file_get_contents($r64gRoot . '/sitemap.php'), 'StagingGuard::enforce();')
    && str_contains((string)file_get_contents($r64gRoot . '/.htaccess'), 'SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1'),
    'R64 staging guard: robots.txt and the sitemap too; Apache passes the Authorization header to PHP-FPM');

// The real shop cloned and served: password, noindex, robots, and the storefront with the copied data.
if ((Security::config()['db_driver'] ?? '') === 'sqlite' && PHP_OS_FAMILY !== 'Windows') {
    $r64gProbe = stream_socket_server('tcp://127.0.0.1:0');
    $r64gPort = (int)substr(strrchr((string)stream_socket_get_name($r64gProbe, false), ':'), 1);
    fclose($r64gProbe);
    $r64gAppTarget = $r64gBase . '/app-staging';
    $r64gAppPlan = StagingClone::plan($r64gRoot, Security::config(), $r64gExample, ['target' => $r64gAppTarget, 'url' => "http://127.0.0.1:{$r64gPort}",
        'private_dir' => $r64gBase . '/app-staging-private', 'password' => 'staging-password-1']);
    StagingClone::run($r64gAppPlan, static function (string $line): void {});
    $r64gServer = test_spawn_server([PHP_BINARY, '-d', 'session.save_path=' . $r64gBase, '-S', "127.0.0.1:{$r64gPort}", 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $r64gBase . '/server.log', 'a'], 2 => ['file', $r64gBase . '/server.log', 'a']], $r64gPipes, $r64gAppTarget);
    try {
        $r64gGet = static function (string $path, ?string $auth = null) use ($r64gPort): array {
            $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => $auth !== null ? 'Authorization: Basic ' . base64_encode($auth) : '']]);
            $body = @file_get_contents("http://127.0.0.1:{$r64gPort}{$path}", false, $context);
            $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string)($http_response_header[0] ?? ''), $m) ? (int)$m[1] : 0;
            return [$status, (string)$body, implode("\n", $http_response_header ?? [])];
        };
        for ($i = 0; $i < 50 && $r64gGet('/robots.txt')[0] === 0; $i++) usleep(100000);
        assert_equals("User-agent: *\nDisallow: /\n", $r64gGet('/robots.txt')[1], 'R64 staging (served): robots.txt disallows everything');
        [$r64gStatus, , $r64gHeaders] = $r64gGet('/');
        assert_true($r64gStatus === 401 && str_contains($r64gHeaders, 'WWW-Authenticate: Basic') && stripos($r64gHeaders, 'X-Robots-Tag: noindex') !== false,
            "R64 staging (served): the storefront asks for the staging password and is noindex\n{$r64gHeaders}");
        assert_equals(401, $r64gGet('/', 'staging:wrong')[0], 'R64 staging (served): a wrong password is refused');
        assert_equals(401, $r64gGet('/sitemap.xml')[0], 'R64 staging (served): so is the sitemap');
        [$r64gStatus, $r64gBody] = $r64gGet('/', 'staging:staging-password-1');
        assert_true($r64gStatus === 200 && str_contains($r64gBody, 'window.BareBonesStorefront'), "R64 staging (served): with the password the staging storefront answers ({$r64gStatus})\n" . ($r64gStatus === 200 ? '' : substr((string)@file_get_contents($r64gBase . '/server.log'), -1500)));
    } finally {
        proc_terminate($r64gServer);
        proc_close($r64gServer);
        // R68: the suite's own record of this copy goes too (later worker runs would maintain it).
        if (class_exists('StagingRegistry')) foreach (glob(StagingRegistry::dir((string)Security::config()['private_runtime_dir']) . '/' . StagingRegistry::id($r64gAppPlan['target']) . '.*') ?: [] as $r64gFile) @unlink($r64gFile);
    }
}

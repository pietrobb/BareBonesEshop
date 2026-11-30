<?php

// R66 (code review 26): the R64 staging copy and its upgrade trials must stay apart from the live shop.

echo "\n--- R66 high 1: the staging copy has a Redis queue of its own ---\n";
$r66sBase = test_fixture_path('r66-staging-queue');
$r66sLive = $r66sBase . '/www/shop';
$r66sLivePrivate = $r66sBase . '/shop-private';
foreach ([$r66sLive, $r66sLivePrivate] as $r66sDir) if (!is_dir($r66sDir)) mkdir($r66sDir, 0777, true);
$r66sExample = (array)(require dirname(TEST_CLI_DIR) . '/config.example.php');
$r66sRedis = ['host' => 'redis.internal', 'port' => 6380, 'database' => 2, 'password' => 'REDIS-PW', 'timeout' => 2.0, 'prefix' => 'bbe:queue:'];
$r66sLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r66sLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r66sLivePrivate,
    'app_url' => 'https://shop.example', 'jobs_dir' => $r66sLivePrivate . '/jobs',
    'queue' => ['backend' => 'redis', 'lease_seconds' => 120, 'redis' => $r66sRedis],
    'operations' => ['web_worker' => true, 'web_worker_interval' => 60]];
$r66sPlan = static fn(string $target): array => StagingClone::plan($r66sLive, $r66sLiveCfg, $r66sExample,
    ['target' => $target, 'url' => 'https://shop.example/test', 'private_dir' => $r66sBase . '/private-' . basename($target), 'password' => 'staging-password-1']);
$r66sCfg = $r66sPlan($r66sLive . '/test')['config'];
$r66sPrefix = (string)($r66sCfg['queue']['redis']['prefix'] ?? '');
assert_true($r66sPrefix !== 'bbe:queue:' && str_starts_with($r66sPrefix, 'staging-'),
    "R66 staging: the copy's Redis queue prefix is a staging one, not live's bbe:queue: (each ran the other's jobs): {$r66sPrefix}");
assert_true(!str_starts_with($r66sPrefix, 'bbe:queue:') && !str_starts_with('bbe:queue:', $r66sPrefix),
    'R66 staging: neither prefix contains the other (no key of one queue falls under the other)');
assert_true(preg_match('/^[A-Za-z0-9:_-]{1,80}$/', $r66sPrefix) === 1, 'R66 staging: the prefix is one RedisQueue accepts');
assert_equals(array_diff_key($r66sRedis, ['prefix' => 1]), array_diff_key((array)$r66sCfg['queue']['redis'], ['prefix' => 1]),
    'R66 staging: the same Redis server and settings otherwise (the upgrade is tried on the same backend as live)');
assert_equals('redis', $r66sCfg['queue']['backend'] ?? null, 'R66 staging: the backend stays Redis');
$r66sOther = (string)($r66sPlan($r66sBase . '/www/staging2')['config']['queue']['redis']['prefix'] ?? '');
assert_true($r66sOther !== '' && $r66sOther !== $r66sPrefix, 'R66 staging: a second staging copy has yet another prefix');

$r66sBackendFor = static function (array $cfg): string {
    if (!method_exists('JobQueue', 'backendFor')) return 'no JobQueue::backendFor';
    try {
        JobQueue::backendFor($cfg);
        return 'opened';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
$r66sLegacy = $r66sCfg;
$r66sLegacy['queue']['redis']['prefix'] = 'bbe:queue:';
$r66sRefused = $r66sBackendFor($r66sLegacy);
assert_true(str_contains($r66sRefused, 'staging-clone.php --refresh'),
    "R66 staging: a staging config on live's prefix (a copy made before R66) is refused before it connects: {$r66sRefused}");
$r66sLegacy['queue']['redis']['prefix'] = 'shop:';
assert_true(str_contains($r66sBackendFor($r66sLegacy), 'staging-clone.php --refresh'), 'R66 staging: so is any other non-staging prefix');
assert_true(method_exists('StagingClone', 'sharedQueueRefusal') && StagingClone::sharedQueueRefusal($r66sCfg) === null,
    "R66 staging: the clone's own config passes the check");
assert_true(method_exists('StagingClone', 'sharedQueueRefusal') && StagingClone::sharedQueueRefusal($r66sLiveCfg) === null,
    'R66 staging: a live config (no staging section) is never refused');
$r66sFile = $r66sLegacy;
$r66sFile['queue'] = ['backend' => 'file'];
assert_equals('opened', $r66sBackendFor($r66sFile), 'R66 staging: a staging copy on the file queue (jobs_dir moves with it) opens');

// Against a real Redis (CI's service): a job either side queues is never pulled by the other.
$r66sHost = (string)(getenv('TEST_REDIS_HOST') ?: '');
if (!class_exists('Redis') || $r66sHost === '') {
    if (getenv('BAREBONES_REQUIRE_REDIS_TEST') === '1') assert_true(false, 'R66 staging: BAREBONES_REQUIRE_REDIS_TEST=1 needs ext-redis and TEST_REDIS_HOST');
    else print "  [SKIP] R66 staging queue against a live Redis (load ext-redis and set TEST_REDIS_HOST)\n";
} else {
    $r66sRun = 'r66s' . bin2hex(random_bytes(4)) . ':';
    $r66sConn = ['host' => $r66sHost, 'port' => (int)(getenv('TEST_REDIS_PORT') ?: 6379), 'database' => 0, 'password' => '', 'timeout' => 2.0];
    $r66sLiveQueue = new RedisQueue(['prefix' => $r66sRun . 'bbe:queue:'] + $r66sConn);
    $r66sStagingQueue = JobQueue::backendFor(['staging' => ['enabled' => true],
        'queue' => ['backend' => 'redis', 'redis' => ['prefix' => $r66sPrefix . $r66sRun] + $r66sConn]]);
    try {
        $r66sLiveJob = $r66sLiveQueue->push('payment_refund', ['order_id' => 123]);
        $r66sStagingJob = $r66sStagingQueue->push('email_send', ['order_id' => 123]);
        assert_equals([$r66sStagingJob], array_column($r66sStagingQueue->pull(50), 'id'), "R66 staging: staging's worker pulls only staging's job, never live's refund");
        assert_equals([$r66sLiveJob], array_column($r66sLiveQueue->pull(50), 'id'), "R66 staging: live's worker pulls only live's job, never staging's e-mail");
    } finally {
        $r66sClean = new Redis();
        $r66sClean->connect($r66sConn['host'], $r66sConn['port'], 2.0);
        foreach ([$r66sRun . 'bbe:queue:*', $r66sPrefix . $r66sRun . '*'] as $r66sPattern) {
            $r66sKeys = $r66sClean->keys($r66sPattern);
            if ($r66sKeys) $r66sClean->del($r66sKeys);
        }
        $r66sClean->close();
    }
}

echo "\n--- R66 high 2: post-upgrade reports are private and hold no secrets ---\n";
$r66rRoot = dirname(TEST_CLI_DIR);
$r66rBase = test_fixture_path('r66-live-report');
mkdir($r66rBase . '/private', 0777, true);
mkdir($r66rBase . '/www', 0777, true);
$r66rHas = method_exists('LiveScenarioReport', 'reportDir');
$r66rDir = static function (?string $option, ?array $config) use ($r66rRoot, $r66rHas): string {
    if (!$r66rHas) return 'no LiveScenarioReport::reportDir';
    try {
        return LiveScenarioReport::reportDir($r66rRoot, $option, $config);
    } catch (InvalidArgumentException $e) {
        return 'refused: ' . $e->getMessage();
    }
};
$r66rCfg = ['private_runtime_dir' => $r66rBase . '/private', 'operations' => ['document_root' => $r66rBase . '/www']];
$r66rDefault = str_replace('\\', '/', $r66rDir(null, $r66rCfg));
assert_true(str_starts_with($r66rDefault, str_replace('\\', '/', $r66rBase) . '/private/live-reports/') && preg_match('#/\d{8}-\d{6}-[a-f0-9]{16}$#', $r66rDefault) === 1,
    "R66 live report: by default in the shop's private directory with an unguessable name (was <shop>/live-report/<time>): {$r66rDefault}");
assert_true($r66rHas && $r66rDir(null, $r66rCfg) !== $r66rDefault, 'R66 live report: two runs in the same second get different directories');
$r66rTemp = str_replace('\\', '/', $r66rDir(null, null));
assert_true(str_starts_with($r66rTemp, rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/bbe-live-reports-'),
    "R66 live report: without a shop config, a per-user directory in the temp directory (never the shop tree): {$r66rTemp}");
foreach ([
    'the shop tree' => $r66rRoot . '/live-report/x',
    'the shop tree itself' => $r66rRoot,
    'the document root' => $r66rBase . '/www/reports',
    'a relative path' => 'live-report/x',
    'a path with ..' => $r66rBase . '/private/../www/x',
] as $r66rCase => $r66rOption) {
    assert_true(str_starts_with($r66rDir($r66rOption, $r66rCfg), 'refused: '), "R66 live report: --report-dir in {$r66rCase} is refused");
}
assert_equals($r66rBase . '/private/mine', $r66rDir($r66rBase . '/private/mine', $r66rCfg), 'R66 live report: --report-dir outside the shop and the web root is used as given');
if ($r66rHas && DIRECTORY_SEPARATOR === '/') {
    $r66rMade = $r66rBase . '/private/live-reports/run';
    $r66rUmask = umask(0022);
    LiveScenarioReport::createReportDir($r66rMade);
    umask($r66rUmask);
    assert_equals('0700', sprintf('%04o', fileperms($r66rMade) & 0777), 'R66 live report: the run directory is 0700 (was 0775)');
    assert_equals('0700', sprintf('%04o', fileperms(dirname($r66rMade)) & 0777), 'R66 live report: so is the live-reports directory');
    symlink($r66rBase . '/www', $r66rBase . '/private/linked');
    $r66rLinked = '';
    try {
        LiveScenarioReport::createReportDir($r66rBase . '/private/linked/run');
    } catch (RuntimeException $e) {
        $r66rLinked = $e->getMessage();
    }
    assert_true(str_contains($r66rLinked, 'symbolic link') && !is_dir($r66rBase . '/www/run'), 'R66 live report: a report directory under a symbolic link is refused');
}

// Secrets Playwright copies into the text files (page errors, URLs, the JSON report) are taken out.
$r66rSecretDir = $r66rBase . '/private/redact';
mkdir($r66rSecretDir . '/artifacts/x', 0777, true);
$r66rToken = str_repeat('T', 20) . 'synthetic/+=token' . str_repeat('k', 12);
$r66rBasic = 'staging:Basic-Pass/word+1';
$r66rAccount = 'Customer "pw" 9';
file_put_contents($r66rSecretDir . '/results.json', json_encode(['error' => "token {$r66rToken} pw {$r66rAccount}", 'url' => 'https://x/?t=' . rawurlencode($r66rToken)]));
file_put_contents($r66rSecretDir . '/artifacts/x/error-context.md', 'Authorization: Basic ' . base64_encode($r66rBasic) . "\nx-barebones-synthetic: {$r66rToken}");
file_put_contents($r66rSecretDir . '/report.md', 'nothing secret');
$r66rChanged = $r66rHas ? LiveScenarioReport::redact($r66rSecretDir, [$r66rToken, $r66rBasic, 'Basic-Pass/word+1', $r66rAccount, '']) : 0;
$r66rAll = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r66rSecretDir, FilesystemIterator::SKIP_DOTS)) as $r66rFile) $r66rAll .= (string)file_get_contents($r66rFile->getPathname());
assert_equals(2, $r66rChanged, 'R66 live report: the two files holding secrets are redacted, the clean one is left alone');
foreach (['the token' => $r66rToken, 'the URL-encoded token' => rawurlencode($r66rToken), 'the Basic header' => base64_encode($r66rBasic),
    'the staging password' => 'Basic-Pass/word+1', 'the account password (JSON-escaped)' => substr((string)json_encode($r66rAccount), 1, -1)] as $r66rWhat => $r66rSecret) {
    assert_true(!str_contains($r66rAll, $r66rSecret), "R66 live report: {$r66rWhat} is not in the report files");
}

// Playwright traces (every request header and typed password) only on request; the web server denies old report folders.
$r66rPw = (string)file_get_contents($r66rRoot . '/tests/live/playwright.config.js');
assert_true(str_contains($r66rPw, "trace: process.env.LIVE_TRACE === '1' ? 'retain-on-failure' : 'off'") && !str_contains($r66rPw, "path.join(process.cwd(), 'live-report')"),
    'R66 live report: Playwright keeps no trace unless LIVE_TRACE=1, and never writes under the shop');
preg_match('#^RewriteRule (\^\(\?:storage\S+) - \[F#m', (string)file_get_contents($r66rRoot . '/.htaccess'), $r66rApache);
preg_match('#location ~\* (\^/\(\?:storage\S+) \{ return 403; \}#', (string)file_get_contents($r66rRoot . '/deploy/nginx.conf'), $r66rNginx);
assert_true(isset($r66rApache[1]) && preg_match('#' . $r66rApache[1] . '#i', 'live-report/20261130-101500/artifacts/trace.zip') === 1, 'R66 live report: .htaccess denies live-report/');
assert_true(isset($r66rNginx[1]) && preg_match('#' . $r66rNginx[1] . '#i', '/live-report/20261130-101500/report.md') === 1, 'R66 live report: deploy/nginx.conf denies /live-report/');

// The runner itself refuses a report directory under the shop before it creates anything.
$r66rUnder = $r66rRoot . '/live-report/r66-' . bin2hex(random_bytes(4));
$r66rProc = proc_open([PHP_BINARY, TEST_CLI_DIR . '/live-scenarios.php', '--url=https://shop.example', '--report-dir=' . $r66rUnder],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r66rPipes, null, getenv());
fclose($r66rPipes[0]);
$r66rOut = stream_get_contents($r66rPipes[1]) . stream_get_contents($r66rPipes[2]);
fclose($r66rPipes[1]);
fclose($r66rPipes[2]);
$r66rCode = proc_close($r66rProc);
$r66rCreated = is_dir($r66rUnder);
if ($r66rCreated) @rmdir($r66rUnder);
assert_true($r66rCode === 2 && str_contains($r66rOut, 'which the web server may serve') && !$r66rCreated,
    "R66 live report: cli/live-scenarios.php refuses --report-dir under the shop and creates nothing there (exit {$r66rCode}): {$r66rOut}");

echo "\n--- R66 high 3: the staging clone never writes through a link planted in the staging tree ---\n";
if (DIRECTORY_SEPARATOR !== '/') {
    print "  [SKIP] R66 staging links (POSIX symbolic links)\n";
} else {
    $r66lBase = test_fixture_path('r66-staging-links');
    $r66lLive = $r66lBase . '/www/shop';
    $r66lLivePrivate = $r66lBase . '/shop-private';
    $r66lTarget = $r66lBase . '/www/test';
    $r66lPrivate = $r66lBase . '/shop-private-staging';
    $r66lVictim = $r66lBase . '/victim';
    foreach ([
        $r66lLive . '/index.php' => '<?php // shop', $r66lLive . '/src/Shop.php' => '<?php', $r66lLive . '/themes/t/x.css' => '/* live css */',
        $r66lLive . '/config.php' => '<?php return [];', $r66lLivePrivate . '/stores.json' => '{"stores":{"live":1}}',
        $r66lVictim . '/authorized_keys' => "ssh-ed25519 AAAA root-only\n", $r66lVictim . '/shadow' => 'root:x:',
    ] as $r66lFile => $r66lContent) {
        if (!is_dir(dirname($r66lFile))) mkdir(dirname($r66lFile), 0777, true);
        file_put_contents($r66lFile, $r66lContent);
    }
    mkdir($r66lLivePrivate . '/db', 0777, true);
    $r66lDb = new PDO('sqlite:' . $r66lLivePrivate . '/db/shop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r66lDb->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
    $r66lDb = null;
    $r66lCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r66lLivePrivate . '/db/shop.sqlite', 'private_runtime_dir' => $r66lLivePrivate,
        'app_url' => 'https://shop.example', 'jobs_dir' => $r66lLivePrivate . '/jobs'];
    $r66lOpts = ['target' => $r66lTarget, 'url' => 'https://shop.example/test', 'private_dir' => $r66lPrivate, 'password' => 'staging-password-1'];
    StagingClone::run(StagingClone::plan($r66lLive, $r66lCfg, $r66sExample, $r66lOpts), static function (string $line): void {});
    $r66lVictims = static function () use ($r66lVictim): array {
        $files = scandir($r66lVictim) ?: [];
        sort($files);
        return [$files, (string)file_get_contents($r66lVictim . '/authorized_keys'), (string)file_get_contents($r66lVictim . '/shadow')];
    };
    $r66lBefore = $r66lVictims();

    // What the web user (who can write the staging tree) plants before the next --refresh.
    $r66lPlant = static function (string $link, string $to): void {
        if (is_link($link) || is_file($link)) unlink($link);
        elseif (is_dir($link)) {
            foreach (array_reverse(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($link, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST), false)) as $r66lEntry) {
                $r66lEntry->isDir() && !$r66lEntry->isLink() ? rmdir($r66lEntry->getPathname()) : unlink($r66lEntry->getPathname());
            }
            rmdir($link);
        }
        symlink($to, $link);
    };
    $r66lRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $r66lPlant($r66lTarget . '/config.php.tmp', $r66lVictim . '/authorized_keys');
    $r66lPlant($r66lTarget . '/index.php', $r66lVictim . '/shadow');
    $r66lPlant($r66lPrivate . '/stores.json', $r66lVictim . '/authorized_keys');
    $r66lPlant($r66lPrivate . '/' . MailSettings::FILE, $r66lVictim . '/shadow');
    unlink($r66lPrivate . '/db/shop.sqlite');
    $r66lPlant($r66lPrivate . '/db/shop.sqlite', $r66lVictim . '/new.sqlite');
    $r66lPlant($r66lTarget . '/src', $r66lVictim);
    $r66lRefresh = StagingClone::plan($r66lLive, $r66lCfg, $r66sExample, $r66lOpts + ['refresh' => true]);
    $r66lError = '';
    try {
        StagingClone::run($r66lRefresh, static function (string $line): void {});
    } catch (Throwable $e) {
        $r66lError = $e->getMessage();
    }
    // Root does not even start where links out of the tree are (cli_not_root_only()); another account writes around them.
    assert_true($r66lRoot ? str_contains($r66lError, 'Running as root') : $r66lError === '',
        "R66 staging links: a refresh over planted file links " . ($r66lRoot ? 'is refused to root' : 'completes') . ": {$r66lError}");
    assert_equals($r66lBefore, $r66lVictims(), 'R66 staging links: no file outside the staging tree was written or created (config.php.tmp, index.php, stores.json, mail.json, the database and src/ all pointed out of it)');
    if (!$r66lRoot) {
        foreach ([$r66lTarget . '/config.php', $r66lTarget . '/index.php', $r66lTarget . '/src', $r66lPrivate . '/stores.json', $r66lPrivate . '/' . MailSettings::FILE, $r66lPrivate . '/db/shop.sqlite'] as $r66lPath) {
            assert_true(!is_link($r66lPath) && file_exists($r66lPath), 'R66 staging links: ' . basename($r66lPath) . ' is a real file or directory of the copy again');
        }
        assert_true(is_array(require $r66lTarget . '/config.php') && (string)file_get_contents($r66lPrivate . '/stores.json') === '{"stores":{"live":1}}',
            'R66 staging links: with the staging config and the live store settings in it');
    }

    // A directory link where the copy must write: refused, nothing written through it.
    $r66lPlant($r66lTarget . '/cache', $r66lVictim);
    $r66lPlant($r66lPrivate . '/secrets', $r66lVictim);
    $r66lError = '';
    try {
        StagingClone::run(StagingClone::plan($r66lLive, $r66lCfg, $r66sExample, $r66lOpts + ['refresh' => true]), static function (string $line): void {});
    } catch (Throwable $e) {
        $r66lError = $e->getMessage();
    }
    assert_true(str_contains($r66lError, 'symbolic link'), "R66 staging links: a directory replaced by a link is refused (to root too): {$r66lError}");
    assert_equals($r66lBefore, $r66lVictims(), 'R66 staging links: and nothing was written through it');

    // The target or the private directory given as a link is refused (realpath took the copy to wherever it pointed).
    symlink($r66lVictim, $r66lBase . '/www/linked');
    $r66lLinked = '';
    try {
        StagingClone::plan($r66lLive, $r66lCfg, $r66sExample, ['target' => $r66lBase . '/www/linked'] + $r66lOpts);
    } catch (InvalidArgumentException $e) {
        $r66lLinked = $e->getMessage();
    }
    assert_true(str_contains($r66lLinked, 'symbolic link'), "R66 staging links: a target that is a link is refused: {$r66lLinked}");

    // Root makes no copy where another account can plant links (it switches to the directories' owner otherwise).
    if ($r66lRoot) {
        $r66lOpen = $r66lBase . '/open';
        mkdir($r66lOpen . '/test', 0777, true);
        chmod($r66lOpen, 0777);
        chmod($r66lOpen . '/test', 0777);
        $r66lError = '';
        try {
            StagingClone::run(StagingClone::plan($r66lLive, $r66lCfg, $r66sExample, ['target' => $r66lOpen . '/test', 'private_dir' => $r66lOpen . '/private'] + $r66lOpts),
                static function (string $line): void {});
        } catch (Throwable $e) {
            $r66lError = $e->getMessage();
        }
        assert_true(str_contains($r66lError, 'Running as root') && !is_file($r66lOpen . '/test/config.php'),
            "R66 staging links: root refuses a root-owned staging tree other accounts can write: {$r66lError}");
    } else {
        print "  [SKIP] R66 staging links as root (run as root, as CI's root job does)\n";
    }
}

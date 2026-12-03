<?php

// R71 (review round 30, high 2): the staging clone/refresh and the purge of an expired copy checked a path and then used
// it (unlink, VACUUM INTO, new PDO, scandir). The staging account, which owns the copy's private directory, swapped db/
// (or logs/) for a link to live's directory in between: live's shop.sqlite was deleted (28 of 553 runs) and detach()
// cleared live's queue_jobs and disabled its feeds (151 of 183). Deterministic here: StagingClone::setRaceHook() makes the
// swap exactly between the check and the use. And a copy whose directories another account may write is refused.
// Needs symlinks and POSIX (Linux CI); skipped on Windows.
echo "\n--- R71 staging: db/ or logs/ swapped for a link to live between check and use; copy writable by another account ---\n";
$r71rCan = PHP_OS_FAMILY !== 'Windows' && function_exists('symlink') && function_exists('posix_geteuid');
if (!$r71rCan) {
    print "  [SKIP] R71 staging race (needs symlinks and POSIX)\n";
} else {
    $r71rRoot = dirname(TEST_CLI_DIR);
    $r71rExample = (array)(require $r71rRoot . '/config.example.php');
    $r71rBase = test_fixture_path('r71-staging-race');
    $r71rLive = $r71rBase . '/www/shop';
    $r71rLivePrivate = $r71rBase . '/shop-private';
    $r71rTarget = $r71rLive . '/test';
    $r71rPrivate = $r71rBase . '/shop-private-staging';
    $r71rFail = static fn(string $case, Throwable $e) => assert_true(false, 'R71 staging race ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    foreach ([$r71rLive . '/src', $r71rLivePrivate . '/db', $r71rLivePrivate . '/backups'] as $r71rDir) @mkdir($r71rDir, 0755, true);
    chmod($r71rLivePrivate, 0700);
    file_put_contents($r71rLive . '/index.php', '<?php // shop');
    copy($r71rRoot . '/config.example.php', $r71rLive . '/config.example.php');
    file_put_contents($r71rLivePrivate . '/backups/live-backup.sql', 'LIVE BACKUP');
    $r71rLiveFile = $r71rLivePrivate . '/db/shop.sqlite';
    $r71rLiveDb = new PDO('sqlite:' . $r71rLiveFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r71rLiveDb->exec('CREATE TABLE gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
    $r71rLiveDb->exec('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY, type TEXT)');
    $r71rLiveDb->exec('CREATE TABLE feeds (id INTEGER PRIMARY KEY, enabled INTEGER)');
    $r71rLiveDb->exec("INSERT INTO queue_jobs (type) VALUES ('live-1'), ('live-2'), ('live-3')");
    $r71rLiveDb->exec('INSERT INTO feeds (enabled) VALUES (1)');
    $r71rLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r71rLiveFile, 'private_runtime_dir' => $r71rLivePrivate, 'app_url' => 'https://shop.example',
        'jobs_dir' => $r71rLivePrivate . '/jobs', 'admin_identity_key' => str_repeat('ab', 32)];
    $r71rOpts = ['target' => $r71rTarget, 'url' => 'https://shop.example/test', 'password' => 'staging-password-1'];
    // Live as it must stay: its database file with its jobs and feed, and its backup.
    $r71rLiveState = static function () use ($r71rLiveFile, $r71rLivePrivate): array {
        clearstatcache();
        if (!is_file($r71rLiveFile)) return ['live database deleted'];
        $db = new PDO('sqlite:' . $r71rLiveFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        return [(int)$db->query('SELECT COUNT(*) FROM queue_jobs')->fetchColumn(), (int)$db->query('SELECT SUM(enabled) FROM feeds')->fetchColumn(),
            is_file($r71rLivePrivate . '/backups/live-backup.sql')];
    };
    $r71rIntact = [3, 1, true];
    // The staging account's move: its entry $name swapped for a link to live's directory $to (the real one set aside).
    $r71rSwap = static function (string $name, string $to): void {
        if (is_link($name) || file_exists($name)) rename($name, $name . '-aside-' . bin2hex(random_bytes(3)));
        symlink($to, $name);
    };
    $r71rRefresh = static function () use ($r71rLive, $r71rLiveCfg, $r71rExample, $r71rOpts): string {
        try {
            StagingClone::run(StagingClone::plan($r71rLive, $r71rLiveCfg, $r71rExample, ['refresh' => true, 'password' => ''] + $r71rOpts), static function (string $line): void {});
            return 'done';
        } catch (Throwable $e) {
            return 'refused: ' . $e->getMessage();
        }
    };
    $r71rHook = method_exists(StagingClone::class, 'setRaceHook');
    assert_true($r71rHook, 'R71 high 2: StagingClone has a hook between a path\'s check and its use (the swap below lands exactly there)');
    try {
        StagingClone::run(StagingClone::plan($r71rLive, $r71rLiveCfg, $r71rExample, $r71rOpts), static function (string $line): void {});
        assert_true(is_file($r71rPrivate . '/db/shop.sqlite'), 'R71 setup: the copy is made');
    } catch (Throwable $e) {
        $r71rFail('clone', $e);
    }

    if ($r71rHook) {
        // 1. Refresh: db/ swapped after the old database went and the snapshot was written, before it is opened.
        $r71rFired = [];
        StagingClone::setRaceHook(static function (string $point, string $path) use (&$r71rFired, $r71rSwap, $r71rPrivate, $r71rLivePrivate): void {
            if ($point === 'open' && $r71rFired === []) {
                $r71rFired[] = $point;
                $r71rSwap($r71rPrivate . '/db', $r71rLivePrivate . '/db');
            }
        });
        $r71rResult = $r71rRefresh();
        StagingClone::setRaceHook(null);
        assert_true($r71rFired === ['open'] && str_starts_with($r71rResult, 'refused'), "R71 high 2: a refresh whose db/ became a link before the open stops ({$r71rResult})");
        assert_equals($r71rIntact, $r71rLiveState(), 'R71 high 2: ... and detach() did not run on live\'s database (its jobs and feed kept)');
        if (is_link($r71rPrivate . '/db')) unlink($r71rPrivate . '/db');

        // 2. Refresh: db/ swapped just before the old database is deleted — only the link goes, the refresh completes.
        $r71rFired = [];
        StagingClone::setRaceHook(static function (string $point, string $path) use (&$r71rFired, $r71rSwap, $r71rPrivate, $r71rLivePrivate): void {
            if ($point === 'discard' && $path === $r71rPrivate . '/db' && $r71rFired === []) {
                $r71rFired[] = $point;
                $r71rSwap($r71rPrivate . '/db', $r71rLivePrivate . '/db');
            }
        });
        $r71rResult = $r71rRefresh();
        StagingClone::setRaceHook(null);
        assert_equals([['discard'], 'done', $r71rIntact], [$r71rFired, $r71rResult, $r71rLiveState()],
            'R71 high 2: a db/ swapped for a link to live\'s just before the old copy is deleted loses only the link; live\'s database stays');
        assert_true(is_dir($r71rPrivate . '/db') && !is_link($r71rPrivate . '/db') && is_file($r71rPrivate . '/db/shop.sqlite'), 'R71 high 2: ... and the copy has its own database again');

        // 3. Purge of the expired copy: db/ and logs/ swapped between purgeRefusal() and the deletes.
        @mkdir($r71rPrivate . '/logs', 0700, true);
        file_put_contents($r71rPrivate . '/logs/staging.log', 'staging');
        $r71rFired = [];
        StagingClone::setRaceHook(static function (string $point, string $path) use (&$r71rFired, $r71rSwap, $r71rPrivate, $r71rLivePrivate): void {
            if ($point !== 'discard') return;
            if ($path === $r71rPrivate . '/db' && !in_array('db', $r71rFired, true)) {
                $r71rFired[] = 'db';
                $r71rSwap($r71rPrivate . '/db', $r71rLivePrivate . '/db');
            } elseif ($path === $r71rPrivate . '/logs' && !in_array('logs', $r71rFired, true)) {
                $r71rFired[] = 'logs';
                $r71rSwap($r71rPrivate . '/logs', $r71rLivePrivate . '/backups');
            }
        });
        try {
            $r71rMaintained = StagingClone::maintainAll($r71rLive, $r71rLiveCfg, $r71rLiveDb, [], null, static fn(array $e): array => ['customers' => 0, 'guests' => 0, 'skipped' => 0],
                time() + 400 * 86400);
        } catch (Throwable $e) {
            $r71rMaintained = [];
            $r71rFail('purge', $e);
        }
        StagingClone::setRaceHook(null);
        sort($r71rFired);
        assert_equals([['db', 'logs'], $r71rIntact], [$r71rFired, $r71rLiveState()],
            'R71 high 2: the purge with db/ and logs/ swapped for links to live\'s (database, backups) deletes neither live\'s database nor its backup');
        assert_true(($r71rMaintained[$r71rTarget]['error'] ?? 'none') === '' && (StagingRegistry::find($r71rLivePrivate, $r71rTarget)['purged_at'] ?? '') !== '',
            'R71 high 2: ... and the copy is purged (' . json_encode($r71rMaintained[$r71rTarget] ?? null) . ')');
        foreach (['db', 'logs'] as $r71rEntry) if (is_link($r71rPrivate . '/' . $r71rEntry)) unlink($r71rPrivate . '/' . $r71rEntry);
    }

    // 4. A copy another account may change is not touched: private directory writable by the group, or not this account's.
    if (method_exists(StagingClone::class, 'foreignWritable')) {
        chmod($r71rPrivate, 0770);
        $r71rResult = $r71rRefresh();
        chmod($r71rPrivate, 0700);
        assert_true(str_contains($r71rResult, 'refused') && str_contains($r71rResult, $r71rPrivate) && str_contains($r71rResult, 'another account'),
            "R71 high 2: a refresh of a copy whose private directory the group may write is refused ({$r71rResult})");
        assert_equals($r71rIntact, $r71rLiveState(), 'R71 high 2: ... live untouched');
        assert_equals(null, StagingClone::foreignWritable($r71rPrivate), 'R71 high 2: this account\'s own 0700 private directory is accepted');
        if (posix_geteuid() !== 0) {
            assert_true(str_contains((string)StagingClone::foreignWritable('/'), 'another account') || str_contains((string)StagingClone::foreignWritable('/'), 'refused'),
                'R71 high 2: a directory of another account (/, root\'s, for a non-root run) is refused as the place to delete in');
        }
    } else {
        assert_true(false, 'R71 high 2: StagingClone::foreignWritable() refuses a copy another account may change');
    }

    // 5. FileSystem::removeTree (backups, updater, themes): a sub-directory swapped for a link to live's directory just
    //    before it is removed loses only the link; the tree goes, nothing named .removing-* stays.
    $r71rFsHook = method_exists(FileSystem::class, 'setRaceHook');
    assert_true($r71rFsHook, 'R71 high 2: FileSystem::removeTree has a hook before it renames an entry (the swap below lands exactly there)');
    if ($r71rFsHook) {
        $r71rTree = $r71rBase . '/fs-tree';
        @mkdir($r71rTree . '/sub', 0700, true);
        file_put_contents($r71rTree . '/sub/own.txt', 'own');
        file_put_contents($r71rTree . '/top.txt', 'top');
        $r71rFired = [];
        FileSystem::setRaceHook(static function (string $path) use (&$r71rFired, $r71rSwap, $r71rLivePrivate): void {
            // The tree itself is renamed first, so sub/ is reached as .removing-*/sub.
            if (basename($path) === 'sub' && $r71rFired === []) {
                $r71rFired[] = 'sub';
                $r71rSwap($path, $r71rLivePrivate . '/backups');
            }
        });
        FileSystem::removeTree($r71rTree);
        FileSystem::setRaceHook(null);
        clearstatcache();
        // The swap set the real sub/ aside after the listing, so the tree keeps that one entry and gets its name back.
        assert_equals([['sub'], false, false, $r71rIntact, []],
            [$r71rFired, file_exists($r71rTree . '/top.txt'), is_link($r71rTree . '/sub') || file_exists($r71rTree . '/sub'), $r71rLiveState(), glob($r71rBase . '/.removing-*') ?: []],
            'R71 high 2: removeTree with sub/ swapped for a link to live\'s backups removes only the link and the listed files (live\'s backup kept, the tree\'s name back)');
        FileSystem::removeTree($r71rTree);
        clearstatcache();
        assert_true(!file_exists($r71rTree), 'R71 high 2: ... and a second removeTree removes the rest');
    }
}

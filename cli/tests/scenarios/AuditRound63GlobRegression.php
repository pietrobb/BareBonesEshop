<?php

// Review round 28 (R63), finding 8 (goal #667): a configured path went into glob() unescaped. With the SQLite database at
// /x/shop[1]/db the [1] was a character class: the doctor listed the restore copies of /x/shop1 and the restore sweep
// deleted them; migrations, jobs and backups under such a directory were not found at all.
echo "\n--- Audit round 63: paths with glob characters match themselves only ---\n";
if (DIRECTORY_SEPARATOR === '\\') {
    echo "  [SKIP] R63 glob: Windows has no glob escape\n";
} else {
    $r63pRoot = sys_get_temp_dir() . '/bbe-r63-glob-' . bin2hex(random_bytes(4));
    $r63pRm = static function (string $path) use (&$r63pRm): void {
        if (is_link($path) || is_file($path)) { @unlink($path); return; }
        if (!is_dir($path)) return;
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') $r63pRm($path . '/' . $entry);
        }
        @rmdir($path);
    };
    try {
        assert_equals('/x/shop\\[1\\]/a\\*b\\?c\\{d\\}\\\\e', PathPattern::quote('/x/shop[1]/a*b?c{d}\\e'),
            'R63 glob: PathPattern::quote escapes [ ] * ? { } and the backslash');
        assert_equals([__FILE__], glob(PathPattern::quote(__FILE__)) ?: [], 'R63 glob: a quoted plain path still matches itself');

        $r63pOwn = $r63pRoot . '/shop[1]';
        $r63pOther = $r63pRoot . '/shop1';
        mkdir($r63pOwn, 0700, true);
        mkdir($r63pOther, 0700, true);
        $r63pOwnDb = $r63pOwn . '/db';
        $r63pOtherTemp = $r63pOther . '/db.restore-' . str_repeat('a', 12) . '.tmp';
        $r63pOtherRollback = $r63pOther . '/db.pre-restore-' . str_repeat('b', 12) . '.rollback';
        $r63pOwnTemp = $r63pOwnDb . '.restore-' . str_repeat('c', 12) . '.tmp';
        foreach ([$r63pOtherTemp, $r63pOtherRollback, $r63pOwnTemp] as $r63pFile) {
            file_put_contents($r63pFile, 'copy');
            touch($r63pFile, time() - 3600);
        }
        $r63pOwnRecovery = $r63pRoot . '/rec[1]';
        mkdir($r63pOwnRecovery, 0700);
        mkdir($r63pRoot . '/rec1', 0700);
        file_put_contents($r63pRoot . '/rec1/pre-restore-other.sql', '-- dump');
        file_put_contents($r63pRoot . '/rec1/scratch-other.marker', 'other_scratch');
        assert_equals([$r63pOwnTemp], BackupService::restoreLeftovers($r63pOwnRecovery, $r63pOwnDb),
            'R63 doctor: the restore leftovers of /x/shop[1]/db are its own only, not the copies, rollback, dump and scratch database of /x/shop1');

        $r63pPdo = new PDO('sqlite:' . $r63pRoot . '/backup.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        BackupService::init($r63pPdo, ['enabled' => true, 'storage' => 'local', 'storage_dir' => $r63pRoot . '/backups',
            'log_file' => $r63pRoot . '/backup.log'], $r63pRoot);
        $r63pSweep = new ReflectionMethod(BackupService::class, 'sweepRestoreTemps');
        $r63pSweep->setAccessible(true);
        $r63pSweep->invoke(null, $r63pOwnDb, null);
        clearstatcache();
        assert_equals([false, true, true], [file_exists($r63pOwnTemp), file_exists($r63pOtherTemp), file_exists($r63pOtherRollback)],
            'R63 restore: the sweep removes the stale copy of /x/shop[1]/db and leaves those of /x/shop1 (was: deleted)');
        $r63pPdo = null;

        $r63pMigrations = $r63pRoot . '/migrations[1]';
        mkdir($r63pMigrations, 0700);
        mkdir($r63pRoot . '/migrations1', 0700);
        file_put_contents($r63pMigrations . '/20260101000000_own.php', '<?php return [];');
        file_put_contents($r63pRoot . '/migrations1/20260101000001_other.php', '<?php return [];');
        $r63pMigrator = new Migrator(new PDO('sqlite::memory:'), $r63pMigrations, $r63pRoot . '/migrate.lock');
        assert_equals(['20260101000000_own'], array_keys($r63pMigrator->allFiles()),
            'R63 migrations: a migrations directory with [1] in its path lists its own files (was: none, or another directory\'s)');
    } catch (Throwable $e) {
        assert_true(false, 'R63 glob (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        BackupService::reset();
        $r63pRm($r63pRoot);
    }
}

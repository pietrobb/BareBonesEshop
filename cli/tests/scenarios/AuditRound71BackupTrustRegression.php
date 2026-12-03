<?php

// R71 (review round 30, medium 9): an uploaded backup bundle carries its own metadata (date, label), which ordered and
// rotated the shop's backups. Seven bundles dated 2031 made gc() delete every real backup (and each new one at once), the
// scheduler skip its backup ("fresh") and doctor report a backup "0 h ago"; a bundle labelled pre-restore-snapshot made a
// restore prune the snapshot it had just taken. Now an imported bundle is stored as "uploaded", at the upload time.
echo "\n--- R71 medium 9: an uploaded bundle's date and label do not order, rotate or freshen the shop's backups ---\n";
$r71bRoot = sys_get_temp_dir() . '/bbe-r71b-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r71bRm = static function (string $path) use (&$r71bRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r71bRm($path . '/' . $entry);
    }
    @rmdir($path);
};
try {
    $r71bShop = $r71bRoot . '/shop';
    $r71bData = $r71bRoot . '/data';
    @mkdir($r71bShop . '/uploads', 0700, true);
    @mkdir($r71bData, 0700, true);
    file_put_contents($r71bShop . '/config.php', "<?php return ['db_name' => 'r71b'];");
    $r71bDb = $r71bRoot . '/shop.db';
    $r71bPdo = new PDO('sqlite:' . $r71bDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r71bPdo->exec("CREATE TABLE r71b (id INTEGER PRIMARY KEY, note TEXT)");
    $r71bPdo = null;
    $r71bAppCfg = ['private_runtime_dir' => $r71bData, 'jobs_dir' => $r71bData . '/jobs', 'invoice_storage_dir' => $r71bData . '/invoices',
        'uploads_dir' => $r71bShop . '/uploads', 'gdpr_salt_file' => $r71bData . '/gdpr_salt', 'digital_assets_base_dir' => $r71bData . '/downloads'];
    $r71bStorage = $r71bRoot . '/backups';
    BackupAdmin::useBackups($r71bDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 1, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 1, 'pre_migration' => 5, 'manual' => 10, 'manual_max_age_days' => 180],
        'storage_dir' => $r71bStorage, 'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r71bRoot . '/recovery',
        'files' => BackupService::defaultFileSources($r71bAppCfg, $r71bShop)], $r71bShop);
    assert_equals(null, BackupAdmin::unavailable(), 'R71 backup trust fixture: backups can be made');
    BackupService::create(['label' => 'scheduled', 'trigger' => 'cron']);
    $r71bReal = (string)BackupService::create(['label' => 'scheduled', 'trigger' => 'cron'])['remote_path'];

    // Eight bundles somebody made: seven "scheduled" ones dated 2031 and one "pre-restore-snapshot".
    $r71bHeader = new ReflectionMethod(BackupBundle::class, 'header');
    $r71bBundle = static function (string $path, string $label, string $when) use ($r71bHeader, $r71bRoot): string {
        $data = 'r71b-forged-' . $path . str_repeat('x', 300);
        $meta = (string)json_encode(['filename' => basename($path), 'remote_path' => $path, 'timestamp' => $when,
            'created_us' => (new DateTimeImmutable($when))->format('Uu'), 'size_bytes' => strlen($data), 'sha256' => hash('sha256', $data),
            'label' => $label, 'trigger' => 'cron', 'driver' => 'sqlite', 'files_archive' => null]);
        $tar = '';
        foreach ([[$path, $data], [$path . '.meta.json', $meta]] as [$name, $bytes]) {
            $tar .= $r71bHeader->invoke(null, $name, strlen($bytes)) . str_pad($bytes, (int)(ceil(strlen($bytes) / 512) * 512), "\0");
        }
        $file = $r71bRoot . '/' . md5($path) . '.tar';
        file_put_contents($file, $tar . str_repeat("\0", 1024));
        return $file;
    };
    $r71bForged = [];
    for ($i = 1; $i <= 7; $i++) {
        $r71bForged[] = BackupAdmin::import($r71bBundle("2031/01/0{$i}/eshop-2031010{$i}-000000.db", 'scheduled', "2031-01-0{$i}T00:00:00+00:00"), 'r71-test@example.test');
    }
    $r71bForged[] = BackupAdmin::import($r71bBundle('2031/02/01/eshop-20310201-000000.db', BackupService::SNAPSHOT_LABEL, '2031-02-01T00:00:00+00:00'), 'r71-test@example.test');

    $r71bRows = array_column(BackupService::list(), null, 'path');
    $r71bMetas = array_map(static fn(string $path): array => (array)($r71bRows[$path]['meta'] ?? []), $r71bForged);
    assert_equals([array_fill(0, 8, 'uploaded'), array_fill(0, 8, true), 'scheduled', BackupService::SNAPSHOT_LABEL],
        [array_column($r71bMetas, 'label'), array_map(static fn(array $meta): bool => BackupService::rowTime(['meta' => $meta]) <= time() + 5, $r71bMetas),
         $r71bMetas[0]['source_label'] ?? null, $r71bMetas[7]['source_label'] ?? null],
        'R71 medium 9: an uploaded bundle is stored as "uploaded" at the upload time; what it said is kept as source_label');

    $r71bNewest = BackupService::newestBackupTime(['backup_storage_dir' => $r71bStorage, 'backup_storage_adapter' => 'LocalBackupStorage'], $r71bShop);
    assert_equals([$r71bReal, true], [(string)(BackupService::latestRestorePoint()['path'] ?? ''), $r71bNewest !== null && $r71bNewest <= time() + 5],
        'R71 medium 9: the scheduler and doctor see the shop\'s own newest backup, not an uploaded one dated 2031');

    $r71bGc = BackupService::gc();
    $r71bLeft = array_column(BackupService::list(), 'path');
    $r71bNext = (string)BackupService::create(['label' => 'scheduled', 'trigger' => 'cron'])['remote_path'];
    BackupService::gc();
    $r71bAfter = array_column(BackupService::list(), 'path');
    assert_equals([true, [], true, false],
        [in_array($r71bReal, $r71bLeft, true), array_values(array_diff($r71bForged, $r71bLeft)), in_array($r71bNext, $r71bAfter, true), in_array($r71bReal, $r71bAfter, true)],
        'R71 medium 9: gc keeps the newest real backup and the uploaded ones (as manual backups); the next backup replaces the real one, not deleted at once ('
        . json_encode($r71bGc['deleted'] ?? null) . ')');
} catch (Throwable $e) {
    assert_true(false, 'R71 backup trust (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $r71bRm($r71bRoot);
}

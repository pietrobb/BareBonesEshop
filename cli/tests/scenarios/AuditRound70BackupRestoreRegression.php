<?php

// R70 (review round 29, mediums 1 and 2): a backup downloaded from Admin → Backups was the .db or .files.tar alone, which
// cli/restore.php refused (no .meta.json), and a merchant without a command line had no restore at all. The download was
// first copied in full to the system temp directory, where an interrupted download left it (config.php and the customers).
// Now: one bundle (BackupBundle) with the database, the files archive and their metadata, streamed from the storage;
// importable (cli/restore.php --import, Admin → Backups upload) and restorable from the admin (RestoreRun).
echo "\n--- R70 backups: the downloaded bundle restores, the admin restores, nothing is left in /tmp ---\n";
if (!class_exists('R70NonLocalBackupStorage') && interface_exists('BackupStorage')) {
    /** A storage that is not LocalBackupStorage: the download stages its copy privately. */
    final class R70NonLocalBackupStorage implements BackupStorage
    {
        private LocalBackupStorage $inner;
        public function __construct(string $root) { $this->inner = new LocalBackupStorage($root); }
        public function put(string $localPath, string $remotePath, array $meta): void { $this->inner->put($localPath, $remotePath, $meta); }
        public function get(string $remotePath, string $localPath): void { $this->inner->get($remotePath, $localPath); }
        public function delete(string $remotePath): void { $this->inner->delete($remotePath); }
        public function list(string $prefix = ''): array { return $this->inner->list($prefix); }
    }
}
$r70bRoot = sys_get_temp_dir() . '/bbe-r70b-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r70bRm = static function (string $path) use (&$r70bRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r70bRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r70bStaged = static fn(): array => glob(sys_get_temp_dir() . '/bbe-backup-*') ?: [];
try {
    if (!class_exists('BackupBundle') || !class_exists('RestoreRun')) throw new RuntimeException('no backup bundle (BackupBundle) or admin restore (RestoreRun)');
    $r70bShop = $r70bRoot . '/shop';
    $r70bData = $r70bRoot . '/data';
    @mkdir($r70bShop . '/uploads', 0700, true);
    @mkdir($r70bData, 0700, true);
    file_put_contents($r70bShop . '/config.php', "<?php return ['db_name' => 'r70b'];");
    file_put_contents($r70bShop . '/uploads/logo.png', 'r70b-logo-v1');
    $r70bDb = $r70bRoot . '/shop.db';
    $r70bPdo = new PDO('sqlite:' . $r70bDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r70bPdo->exec("CREATE TABLE r70b (id INTEGER PRIMARY KEY, note TEXT)");
    $r70bPdo->exec("INSERT INTO r70b (note) VALUES ('before')");
    $r70bPdo = null;
    $r70bAppCfg = ['private_runtime_dir' => $r70bData, 'jobs_dir' => $r70bData . '/jobs', 'invoice_storage_dir' => $r70bData . '/invoices',
        'uploads_dir' => $r70bShop . '/uploads', 'gdpr_salt_file' => $r70bData . '/gdpr_salt', 'digital_assets_base_dir' => $r70bData . '/downloads'];
    $r70bConfig = static fn(string $storage, string $adapter = 'LocalBackupStorage'): array => ['enabled' => true, 'storage' => 'local', 'compression' => false,
        'auto_gc_on_backup' => false, 'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $storage,
        'storage_adapter' => $adapter, 'recovery_dir' => $r70bRoot . '/recovery', 'files' => BackupService::defaultFileSources($r70bAppCfg, $r70bShop)];
    BackupAdmin::useBackups($r70bDb, $r70bConfig($r70bRoot . '/backups'), $r70bShop);
    $r70bMeta = BackupAdmin::create('r70-test@example.test');
    $r70bPath = (string)$r70bMeta['remote_path'];

    // R69's download left its plain copy (tempnam 'bbe-backup-XXXXXX') for good: a download removes an hour-old one.
    $r70bOld = sys_get_temp_dir() . '/bbe-backup-R70o' . bin2hex(random_bytes(1));
    $r70bNew = sys_get_temp_dir() . '/bbe-backup-R70n' . bin2hex(random_bytes(1));
    foreach ([$r70bOld, $r70bNew] as $r70bCopy) { file_put_contents($r70bCopy, 'r70b-plain-copy'); @chmod($r70bCopy, 0600); }
    touch($r70bOld, time() - 7200);

    // The download: one bundle with the database, the files archive and both metadata files, read in place.
    $r70bBefore = array_values(array_diff($r70bStaged(), [$r70bOld]));
    $r70bBundle = $r70bRoot . '/download.tar';
    $r70bOut = fopen($r70bBundle, 'wb');
    $r70bSent = BackupAdmin::sendBundle($r70bPath, 'r70-test@example.test', $r70bOut);
    fclose($r70bOut);
    $r70bTar = (string)file_get_contents($r70bBundle);
    $r70bNames = [];
    for ($r70bAt = 0; $r70bAt + 512 <= strlen($r70bTar) && trim(substr($r70bTar, $r70bAt, 512), "\0") !== '';) {
        $r70bNames[] = rtrim(substr($r70bTar, $r70bAt, 100), "\0");
        $r70bAt += 512 + (int)(ceil(octdec(trim(substr($r70bTar, $r70bAt + 124, 12), " \0")) / 512) * 512);
    }
    assert_equals([true, [$r70bPath, $r70bPath . '.meta.json', $r70bPath . '.files.tar', $r70bPath . '.files.tar.meta.json'], $r70bBefore, null],
        [$r70bSent, $r70bNames, $r70bStaged(), BackupAdmin::downloadable($r70bPath . '.files.tar')],
        'R70 medium 1/2: the download is one bundle (database, files archive and their metadata) streamed from the storage, no copy in the temp directory');
    assert_equals([false, true], [file_exists($r70bOld), file_exists($r70bNew)],
        'R70 medium 2: a download removes the hour-old plain copy an interrupted R69 download left in the temp directory, not a fresh one');

    // A storage read through a staged copy: a cut-off download (the receiver gone) leaves no copy behind either.
    BackupAdmin::useBackups($r70bDb, $r70bConfig($r70bRoot . '/backups', 'R70NonLocalBackupStorage'), $r70bShop);
    $r70bGone = fopen('php://memory', 'rb');
    $r70bCut = BackupAdmin::sendBundle($r70bPath, 'r70-test@example.test', $r70bGone);
    fclose($r70bGone);
    assert_equals([false, $r70bBefore], [$r70bCut, $r70bStaged()],
        'R70 medium 2: an interrupted download of a staged backup removes its private copy (was: a full plain copy left in /tmp)');

    // The bundle is a stored backup again on another server: checked against its metadata, then restorable.
    BackupAdmin::useBackups($r70bDb, $r70bConfig($r70bRoot . '/other-server'), $r70bShop);
    $r70bImported = BackupAdmin::import($r70bBundle, 'r70-test@example.test');
    $r70bAgain = BackupAdmin::import($r70bBundle, 'r70-test@example.test');
    $r70bListed = array_column(BackupAdmin::restorePoints(), 'files', 'path');
    $r70bRefused = [];
    $r70bBroken = [
        'damaged' => substr_replace($r70bTar, $r70bTar[1024 + 200] === 'x' ? 'y' : 'x', 1024 + 200, 1),
        'no metadata' => substr($r70bTar, 0, 512 + (int)(ceil((int)$r70bMeta['size_bytes'] / 512) * 512)) . str_repeat("\0", 1024),
        'cut off' => substr($r70bTar, 0, 700),
        'not a tar' => str_repeat('A', 2048),
    ];
    foreach ($r70bBroken as $r70bKind => $r70bBytes) {
        file_put_contents($r70bRoot . '/broken.tar', $r70bBytes);
        try {
            BackupAdmin::useBackups($r70bDb, $r70bConfig($r70bRoot . '/third-server-' . md5($r70bKind)), $r70bShop);
            BackupAdmin::import($r70bRoot . '/broken.tar', 'r70-test@example.test');
            $r70bRefused[$r70bKind] = false;
        } catch (RuntimeException $e) {
            $r70bRefused[$r70bKind] = BackupAdmin::restorePoints() === [];
        }
    }
    assert_equals([$r70bPath, $r70bPath, [$r70bPath => $r70bPath . '.files.tar'], array_fill_keys(array_keys($r70bBroken), true)],
        [$r70bImported, $r70bAgain, $r70bListed, $r70bRefused],
        'R70 medium 1: the downloaded bundle is stored again with its files archive (once); a damaged, incomplete or foreign file is refused, nothing stored');

    // The admin restores it: the live database and the files go back, the shop reopens, a pre-restore snapshot is kept.
    BackupAdmin::useBackups($r70bDb, $r70bConfig($r70bRoot . '/other-server'), $r70bShop);
    $r70bLive = new PDO('sqlite:' . $r70bDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r70bLive->exec("INSERT INTO r70b (note) VALUES ('after')");
    $r70bLive = null;
    @unlink($r70bShop . '/uploads/logo.png');
    $r70bResult = BackupAdmin::restore($r70bPath, true, 'r70-test@example.test');
    $r70bLive = new PDO('sqlite:' . $r70bDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r70bNotes = $r70bLive->query('SELECT note FROM r70b ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $r70bLive = null;
    $r70bLabels = array_column(BackupAdmin::restorePoints(), 'label');
    assert_equals([0, ['before'], 'r70b-logo-v1', false, true],
        [$r70bResult['code'], $r70bNotes, @file_get_contents($r70bShop . '/uploads/logo.png'), MaintenanceMode::active($r70bShop), in_array(BackupService::SNAPSHOT_LABEL, $r70bLabels, true)],
        'R70 medium 1: Admin → Backups restores a backup (database and files) without a command line; the shop reopens and the snapshot of the replaced database is kept'
        . ' (' . implode(' | ', $r70bResult['lines']) . ')');

    // The page offers the restore and the upload; both are routed.
    foreach (['Shared', 'Integrations', 'Backups'] as $r70bModule) require_once dirname(TEST_CLI_DIR) . "/src/Entrypoints/Admin/{$r70bModule}.php";
    ob_start();
    pageBackups();
    $r70bPage = (string)ob_get_clean();
    $r70bRequest = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Request.php');
    $r70bCli = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/cli/restore.php');
    assert_true(str_contains($r70bPage, 'action=restore') && str_contains($r70bPage, 'name="confirm_restore"') && str_contains($r70bPage, 'action=upload')
        && str_contains($r70bPage, 'enctype="multipart/form-data"') && str_contains($r70bRequest, "'backups:restore' => handleBackupsRestore()")
        && str_contains($r70bRequest, "'backups:upload' => handleBackupsUpload()") && str_contains($r70bCli, "\$flags['import']"),
        'R70 medium 1: Admin → Backups offers restore (confirmed) and upload of a downloaded backup; cli/restore.php --import takes a bundle too');
} catch (Throwable $e) {
    if (ob_get_level() > 0 && !isset($r70bPage)) @ob_end_clean();
    assert_true(false, 'R70 backups restore (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $r70bRm($r70bRoot);
    foreach ([$r70bOld ?? '', $r70bNew ?? ''] as $r70bCopy) if ($r70bCopy !== '') @unlink($r70bCopy);
}

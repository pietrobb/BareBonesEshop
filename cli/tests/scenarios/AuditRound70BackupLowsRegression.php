<?php

// R70 (review round 29, lows of Admin → Backups): a backup was started on a full disk, the admin's manual backups piled up
// for 180 days (six an hour), the audit log said "Created" for a download and printed its notes in English, the admin's
// session stayed locked for the whole backup (every other admin tab waited), one unreadable file in the backup storage
// made the page an HTTP 500, a backup still being written was listed and downloadable, nothing told that a restore on a new
// server needs config.php's admin_identity_key, and a 3 GB backup was "3072,0 MB".
echo "\n--- R70 backups: lows of Admin → Backups ---\n";
$r70xRoot = sys_get_temp_dir() . '/bbe-r70x-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r70xRm = static function (string $path) use (&$r70xRm): void {
    if (!is_link($path) && is_dir($path)) @chmod($path, 0700);
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r70xRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r70xFail = static function (string $case, Throwable $e): void {
    if (ob_get_level() > 0) @ob_end_clean();
    assert_true(false, 'R70 backup lows ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r70xShop = $r70xRoot . '/shop';
$r70xData = $r70xRoot . '/data';
@mkdir($r70xShop . '/uploads', 0700, true);
@mkdir($r70xData, 0700, true);
file_put_contents($r70xShop . '/config.php', "<?php return ['db_name' => 'r70x'];");
$r70xDb = $r70xRoot . '/shop.db';
$r70xPdo = new PDO('sqlite:' . $r70xDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r70xPdo->exec("CREATE TABLE r70x (id INTEGER PRIMARY KEY, note TEXT)");
$r70xPdo->exec("INSERT INTO r70x (note) VALUES ('r70x-row')");
$r70xPdo = null;
$r70xAppCfg = ['private_runtime_dir' => $r70xData, 'jobs_dir' => $r70xData . '/jobs', 'invoice_storage_dir' => $r70xData . '/invoices',
    'uploads_dir' => $r70xShop . '/uploads', 'gdpr_salt_file' => $r70xData . '/gdpr_salt', 'digital_assets_base_dir' => $r70xData . '/downloads'];
$r70xConfig = static fn(string $storage, array $more = []): array => array_replace(['enabled' => true, 'storage' => 'local', 'compression' => false,
    'auto_gc_on_backup' => false, 'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 1], 'storage_dir' => $storage,
    'recovery_dir' => $r70xRoot . '/recovery', 'files' => BackupService::defaultFileSources($r70xAppCfg, $r70xShop)], $more);
$r70xPosix = PHP_OS_FAMILY !== 'Windows' && !(function_exists('posix_geteuid') && posix_geteuid() === 0);

try {
    // Free space: a backup that cannot fit is refused before anything is written, with what it needs.
    if (!method_exists('BackupService', 'useFreeSpace')) throw new RuntimeException('no free-space check (BackupService::useFreeSpace)');
    BackupAdmin::useBackups($r70xDb, $r70xConfig($r70xRoot . '/full'), $r70xShop);
    BackupService::useFreeSpace(static fn(string $dir): float => 4096.0);
    $r70xFull = null;
    try { BackupAdmin::create('r70x@example.test'); } catch (RuntimeException $e) { $r70xFull = $e->getMessage(); }
    BackupService::useFreeSpace(null);
    assert_equals([true, []], [$r70xFull !== null && str_contains($r70xFull, 'disk space'), BackupAdmin::restorePoints()],
        'R70 backup lows: a backup that does not fit the free disk space is refused before it starts, saying so (was: started and failed half-way)');
} catch (Throwable $e) {
    $r70xFail('free space', $e);
} finally {
    if (method_exists('BackupService', 'useFreeSpace')) BackupService::useFreeSpace(null);
}

try {
    // Retention: only the newest retention.manual (10) manual backups are kept, not every one of 180 days.
    BackupAdmin::useBackups($r70xDb, $r70xConfig($r70xRoot . '/many', ['auto_gc_on_backup' => true, 'files' => []]), $r70xShop);
    for ($r70xI = 0; $r70xI < 12; $r70xI++) BackupAdmin::create('r70x@example.test');
    $r70xManual = array_filter(BackupAdmin::restorePoints(), static fn(array $p): bool => $p['label'] === 'manual');
    assert_equals(10, count($r70xManual), 'R70 backup lows: the rotation keeps the newest 10 manual backups (was: every manual backup for 180 days)');
} catch (Throwable $e) {
    $r70xFail('retention', $e);
}

try {
    // The audit log: a download, a restore and an upload are their own actions, the notes in the admin's language.
    BackupAdmin::useBackups($r70xDb, $r70xConfig($r70xRoot . '/backups'), $r70xShop);
    $r70xPath = (string)BackupAdmin::create('r70x@example.test')['remote_path'];
    $r70xOut = fopen('php://memory', 'w+b');
    BackupAdmin::sendBundle($r70xPath, 'r70x@example.test', $r70xOut);
    fclose($r70xOut);
    $r70xAudit = Db::get()->query("SELECT action, note FROM audit_log WHERE entity = 'backup' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!function_exists('adminCodeLabel')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    $r70xLocale = I18n::locale();
    I18n::setLocale('sk');
    $r70xShown = [adminCodeLabel('admin.audit.action.', (string)($r70xAudit['action'] ?? '')), AuditLogLabels::note('backup', 0, (string)($r70xAudit['note'] ?? ''))];
    $r70xKeys = [];
    foreach (['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'] as $r70xLang) {
        I18n::setLocale($r70xLang);
        foreach (['download', 'restore', 'upload'] as $r70xAction) $r70xKeys[] = I18n::t('admin.audit.action.' . $r70xAction) !== 'admin.audit.action.' . $r70xAction;
        foreach (['Backup made in the admin by a', 'Backup downloaded in the admin by a', 'Backup restored in the admin by a', 'Backup restore failed in the admin, by a',
            'Backup uploaded in the admin by a'] as $r70xNote) $r70xKeys[] = $r70xLang === 'en' || AuditLogLabels::note('backup', 0, $r70xNote) !== $r70xNote;
    }
    I18n::setLocale($r70xLocale);
    assert_equals(['download', 'Stiahnuté', 'Zálohu stiahol v administrácii r70x@example.test', true],
        [$r70xAudit['action'] ?? null, $r70xShown[0], $r70xShown[1], !in_array(false, $r70xKeys, true)],
        'R70 backup lows: the audit log records a download as "Downloaded" (was: "Created"), and the backup notes in the admin\'s language');
} catch (Throwable $e) {
    if (isset($r70xLocale)) I18n::setLocale($r70xLocale);
    $r70xFail('audit', $e);
}

try {
    // A backup still being written (no metadata yet, or not all of it) is neither listed nor downloadable.
    BackupAdmin::useBackups($r70xDb, $r70xConfig($r70xRoot . '/backups'), $r70xShop);
    $r70xDay = $r70xRoot . '/backups/2026/01/01';
    @mkdir($r70xDay, 0700, true);
    file_put_contents($r70xDay . '/eshop-20260101-000000.db', 'half');
    file_put_contents($r70xDay . '/eshop-20260101-000001.db', 'half-of-it');
    file_put_contents($r70xDay . '/eshop-20260101-000001.db.meta.json', json_encode(['remote_path' => '2026/01/01/eshop-20260101-000001.db', 'size_bytes' => 4096,
        'sha256' => str_repeat('a', 64), 'timestamp' => '2026-01-01T00:00:01+00:00', 'label' => 'manual']));
    $r70xListed = array_column(BackupAdmin::restorePoints(), 'path');
    assert_equals([false, false, null, true], [in_array('2026/01/01/eshop-20260101-000000.db', $r70xListed, true), in_array('2026/01/01/eshop-20260101-000001.db', $r70xListed, true),
        BackupAdmin::downloadable('2026/01/01/eshop-20260101-000000.db'), in_array($r70xPath ?? '', $r70xListed, true)],
        'R70 backup lows: a backup without its metadata or shorter than it says (still being written) is not listed or downloadable; a complete one is');

    // A local backup is written under a temporary name and renamed when complete.
    $r70xNames = [];
    $r70xProbe = new LocalBackupStorage($r70xRoot . '/probe');
    $r70xSource = $r70xRoot . '/probe-source.db';
    file_put_contents($r70xSource, str_repeat('x', 1024));
    $r70xProbe->put($r70xSource, '2026/02/02/eshop-20260202-000000.db', ['size_bytes' => 1024]);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r70xRoot . '/probe', FilesystemIterator::SKIP_DOTS)) as $r70xFile) $r70xNames[] = $r70xFile->getFilename();
    sort($r70xNames);
    assert_true($r70xNames === ['eshop-20260202-000000.db', 'eshop-20260202-000000.db.meta.json']
        && str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/adapters/contrib/LocalBackupStorage.php'), 'rename('),
        'R70 backup lows: the local storage writes a backup under a temporary name and renames it complete (no partial file under the backup name)');
} catch (Throwable $e) {
    $r70xFail('half-written', $e);
}

try {
    // An unreadable file or folder in the backup storage (e.g. made by root) leaves the page working.
    if (!$r70xPosix) {
        echo "  [SKIP] R70 backup lows: unreadable files need a POSIX system and a non-root user\n";
    } else {
        BackupAdmin::useBackups($r70xDb, $r70xConfig($r70xRoot . '/backups'), $r70xShop);
        @mkdir($r70xRoot . '/backups/2026/03/03', 0700, true);
        file_put_contents($r70xRoot . '/backups/2026/03/03/eshop-20260303-000000.db', 'x');
        file_put_contents($r70xRoot . '/backups/2026/03/03/eshop-20260303-000000.db.meta.json', '{}');
        chmod($r70xRoot . '/backups/2026/03/03/eshop-20260303-000000.db.meta.json', 0);
        @mkdir($r70xRoot . '/backups/2026/04', 0700, true);
        chmod($r70xRoot . '/backups/2026/04', 0);
        foreach (['Shared', 'Integrations', 'Backups'] as $r70xModule) require_once dirname(TEST_CLI_DIR) . "/src/Entrypoints/Admin/{$r70xModule}.php";
        $r70xPoints = null;
        try { $r70xPoints = array_column(BackupAdmin::restorePoints(), 'path'); } catch (Throwable $e) { $r70xPoints = get_class($e) . ': ' . $e->getMessage(); }
        ob_start();
        try { pageBackups(); $r70xPage = (string)ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); $r70xPage = 'THROWN ' . $e->getMessage(); }
        assert_equals([true, true], [is_array($r70xPoints) && in_array($r70xPath ?? '', $r70xPoints, true), str_contains($r70xPage, 'data-backup="' . esc($r70xPath ?? '') . '"')],
            'R70 backup lows: an unreadable file or folder in the backup storage is skipped, the page lists the others (was: HTTP 500)');
    }
} catch (Throwable $e) {
    $r70xFail('unreadable', $e);
} finally {
    @chmod($r70xRoot . '/backups/2026/04', 0700);
}

try {
    // The admin's session is released while a backup runs (another tab is not blocked) and taken back for the message.
    if (!method_exists('BackupAdmin', 'resumeSession')) throw new RuntimeException('no session release (BackupAdmin::resumeSession)');
    if (!function_exists('proc_open')) {
        echo "  [SKIP] R70 backup lows: the session check needs proc_open\n";
    } else {
        @mkdir($r70xRoot . '/sessions', 0700, true);
        $r70xChild = $r70xRoot . '/session-child.php';
        file_put_contents($r70xChild, <<<'PHP'
<?php
[, $app, $root, $cfg] = $argv;
require $app . '/src/autoload.php';
final class R70xSessionStorage implements BackupStorage
{
    public static array $seen = [];
    private LocalBackupStorage $inner;
    public function __construct(string $root) { $this->inner = new LocalBackupStorage($root); }
    public function put(string $localPath, string $remotePath, array $meta): void { self::$seen[] = session_status(); $this->inner->put($localPath, $remotePath, $meta); }
    public function get(string $remotePath, string $localPath): void { self::$seen[] = session_status(); $this->inner->get($remotePath, $localPath); }
    public function delete(string $remotePath): void { $this->inner->delete($remotePath); }
    public function list(string $prefix = ''): array { return $this->inner->list($prefix); }
}
session_start(['use_cookies' => 0, 'cache_limiter' => '', 'save_path' => $root . '/sessions']);
$_SESSION['r70x'] = 'kept';
$audit = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$audit->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, entity TEXT, entity_id INTEGER, action TEXT, old_value TEXT, new_value TEXT, note TEXT,
    actor TEXT, ip_address TEXT, store_id TEXT, correlation_id TEXT, created_at TEXT)');
Db::init($audit);
BackupAdmin::useBackups($root . '/shop.db', json_decode($cfg, true), $root . '/shop');
$error = null;
try {
    $path = (string)BackupAdmin::create('r70x')['remote_path'];
    BackupAdmin::resumeSession();
    $out = fopen('php://memory', 'w+b');
    BackupAdmin::sendBundle($path, 'r70x', $out);
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$during = R70xSessionStorage::$seen;
BackupAdmin::resumeSession();
echo json_encode(['during' => $during, 'after' => session_status(), 'kept' => $_SESSION['r70x'] ?? null, 'error' => $error]);
PHP);
        $r70xCfg = json_encode($r70xConfig($r70xRoot . '/session-backups', ['storage_adapter' => 'R70xSessionStorage']));
        $r70xProc = proc_open([PHP_BINARY, $r70xChild, dirname(TEST_CLI_DIR), $r70xRoot, $r70xCfg], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r70xPipes);
        $r70xJson = (string)stream_get_contents($r70xPipes[1]);
        $r70xErr = (string)stream_get_contents($r70xPipes[2]);
        fclose($r70xPipes[1]);
        fclose($r70xPipes[2]);
        proc_close($r70xProc);
        $r70xResult = json_decode($r70xJson, true);
        // Two puts (files archive, database) and the download's gets: every one with the session closed.
        if (is_array($r70xResult) && is_array($r70xResult['during'] ?? null)) {
            $r70xResult['during'] = count($r70xResult['during']) >= 3 ? array_values(array_unique($r70xResult['during'])) : $r70xResult['during'];
        }
        assert_equals(['during' => [PHP_SESSION_NONE], 'after' => PHP_SESSION_ACTIVE, 'kept' => 'kept', 'error' => null],
            is_array($r70xResult) ? $r70xResult : ['output' => $r70xJson . $r70xErr],
            'R70 backup lows: the admin\'s session is released while the backup is made and downloaded (was: locked, other admin tabs waited) and taken back afterwards');
    }
} catch (Throwable $e) {
    $r70xFail('session', $e);
}

try {
    // The restore and upload say that encrypted settings need config.php's admin_identity_key; sizes up to gigabytes.
    if (!function_exists('backupsSize')) foreach (['Shared', 'Integrations', 'Backups'] as $r70xModule) require_once dirname(TEST_CLI_DIR) . "/src/Entrypoints/Admin/{$r70xModule}.php";
    $r70xLocale = I18n::locale();
    $r70xHints = [];
    foreach (['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'] as $r70xLang) {
        I18n::setLocale($r70xLang);
        $r70xHints[$r70xLang] = [str_contains(I18n::t('admin.backups.restore_hint'), 'admin_identity_key'), str_contains(I18n::t('admin.backups.upload_hint'), 'admin_identity_key'),
            str_contains(backupsSize(3 * 1073741824), 'GB'), str_contains(backupsSize(512), 'B') && !str_contains(backupsSize(512), 'kB')];
    }
    I18n::setLocale($r70xLocale);
    assert_equals(array_fill_keys(['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'], [true, true, true, true]), $r70xHints,
        'R70 backup lows: restore and upload warn that config.php\'s admin_identity_key decrypts the saved settings; sizes in B, kB, MB and GB (was: "3072,0 MB", 512 B "1 kB")');
} catch (Throwable $e) {
    if (isset($r70xLocale)) I18n::setLocale($r70xLocale);
    $r70xFail('texts', $e);
} finally {
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $r70xRm($r70xRoot);
}

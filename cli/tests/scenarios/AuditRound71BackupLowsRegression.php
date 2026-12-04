<?php

// R71 (review round 30, low 15) and R72 (review round 30, low 11): Admin → Backups. The restore sign-in (AdminRecoveryLogin)
// took the TOTP code of the sign-in just before the restore again and counted no wrong codes (~9 600 guesses a day); its
// record stayed on disk once the window was lifted. A download needed the password only. A restore signed the admin out and
// its result was lost; a killed restore's database dump could only be deleted from a shell; the first MySQL backup, an
// upload and a restore skipped the free-space check; backup names were in UTC from the command line, local time from the admin.
echo "\n--- R71 low 15 / R72 low 11: restore sign-in, download second factor, restore result, leftovers, space, UTC names ---\n";
$r71lRoot = sys_get_temp_dir() . '/bbe-r71l-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r71lRm = static function (string $path) use (&$r71lRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r71lRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r71lFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R71 backup lows ({$what}): " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
};
$r71lSession = $_SESSION ?? [];
$r71lKey = getenv('BBE_ADMIN_IDENTITY_KEY');
putenv('BBE_ADMIN_IDENTITY_KEY=' . base64_encode(str_repeat('R', 32)));

// ── The restore sign-in: no replayed code, wrong codes counted and locked, the record gone with the window ──
try {
    $r71lShop = $r71lRoot . '/signin';
    @mkdir($r71lShop, 0700, true);
    $r71lAppCfg = ['backup_recovery_dir' => $r71lRoot . '/signin-recovery'];
    file_put_contents($r71lShop . '/config.php', '<?php return ' . var_export($r71lAppCfg, true) . ';');
    file_put_contents(MaintenanceMode::path($r71lShop), json_encode(['since' => gmdate('c'), 'reason' => 'r71l restore failed half-way', 'failed' => true, 'restore_scope' => 'both']));
    $r71lUser = 'r71l-' . bin2hex(random_bytes(3));
    $r71lPass = 'R71l-recovery-admin-2026';
    $r71lId = AdminIdentity::create($r71lUser, $r71lPass, 'owner', true);
    $r71lSecret = AdminIdentity::enrollTotp($r71lId)['secret'];
    $r71lCode = Totp::code($r71lSecret);
    $r71lLogin = AdminIdentity::authenticate($r71lUser, $r71lPass, $r71lCode, '127.0.0.1', 'R71l browser');
    $_SESSION = ['admin_authenticated' => true, 'admin_identity_id' => $r71lId, 'admin_user' => $r71lUser, 'admin_role' => 'owner', 'admin_store_permissions' => []];
    AdminRecoveryLogin::arm($r71lShop, $r71lAppCfg);
    $r71lRecord = AdminRecoveryLogin::path($r71lShop, $r71lAppCfg);
    unset($_SESSION['admin_recovery']);
    $r71lReplay = AdminRecoveryLogin::signIn($r71lShop, $r71lUser, $r71lPass, $r71lCode, $r71lAppCfg);
    assert_equals([true, true, null], [$r71lLogin !== null, is_file($r71lRecord), $r71lReplay],
        'R71 low 15: the TOTP code of the sign-in before the restore does not sign in again with the restore\'s record (was: accepted a second time)');

    $r71lWrong = Totp::code($r71lSecret, time() + 7200);
    for ($i = 0; $i < 5; $i++) AdminRecoveryLogin::signIn($r71lShop, $r71lUser, $r71lPass, $r71lWrong, $r71lAppCfg);
    $r71lNext = AdminRecoveryLogin::signIn($r71lShop, $r71lUser, $r71lPass, Totp::code($r71lSecret, time() + 30), $r71lAppCfg);
    $r71lStored = (array)json_decode((string)@file_get_contents($r71lRecord), true);
    assert_equals([null, true], [$r71lNext, (int)($r71lStored['mfa_locked_until'] ?? 0) > time()],
        'R72 low 11: after five wrong TOTP codes the restore sign-in is locked, a right code too (was: no count, ~9 600 guesses a day)');

    MaintenanceMode::leave($r71lShop);
    clearstatcache();
    assert_equals(false, is_file($r71lRecord), 'R71 low 15: lifting the window removes the restore sign-in record (password hash, TOTP secret; was: left on disk)');

    // Armed, then killed before its window opened: no window ever lifts it; swept once older than a restore's start.
    $_SESSION['admin_recovery'] = 'r71l-stale';
    AdminRecoveryLogin::arm($r71lShop, $r71lAppCfg);
    touch($r71lRecord, time() - 3600);
    if (method_exists(AdminRecoveryLogin::class, 'sweep')) AdminRecoveryLogin::sweep($r71lShop, $r71lAppCfg);
    clearstatcache();
    assert_equals(false, is_file($r71lRecord), 'R71 low 15: the record of an admin restore killed before its window opened is swept (was: kept for good)');

    // A download asks the second factor of an admin who signs in with one.
    $r71lConfirm = method_exists(AdminIdentity::class, 'confirmMfa');
    $r71lFresh = Totp::code($r71lSecret, time() + 30);
    $r71lResults = $r71lConfirm ? with_expected_structured_log('admin.mfa_confirm_failed', static fn(): array => [
        AdminIdentity::confirmMfa($r71lId, ''), AdminIdentity::confirmMfa($r71lId, $r71lWrong), AdminIdentity::confirmMfa($r71lId, $r71lFresh), AdminIdentity::confirmMfa($r71lId, $r71lFresh),
    ]) : [];
    $r71lBackupsSrc = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Backups.php');
    preg_match('/function handleBackupsDownload\(\): void \{(.*?)\n\}/s', $r71lBackupsSrc, $r71lDownload);
    // R73: the check is backupsSecondFactor() (upload and restore too; AuditRound73BackupMfaRegression.php over HTTP).
    // R74: whose body is BackupAdmin::secondFactorRefusal().
    preg_match('/function backupsSecondFactor\(.*?\n\}/s', $r71lBackupsSrc, $r71lSecond);
    preg_match('/function secondFactorRefusal\(.*?\n    \}/s', (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/BackupAdmin.php'), $r71lRefusal);
    $r71lAsks = str_contains($r71lDownload[1] ?? '', 'AdminIdentity::confirmMfa(')
        || (str_contains($r71lDownload[1] ?? '', 'backupsSecondFactor(') && (str_contains($r71lSecond[0] ?? '', 'AdminIdentity::confirmMfa(')
            || (str_contains($r71lSecond[0] ?? '', 'BackupAdmin::secondFactorRefusal(') && str_contains($r71lRefusal[0] ?? '', 'AdminIdentity::confirmMfa('))));
    assert_equals([[false, false, true, false], true], [$r71lResults, $r71lAsks],
        'R71 low 15: a backup download (config.php, every admin\'s TOTP secret) needs a fresh TOTP code, used once (was: the password only)');
} catch (Throwable $e) {
    $r71lFail('restore sign-in', $e);
} finally {
    $_SESSION = $r71lSession;
    putenv($r71lKey === false ? 'BBE_ADMIN_IDENTITY_KEY' : 'BBE_ADMIN_IDENTITY_KEY=' . $r71lKey);
}

// ── Admin → Backups on a fixture shop: UTC names, free space, the restore's result, a killed restore's leftovers ──
$r71lTz = date_default_timezone_get();
try {
    $r71lShop = $r71lRoot . '/shop';
    $r71lData = $r71lRoot . '/data';
    @mkdir($r71lShop . '/uploads', 0700, true);
    @mkdir($r71lData, 0700, true);
    file_put_contents($r71lShop . '/config.php', "<?php return ['db_name' => 'r71l'];");
    file_put_contents($r71lShop . '/uploads/logo.png', 'r71l-logo');
    $r71lDb = $r71lRoot . '/shop.db';
    $r71lPdo = new PDO('sqlite:' . $r71lDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r71lPdo->exec("CREATE TABLE r71l (id INTEGER PRIMARY KEY, note TEXT)");
    $r71lPdo = null;
    $r71lFiles = ['private_runtime_dir' => $r71lData, 'jobs_dir' => $r71lData . '/jobs', 'invoice_storage_dir' => $r71lData . '/invoices',
        'uploads_dir' => $r71lShop . '/uploads', 'gdpr_salt_file' => $r71lData . '/gdpr_salt', 'digital_assets_base_dir' => $r71lData . '/downloads'];
    $r71lRecovery = $r71lRoot . '/recovery';
    BackupAdmin::useBackups($r71lDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r71lRoot . '/backups',
        'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r71lRecovery, 'files' => BackupService::defaultFileSources($r71lFiles, $r71lShop)], $r71lShop);

    // The admin runs in the store's time zone (UTC+14 here); the name is UTC as from the command line.
    date_default_timezone_set('Pacific/Kiritimati');
    $r71lPath = (string)BackupAdmin::create('r71l@example.test')['remote_path'];
    date_default_timezone_set($r71lTz);
    $r71lStamp = preg_match('/eshop-(\d{8}-\d{6})/', $r71lPath, $m) === 1 ? DateTimeImmutable::createFromFormat('Ymd-His', $m[1], new DateTimeZone('UTC')) : false;
    assert_true($r71lStamp !== false && abs($r71lStamp->getTimestamp() - time()) < 600,
        "R71 low 15: a backup made in the admin is named in UTC, as one from the command line (got {$r71lPath} at " . gmdate('Y-m-d H:i') . ' UTC)');

    // No room: the upload and the restore are refused before they start (was: only a backup was checked).
    $r71lBundle = $r71lRoot . '/bundle.tar';
    $r71lOut = fopen($r71lBundle, 'wb');
    BackupAdmin::sendBundle($r71lPath, 'r71l@example.test', $r71lOut);
    fclose($r71lOut);
    BackupAdmin::useBackups($r71lDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r71lRoot . '/other-server',
        'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r71lRecovery, 'files' => BackupService::defaultFileSources($r71lFiles, $r71lShop)], $r71lShop);
    BackupService::useFreeSpace(static fn(string $dir): float => 1.0);
    $r71lRefused = [];
    foreach (['upload' => static fn() => BackupAdmin::import($r71lBundle, 'r71l@example.test'), 'restore' => static fn() => BackupAdmin::restore($r71lPath, true, 'r71l@example.test')] as $r71lWhat => $r71lRun) {
        try {
            $r71lRun();
            $r71lRefused[$r71lWhat] = 'ran';
        } catch (RuntimeException $e) {
            $r71lRefused[$r71lWhat] = str_contains($e->getMessage(), 'Not enough free disk space') ? 'refused' : $e->getMessage();
        }
    }
    BackupService::useFreeSpace(null);
    assert_equals(['upload' => 'refused', 'restore' => 'refused'], $r71lRefused, 'R71 low 15: an upload and a restore check the free disk space first (was: started on a full disk)');

    // The restore's result is still shown after the restored sessions signed the admin out.
    BackupAdmin::useBackups($r71lDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r71lRoot . '/backups',
        'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r71lRecovery, 'files' => BackupService::defaultFileSources($r71lFiles, $r71lShop)], $r71lShop);
    $r71lResult = BackupAdmin::restore($r71lPath, true, 'r71l@example.test');
    $r71lLast = method_exists(BackupAdmin::class, 'lastRestore') ? BackupAdmin::lastRestore() : null;
    foreach (['Shared', 'Integrations', 'Backups'] as $r71lModule) require_once dirname(TEST_CLI_DIR) . "/src/Entrypoints/Admin/{$r71lModule}.php";
    $_SESSION = $r71lSession;
    unset($_SESSION['backups_restore_seen']); // signed in again: a new session
    ob_start();
    pageBackups();
    $r71lPage = (string)ob_get_clean();
    assert_equals([0, $r71lPath, 0, true], [$r71lResult['code'], $r71lLast['path'] ?? null, $r71lLast['code'] ?? null, str_contains($r71lPage, 'data-backups-last-restore')],
        'R71 low 15: after a restore the page shows its result and report also in a new session (was: a session message lost with the sign-out)');

    // A killed MySQL restore's rollback dump (personal data): listed on the page and deleted from it, never in a window.
    @mkdir($r71lRecovery, 0700, true);
    $r71lDump = $r71lRecovery . '/pre-restore-r71l-20261203-101010-0123abcd.sql';
    file_put_contents($r71lDump, "INSERT INTO customers VALUES ('jana@example.test');");
    $r71lListed = method_exists(BackupAdmin::class, 'leftovers') ? BackupAdmin::leftovers() : [];
    ob_start();
    pageBackups();
    $r71lPage = (string)ob_get_clean();
    file_put_contents(MaintenanceMode::path($r71lShop), json_encode(['since' => gmdate('c'), 'reason' => 'r71l restore failed', 'failed' => true, 'restore_scope' => 'db']));
    try {
        $r71lInWindow = method_exists(BackupAdmin::class, 'removeLeftovers') ? (string)BackupAdmin::removeLeftovers('r71l@example.test') : 'missing';
    } catch (RuntimeException $e) {
        $r71lInWindow = 'refused';
    }
    @unlink(MaintenanceMode::path($r71lShop));
    $r71lRemoved = method_exists(BackupAdmin::class, 'removeLeftovers') ? BackupAdmin::removeLeftovers('r71l@example.test') : 0;
    clearstatcache();
    assert_equals([[basename($r71lDump)], true, 'refused', 1, false],
        [$r71lListed, str_contains($r71lPage, 'data-backups="leftovers"') && str_contains($r71lPage, 'action=leftovers'), $r71lInWindow, $r71lRemoved, is_file($r71lDump)],
        'R71 low 15: the dump a killed restore left is listed in Admin → Backups and deleted there, not while a window is open (was: a shell was needed)');
} catch (Throwable $e) {
    if (ob_get_level() > 0 && isset($r71lResult) && !isset($r71lPage)) @ob_end_clean();
    $r71lFail('Admin → Backups', $e);
} finally {
    date_default_timezone_set($r71lTz);
    BackupService::useFreeSpace(null);
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $_SESSION = $r71lSession;
    $r71lRm($r71lRoot);
}

// ── MySQL/MariaDB: the first backup (no earlier dump to estimate from) checks the free space too ──
$r71mDsn = (string)(getenv('TEST_MYSQL_DSN') ?: '');
if ($r71mDsn === '') {
    echo "  [SKIP] R71 low 15 first MySQL backup space check (set TEST_MYSQL_DSN)\n";
} else {
    $r71mRoot = sys_get_temp_dir() . '/bbe-r71m-' . getmypid() . '-' . bin2hex(random_bytes(4));
    $r71mName = 'barebones_r71m_' . bin2hex(random_bytes(4));
    $r71mServer = new PDO((string)preg_replace('/dbname=[^;]*;?/', '', $r71mDsn), (string)(getenv('TEST_MYSQL_USER') ?: 'root'), (string)(getenv('TEST_MYSQL_PASS') ?: ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    try {
        @mkdir($r71mRoot, 0700, true);
        $r71mServer->exec("CREATE DATABASE `{$r71mName}` CHARACTER SET utf8mb4");
        $r71mDb = new PDO((string)preg_replace('/dbname=[^;]*/', 'dbname=' . $r71mName, $r71mDsn), (string)(getenv('TEST_MYSQL_USER') ?: 'root'),
            (string)(getenv('TEST_MYSQL_PASS') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r71mDb->exec('CREATE TABLE customers (id INT PRIMARY KEY, email VARCHAR(190)) ENGINE=InnoDB');
        $r71mDb->exec("INSERT INTO customers VALUES (1, 'jana@example.test')");
        BackupService::init($r71mDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
            'storage_dir' => $r71mRoot . '/backups', 'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r71mRoot . '/recovery', 'files' => []], $r71mRoot);
        BackupService::useMysqlDumper(static function (string $path): array { file_put_contents($path, '-- r71m'); return []; });
        BackupService::useFreeSpace(static fn(string $dir): float => 1.0);
        try {
            BackupService::create(['label' => 'manual']);
            $r71mOutcome = 'made';
        } catch (RuntimeException $e) {
            $r71mOutcome = str_contains($e->getMessage(), 'Not enough free disk space') ? 'refused' : $e->getMessage();
        }
        assert_equals('refused', $r71mOutcome, 'R71 low 15 (MySQL): the first MySQL backup is checked against the database size (was: no earlier dump, no check)');
    } catch (Throwable $e) {
        $r71lFail('first MySQL backup', $e);
    } finally {
        BackupService::useFreeSpace(null);
        BackupService::reset();
        $r71mDb = null;
        try { $r71mServer->exec("DROP DATABASE IF EXISTS `{$r71mName}`"); } catch (Throwable $e) {}
        $r71mServer = null;
        $r71lRm($r71mRoot);
    }
}

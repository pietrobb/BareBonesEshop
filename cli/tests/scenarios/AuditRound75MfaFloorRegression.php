<?php

// R75 (review round 33, lows 3 and 10): the floor of Admin → Backups (mfa-floor.json, R73/R74) failed open. Missing,
// unreadable, R74's file without restores, or not written after a restore (a full disk): no code was asked for the snapshot
// of the replaced database. Wrong codes were counted on the restored account (a new sign-in cleared them), a backup older
// than the 20 restores kept took the secrets of a later one, and the secrets of deleted admins stayed for good. The page
// said a recovery code works, and a mistyped code was told to use an authenticator of before the restore.
echo "\n--- R75 lows 3 and 10: the backup MFA floor fails closed, counts its own codes and forgets what no backup needs ---\n";
$r75fRoot = sys_get_temp_dir() . '/bbe-r75f-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r75fRm = static function (string $path) use (&$r75fRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r75fRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r75fSession = $_SESSION ?? [];
$r75fKey = getenv('BBE_ADMIN_IDENTITY_KEY');
putenv('BBE_ADMIN_IDENTITY_KEY=' . base64_encode(str_repeat('F', 32)));
$r75fIds = [];
try {
    $r75fShop = $r75fRoot . '/shop';
    @mkdir($r75fShop . '/uploads', 0700, true);
    file_put_contents($r75fShop . '/config.php', "<?php return ['db_name' => 'r75f'];");
    $r75fDb = $r75fRoot . '/shop.db';
    (new PDO('sqlite:' . $r75fDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec('CREATE TABLE r75f (id INTEGER PRIMARY KEY, note TEXT)');
    $r75fStorage = $r75fRoot . '/backups';
    BackupAdmin::useBackups($r75fDb, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 50], 'storage_dir' => $r75fStorage,
        'storage_adapter' => 'LocalBackupStorage', 'recovery_dir' => $r75fRoot . '/recovery', 'files' => []], $r75fShop);
    $r75fFloor = dirname(AdminRecoveryLogin::path($r75fShop)) . DIRECTORY_SEPARATOR . 'mfa-floor.json';
    $_SESSION = [];

    // The owner signs in with an authenticator before the restore.
    $r75fUser = 'r75f-' . bin2hex(random_bytes(3));
    $r75fId = $r75fIds[] = AdminIdentity::create($r75fUser, 'R75f-owner-password-2026', 'owner', true);
    $r75fSecret = AdminIdentity::enrollTotp($r75fId)['secret'];
    AdminIdentity::setStatus($r75fId, 'active');
    $r75fEncrypted = (string)(AdminIdentity::accountById($r75fId)['totp_secret_encrypted'] ?? '');
    $r75fOld = (string)BackupAdmin::create('r75f@example.test')['remote_path'];
    sleep(1);

    // A floor file the shop cannot read (here a directory where it belongs): every backup asks a code none passes, and an
    // admin restore that cannot record the floor is refused before it starts (was: no code asked; the restore ran and the
    // failed write was only logged).
    @mkdir($r75fFloor, 0700, true);
    $r75fUnreadable = [BackupAdmin::downloadNeedsMfa($r75fOld), BackupAdmin::preRestoreSecrets($r75fOld)];
    try {
        BackupAdmin::restore($r75fOld, false, 'r75f@example.test');
        $r75fBlocked = 'ran';
    } catch (RuntimeException $e) {
        $r75fBlocked = 'refused';
    }
    $r75fListedBlocked = count(BackupService::list());
    @rmdir($r75fFloor);
    assert_equals([[true, []], 'refused', 1], [$r75fUnreadable, $r75fBlocked, $r75fListedBlocked],
        'R75 low 3: an unreadable floor asks a code for every backup and none passes; a restore that cannot record the floor is refused before its snapshot (was: no code, the restore ran)');

    // The restore records the floor before it runs and closes it after; its snapshot says an admin restore took it.
    $r75fRun = BackupAdmin::restore($r75fOld, false, 'r75f@example.test');
    $r75fStored = (array)json_decode((string)@file_get_contents($r75fFloor), true);
    $r75fSnapRow = null;
    foreach (BackupService::list() as $r75fRow) {
        if (($r75fRow['meta']['label'] ?? '') === BackupService::SNAPSHOT_LABEL) $r75fSnapRow = $r75fRow;
    }
    $r75fSnap = (string)($r75fSnapRow['path'] ?? '');
    assert_equals([0, 1, false, true, 'admin-restore', true],
        [$r75fRun['code'], count((array)($r75fStored['restores'] ?? [])), $r75fStored['restores'][0]['open'] ?? null,
         in_array($r75fEncrypted, (array)($r75fStored['restores'][0]['secrets'] ?? []), true), $r75fSnapRow['meta']['trigger'] ?? null, BackupAdmin::downloadNeedsMfa($r75fSnap)],
        'R75 low 3: the admin restore records the second factors before it, closed after it; its snapshot is marked as an admin restore\'s');

    // Low 10: a mistyped code is told so; the restored account's own code or a recovery code is told which code it takes.
    // The codes are counted in the floor file: once used, a code does not pass again.
    $r75fNewUser = 'r75f-new-' . bin2hex(random_bytes(3));
    $r75fNewId = $r75fIds[] = AdminIdentity::create($r75fNewUser, 'R75f-new-password-2026', 'owner', true);
    $r75fNewSecret = AdminIdentity::enrollTotp($r75fNewId)['secret'];
    AdminIdentity::setStatus($r75fNewId, 'active');
    $r75fRight = Totp::code($r75fSecret);
    $r75fAnswers = with_expected_structured_log('admin.mfa_confirm_failed', static fn(): array => [
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fSecret, time() + 7200)),
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fNewSecret)),
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, 'abcd-efgh-2345'),
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, $r75fRight),
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, $r75fRight),
    ]);
    assert_equals(['admin.backups.download_mfa_invalid', 'admin.backups.download_mfa_setup', 'admin.backups.download_mfa_setup', null, 'admin.backups.download_mfa_invalid'], $r75fAnswers,
        'R75 low 10: a typo is "wrong code", the account\'s own code and a recovery code are told to use an authenticator of before the restore, its code passes once (was: one message for all)');
    // R76 (review round 34, low 10): any digits typed are "wrong code"; a used code is not counted towards the lock; a
    // floor that cannot be locked says the code was not checked (was: all told to use an authenticator of before the restore).
    $r76fFailures = static fn(): int => (int)(((array)json_decode((string)@file_get_contents($r75fFloor), true))['mfa_failures'] ?? 0);
    $r76fBefore = $r76fFailures();
    $r76fReused = BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, $r75fRight);
    $r76fAfterReuse = $r76fFailures();
    $r76fTypos = with_expected_structured_log('admin.mfa_confirm_failed', static fn(): array => [
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, '12345'),
        BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, '123 456'),
    ]);
    rename($r75fFloor . '.lock', $r75fFloor . '.lock.bak');
    @mkdir($r75fFloor . '.lock', 0700);
    $r76fNoLock = with_expected_structured_log('backup.admin_mfa_floor_unsaved',
        static fn(): ?string => BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fSecret, time() + 30)));
    @rmdir($r75fFloor . '.lock');
    rename($r75fFloor . '.lock.bak', $r75fFloor . '.lock');
    assert_equals(['admin.backups.download_mfa_invalid', 0, ['admin.backups.download_mfa_invalid', 'admin.backups.download_mfa_invalid'], 'admin.backups.download_mfa_unavailable'],
        [$r76fReused, $r76fAfterReuse - $r76fBefore, $r76fTypos, $r76fNoLock],
        'R76 low 10: a used code is "wrong or used" and not counted, a typo and "123 456" are "wrong", an unlockable floor says the code was not checked (was: "use an authenticator of before the restore", the used code counted)');

    // Low 3: five wrong codes lock the pre-restore codes in the file; a new sign-in of the account does not clear them.
    $r75fLocked = with_expected_structured_log('admin.mfa_confirm_failed', static function () use ($r75fNewId, $r75fNewUser, $r75fNewSecret, $r75fSecret, $r75fSnap): array {
        for ($i = 0; $i < 5; $i++) BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fSecret, time() + 7200 + 60 * $i));
        $signIn = AdminIdentity::authenticate($r75fNewUser, 'R75f-new-password-2026', Totp::code($r75fNewSecret, time() + 30), '127.0.0.1', 'R75f browser');
        return [$signIn !== null, BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fSecret, time() + 30))];
    });
    $r75fStored = (array)json_decode((string)@file_get_contents($r75fFloor), true);
    assert_equals([[true, 'admin.backups.download_mfa_locked'], true], [$r75fLocked, (int)($r75fStored['mfa_locked_until'] ?? 0) > time()],
        'R75 low 3: after five wrong codes the pre-restore codes are locked in the floor file, the right one too, whatever the account does (was: counted on the restored account, cleared by its sign-in)');

    // R74's file (no restores kept), a restore dropped from the file, a missing file while an admin restore's snapshot is
    // listed: no code passes (was: the account's own code; the secrets of a later restore; no code asked).
    $r75fKept = (string)file_get_contents($r75fFloor);
    $r75fSnapTime = BackupService::rowTime($r75fSnapRow ?? []);
    $r75fCases = [];
    file_put_contents($r75fFloor, json_encode(['time' => time()]));
    $r75fCases['r74 file'] = [BackupAdmin::preRestoreSecrets($r75fSnap), BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fNewSecret, time() - 30))];
    file_put_contents($r75fFloor, json_encode(['time' => time(), 'restores' => [['time' => time(), 'secrets' => [$r75fEncrypted]]], 'dropped_until' => $r75fSnapTime]));
    $r75fCases['dropped'] = [BackupAdmin::preRestoreSecrets($r75fSnap), BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fSecret, time() - 30))];
    unlink($r75fFloor);
    $r75fCases['missing'] = [BackupAdmin::downloadNeedsMfa($r75fSnap), BackupAdmin::secondFactorRefusal($r75fNewId, $r75fSnap, Totp::code($r75fNewSecret, time() + 60))];
    $r75fUnknown = 'admin.backups.download_mfa_unknown';
    assert_equals(['r74 file' => [[], $r75fUnknown], 'dropped' => [[], $r75fUnknown], 'missing' => [true, $r75fUnknown]], $r75fCases,
        'R75 low 3: R74\'s floor file, a restore dropped from the file and a missing file while an admin restore\'s snapshot is listed pass no code (was: own code, a later restore\'s secrets, no code)');

    // GDPR: once no stored backup answers to a restore, its second factors are forgotten (was: kept for good).
    file_put_contents($r75fFloor, $r75fKept);
    foreach ([$r75fOld, $r75fSnap] as $r75fPath) {
        @unlink($r75fStorage . '/' . $r75fPath);
        @unlink($r75fStorage . '/' . $r75fPath . '.meta.json');
    }
    $r75fBefore = str_contains((string)file_get_contents($r75fFloor), $r75fEncrypted);
    BackupAdmin::leftovers();
    $r75fAfter = (string)file_get_contents($r75fFloor);
    assert_equals([true, false, 0, true], [$r75fBefore, str_contains($r75fAfter, $r75fEncrypted), count(BackupService::list()),
        (int)((array)json_decode($r75fAfter, true))['dropped_until'] >= $r75fSnapTime],
        'R75 low 3: with no stored backup made before the restore, its second factors are forgotten (was: the secrets of every admin kept in the file for good)');

    // Low 10: the page says a recovery code does not open a backup from before a restore.
    $r75fEn = (array)(require dirname(TEST_CLI_DIR) . '/lang/en.php');
    assert_true(str_contains((string)($r75fEn['admin.backups.download_mfa_hint'] ?? ''), 'except for a backup made before a restore'),
        'R75 low 10: the Backups page hint no longer says a recovery code works for every backup (was: "A recovery code works too.")');
} catch (Throwable $e) {
    assert_true(false, 'R75 backup MFA floor: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    foreach ($r75fIds as $r75fAccount) AdminIdentity::setStatus($r75fAccount, 'disabled');
    $_SESSION = $r75fSession;
    putenv($r75fKey === false ? 'BBE_ADMIN_IDENTITY_KEY' : 'BBE_ADMIN_IDENTITY_KEY=' . $r75fKey);
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $r75fRm($r75fRoot);
}

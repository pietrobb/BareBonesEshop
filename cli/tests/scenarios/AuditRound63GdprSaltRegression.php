<?php

// Review round 28 (R63), the GDPR salt a restore sets aside (goal #666):
//  finding 2:  while the copy waited to be moved in, hashPii() threw into the storefront: the cookie banner (with and without
//              JS), account preferences and a checkout with a consent answered 500, the admin GDPR export and a guest's
//              customer page too; the doctor only warned;
//  finding 3:  a restore run as another user (root, a deploy user) left its copies in 0700 directories the web user cannot
//              list, which then saw no copy and started a new salt (the R61 finding again);
//  finding 11: the doctor named only the one-file copies of a restore onto a new server, not its legal texts and jobs.
echo "\n--- Audit round 63: the shop keeps running while a restore holds the GDPR salt aside, other users, legal texts and jobs ---\n";
$r63gRoot = dirname(TEST_CLI_DIR);
$r63gCfg = (array)(require AppConfig::path($r63gRoot));
$r63gSaltFile = (string)($r63gCfg['gdpr_salt_file'] ?? '');
$r63gRecovery = RestoreRecovery::directory($r63gCfg, $r63gRoot);
$r63gCached = new ReflectionProperty(GdprService::class, 'cachedSalt');
$r63gCached->setAccessible(true);
$r63gSaltOf = new ReflectionMethod(GdprService::class, 'saltOf');
$r63gSaltOf->setAccessible(true);
$r63gRm = static function (string $path) use (&$r63gRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    @chmod($path, 0700);
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r63gRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r63gTry = static function (callable $call): array {
    try {
        return ['ok' => true, 'value' => $call()];
    } catch (Throwable $e) {
        return ['ok' => false, 'value' => get_class($e) . ': ' . $e->getMessage()];
    }
};
$r63gDoctor = static function (array $config) use ($r63gRoot): array {
    $checks = [];
    foreach ((array)(Setup::doctor($config + ['db_driver' => 'sqlite'], $r63gRoot)['checks'] ?? []) as $check) $checks[(string)$check['name']] = $check;
    return $checks;
};

// Finding 2: the suite shop itself, its salt set aside by a restore onto a "new server".
if ($r63gSaltFile === '' || trim((string)($r63gCfg['gdpr_hash_salt'] ?? '')) !== '') {
    echo "  [SKIP] R63 GDPR: the suite config injects gdpr_hash_salt\n";
} else {
    $r63gLiveSalt = is_file($r63gSaltFile) ? (string)file_get_contents($r63gSaltFile) : null;
    $r63gRun = $r63gRecovery . '/from-backup/20261128-120000-' . str_repeat('6', 12);
    $r63gOldLogger = ini_set('error_log', sys_get_temp_dir() . '/bbe-r63g-' . getmypid() . '.log');
    try {
        @unlink($r63gSaltFile);
        @mkdir($r63gRun, 0700, true);
        file_put_contents($r63gRun . '/' . basename($r63gSaltFile), str_repeat('b2', 32));
        $r63gCached->setValue(null, null);
        clearstatcache();
        $db = Db::get();

        $r63gCookie = $r63gTry(static fn(): int => GdprService::logCookieConsent(['ip' => '203.0.113.63', 'categories' => ['analytics' => true], 'method' => 'banner_accept_all']));
        assert_true($r63gCookie['ok'] && $db->query('SELECT ip_hash FROM cookie_consent WHERE id = ' . (int)$r63gCookie['value'])->fetchColumn() === null,
            'R63 GDPR: the cookie banner records the choice without the IP hash while the salt is set aside (was: 500): ' . (string)$r63gCookie['value']);
        $r63gEvent = $r63gTry(static fn(): int => GdprService::logEvent(['action' => 'consent_change', 'email' => 'r63-pending@example.test', 'ip' => '203.0.113.63']));
        assert_true($r63gEvent['ok'] && $db->query('SELECT email_hash FROM gdpr_events WHERE id = ' . (int)$r63gEvent['value'])->fetchColumn() === null,
            'R63 GDPR: account preferences and the admin export log their event without the hash (was: 500): ' . (string)$r63gEvent['value']);
        $r63gOrder = (int)$db->query('SELECT MAX(id) FROM orders')->fetchColumn();
        if ($r63gOrder > 0) {
            ConsentService::setDefinitionsForTesting([]);
            $r63gConsent = $r63gTry(static fn() => ConsentService::record($r63gOrder, [ConsentService::DIGITAL_KEY => true],
                ['product_types' => VariantAvailability::DIGITAL_TYPES], '203.0.113.63', 'R63'));
            ConsentService::setDefinitionsForTesting(null);
            $r63gStored = $db->query("SELECT ip_hash FROM order_consents WHERE order_id = {$r63gOrder} AND consent_key = '" . ConsentService::DIGITAL_KEY . "'")->fetchColumn();
            assert_true($r63gConsent['ok'] && $r63gStored !== false,
                'R63 GDPR: a checkout with the digital-delivery consent records it while the salt is set aside (was: checkout failed): ' . (string)$r63gConsent['value']);
        } else {
            echo "  [SKIP] R63 GDPR: checkout consent (no order in this run)\n";
        }
        $r63gGuest = $r63gTry(static fn(): ?array => GdprService::guestErasure('r63-pending@example.test'));
        assert_true($r63gGuest['ok'] && $r63gGuest['value'] === null, 'R63 GDPR: a guest\'s customer page opens while the salt is set aside (was: 500): ' . json_encode($r63gGuest['value']));
        $r63gErase = $r63gTry(static fn(): array => GdprService::anonymizeGuest('r63-pending@example.test', 'admin'));
        assert_true(!$r63gErase['ok'] && str_contains((string)$r63gErase['value'], 'GdprSaltPending') && str_contains((string)$r63gErase['value'], 'mv '),
            'R63 GDPR: an erasure still waits for the salt, with the reason (it hashes what it keeps): ' . (string)$r63gErase['value']);
        clearstatcache();
        assert_true(!file_exists($r63gSaltFile), 'R63 GDPR: no new salt was started meanwhile');

        $r63gChecks = $r63gDoctor($r63gCfg);
        $r63gAside = $r63gChecks['backup.set_aside'] ?? [];
        assert_true(($r63gAside['status'] ?? '') === 'fail' && str_contains((string)($r63gAside['message'] ?? ''), 'erasures are refused'),
            'R63 doctor: backup.set_aside fails and says what the missing salt stops (was: a warning): ' . json_encode($r63gAside));
    } finally {
        $r63gRm($r63gRun);
        if ($r63gLiveSalt !== null) {
            file_put_contents($r63gSaltFile, $r63gLiveSalt);
            @chmod($r63gSaltFile, 0600);
        }
        @unlink($r63gSaltFile . RestoreRecovery::PENDING_SUFFIX);
        $r63gCached->setValue(null, null);
        ini_set('error_log', (string)$r63gOldLogger);
        clearstatcache();
    }
}

// Findings 3 and 11: a restore onto a new server, read by a shop that cannot see the restore's directories.
$r63gTmp = sys_get_temp_dir() . '/bbe-r63g-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r63gShop = $r63gTmp . '/shop';
$r63gData = $r63gTmp . '/data';
$r63gJob = $r63gData . '/jobs/pending/20261128-email_send-r63.json';
$r63gLegal = $r63gData . '/legal/stores/default/sk/privacy.html';
@mkdir($r63gShop . '/themes/default', 0700, true);
@mkdir(dirname($r63gJob), 0700, true);
@mkdir(dirname($r63gLegal), 0700, true);
file_put_contents($r63gShop . '/config.php', "<?php return ['db_name' => 'r63'];");
file_put_contents($r63gData . '/gdpr_salt', str_repeat('c3', 32));
file_put_contents($r63gJob, '{"type":"email_send"}');
file_put_contents($r63gLegal, '<p>Privacy</p>');
$r63gAppCfg = ['private_runtime_dir' => $r63gData, 'jobs_dir' => $r63gData . '/jobs', 'invoice_storage_dir' => $r63gData . '/invoices',
    'uploads_dir' => $r63gShop . '/uploads', 'gdpr_salt_file' => $r63gData . '/gdpr_salt', 'digital_assets_base_dir' => $r63gData . '/downloads'];
$r63gRecoveryDir = $r63gTmp . '/recovery';
$r63gCfgRestore = $r63gAppCfg + ['backup_recovery_dir' => $r63gRecoveryDir];
$r63gPdo = new PDO('sqlite:' . $r63gTmp . '/files.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r63gPdo->exec('CREATE TABLE x (id INTEGER PRIMARY KEY)');
try {
    BackupService::init($r63gPdo, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r63gTmp . '/backups',
        'recovery_dir' => $r63gRecoveryDir, 'files' => BackupService::defaultFileSources($r63gAppCfg, $r63gShop)], $r63gShop);
    $r63gPath = (string)BackupService::create(['label' => 'manual'])['remote_path'];
    foreach ([$r63gData . '/gdpr_salt', $r63gJob, $r63gLegal] as $r63gFile) unlink($r63gFile);
    $r63gFiles = BackupService::restoreFiles($r63gPath);
    $r63gRunDir = (string)($r63gFiles['aside_dir'] ?? '');
    clearstatcache();
    assert_equals($r63gRunDir . '/gdpr_salt', RestoreRecovery::pendingCopy($r63gData . '/gdpr_salt'),
        'R63 restore: the salt set aside is named next to where it belongs (gdpr_salt.pending), readable by the web user');

    // The web user cannot see the restore's recovery directory (another user's, 0700): modelled by a recovery path it lacks.
    $r63gWebCfg = $r63gAppCfg + ['backup_recovery_dir' => $r63gTmp . '/not-visible'];
    $r63gWeb = $r63gTry(static fn(): string => $r63gSaltOf->invoke(null, $r63gWebCfg));
    clearstatcache();
    assert_true(!$r63gWeb['ok'] && str_contains((string)$r63gWeb['value'], 'GdprSaltPending') && str_contains((string)$r63gWeb['value'], $r63gRunDir . '/gdpr_salt')
        && !file_exists($r63gData . '/gdpr_salt'),
        'R63 GDPR: a shop that cannot see the restore\'s directories starts no new salt; the error names the copy (was: a fresh salt): ' . (string)$r63gWeb['value']);
    assert_equals('fail', $r63gDoctor($r63gWebCfg)['backup.set_aside']['status'] ?? null, 'R63 doctor: it reports the salt set aside from the .pending note');

    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        echo "  [SKIP] R63 GDPR: an unlistable recovery directory (root lists every directory)\n";
    } else {
        rename($r63gData . '/gdpr_salt.pending', $r63gTmp . '/pending.keep');
        chmod($r63gRecoveryDir . '/from-backup', 0);
        try {
            clearstatcache();
            $r63gClosed = $r63gTry(static fn(): string => $r63gSaltOf->invoke(null, $r63gCfgRestore));
            clearstatcache();
            assert_true(!$r63gClosed['ok'] && str_contains((string)$r63gClosed['value'], 'cannot list ' . $r63gRecoveryDir . '/from-backup') && !file_exists($r63gData . '/gdpr_salt'),
                'R63 GDPR: a recovery directory this user cannot list is not taken as empty, no new salt: ' . (string)$r63gClosed['value']);
        } finally {
            chmod($r63gRecoveryDir . '/from-backup', 0700);
            rename($r63gTmp . '/pending.keep', $r63gData . '/gdpr_salt.pending');
        }
    }

    // Finding 11: the legal text and the job set aside are listed with the salt.
    $r63gMissing = RestoreRecovery::missingLive($r63gRecoveryDir, BackupService::defaultFileSources($r63gCfgRestore, $r63gShop));
    assert_equals(['gdpr_salt', 'legal', 'jobs'], array_keys($r63gMissing), 'R63 restore: the legal texts and jobs the shop lacks are found set aside too (was: one-file copies only)');
    assert_equals(['copy' => $r63gRunDir . '/legal', 'live' => $r63gData . '/legal', 'files' => 1], $r63gMissing['legal'] ?? null, 'R63 restore: a directory copy with its live directory and file count');
    $r63gMessage = (string)($r63gDoctor($r63gCfgRestore)['backup.set_aside']['message'] ?? '');
    assert_true(str_contains($r63gMessage, $r63gRunDir . '/jobs (1 file(s)) -> ' . $r63gData . '/jobs') && str_contains($r63gMessage, 'template terms'),
        'R63 doctor: backup.set_aside names the legal texts and jobs and what they stop: ' . $r63gMessage);

    rename($r63gRunDir . '/gdpr_salt', $r63gData . '/gdpr_salt');
    clearstatcache();
    assert_equals(str_repeat('c3', 32), $r63gSaltOf->invoke(null, $r63gWebCfg), 'R63 GDPR: once moved in, the backup\'s salt is used');
    clearstatcache();
    assert_true(!file_exists($r63gData . '/gdpr_salt.pending'), 'R63 GDPR: the .pending note goes once the salt is in place');
} catch (Throwable $e) {
    assert_true(false, 'R63 GDPR restore (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    BackupService::reset();
    $r63gPdo = null;
    gc_collect_cycles();
}
$r63gRm($r63gTmp);

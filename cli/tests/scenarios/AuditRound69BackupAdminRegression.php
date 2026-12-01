<?php

// R69 (review round 28, low): a merchant without a command line could neither make a backup nor take one off the server
// (only cli/backup.php could). Admin → Backups (BackupAdmin) makes one at once and downloads a listed backup's database or
// files archive; nothing outside the list is served.
echo "\n--- R69 backups: the admin makes a backup and downloads it ---\n";
$r69bRoot = sys_get_temp_dir() . '/bbe-r69b-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r69bRm = static function (string $path) use (&$r69bRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r69bRm($path . '/' . $entry);
    }
    @rmdir($path);
};
try {
    if (!class_exists('BackupAdmin')) throw new RuntimeException('no Admin → Backups (BackupAdmin)');
    $r69bShop = $r69bRoot . '/shop';
    $r69bData = $r69bRoot . '/data';
    @mkdir($r69bShop . '/uploads', 0700, true);
    @mkdir($r69bData, 0700, true);
    file_put_contents($r69bShop . '/config.php', "<?php return ['db_name' => 'r69b'];");
    $r69bPdo = new PDO('sqlite:' . $r69bRoot . '/shop.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r69bPdo->exec("CREATE TABLE r69b (id INTEGER PRIMARY KEY, note TEXT)");
    $r69bPdo->exec("INSERT INTO r69b (note) VALUES ('r69b-row')");
    $r69bAppCfg = ['private_runtime_dir' => $r69bData, 'jobs_dir' => $r69bData . '/jobs', 'invoice_storage_dir' => $r69bData . '/invoices',
        'uploads_dir' => $r69bShop . '/uploads', 'gdpr_salt_file' => $r69bData . '/gdpr_salt', 'digital_assets_base_dir' => $r69bData . '/downloads'];
    BackupAdmin::useBackups($r69bPdo, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r69bRoot . '/backups',
        'recovery_dir' => $r69bRoot . '/recovery', 'files' => BackupService::defaultFileSources($r69bAppCfg, $r69bShop)], $r69bShop);

    $r69bNone = BackupAdmin::restorePoints();
    $r69bMeta = BackupAdmin::create('r69-test@example.test');
    $r69bPoints = BackupAdmin::restorePoints();
    $r69bPoint = $r69bPoints[0] ?? [];
    assert_equals([null, [], 1, (string)$r69bMeta['remote_path'], 'manual', true, true],
        [BackupAdmin::unavailable(), $r69bNone, count($r69bPoints), $r69bPoint['path'] ?? null, $r69bPoint['label'] ?? null, ($r69bPoint['files'] ?? '') !== '', ($r69bPoint['size'] ?? 0) > 0],
        'R69 low: the admin makes a backup (labelled manual, with its files archive) and it is listed');

    // Only a listed backup or its files archive is served, exactly as listed.
    $r69bPath = (string)($r69bPoint['path'] ?? '');
    $r69bFiles = (string)($r69bPoint['files'] ?? '');
    assert_equals([$r69bPath, $r69bFiles, null, null, null, null],
        [BackupAdmin::downloadable($r69bPath), BackupAdmin::downloadable($r69bFiles), BackupAdmin::downloadable(''), BackupAdmin::downloadable('../' . $r69bPath),
            BackupAdmin::downloadable($r69bPath . '.meta.json'), BackupAdmin::downloadable('/etc/passwd')],
        'R69 low: a download takes a listed backup or files archive only (not its metadata, another path or a traversal)');
    $r69bLocal = BackupAdmin::fetch($r69bPath, 'r69-test@example.test');
    $r69bCopy = new PDO('sqlite:' . $r69bLocal, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r69bRow = (string)$r69bCopy->query('SELECT note FROM r69b')->fetchColumn();
    $r69bCopy = null;
    $r69bMode = DIRECTORY_SEPARATOR === '/' ? (fileperms($r69bLocal) & 0777) : 0600;
    @unlink($r69bLocal);
    $r69bArchive = BackupAdmin::fetch($r69bFiles, 'r69-test@example.test');
    $r69bTar = (string)file_get_contents($r69bArchive);
    @unlink($r69bArchive);
    assert_equals(['r69b-row', 0600, true], [$r69bRow, $r69bMode, str_contains($r69bTar, 'config.php')],
        'R69 low: the downloaded database is the backup (a private temporary copy), the files archive holds the shop\'s files');

    // The page: owner only (mail.manage, as the staging copy), the create form and the listed backup.
    foreach (['Shared', 'Integrations', 'Backups'] as $r69bModule) require_once dirname(TEST_CLI_DIR) . "/src/Entrypoints/Admin/{$r69bModule}.php";
    ob_start();
    pageBackups();
    $r69bPage = (string)ob_get_clean();
    $r69bNav = require dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Navigation.php';
    $r69bPerm = require dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Permissions.php';
    $r69bModules = require dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Modules.php';
    assert_true(str_contains($r69bPage, 'data-backups="create"') && str_contains($r69bPage, 'action=create') && str_contains($r69bPage, 'data-backup="' . esc($r69bPath) . '"')
        && str_contains($r69bPage, 'value="' . esc($r69bFiles) . '"') && ($r69bPerm['backups'] ?? '') === 'mail.manage'
        && in_array(['backups', 'mail.manage', 'admin.nav.backups', [], 'admin.nav.group.settings'], $r69bNav, true) && in_array('Backups', $r69bModules['backups'] ?? [], true),
        'R69 low: Admin → Backups (owner only) offers "Make backup" and lists the backup with its database and files archive');
} catch (Throwable $e) {
    if (ob_get_level() > 0 && !isset($r69bPage)) @ob_end_clean();
    assert_true(false, 'R69 backups admin (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if (class_exists('BackupAdmin')) BackupAdmin::useBackups(null);
    $r69bRm($r69bRoot);
}

// A backup stopped by the web worker's time limit raised an incident that named only its code: the e-mail, the Telegram
// message and the dashboard now say what to do.
echo "\n--- R69 backups: the time-limit incident says what to do ---\n";
try {
    if (!method_exists('IncidentMonitor', 'hint')) throw new RuntimeException('no incident hints (IncidentMonitor::hint)');
    $r69bIncident = ['code' => 'backup.scheduled_time_limit', 'phase' => 'backup', 'severity' => 'critical', 'store_id' => 'default',
        'correlation_id' => 'r69b', 'count' => 1, 'occurred_at' => gmdate('c')];
    $r69bHints = [];
    foreach (['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'] as $r69bLocale) {
        $r69bHint = IncidentMonitor::hint('backup.scheduled_time_limit', $r69bLocale);
        $r69bMail = MailService::render('merchant_incident', $r69bLocale, $r69bIncident + ['hint' => $r69bHint])['html'] ?? '';
        $r69bPlain = MailService::render('merchant_incident', $r69bLocale, $r69bIncident + ['hint' => ''])['html'] ?? '';
        $r69bHints[$r69bLocale] = [str_contains($r69bHint, 'cli/backup.php') && str_contains($r69bMail, 'cli/backup.php'), !str_contains($r69bPlain, '<strong>')];
    }
    $r69bTelegram = TelegramNotifier::incidentText($r69bIncident + ['hint' => IncidentMonitor::hint('backup.scheduled_time_limit', 'en')], 'shop.example');
    assert_equals([array_fill_keys(['sk', 'cs', 'en', 'de', 'pl', 'hu', 'es'], [true, true]), true, '', true],
        [$r69bHints, str_contains($r69bTelegram, 'What to do: ') && str_contains($r69bTelegram, 'Backups'), IncidentMonitor::hint('monitoring.test_alert', 'sk'),
            str_contains(IncidentMonitor::hint('backup.scheduled_interrupted', 'sk'), 'Zálohy')],
        'R69 low: the backup time-limit incident tells what to do in each language (e-mail, Telegram); a code without a hint adds nothing');
} catch (Throwable $e) {
    assert_true(false, 'R69 incident hint (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

<?php
/**
 * R69 (review round 28, low): Admin → Backups (BackupAdmin). Make a backup now and download it, without a command line.
 * A copy of every store's customers: mail.manage in every store and the current password, as Alerts & integrations
 * (integrationsEveryStore(), integrationsReauthenticated()).
 * R70 (review round 29, medium 1): the download is the whole backup in one file, and the admin restores a listed backup
 * or stores an uploaded one (a new server) — a restore no longer needs the command line.
 */

function backupsDone(?string $error = null): never {
    if ($error !== null) setFlash('err', $error);
    header('Location: admin.php?p=backups');
    exit;
}

/**
 * R71 (review round 30, low 17): a failed backup action in the admin's language; the error (technical, English) is the
 * detail line, with the shop's and its private directory's absolute paths shortened (was: the bare message with them).
 */
function backupsFailed(string $key, Throwable $e): never {
    $config = Security::config();
    $paths = array_filter([(string)($config['private_runtime_dir'] ?? '') => '<private>', dirname(__DIR__, 3) => '<shop>'], static fn(string $to, string $from): bool => $from !== '', ARRAY_FILTER_USE_BOTH);
    setFlash('err', I18n::format($key, ['reason' => I18n::t('admin.backups.reason_detail')]), [strtr($e->getMessage(), $paths)]);
    backupsDone();
}

/** R70 (review round 29, low): B, kB, MB and GB (was: kB and MB only — 3 GB read "3072,0 MB", 512 B "1 kB"). */
function backupsSize(int $bytes): string {
    $decimal = I18n::locale() === 'en' ? '.' : ',';
    if ($bytes >= 1073741824) return I18n::format('admin.backups.size_gb', ['size' => number_format($bytes / 1073741824, 1, $decimal, '')]);
    if ($bytes >= 1048576) return I18n::format('admin.backups.size_mb', ['size' => number_format($bytes / 1048576, 1, $decimal, '')]);
    if ($bytes >= 1024) return I18n::format('admin.backups.size_kb', ['size' => (string)(int)ceil($bytes / 1024)]);
    return I18n::format('admin.backups.size_b', ['size' => (string)$bytes]);
}

/** The largest upload PHP accepts here, in bytes (upload_max_filesize and post_max_size). */
function backupsUploadLimit(): int {
    $bytes = static function (string $value): int {
        $value = trim($value);
        $number = (int)$value;
        return match (strtolower(substr($value, -1))) { 'g' => $number << 30, 'm' => $number << 20, 'k' => $number << 10, default => $number };
    };
    $limits = array_filter([$bytes((string)ini_get('upload_max_filesize')), $bytes((string)ini_get('post_max_size'))], static fn(int $b): bool => $b > 0);
    return $limits === [] ? 0 : min($limits);
}

/** R71 (review round 30, low 15): the second factor a download asks of an admin who signs in with one (AdminIdentity::confirmMfa()). */
function backupsMfaField(): string {
    if (empty($_SESSION['admin_identity_id']) || !AdminIdentity::mfaRequired((int)$_SESSION['admin_identity_id'])) return '';
    return '<div class="form-row"><label>' . esc(I18n::t('admin.backups.download_mfa')) . ' <input type="text" name="current_mfa" inputmode="numeric" autocomplete="one-time-code"></label>'
        . '<small class="muted" style="display:block">' . esc(I18n::t('admin.backups.download_mfa_hint')) . '</small></div>';
}

/**
 * R73 (review round 31, medium 1): the second factor of every backup action that hands over or replaces the data — a
 * download, a restore and an upload (was: the download only; an upload and a restore of a bundle with an owner of the
 * attacker's, then that owner downloading the "before restore" snapshot, took everything with the password alone). A
 * backup made before a restore while admins had a second factor downloads only for an account with one. A restore run
 * from the recovery window is exempt: its sign-in took a fresh code from the record kept outside the database.
 * Null when the action may go on, else the message.
 */
function backupsSecondFactor(?string $download = null): ?string {
    if ($download === null && MaintenanceMode::recovery() !== []) return null;
    $id = (int)($_SESSION['admin_identity_id'] ?? 0);
    if ($download !== null && BackupAdmin::downloadNeedsMfa($download) && ($id === 0 || !AdminIdentity::mfaRequired($id))) {
        return I18n::t('admin.backups.download_mfa_setup');
    }
    if ($id > 0 && !AdminIdentity::confirmMfa($id, (string)($_POST['current_mfa'] ?? ''))) return I18n::t('admin.backups.download_mfa_invalid');
    return null;
}

/**
 * R71 (review round 30, low 15): the result of the last restore, also after it signed the admin out (sessions restored),
 * and, outside a restore's window ($open), the database copies a killed restore left, to delete here.
 */
function backupsAfterRestore(bool $open, string $csrf, Closure $t): void {
    $last = BackupAdmin::lastRestore();
    if ($last !== null && $last['id'] !== ($_SESSION['backups_restore_seen'] ?? null)): ?>
    <div class="flash flash-<?= $last['code'] === 0 ? 'ok' : 'err' ?>" role="status" data-backups-last-restore>
        <p><?= esc(I18n::format($last['code'] === 0 ? 'admin.backups.restored' : 'admin.backups.restore_failed', ['path' => $last['path'], 'reason' => (string)end($last['lines'])]))
            . ' (' . esc(I18n::dateTime(gmdate('Y-m-d H:i:s', $last['time']))) . ')' ?></p>
        <?php if ($last['lines'] !== []): ?><details><summary><?= $t('restore_report') ?></summary><pre><?= esc(implode("\n", $last['lines'])) ?></pre></details><?php endif; ?>
    </div>
    <?php endif;
    $leftovers = $open ? BackupAdmin::leftovers() : [];
    if ($leftovers === []) return; ?>
    <div class="card" data-backups="leftovers">
        <h3><?= $t('leftovers') ?></h3>
        <p class="muted"><?= $t('leftovers_hint') ?></p>
        <ul><?php foreach ($leftovers as $leftover): ?><li><code><?= esc($leftover) ?></code></li><?php endforeach; ?></ul>
        <form method="post" action="admin.php?p=backups&amp;action=leftovers"><?= $csrf ?><?= integrationsPasswordField() ?>
            <button class="btn btn-danger" type="submit"><?= $t('leftovers_run') ?></button></form>
    </div>
    <?php
}

function pageBackups(): void {
    $t = static fn(string $key): string => esc(I18n::t('admin.backups.' . $key));
    echo '<h1>' . esc(I18n::t('admin.title.backups')) . '</h1>';
    if (!integrationsEveryStore()) {
        ?><p class="flash flash-err" role="alert" data-backups-every-store><?= $t('every_store') ?></p><?php
        return;
    }
    $refusal = BackupAdmin::unavailable();
    $points = BackupService::isEnabled() ? BackupAdmin::restorePoints() : [];
    $csrf = '<input type="hidden" name="csrf_token" value="' . Security::csrfToken() . '">';
    // R70 (capability review run 770): a restore was killed or left half-done; only running a restore again is offered.
    $recovery = MaintenanceMode::recovery();
    if ($recovery !== []): ?>
    <div class="flash flash-err" role="alert" data-backups-recovery><p><?= $t('recovery') ?></p>
        <?php foreach ($recovery as $failure): ?><p><code><?= esc($failure['reason']) ?></code></p><?php endforeach; ?></div>
    <?php else: ?>
    <p class="muted"><?= $t('intro') ?></p>
    <?php endif; backupsAfterRestore($recovery === [], $csrf, $t); if ($recovery === []): ?>
    <div class="card" data-backups="create">
        <h3><?= $t('create') ?></h3>
        <?php if ($refusal !== null): ?><div class="flash flash-err" role="alert" data-backups-unavailable><?= esc($refusal) ?></div>
        <?php else: ?><form method="post" action="admin.php?p=backups&amp;action=create"><?= $csrf ?>
            <p class="muted"><?= $t('create_hint') ?></p><?= integrationsPasswordField() ?>
            <button class="btn btn-primary" type="submit"><?= $t('create_run') ?></button></form><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="card" data-backups="list">
        <h3><?= $t('list') ?></h3>
        <?php if ($points === []): ?><p class="muted" data-backups-none><?= $t('none') ?></p>
        <?php else: ?><form method="post" action="admin.php?p=backups&amp;action=download"><?= $csrf ?>
        <p class="muted"><?= $t('download_hint') ?></p>
        <div class="table-scroll"><table><tr><th></th><th><?= $t('time') ?></th><th><?= $t('label') ?></th><th><?= $t('database') ?></th><th><?= $t('files') ?></th></tr>
        <?php foreach ($points as $i => $point): ?><tr data-backup="<?= esc($point['path']) ?>">
            <td><input type="radio" name="path" id="backup-<?= $i ?>" value="<?= esc($point['path']) ?>" required<?= $i === 0 ? ' checked' : '' ?>></td>
            <td><label for="backup-<?= $i ?>"><?= esc(I18n::dateTime(gmdate('Y-m-d H:i:s', $point['time']))) ?></label></td><td><?= esc(adminCodeLabel('admin.backups.label_', $point['label'])) ?></td>
            <td><?= esc(backupsSize($point['size'])) ?></td><td><?= $point['files'] !== '' ? esc(backupsSize($point['files_size'])) : '—' ?></td></tr>
        <?php endforeach; ?></table></div>
        <?= integrationsPasswordField() ?><?php if ($recovery === []): ?><?= backupsMfaField() ?><button class="btn" type="submit"><?= $t('download') ?></button><?php endif; ?>
        <fieldset class="card" data-backups="restore"><legend><?= $t('restore') ?></legend>
            <p class="muted"><?= $t('restore_hint') ?></p>
            <label><input type="checkbox" name="files" value="1" checked> <?= $t('restore_files') ?></label><br>
            <label><input type="checkbox" name="confirm_restore" value="1"> <?= $t('restore_confirm') ?></label><br>
            <button class="btn btn-danger" type="submit" formaction="admin.php?p=backups&amp;action=restore"><?= $t('restore_run') ?></button>
        </fieldset></form><?php endif; ?>
    </div>
    <?php if ($recovery !== []) return; ?>
    <div class="card" data-backups="upload">
        <h3><?= $t('upload') ?></h3>
        <form method="post" action="admin.php?p=backups&amp;action=upload" enctype="multipart/form-data"><?= $csrf ?>
            <p class="muted"><?= esc(I18n::format('admin.backups.upload_hint', ['limit' => backupsSize(backupsUploadLimit())])) ?></p>
            <input type="file" name="bundle" accept=".tar,application/x-tar" required><?= integrationsPasswordField() ?><?= backupsMfaField() ?>
            <button class="btn" type="submit"><?= $t('upload_run') ?></button></form>
    </div>
    <?php
}

function handleBackupsCreate(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    if (!Security::rateLimit('admin_backup_create', 6, 3600)) backupsDone(I18n::t('admin.backups.limited'));
    try {
        $meta = BackupAdmin::create(Security::adminUser());
        setFlash('ok', I18n::format('admin.backups.created', ['path' => (string)$meta['remote_path']]));
    } catch (Throwable $e) {
        Logger::exception('backup.admin_failed', $e);
        backupsFailed('admin.backups.failed', $e);
    }
    backupsDone();
}

function handleBackupsDownload(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    $path = BackupAdmin::downloadable(is_string($_POST['path'] ?? null) ? $_POST['path'] : '');
    if ($path === null) backupsDone(I18n::t('admin.backups.unknown'));
    if (!Security::rateLimit('admin_backup_download', 10, 3600)) backupsDone(I18n::t('admin.backups.limited'));
    // R71 (review round 30, low 15): the bundle holds config.php and every admin's TOTP secret: the second factor too.
    $refused = backupsSecondFactor($path);
    if ($refused !== null) backupsDone($refused);
    try {
        BackupAdmin::sendBundle($path, Security::adminUser());
    } catch (Throwable $e) {
        Logger::exception('backup.admin_download_failed', $e);
        if (!headers_sent()) backupsDone(I18n::t('admin.backups.download_failed'));
    }
    exit;
}

function handleBackupsRestore(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    $path = BackupAdmin::downloadable(is_string($_POST['path'] ?? null) ? $_POST['path'] : '');
    if ($path === null) backupsDone(I18n::t('admin.backups.unknown'));
    if (($_POST['confirm_restore'] ?? '') !== '1') backupsDone(I18n::t('admin.backups.restore_unconfirmed'));
    if (!Security::rateLimit('admin_backup_restore', 3, 3600)) backupsDone(I18n::t('admin.backups.limited'));
    $refused = backupsSecondFactor();
    if ($refused !== null) backupsDone($refused);
    try {
        $result = BackupAdmin::restore($path, ($_POST['files'] ?? '') === '1', Security::adminUser());
    } catch (Throwable $e) {
        Logger::exception('backup.admin_restore_failed', $e);
        backupsFailed('admin.backups.restore_failed', $e);
    }
    setFlash($result['code'] === 0 ? 'ok' : 'err', I18n::format($result['code'] === 0 ? 'admin.backups.restored' : 'admin.backups.restore_failed',
        ['path' => $path, 'reason' => (string)end($result['lines'])]), $result['lines']);
    $_SESSION['backups_restore_seen'] = $result['id']; // this session shows it as its message; a new sign-in on the page
    backupsDone();
}

function handleBackupsLeftovers(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    try {
        $removed = BackupAdmin::removeLeftovers(Security::adminUser());
        setFlash('ok', I18n::format('admin.backups.leftovers_removed', ['count' => (string)$removed]));
    } catch (Throwable $e) {
        Logger::exception('backup.admin_leftovers_failed', $e);
        backupsFailed('admin.backups.failed', $e);
    }
    backupsDone();
}

function handleBackupsUpload(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    if (!Security::rateLimit('admin_backup_upload', 6, 3600)) backupsDone(I18n::t('admin.backups.limited'));
    $refused = backupsSecondFactor();
    if ($refused !== null) backupsDone($refused);
    $file = $_FILES['bundle'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        $tooLarge = is_array($file) && in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        backupsDone($tooLarge ? I18n::format('admin.backups.upload_too_large', ['limit' => backupsSize(backupsUploadLimit())]) : I18n::t('admin.backups.upload_missing'));
    }
    try {
        $path = BackupAdmin::import($file['tmp_name'], Security::adminUser());
        setFlash('ok', I18n::format('admin.backups.uploaded', ['path' => $path]));
    } catch (Throwable $e) {
        Logger::exception('backup.admin_upload_failed', $e);
        backupsFailed('admin.backups.upload_failed', $e);
    }
    backupsDone();
}

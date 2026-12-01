<?php
/**
 * R69 (review round 28, low): Admin â†’ Backups (BackupAdmin). Make a backup now and download a backup's database or files
 * archive, without a command line. A copy of every store's customers: mail.manage in every store and the current
 * password, as Alerts & integrations (integrationsEveryStore(), integrationsReauthenticated()).
 */

function backupsDone(?string $error = null): never {
    if ($error !== null) setFlash('err', $error);
    header('Location: admin.php?p=backups');
    exit;
}

function backupsSize(int $bytes): string {
    return $bytes >= 1048576 ? sprintf('%.1f MB', $bytes / 1048576) : sprintf('%d kB', (int)ceil($bytes / 1024));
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
    ?>
    <p class="muted"><?= $t('intro') ?></p>
    <div class="card" data-backups="create">
        <h3><?= $t('create') ?></h3>
        <?php if ($refusal !== null): ?><div class="flash flash-err" role="alert" data-backups-unavailable><?= esc($refusal) ?></div>
        <?php else: ?><form method="post" action="admin.php?p=backups&amp;action=create"><?= $csrf ?>
            <p class="muted"><?= $t('create_hint') ?></p><?= integrationsPasswordField() ?>
            <button class="btn btn-primary" type="submit"><?= $t('create_run') ?></button></form><?php endif; ?>
    </div>
    <div class="card" data-backups="list">
        <h3><?= $t('list') ?></h3>
        <?php if ($points === []): ?><p class="muted" data-backups-none><?= $t('none') ?></p>
        <?php else: ?><form method="post" action="admin.php?p=backups&amp;action=download"><?= $csrf ?>
        <p class="muted"><?= $t('download_hint') ?></p>
        <div class="table-scroll"><table><tr><th><?= $t('time') ?></th><th><?= $t('label') ?></th><th><?= $t('database') ?></th><th><?= $t('files') ?></th></tr>
        <?php foreach ($points as $point): ?><tr data-backup="<?= esc($point['path']) ?>"><td><?= esc(I18n::dateTime(gmdate('Y-m-d H:i:s', $point['time']))) ?></td><td><?= esc($point['label']) ?></td>
            <td><label><input type="radio" name="path" value="<?= esc($point['path']) ?>" required> <?= esc(backupsSize($point['size'])) ?></label></td>
            <td><?php if ($point['files'] !== ''): ?><label><input type="radio" name="path" value="<?= esc($point['files']) ?>"> <?= esc(backupsSize($point['files_size'])) ?></label><?php endif; ?></td></tr>
        <?php endforeach; ?></table></div>
        <?= integrationsPasswordField() ?><button class="btn" type="submit"><?= $t('download') ?></button></form><?php endif; ?>
        <p class="muted"><?= $t('restore_hint') ?></p>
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
        backupsDone(I18n::format('admin.backups.failed', ['reason' => $e->getMessage()]));
    }
    backupsDone();
}

function handleBackupsDownload(): void {
    if (!integrationsEveryStore()) backupsDone(I18n::t('admin.backups.every_store'));
    if (!integrationsReauthenticated()) backupsDone();
    $path = BackupAdmin::downloadable(is_string($_POST['path'] ?? null) ? $_POST['path'] : '');
    if ($path === null) backupsDone(I18n::t('admin.backups.unknown'));
    if (!Security::rateLimit('admin_backup_download', 10, 3600)) backupsDone(I18n::t('admin.backups.limited'));
    try {
        $local = BackupAdmin::fetch($path, Security::adminUser());
    } catch (Throwable $e) {
        Logger::exception('backup.admin_download_failed', $e);
        backupsDone(I18n::t('admin.backups.download_failed'));
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) . '"');
    header('Content-Length: ' . (string)filesize($local));
    header('Cache-Control: no-store, private');
    readfile($local);
    @unlink($local);
    exit;
}

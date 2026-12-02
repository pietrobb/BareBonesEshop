<?php
/**
 * R66 (review round 26, medium 10): Admin → Alerts & integrations. What a merchant without a command line could not set
 * before: the address notifications and alerts go to, the Telegram chat for alerts, the Packeta API key (and a refresh
 * of its pick-up points) and the staging copy. Stored by OperationsSettings; run by OperationsTasks and the worker.
 */

/**
 * R68 (review round 27, low L5): the page holds settings of the whole installation (alert addresses, Telegram, the
 * Packeta key, a copy of every store's customers): mail.manage in every store, not only in the store being viewed.
 */
function integrationsEveryStore(): bool {
    return AdminStoreScope::canEveryStore('mail.manage', Bootstrap::stores(), $_SESSION);
}

/** R68 (review round 27, low L5): a secret or a staging copy changes only with the admin's current password (throttled). */
function integrationsReauthenticated(): bool {
    // R70 (capability review run 772): signed in with an admin restore's record (the database may be gone): its password.
    if (AdminRecoveryLogin::signedIn()) {
        if (AdminRecoveryLogin::confirm((string)($_POST['current_password'] ?? ''))) return true;
        setFlash('err', I18n::t('admin.users.current_password_invalid'));
        return false;
    }
    if (empty($_SESSION['admin_identity_id'])) return true; // the config admin of a legacy install has no account password
    $result = AdminIdentity::reauthenticate((int)$_SESSION['admin_identity_id'], (string)($_POST['current_password'] ?? ''), (string)($_SESSION['admin_session_id'] ?? ''));
    if ($result !== 'ok') setFlash('err', I18n::t($result === 'locked' ? 'admin.users.reauth_locked' : 'admin.users.current_password_invalid'));
    return $result === 'ok';
}

function integrationsPasswordField(): string {
    if (empty($_SESSION['admin_identity_id']) && !AdminRecoveryLogin::signedIn()) return '';
    return '<div class="form-row"><label>' . esc(I18n::t('admin.users.current_password')) . ' <input type="password" name="current_password" required autocomplete="current-password"></label></div>';
}

function pageIntegrations(): void {
    if (!integrationsEveryStore()) {
        echo '<h1>' . esc(I18n::t('admin.title.integrations')) . '</h1><p class="flash flash-err" role="alert" data-integrations-every-store>' . esc(I18n::t('admin.integrations.every_store')) . '</p>';
        return;
    }
    $config = Security::config();
    $saved = OperationsSettings::raw();
    $recipients = MerchantNotifier::recipients($config);
    $staging = OperationsTasks::stagingState();
    $packetaEnv = (string)Env::get('SHIP_PACKETA_API_KEY') !== '';
    $csrf = '<input type="hidden" name="csrf_token" value="' . Security::csrfToken() . '">';
    $t = static fn(string $key): string => esc(I18n::t('admin.integrations.' . $key));
    ?>
    <h1><?= esc(I18n::t('admin.title.integrations')) ?></h1>
    <?php // R68 (review round 27, low): a copy under a URL path is open on nginx until its include is added by hand.
    foreach (StagingClone::warnings($config, stripos((string)($_SERVER['SERVER_SOFTWARE'] ?? ''), 'nginx') !== false) as $warning): ?>
    <div class="flash flash-err" role="alert" data-integrations-staging-warning="<?= esc($warning['name']) ?>"><?= esc(I18n::format('admin.integrations.' . $warning['name'], $warning['vars'])) ?></div>
    <?php endforeach; ?>
    <p class="muted"><?= $t('intro') ?></p>
    <div class="card" data-integrations="notifications">
        <h3><?= $t('notifications') ?></h3>
        <p class="muted" data-integrations-recipients><?= esc(I18n::format('admin.integrations.recipients_now', ['emails' => $recipients === [] ? '—' : implode(', ', $recipients)])) ?></p>
        <form method="post" action="admin.php?p=integrations&amp;action=save"><?= $csrf ?><input type="hidden" name="section" value="notifications">
            <div class="form-row"><label for="int-recipients"><?= $t('recipients') ?></label>
                <textarea id="int-recipients" name="recipients" rows="2" maxlength="1300"><?= esc(implode("\n", OperationsSettings::recipients())) ?></textarea>
                <p class="muted"><?= esc(I18n::format('admin.integrations.recipients_hint', ['max' => OperationsSettings::MAX_RECIPIENTS])) ?></p></div>
            <label><input type="checkbox" name="alerts_enabled" value="1"<?= ($saved['alerts_enabled'] ?? (($config['incident_alerts']['enabled'] ?? false) === true)) ? ' checked' : '' ?>> <?= $t('alerts_enabled') ?></label>
            <p><button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.btn.save')) ?></button></p>
        </form>
        <?php /* R68 (review round 27, low L5): a test alert on the channels set here, without a command line */ ?>
        <form method="post" action="admin.php?p=integrations&amp;action=test_alert" data-integrations-test-alert><?= $csrf ?>
            <p class="muted"><?= $t('test_alert_hint') ?></p><button class="btn" type="submit"><?= $t('test_alert') ?></button></form>
    </div>
    <div class="card" data-integrations="telegram">
        <h3><?= $t('telegram') ?></h3>
        <p class="muted"><?= $t('telegram_hint') ?></p>
        <?php if (OperationsSettings::secretUnreadable('telegram_bot_token')): ?><div class="flash flash-err" role="alert"><?= $t('secret_unreadable') ?></div><?php endif; ?>
        <form method="post" action="admin.php?p=integrations&amp;action=save" autocomplete="off"><?= $csrf ?><input type="hidden" name="section" value="telegram">
            <div class="form-row"><label for="int-chat"><?= $t('telegram_chat_id') ?></label>
                <input id="int-chat" name="telegram_chat_id" maxlength="33" value="<?= esc((string)($saved['telegram_chat_id'] ?? '')) ?>"></div>
            <div class="form-row"><label for="int-bot"><?= $t('telegram_bot_token') ?></label>
                <input id="int-bot" name="telegram_bot_token" type="password" maxlength="110" autocomplete="new-password"></div>
            <?php if ((string)($saved['telegram_bot_token'] ?? '') !== ''): ?>
            <p class="muted" data-integrations-secret="telegram"><?= $t('secret_saved') ?></p>
            <label><input type="checkbox" name="clear_telegram_bot_token" value="1"> <?= $t('secret_clear') ?></label>
            <?php endif; ?>
            <?= integrationsPasswordField() ?>
            <p><button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.btn.save')) ?></button></p>
        </form>
    </div>
    <div class="card" data-integrations="packeta">
        <h3><?= $t('packeta') ?></h3>
        <p class="muted"><?= $t('packeta_hint') ?></p>
        <?php if ($packetaEnv): ?><p class="muted" data-integrations-env="SHIP_PACKETA_API_KEY"><?= esc(I18n::format('admin.mail.env_locked', ['name' => 'SHIP_PACKETA_API_KEY'])) ?></p>
        <?php else: ?>
        <?php if (OperationsSettings::secretUnreadable('packeta_api_key')): ?><div class="flash flash-err" role="alert"><?= $t('secret_unreadable') ?></div><?php endif; ?>
        <form method="post" action="admin.php?p=integrations&amp;action=save" autocomplete="off"><?= $csrf ?><input type="hidden" name="section" value="packeta">
            <div class="form-row"><label for="int-packeta"><?= $t('packeta_api_key') ?></label>
                <input id="int-packeta" name="packeta_api_key" type="password" maxlength="64" autocomplete="new-password"></div>
            <?php if ((string)($saved['packeta_api_key'] ?? '') !== ''): ?>
            <p class="muted" data-integrations-secret="packeta"><?= $t('secret_saved') ?></p>
            <label><input type="checkbox" name="clear_packeta_api_key" value="1"> <?= $t('secret_clear') ?></label>
            <?php endif; ?>
            <?= integrationsPasswordField() ?>
            <p><button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.btn.save')) ?></button></p>
        </form>
        <?php endif; ?>
        <?php if (isset($saved['packeta_synced_at'])): ?>
        <p class="muted" data-integrations-packeta-result><?= esc(I18n::format('admin.integrations.packeta_last', ['time' => I18n::dateTime(gmdate('Y-m-d H:i:s', (int)$saved['packeta_synced_at'])),
            'result' => implode(', ', array_map(static fn($country, $value): string => $country . ': ' . (is_int($value) ? (string)$value : I18n::t('admin.integrations.packeta_failed') . ' (' . $value . ')'),
                array_keys((array)($saved['packeta_result'] ?? [])), (array)($saved['packeta_result'] ?? [])))])) ?></p>
        <?php endif; ?>
        <form method="post" action="admin.php?p=integrations&amp;action=packeta_refresh"><?= $csrf ?>
            <button class="btn" type="submit"><?= $t('packeta_refresh') ?></button></form>
    </div>
    <div class="card" data-integrations="staging" data-staging-status="<?= esc((string)($staging['status'] ?? '')) ?>">
        <h3><?= $t('staging') ?></h3>
        <p class="muted"><?= esc(I18n::format('admin.integrations.staging_hint', ['days' => StagingClone::RETENTION_DAYS])) ?></p>
        <?php if (isset($config['staging'])): ?><p class="muted"><?= $t('staging_is_copy') ?></p><?php else: ?>
        <?php if (isset($staging['status'])): ?>
        <p data-integrations-staging-state><?= esc(I18n::format('admin.integrations.staging_status', ['status' => I18n::t('admin.integrations.staging_status.' . $staging['status']),
            'url' => (string)($staging['url'] ?? ''), 'time' => (string)($staging['finished_at'] ?? $staging['started_at'] ?? $staging['queued_at'] ?? '')])) ?></p>
        <?php if ((string)($staging['error'] ?? '') !== ''): ?><div class="flash flash-err" role="alert"><?= esc((string)$staging['error']) ?></div><?php endif; ?>
        <?php if ((string)($staging['maintenance_error'] ?? '') !== ''): ?><div class="flash flash-err" role="alert"><?= esc((string)$staging['maintenance_error']) ?></div><?php endif; ?>
        <?php foreach ((array)($staging['warnings'] ?? []) as $warning): ?><p class="muted"><?= esc((string)$warning) ?></p><?php endforeach; ?>
        <?php if ((array)($staging['log'] ?? []) !== []): ?><pre class="muted"><?= esc(implode("\n", (array)$staging['log'])) ?></pre><?php endif; ?>
        <?php endif; ?>
        <?php // R68 (review round 27, medium M3): every copy the live shop maintains, not only the last request's.
        $copies = array_filter(StagingRegistry::all((string)($config['private_runtime_dir'] ?? '')), static fn(array $c): bool => ($c['purged_at'] ?? '') === '');
        if ($copies !== []): ?>
        <ul data-integrations-staging-copies><?php foreach ($copies as $copy): ?>
            <li><?= esc(I18n::format('admin.integrations.staging_copy', ['url' => (string)$copy['url'], 'target' => (string)$copy['target'], 'expires' => (string)($copy['expires_at'] ?? ''),
                'maintained' => (string)($copy['maintained_at'] ?? '—')])) ?></li>
        <?php endforeach; ?></ul>
        <?php endif; ?>
        <form method="post" action="admin.php?p=integrations&amp;action=staging" autocomplete="off"><?= $csrf ?>
            <div class="form-row"><label for="int-st-target"><?= $t('staging_target') ?></label>
                <input id="int-st-target" name="staging_target" required maxlength="1024" placeholder="<?= esc(dirname(__DIR__, 3) . '/test') ?>" value="<?= esc((string)($staging['target'] ?? '')) ?>"></div>
            <div class="form-row"><label for="int-st-url"><?= $t('staging_url') ?></label>
                <input id="int-st-url" name="staging_url" type="url" required maxlength="1024" placeholder="https://staging.example.com" value="<?= esc((string)($staging['url'] ?? '')) ?>"></div>
            <?php if (($config['db_driver'] ?? 'sqlite') === 'mysql'): ?>
            <div class="form-row"><label for="int-st-db"><?= $t('staging_mysql_database') ?></label>
                <input id="int-st-db" name="staging_mysql_database" required maxlength="64" pattern="[A-Za-z0-9_]{1,64}" value="<?= esc((string)($staging['mysql_database'] ?? '')) ?>"></div>
            <?php endif; ?>
            <div class="form-row"><label for="int-st-days"><?= $t('staging_retention_days') ?></label>
                <input id="int-st-days" name="staging_retention_days" type="number" min="1" max="<?= StagingClone::RETENTION_DAYS ?>" value="<?= (int)($staging['retention_days'] ?? StagingClone::RETENTION_DAYS) ?>"></div>
            <div class="form-row"><label for="int-st-pw"><?= $t('staging_password') ?></label>
                <input id="int-st-pw" name="staging_password" type="password" minlength="12" maxlength="200" autocomplete="new-password">
                <p class="muted"><?= $t('staging_password_hint') ?></p></div>
            <?= integrationsPasswordField() ?>
            <button class="btn btn-primary" type="submit"<?= in_array($staging['status'] ?? '', ['queued', 'running'], true) ? ' disabled' : '' ?>><?= $t('staging_run') ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php
}

function handleIntegrationsSave(): void {
    $section = is_string($_POST['section'] ?? null) ? $_POST['section'] : '';
    if (!integrationsEveryStore()) integrationsRefused();
    [$values, $errors] = OperationsSettings::validate($section, $_POST);
    // R68 (review round 27, low L5): the Telegram bot token and chat and the Packeta key only with the current password.
    if ($errors === [] && in_array($section, ['telegram', 'packeta'], true) && !integrationsReauthenticated()) {
        header('Location: admin.php?p=integrations');
        exit;
    }
    if ($errors === []) {
        $error = OperationsSettings::save($values, null, 'admin:' . Security::adminUser());
        if ($error === null) {
            setFlash('ok', I18n::t('admin.integrations.saved'));
        } else {
            $errors = ['save_' . $error];
        }
    }
    if ($errors !== []) setFlash('err', implode(' ', array_map(static fn(string $code): string => I18n::t('admin.integrations.error.' . $code), $errors)));
    header('Location: admin.php?p=integrations');
    exit;
}

function integrationsRefused(): never {
    setFlash('err', I18n::t('admin.integrations.every_store'));
    header('Location: admin.php?p=integrations');
    exit;
}

function handleIntegrationsPacketaRefresh(): void {
    if (!integrationsEveryStore()) integrationsRefused();
    if (!Security::rateLimit('admin_packeta_refresh', 6, 3600)) {
        setFlash('err', I18n::t('admin.integrations.packeta_limited'));
    } else {
        @set_time_limit(WebWorker::TIME_LIMIT);
        $result = OperationsTasks::refreshPickupPoints(true);
        if ($result === null) {
            setFlash('err', I18n::t('admin.integrations.packeta_nothing'));
        } else {
            $failed = array_filter($result, static fn($value): bool => !is_int($value));
            setFlash($failed === [] ? 'ok' : 'err', I18n::format($failed === [] ? 'admin.integrations.packeta_done' : 'admin.integrations.packeta_some_failed',
                ['result' => integrationsPacketaResult($result)]));
        }
    }
    header('Location: admin.php?p=integrations');
    exit;
}

/** R70 (review round 29, low): points per country and the home-delivery carriers, named in the admin's language (was: "carriers: 4"). */
function integrationsPacketaResult(array $result): string {
    return implode(', ', array_map(static fn($key, $value): string => ($key === 'carriers' ? I18n::t('admin.integrations.packeta_carriers') : $key) . ': ' . $value,
        array_keys($result), $result));
}

/** R68 (review round 27, low L5): sends a test alert on every configured channel and says which delivered it. */
function handleIntegrationsTestAlert(): void {
    if (!integrationsEveryStore()) integrationsRefused();
    if (!Security::rateLimit('admin_alert_test', 5, 3600)) {
        setFlash('err', I18n::t('admin.integrations.test_alert_limited'));
    } else {
        $result = IncidentMonitor::sendTest();
        $lines = array_map(static fn(string $to, string $status): string => I18n::format('admin.integrations.test_alert_mail.' . $status, ['to' => $to]),
            array_keys($result['mail']), $result['mail']);
        if ($result['telegram'] !== null) $lines[] = I18n::t('admin.integrations.test_alert_telegram.' . $result['telegram']);
        $failed = array_intersect(['failed', 'invalid'], [...array_values($result['mail']), (string)$result['telegram']]) !== [];
        setFlash($lines === [] || $failed ? 'err' : 'ok', $lines === [] ? I18n::t('admin.integrations.test_alert_none') : implode(' ', $lines));
    }
    header('Location: admin.php?p=integrations');
    exit;
}

function handleIntegrationsStaging(): void {
    // R68 (review round 27, low L5): a copy of every store's customers, only with the current password.
    if (!integrationsEveryStore()) integrationsRefused();
    if (!integrationsReauthenticated()) {
        header('Location: admin.php?p=integrations');
        exit;
    }
    $refusal = OperationsTasks::queueStaging($_POST);
    if ($refusal === null) {
        AuditLog::log('operations_settings', 0, null, ['staging' => 'queued'], 'Staging copy requested');
        setFlash('ok', I18n::t('admin.integrations.staging_queued'));
    } else {
        setFlash('err', I18n::format('admin.integrations.staging_refused', ['reason' => $refusal]));
    }
    header('Location: admin.php?p=integrations');
    exit;
}

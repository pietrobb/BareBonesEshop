<?php
/** Shared admin presentation helpers. */

/** R21: $details (e.g. the refused rows of an import and why) are listed under the message, the first 20 of them. */
function setFlash(string $type, string $msg, array $details = []): void {
    $more = count($details) - 20;
    // R22: each line is clipped too: one 1 MB feed value made a 9 MB page.
    $details = array_map(static fn($line): string => Str::clip((string)$line), array_slice(array_values($details), 0, 20));
    if ($more > 0) $details[] = strtr(I18n::t('admin.common.flash_more'), ['{count}' => (string)$more]);
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg, 'details' => $details];
}
function flash(): void {
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        $details = array_map(static fn(string $line): string => '<li>' . esc($line) . '</li>', (array)($f['details'] ?? []));
        echo '<div class="flash flash-' . esc($f['type']) . '">' . esc($f['msg'])
            . ($details !== [] ? '<ul class="flash-details">' . implode('', $details) . '</ul>' : '') . '</div>';
        unset($_SESSION['flash']);
    }
}
/**
 * Shutdown guard for the buffered admin page: a fatal error mid-render (memory or time limit, uncaught error) discards
 * the half-rendered page and answers 500, instead of HTTP 200 with a truncated table that looks like real data.
 */
function adminFatalPageGuard(): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
    while (ob_get_level() > 0) ob_end_clean();
    // After an exhausted memory limit the page's data is still allocated: the error page (and its translation) needs
    // headroom, or it dies the same way and the client gets an empty 200.
    @ini_set('memory_limit', (string)(memory_get_usage(true) + 32 * 1024 * 1024));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    try { $message = I18n::t('admin.error.page_failed'); } catch (Throwable) { $message = 'The page could not be rendered.'; }
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>500</title></head><body><h1>500</h1><p>' . esc($message) . '</p></body></html>';
}
/** Label of a stored code in the admin language ($prefix . $code), or the code itself when no label exists for it. */
function adminCodeLabel(string $prefix, string $code): string {
    $text = I18n::t($prefix . $code);
    return $text === $prefix . $code ? $code : $text;
}
/** Windowed pager: first, last and two pages either side of the current one, gaps as "…" (never one link per page). */
function pagination(int $current, int $total, string $baseUrl): void {
    if ($total <= 1) return;
    $sep = str_contains($baseUrl, '?') ? '&' : '?';
    $current = max(1, min($current, $total));
    $pages = array_unique(array_merge([1, $total], range(max(1, $current - 2), min($total, $current + 2))));
    sort($pages);
    echo '<div class="pagination">';
    $previous = 0;
    foreach ($pages as $i) {
        if ($i - $previous > 1) echo '<span class="muted">…</span>';
        echo '<a href="' . esc($baseUrl . $sep . 'page=' . $i) . '" class="btn btn-sm' . ($i === $current ? ' btn-primary' : '') . '">' . $i . '</a>';
        $previous = $i;
    }
    echo '</div>';
}

/**
 * R68 (review round 27, low L5): settings of the whole installation (alert addresses, Telegram, the Packeta account, a copy
 * of every store's customers; R72: the mail server) need mail.manage in every store, not only in the store being viewed.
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

/** $hint (R72): shown under the field when it is needed only for some changes (not required then). */
function integrationsPasswordField(string $hint = ''): string {
    if (empty($_SESSION['admin_identity_id']) && !AdminRecoveryLogin::signedIn()) return '';
    return '<div class="form-row"><label>' . esc(I18n::t('admin.users.current_password')) . ' <input type="password" name="current_password"' . ($hint === '' ? ' required' : '')
        . ' autocomplete="current-password"></label>' . ($hint === '' ? '' : '<small class="muted" style="display:block">' . esc($hint) . '</small>') . '</div>';
}

// ============================================================
// Warehouses
// ============================================================

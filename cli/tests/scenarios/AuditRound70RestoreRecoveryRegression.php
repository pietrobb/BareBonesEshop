<?php

// R70 (capability review run 770): an admin restore (Admin → Backups) killed or left half-done keeps a failed maintenance
// window (restore_scope), and the web gate answered every request with 503 — admin.php too — while the window named only
// `php cli/restore.php … --i-stopped-writers`: the merchant without a command line, for whom the admin restore exists, had
// neither shop nor admin. Now a window that only a restore left failed lets the signed-in admin reach Admin → Backups and
// run the restore again (or put back the pre-restore snapshot); the storefront and every other admin page stay closed.
echo "\n--- R70 restore recovery: a killed admin restore leaves Admin → Backups reachable to finish it ---\n";
$r70rFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R70 restore recovery ({$what}): " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
};

// The gate's decision on a window: only failures a restore left (restore_scope), no step still running.
try {
    $r70rUnit = sys_get_temp_dir() . '/bbe-r70r-unit-' . getmypid() . '-' . bin2hex(random_bytes(3));
    @mkdir($r70rUnit, 0700, true);
    $r70rMarker = static function (array $marker) use ($r70rUnit): bool {
        file_put_contents(MaintenanceMode::path($r70rUnit), json_encode($marker));
        return method_exists(MaintenanceMode::class, 'restoreRecovery') && MaintenanceMode::restoreRecovery($r70rUnit);
    };
    $r70rRestoreFailure = ['since' => gmdate('c'), 'reason' => 'cli/restore.php x failed half-way', 'failed' => true, 'restore_scope' => 'both'];
    assert_equals([true, true, false, false, false], [
        $r70rMarker($r70rRestoreFailure),
        $r70rMarker($r70rRestoreFailure + ['pending_other' => [['reason' => 'cli/restore.php y interrupted', 'restore_scope' => 'db']]]),
        $r70rMarker($r70rRestoreFailure + ['pending_other' => [['reason' => 'cli/migrate.php: 2 pending migration(s) — run php cli/migrate.php apply']]]),
        $r70rMarker(['since' => gmdate('c'), 'reason' => 'update 9.9.9 --snapshot=s1', 'failed' => true, 'rollback_snapshot' => 's1']),
        $r70rMarker(['since' => gmdate('c'), 'reason' => 'update 9.9.9']),
    ], 'R70 restore recovery: only a window that restores alone left failed opens Admin → Backups (not a failed migration or update, not a running update)');
    @unlink(MaintenanceMode::path($r70rUnit));
    @rmdir($r70rUnit);
} catch (Throwable $e) {
    $r70rFail('gate decision', $e);
}

// The whole path over HTTP, on a copy of the shop (its own root, config.php and private directory) under php -S.
$r70rBase = sys_get_temp_dir() . '/bbe-r70r-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r70rShop = $r70rBase . '/shop';
$r70rRm = static function (string $path) use (&$r70rRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r70rRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r70rCopy = static function (string $from, string $to) use (&$r70rCopy): void {
    if (!is_dir($to)) mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.git' || $entry === 'node_modules') continue;
        is_dir($from . '/' . $entry) ? $r70rCopy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
$r70rServer = null;
$r70rPipes = [];
try {
    $r70rApp = dirname(TEST_CLI_DIR);
    mkdir($r70rShop, 0755, true);
    foreach (scandir($r70rApp) ?: [] as $r70rEntry) {
        $r70rFrom = $r70rApp . '/' . $r70rEntry;
        if (is_file($r70rFrom) && !in_array($r70rEntry, ['config.php', 'stores.json', 'admin-roles.json', '.env'], true)) copy($r70rFrom, $r70rShop . '/' . $r70rEntry);
    }
    foreach (['src', 'adapters', 'lang', 'migrations', 'config', 'themes', 'templates', 'vendor', 'assets', 'blocks', 'forms', 'api'] as $r70rDir) {
        if (is_dir($r70rApp . '/' . $r70rDir)) $r70rCopy($r70rApp . '/' . $r70rDir, $r70rShop . '/' . $r70rDir);
    }
    mkdir($r70rShop . '/uploads', 0755);
    mkdir($r70rBase . '/bareboneseshop-private/db', 0700, true);
    file_put_contents($r70rShop . '/uploads/r70r.png', 'r70r-upload-v1');
    $r70rProbe = stream_socket_server('tcp://127.0.0.1:0');
    $r70rPort = (int)substr(strrchr((string)stream_socket_get_name($r70rProbe, false), ':'), 1);
    fclose($r70rProbe);
    file_put_contents($r70rShop . '/config.php', "<?php\nreturn array_replace(require __DIR__ . '/config.example.php', " . var_export([
        'admin_identity_key' => base64_encode(random_bytes(32)), 'app_url' => "http://127.0.0.1:{$r70rPort}", 'web_worker' => false,
    ], true) . ");\n");
    // Its own process environment: the suite's variables (its config.php, data directory) do not reach the copy.
    $r70rEnv = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'TEST_') && !str_starts_with($name, 'BBE_'), ARRAY_FILTER_USE_KEY);
    $r70rRun = static function (string $code, array $args = []) use ($r70rShop, $r70rBase, $r70rEnv): array {
        file_put_contents($r70rBase . '/step.php', "<?php\nrequire " . var_export($r70rShop . '/src/autoload.php', true) . ";\n" . $code);
        $proc = proc_open(array_merge([PHP_BINARY, $r70rBase . '/step.php'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $r70rShop, $r70rEnv);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), (string)$out, (string)$err];
    };
    // An owner who may restore (mail.manage in every store), then a backup with its files archive.
    [$r70rCode, $r70rOut, $r70rErr] = $r70rRun(<<<'PHP'
(new Migrator())->apply();
$id = AdminIdentity::create('r70-recovery', 'R70-recovery-admin-2026', 'owner', false);
foreach (array_keys((array)(Bootstrap::stores()['stores'] ?? [])) as $store) AdminIdentity::grantStore($id, (string)$store, ['*']);
AdminIdentity::setStatus($id, 'active');
BackupService::init(Db::get());
echo (string)BackupService::create(['label' => 'manual', 'trigger' => 'manual'])['remote_path'];
PHP);
    $r70rPath = trim($r70rOut);
    if ($r70rCode !== 0 || $r70rPath === '') throw new RuntimeException("setup failed ({$r70rCode}): {$r70rOut} {$r70rErr}");

    // The admin restore is killed once the database is replaced (before the files): what BackupAdmin::restore() runs.
    [$r70rCode, $r70rOut, $r70rErr] = $r70rRun(<<<'PHP'
BackupService::init(Db::get());
$opts = method_exists(BackupAdmin::class, 'restoreOptions') ? (new ReflectionMethod(BackupAdmin::class, 'restoreOptions'))->invoke(null, true)
    : ['files' => true, 'writers_stopped' => true, 'migrate' => true]; // R70 before the fix
RestoreRun::run((string)getcwd(), $argv[1], $opts, static function (string $line): void { if ($line === 'OK') exit(0); }, static function (string $line): void {});
exit(7);
PHP, [$r70rPath]);
    $r70rKilled = MaintenanceMode::marker($r70rShop);
    assert_equals([0, true, 'both'], [$r70rCode, $r70rKilled['failed'] ?? null, $r70rKilled['restore_scope'] ?? null],
        'R70 restore recovery: the killed admin restore leaves its failed window (restore_scope both) — ' . trim($r70rErr));
    assert_true(str_contains((string)($r70rKilled['reason'] ?? ''), 'Admin → Backups'),
        'R70 restore recovery: the window of an admin restore names the admin action too, not only php cli/restore.php (was: ' . (string)($r70rKilled['reason'] ?? '') . ')');

    unlink($r70rShop . '/uploads/r70r.png'); // the files the killed run never reached
    $r70rServer = test_spawn_server([PHP_BINARY, '-S', "127.0.0.1:{$r70rPort}", 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $r70rBase . '/server.log', 'a'], 2 => ['file', $r70rBase . '/server.log', 'a']], $r70rPipes, $r70rShop, $r70rEnv);
    $r70rCookies = [];
    $r70rHttp = static function (string $path, ?array $post = null) use ($r70rPort, &$r70rCookies): array {
        $cookie = implode('; ', array_map(static fn(string $k, string $v): string => "{$k}={$v}", array_keys($r70rCookies), $r70rCookies));
        $headers = ($cookie !== '' ? "Cookie: {$cookie}\r\n" : '') . ($post !== null ? "Content-Type: application/x-www-form-urlencoded\r\n" : '');
        $context = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'header' => $headers, 'content' => $post === null ? '' : http_build_query($post),
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 120]]);
        $body = @file_get_contents("http://127.0.0.1:{$r70rPort}{$path}", false, $context);
        $response = HttpResponseHeaders::last($http_response_header ?? null);
        $location = '';
        foreach ($response as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) $r70rCookies[$m[1]] = $m[2];
            if (preg_match('/^Location:\s*(\S+)/i', $line, $m)) $location = $m[1];
        }
        return ['status' => (int)(explode(' ', (string)($response[0] ?? ''))[1] ?? 0), 'location' => $location, 'body' => (string)$body];
    };
    for ($i = 0; $i < 100; $i++) {
        $r70rUp = @stream_socket_client("tcp://127.0.0.1:{$r70rPort}", $r70rErrno, $r70rErrstr, .1);
        if ($r70rUp) { fclose($r70rUp); break; }
        usleep(50000);
    }
    $r70rToken = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';

    // Signed out: the admin's sign-in, not the 503 page.
    $r70rLogin = $r70rHttp('/admin.php?p=backups');
    assert_true($r70rLogin['status'] !== 503 && str_contains($r70rLogin['body'], 'name="admin_login"'),
        "R70 restore recovery: with the failed restore window admin.php still offers the sign-in (was: 503 for admin.php too; got {$r70rLogin['status']})");
    $r70rSignedIn = $r70rHttp('/admin.php', ['admin_login' => '1', 'csrf_token' => $r70rToken($r70rLogin['body']), 'return_to' => '/admin.php?p=backups',
        'admin_username' => 'r70-recovery', 'admin_password' => 'R70-recovery-admin-2026', 'admin_mfa' => '']);
    $r70rPage = $r70rHttp('/admin.php?p=backups');
    assert_equals([302, 200, true, true, true], [$r70rSignedIn['status'], $r70rPage['status'], str_contains($r70rPage['body'], 'data-backups-recovery'),
        str_contains($r70rPage['body'], 'Admin → Backups'), substr_count($r70rPage['body'], 'data-backup="') >= 2],
        'R70 restore recovery: the signed-in admin opens Admin → Backups, which shows why the shop is closed and the backups to restore (incl. the pre-restore snapshot)');
    // Everything else stays closed: the storefront, other admin pages, other Backups actions.
    $r70rHome = $r70rHttp('/admin.php');
    assert_equals([302, 'admin.php?p=backups'], [$r70rHome['status'], $r70rHome['location']], 'R70 restore recovery: admin.php leads the signed-in admin to Admin → Backups');
    $r70rClosed = [
        'storefront' => $r70rHttp('/')['status'],
        'orders' => $r70rHttp('/admin.php?p=orders')['status'],
        'dashboard' => $r70rHttp('/admin.php?p=dashboard')['status'],
        'download' => $r70rHttp('/admin.php?p=backups&action=download', ['csrf_token' => $r70rToken($r70rPage['body']), 'path' => $r70rPath, 'current_password' => 'R70-recovery-admin-2026'])['status'],
        'create' => $r70rHttp('/admin.php?p=backups&action=create', ['csrf_token' => $r70rToken($r70rPage['body']), 'current_password' => 'R70-recovery-admin-2026'])['status'],
    ];
    assert_equals(array_fill_keys(array_keys($r70rClosed), 503), $r70rClosed,
        'R70 restore recovery: the storefront, the other admin pages and the other Backups actions stay closed (503) while the window is failed');
    // A wrong password restores nothing.
    $r70rWrong = $r70rHttp('/admin.php?p=backups&action=restore', ['csrf_token' => $r70rToken($r70rPage['body']), 'path' => $r70rPath, 'files' => '1', 'confirm_restore' => '1', 'current_password' => 'wrong-password-r70']);
    assert_equals([302, true], [$r70rWrong['status'], MaintenanceMode::failed($r70rShop)], 'R70 restore recovery: the restore still needs the admin\'s current password');
    // The restore run again from the admin completes what the killed one left and opens the shop.
    $r70rPage = $r70rHttp('/admin.php?p=backups');
    $r70rAgain = $r70rHttp('/admin.php?p=backups&action=restore', ['csrf_token' => $r70rToken($r70rPage['body']), 'path' => $r70rPath, 'files' => '1', 'confirm_restore' => '1', 'current_password' => 'R70-recovery-admin-2026']);
    clearstatcache();
    assert_equals([302, false, 'r70r-upload-v1'], [$r70rAgain['status'], is_file(MaintenanceMode::path($r70rShop)), @file_get_contents($r70rShop . '/uploads/r70r.png')],
        'R70 restore recovery: the restore run again in Admin → Backups replaces the database and the files and lifts the window (was: a shell was needed) — '
        . json_encode(MaintenanceMode::marker($r70rShop)));
    // The restored database has the sessions of the backup's time: the admin signs in again, then every page opens.
    $r70rLogin = $r70rHttp('/admin.php?p=orders');
    $r70rSignedIn = $r70rHttp('/admin.php', ['admin_login' => '1', 'csrf_token' => $r70rToken($r70rLogin['body']), 'return_to' => '/admin.php?p=orders',
        'admin_username' => 'r70-recovery', 'admin_password' => 'R70-recovery-admin-2026', 'admin_mfa' => '']);
    $r70rOpen = [$r70rLogin['status'], $r70rSignedIn['status'], $r70rHttp('/admin.php?p=orders')['status'], $r70rHttp('/admin.php?p=backups')['status'], $r70rHttp('/')['status'] !== 503];
    assert_equals([401, 302, 200, 200, true], $r70rOpen, 'R70 restore recovery: once the restore completed, the storefront and the whole admin open again (after signing in again)');
} catch (Throwable $e) {
    $r70rFail('HTTP', $e);
} finally {
    if ($r70rServer !== null) test_stop_server($r70rServer, $r70rPipes);
    if (getenv('R70R_KEEP') === false) $r70rRm($r70rBase);
}

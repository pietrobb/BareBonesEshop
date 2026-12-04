<?php

// R73 (review round 31, medium 1): Admin → Backups asked the second factor for a download only. A stolen owner session with
// the password (no TOTP) uploaded a bundle with an owner of its own without a second factor, restored it, signed in as that
// owner and downloaded the "before restore" snapshot — the live database (customers, every admin's TOTP secret) and
// config.php — with no code. Now an upload and a restore need the code too, and a backup made before a restore while admins
// had a second factor downloads only for an account with one. Over HTTP, on a copy of the shop.
echo "\n--- R73 medium 1: Admin → Backups upload, restore and the pre-restore snapshot need the second factor ---\n";
$r73mBase = sys_get_temp_dir() . '/bbe-r73m-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r73mShop = $r73mBase . '/shop';
$r73mServer = null;
$r73mPipes = [];
$r73mRm = static function (string $path) use (&$r73mRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r73mRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r73mCopy = static function (string $from, string $to) use (&$r73mCopy): void {
    @mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.git' || $entry === 'node_modules') continue;
        is_dir($from . '/' . $entry) ? $r73mCopy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
try {
    $r73mApp = dirname(TEST_CLI_DIR);
    mkdir($r73mShop, 0755, true);
    foreach (scandir($r73mApp) ?: [] as $r73mEntry) {
        $r73mFrom = $r73mApp . '/' . $r73mEntry;
        if (is_file($r73mFrom) && !in_array($r73mEntry, ['config.php', 'stores.json', 'admin-roles.json', '.env'], true)) copy($r73mFrom, $r73mShop . '/' . $r73mEntry);
    }
    foreach (['src', 'adapters', 'lang', 'migrations', 'config', 'themes', 'templates', 'vendor', 'assets', 'blocks', 'forms', 'api'] as $r73mDir) {
        if (is_dir($r73mApp . '/' . $r73mDir)) $r73mCopy($r73mApp . '/' . $r73mDir, $r73mShop . '/' . $r73mDir);
    }
    mkdir($r73mShop . '/uploads', 0755);
    mkdir($r73mBase . '/bareboneseshop-private/db', 0700, true);
    $r73mProbe = stream_socket_server('tcp://127.0.0.1:0');
    $r73mPort = (int)substr(strrchr((string)stream_socket_get_name($r73mProbe, false), ':'), 1);
    fclose($r73mProbe);
    file_put_contents($r73mShop . '/config.php', "<?php\nreturn array_replace(require __DIR__ . '/config.example.php', " . var_export([
        'admin_identity_key' => base64_encode(random_bytes(32)), 'app_url' => "http://127.0.0.1:{$r73mPort}", 'web_worker' => false,
    ], true) . ");\n");
    $r73mEnv = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'TEST_') && !str_starts_with($name, 'BBE_'), ARRAY_FILTER_USE_KEY);
    $r73mRun = static function (string $code, array $args = []) use ($r73mShop, $r73mBase, $r73mEnv): array {
        file_put_contents($r73mBase . '/step.php', "<?php\nrequire " . var_export($r73mShop . '/src/autoload.php', true) . ";\n" . $code);
        $proc = proc_open(array_merge([PHP_BINARY, $r73mBase . '/step.php'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $r73mShop, $r73mEnv);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), (string)$out, (string)$err];
    };
    // The owner "r73-owner" signs in with TOTP. The attacker's backup: the same shop with an owner "r73-evil" without a
    // second factor (here made on this shop, then that owner disabled, as a bundle of a fresh install would carry one).
    [$r73mCode, $r73mOut, $r73mErr] = $r73mRun(<<<'PHP'
(new Migrator())->apply();
$stores = array_keys((array)(Bootstrap::stores()['stores'] ?? []));
$owner = AdminIdentity::create('r73-owner', 'R73-owner-password-2026', 'owner', true);
$secret = AdminIdentity::enrollTotp($owner)['secret'];
$evil = AdminIdentity::create('r73-evil', 'R73-evil-password-2026', 'owner', false);
foreach ([$owner, $evil] as $id) {
    foreach ($stores as $store) AdminIdentity::grantStore($id, (string)$store, ['*']);
    AdminIdentity::setStatus($id, 'active');
}
BackupService::init(Db::get());
$evilBackup = (string)BackupService::create(['label' => 'manual', 'trigger' => 'manual'])['remote_path'];
BackupAdmin::sendBundle($evilBackup, 'r73', $out = fopen($argv[1], 'wb'));
fclose($out);
AdminIdentity::setStatus($evil, 'disabled');
sleep(1);
echo $secret, "\n", (string)BackupService::create(['label' => 'manual', 'trigger' => 'manual'])['remote_path'], "\n", $evilBackup;
PHP, [$r73mBase . '/evil.tar']);
    [$r73mSecret, $r73mLive, $r73mOld] = array_map('trim', explode("\n", trim($r73mOut)) + [1 => '', 2 => '']);
    if ($r73mCode !== 0 || $r73mLive === '' || !is_file($r73mBase . '/evil.tar')) throw new RuntimeException("setup failed ({$r73mCode}): {$r73mOut} {$r73mErr}");
    $r73mEvilStatus = static function () use ($r73mRun): string {
        return trim($r73mRun("echo (string)Db::get()->query(\"SELECT status FROM admin_accounts WHERE username='r73-evil'\")->fetchColumn();")[1]);
    };

    $r73mServer = test_spawn_server([PHP_BINARY, '-S', "127.0.0.1:{$r73mPort}", 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $r73mBase . '/server.log', 'a'], 2 => ['file', $r73mBase . '/server.log', 'a']], $r73mPipes, $r73mShop, $r73mEnv);
    for ($i = 0; $i < 100; $i++) {
        $r73mUp = @stream_socket_client("tcp://127.0.0.1:{$r73mPort}", $r73mErrno, $r73mErrstr, .1);
        if ($r73mUp) { fclose($r73mUp); break; }
        usleep(50000);
    }
    $r73mHttp = static function (array &$jar, string $path, ?array $post = null, ?array $file = null) use ($r73mPort): array {
        $cookie = implode('; ', array_map(static fn(string $k, string $v): string => "{$k}={$v}", array_keys($jar), $jar));
        $headers = $cookie !== '' ? "Cookie: {$cookie}\r\n" : '';
        $content = '';
        if ($file !== null) {
            $boundary = 'r73m' . bin2hex(random_bytes(8));
            foreach ((array)$post as $name => $value) $content .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
            $content .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$file[0]}\"; filename=\"" . basename($file[1]) . "\"\r\nContent-Type: application/x-tar\r\n\r\n"
                . file_get_contents($file[1]) . "\r\n--{$boundary}--\r\n";
            $headers .= "Content-Type: multipart/form-data; boundary={$boundary}\r\n";
        } elseif ($post !== null) {
            $content = http_build_query($post);
            $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
        }
        $context = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'header' => $headers, 'content' => $content,
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 120]]);
        $body = @file_get_contents("http://127.0.0.1:{$r73mPort}{$path}", false, $context);
        $response = HttpResponseHeaders::last($http_response_header ?? null);
        $type = '';
        foreach ($response as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) $jar[$m[1]] = $m[2];
            if (preg_match('/^Content-Type:\s*([^;\s]+)/i', $line, $m)) $type = strtolower($m[1]);
        }
        return ['status' => (int)(explode(' ', (string)($response[0] ?? ''))[1] ?? 0), 'type' => $type, 'body' => (string)$body];
    };
    $r73mToken = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
    $r73mRows = static fn(string $html): array => preg_match_all('/data-backup="([^"]+)"/', $html, $m) > 0 ? array_map('html_entity_decode', $m[1]) : [];
    $r73mSignIn = static function (array &$jar, string $user, string $password, string $mfa) use ($r73mHttp, $r73mToken): int {
        $login = $r73mHttp($jar, '/admin.php?p=backups');
        return $r73mHttp($jar, '/admin.php', ['admin_login' => '1', 'csrf_token' => $r73mToken($login['body']), 'return_to' => '/admin.php?p=backups',
            'admin_username' => $user, 'admin_password' => $password, 'admin_mfa' => $mfa])['status'];
    };
    $r73mOwner = [];
    $r73mEvil = [];

    // The stolen session: the owner signed in with the password and a code.
    $r73mSigned = $r73mSignIn($r73mOwner, 'r73-owner', 'R73-owner-password-2026', Totp::code($r73mSecret, time() - 30));
    $r73mPage = $r73mHttp($r73mOwner, '/admin.php?p=backups');
    assert_equals([302, 200, [$r73mLive, $r73mOld], true], [$r73mSigned, $r73mPage['status'], $r73mRows($r73mPage['body']), str_contains($r73mPage['body'], 'name="current_mfa"')],
        'R73 medium 1: the owner signed in with TOTP sees the backup and the second-factor field');
    assert_equals(2, substr_count($r73mPage['body'], 'name="current_mfa"'), 'R73 medium 1: the upload form asks the code too (was: the download form only)');

    // The password alone uploads nothing and restores nothing.
    $r73mUpload = static fn(string $mfa): array => $r73mHttp($r73mOwner, '/admin.php?p=backups&action=upload',
        ['csrf_token' => $r73mToken($r73mHttp($r73mOwner, '/admin.php?p=backups')['body']), 'current_password' => 'R73-owner-password-2026', 'current_mfa' => $mfa], ['bundle', $r73mBase . '/evil.tar']);
    $r73mFlash = static fn(string $html): string => preg_match('/class="flash[^"]*"[^>]*>(.{0,300})/s', $html, $m) === 1 ? trim(strip_tags($m[1])) : '';
    $r73mUpload('');
    $r73mPage = $r73mHttp($r73mOwner, '/admin.php?p=backups')['body'];
    assert_true(!str_contains($r73mFlash($r73mPage), $r73mOld) && $r73mRows($r73mPage) === [$r73mLive, $r73mOld],
        'R73 medium 1: an upload with the password and no code stores no backup (was: stored) — ' . $r73mFlash($r73mPage));
    $r73mUpload(Totp::code($r73mSecret));
    $r73mPage = $r73mHttp($r73mOwner, '/admin.php?p=backups')['body'];
    $r73mUploaded = $r73mOld; // the bundle's backup keeps its name
    assert_true(str_contains($r73mFlash($r73mPage), $r73mOld), 'R73 medium 1: with the code the upload is stored — ' . $r73mFlash($r73mPage));

    $r73mRestore = static fn(string $mfa): array => $r73mHttp($r73mOwner, '/admin.php?p=backups&action=restore',
        ['csrf_token' => $r73mToken($r73mHttp($r73mOwner, '/admin.php?p=backups')['body']), 'path' => $r73mUploaded, 'confirm_restore' => '1',
            'current_password' => 'R73-owner-password-2026', 'current_mfa' => $mfa]);
    $r73mRestore('');
    assert_equals('disabled', $r73mEvilStatus(), 'R73 medium 1: a restore with the password and no code replaces nothing (was: restored the attacker\'s owner)');
    $r73mRestore(Totp::code($r73mSecret, time() + 30));
    assert_equals('active', $r73mEvilStatus(), 'R73 medium 1: with the code the owner restores the backup');

    // The restored owner without a second factor downloads no backup made before the restore: not the snapshot of the
    // live database the restore replaced, not the older ones.
    $r73mEvilIn = $r73mSignIn($r73mEvil, 'r73-evil', 'R73-evil-password-2026', '');
    $r73mPage = $r73mHttp($r73mEvil, '/admin.php?p=backups');
    $r73mListed = $r73mRows($r73mPage['body']);
    $r73mSnapshot = array_values(array_diff($r73mListed, [$r73mLive, $r73mOld]))[0] ?? '';
    assert_equals([302, 200, true], [$r73mEvilIn, $r73mPage['status'], $r73mSnapshot !== ''], 'R73 medium 1: the restored owner signs in and sees the pre-restore snapshot — ' . json_encode($r73mListed));
    $r73mDownloads = [];
    foreach ([$r73mSnapshot, $r73mLive] as $r73mPath) {
        $r73mGot = $r73mHttp($r73mEvil, '/admin.php?p=backups&action=download', ['csrf_token' => $r73mToken($r73mHttp($r73mEvil, '/admin.php?p=backups')['body']),
            'path' => $r73mPath, 'current_password' => 'R73-evil-password-2026', 'current_mfa' => '']);
        $r73mDownloads[] = $r73mGot['type'];
    }
    $r73mMessage = $r73mHttp($r73mEvil, '/admin.php?p=backups')['body'];
    assert_equals(['text/html', 'text/html'], $r73mDownloads,
        'R73 medium 1: an owner without a second factor downloads neither the pre-restore snapshot nor an older backup (was: application/x-tar with no code)');
    assert_true(str_contains($r73mMessage, 'data-backup=') && preg_match('/flash-err[^>]*>[^<]*(second factor|druhým faktorom|druhým faktorem|zweiten Faktor|segundo factor|második faktorral|drugim składnikiem)/u', $r73mMessage) === 1,
        'R73 medium 1: the refusal says the account needs a second factor');

    // The owner with the second factor still downloads the snapshot with a fresh code.
    $r73mOwnerIn = $r73mSignIn($r73mOwner, 'r73-owner', 'R73-owner-password-2026', Totp::code($r73mSecret, time() - 30));
    $r73mGot = $r73mHttp($r73mOwner, '/admin.php?p=backups&action=download', ['csrf_token' => $r73mToken($r73mHttp($r73mOwner, '/admin.php?p=backups')['body']),
        'path' => $r73mSnapshot, 'current_password' => 'R73-owner-password-2026', 'current_mfa' => Totp::code($r73mSecret)]);
    assert_equals([302, 'application/x-tar'], [$r73mOwnerIn, $r73mGot['type']], 'R73 medium 1: the owner with a second factor downloads the pre-restore snapshot with a code');

    // The same gap in Admin → Admin users: the password alone reset the owner's own TOTP (the new secret shown) or made an
    // admin with one, which then had every code a backup action asks for.
    $r73mUsers = static fn(): string => $r73mToken($r73mHttp($r73mOwner, '/admin.php?p=admin_users')['body']);
    $r73mUsersPage = $r73mHttp($r73mOwner, '/admin.php?p=admin_users')['body'];
    $r73mOwnerId = trim($r73mRun("echo (int)Db::get()->query(\"SELECT id FROM admin_accounts WHERE username='r73-owner'\")->fetchColumn();")[1]);
    $r73mHttp($r73mOwner, '/admin.php?p=admin_users&action=mfa', ['csrf_token' => $r73mUsers(), 'account_id' => $r73mOwnerId, 'current_password' => 'R73-owner-password-2026']);
    $r73mReset = $r73mHttp($r73mOwner, '/admin.php?p=admin_users')['body'];
    $r73mHttp($r73mOwner, '/admin.php?p=admin_users&action=create', ['csrf_token' => $r73mUsers(), 'username' => 'r73-minted', 'role' => 'manager',
        'password' => 'R73-minted-password-2026', 'current_password' => 'R73-owner-password-2026']);
    $r73mMinted = static fn(): string => trim($r73mRun("echo (int)Db::get()->query(\"SELECT COUNT(*) FROM admin_accounts WHERE username='r73-minted'\")->fetchColumn();")[1]);
    assert_equals([true, false, '0'], [str_contains($r73mUsersPage, 'name="current_mfa"'), str_contains($r73mReset, 'otpauth://'), $r73mMinted()],
        'R73 medium 1: Admin users asks the actor\'s code; with the password alone no TOTP reset (no new secret shown) and no new admin (was: both)');
    $r73mHttp($r73mOwner, '/admin.php?p=admin_users&action=create', ['csrf_token' => $r73mUsers(), 'username' => 'r73-minted', 'role' => 'manager',
        'password' => 'R73-minted-password-2026', 'current_password' => 'R73-owner-password-2026', 'current_mfa' => Totp::code($r73mSecret, time() + 30)]);
    assert_equals('1', $r73mMinted(), 'R73 medium 1: with the password and the code the owner creates the admin');
} catch (Throwable $e) {
    assert_true(false, 'R73 medium 1 (backup second factor): ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($r73mServer !== null) test_stop_server($r73mServer, $r73mPipes);
    if (getenv('R73M_KEEP') === false) $r73mRm($r73mBase);
}

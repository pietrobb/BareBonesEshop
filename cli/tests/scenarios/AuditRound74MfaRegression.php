<?php

// R74 (review round 32, medium 1, lows 8 and 9): the second factor of Admin → Backups (R73 medium 1) was bypassed three ways
// with a stolen owner session and its password (no TOTP): My account minted a new TOTP with the password alone; a restored
// account without a second factor set one up for itself there and downloaded the "before restore" snapshot; Admin users set
// the password of an account without one; and during a failed command-line restore's window (no admin sign-in record) the
// database session restored with the password alone. Over HTTP, on a copy of the shop.
echo "\n--- R74 medium 1, lows 8–9: the backup second factor is not minted, re-enrolled or skipped ---\n";
$r74mBase = sys_get_temp_dir() . '/bbe-r74m-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r74mShop = $r74mBase . '/shop';
$r74mServer = null;
$r74mPipes = [];
$r74mRm = static function (string $path) use (&$r74mRm): void {
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') $r74mRm($path . '/' . $entry);
    }
    @rmdir($path);
};
$r74mCopy = static function (string $from, string $to) use (&$r74mCopy): void {
    @mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === '.git' || $entry === 'node_modules') continue;
        is_dir($from . '/' . $entry) ? $r74mCopy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
    }
};
try {
    $r74mApp = dirname(TEST_CLI_DIR);
    mkdir($r74mShop, 0755, true);
    foreach (scandir($r74mApp) ?: [] as $r74mEntry) {
        $r74mFrom = $r74mApp . '/' . $r74mEntry;
        if (is_file($r74mFrom) && !in_array($r74mEntry, ['config.php', 'stores.json', 'admin-roles.json', '.env', '.maintenance'], true)) copy($r74mFrom, $r74mShop . '/' . $r74mEntry);
    }
    foreach (['src', 'adapters', 'lang', 'migrations', 'config', 'themes', 'templates', 'vendor', 'assets', 'blocks', 'forms', 'api'] as $r74mDir) {
        if (is_dir($r74mApp . '/' . $r74mDir)) $r74mCopy($r74mApp . '/' . $r74mDir, $r74mShop . '/' . $r74mDir);
    }
    mkdir($r74mShop . '/uploads', 0755);
    mkdir($r74mBase . '/bareboneseshop-private/db', 0700, true);
    $r74mProbe = stream_socket_server('tcp://127.0.0.1:0');
    $r74mPort = (int)substr(strrchr((string)stream_socket_get_name($r74mProbe, false), ':'), 1);
    fclose($r74mProbe);
    file_put_contents($r74mShop . '/config.php', "<?php\nreturn array_replace(require __DIR__ . '/config.example.php', " . var_export([
        'admin_identity_key' => base64_encode(random_bytes(32)), 'app_url' => "http://127.0.0.1:{$r74mPort}", 'web_worker' => false,
    ], true) . ");\n");
    $r74mEnv = array_filter(getenv(), static fn(string $name): bool => !str_starts_with($name, 'TEST_') && !str_starts_with($name, 'BBE_'), ARRAY_FILTER_USE_KEY);
    $r74mRun = static function (string $code, array $args = []) use ($r74mShop, $r74mBase, $r74mEnv): array {
        file_put_contents($r74mBase . '/step.php', "<?php\nrequire " . var_export($r74mShop . '/src/autoload.php', true) . ";\n" . $code);
        $proc = proc_open(array_merge([PHP_BINARY, $r74mBase . '/step.php'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $r74mShop, $r74mEnv);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), (string)$out, (string)$err];
    };
    // "r74-owner" signs in with TOTP; "r74-ops" is an owner made without a second factor (cli/admin-user.php --no-mfa);
    // the attacker's bundle carries an owner "r74-evil" without one (then disabled here, as R73's test).
    [$r74mCode, $r74mOut, $r74mErr] = $r74mRun(<<<'PHP'
(new Migrator())->apply();
$stores = array_keys((array)(Bootstrap::stores()['stores'] ?? []));
$owner = AdminIdentity::create('r74-owner', 'R74-owner-password-2026', 'owner', true);
$enrolled = AdminIdentity::enrollTotp($owner);
$evil = AdminIdentity::create('r74-evil', 'R74-evil-password-2026', 'owner', false);
$ops = AdminIdentity::create('r74-ops', 'R74-ops-password-2026', 'owner', false);
foreach ([$owner, $evil, $ops] as $id) {
    foreach ($stores as $store) AdminIdentity::grantStore($id, (string)$store, ['*']);
    AdminIdentity::setStatus($id, 'active');
}
BackupService::init(Db::get());
$evilBackup = (string)BackupService::create(['label' => 'manual', 'trigger' => 'manual'])['remote_path'];
BackupAdmin::sendBundle($evilBackup, 'r74', $out = fopen($argv[1], 'wb'));
fclose($out);
AdminIdentity::setStatus($evil, 'disabled');
sleep(1);
echo $enrolled['secret'], "\n", implode(',', $enrolled['recovery_codes']), "\n", $ops, "\n",
    (string)BackupService::create(['label' => 'manual', 'trigger' => 'manual'])['remote_path'], "\n", $evilBackup;
PHP, [$r74mBase . '/evil.tar']);
    [$r74mSecret, $r74mCodes, $r74mOps, $r74mLive, $r74mOld] = array_map('trim', explode("\n", trim($r74mOut)) + [1 => '', 2 => '', 3 => '', 4 => '']);
    $r74mCodes = explode(',', $r74mCodes);
    if ($r74mCode !== 0 || $r74mOld === '' || count($r74mCodes) < 4 || !is_file($r74mBase . '/evil.tar')) throw new RuntimeException("setup failed ({$r74mCode}): {$r74mOut} {$r74mErr}");
    $r74mQuery = static fn(string $sql): string => trim($r74mRun('echo (string)Db::get()->query(' . var_export($sql, true) . ')->fetchColumn();')[1]);

    $r74mServer = test_spawn_server([PHP_BINARY, '-S', "127.0.0.1:{$r74mPort}", 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $r74mBase . '/server.log', 'a'], 2 => ['file', $r74mBase . '/server.log', 'a']], $r74mPipes, $r74mShop, $r74mEnv);
    for ($i = 0; $i < 100; $i++) {
        $r74mUp = @stream_socket_client("tcp://127.0.0.1:{$r74mPort}", $r74mErrno, $r74mErrstr, .1);
        if ($r74mUp) { fclose($r74mUp); break; }
        usleep(50000);
    }
    $r74mHttp = static function (array &$jar, string $path, ?array $post = null, ?array $file = null) use ($r74mPort): array {
        $cookie = implode('; ', array_map(static fn(string $k, string $v): string => "{$k}={$v}", array_keys($jar), $jar));
        $headers = $cookie !== '' ? "Cookie: {$cookie}\r\n" : '';
        $content = '';
        if ($file !== null) {
            $boundary = 'r74m' . bin2hex(random_bytes(8));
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
        $body = @file_get_contents("http://127.0.0.1:{$r74mPort}{$path}", false, $context);
        $response = HttpResponseHeaders::last($http_response_header ?? null);
        $type = '';
        foreach ($response as $line) {
            if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) $jar[$m[1]] = $m[2];
            if (preg_match('/^Content-Type:\s*([^;\s]+)/i', $line, $m)) $type = strtolower($m[1]);
        }
        return ['status' => (int)(explode(' ', (string)($response[0] ?? ''))[1] ?? 0), 'type' => $type, 'body' => (string)$body];
    };
    $r74mToken = static fn(string $html): string => preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1]) : '';
    $r74mRows = static fn(string $html): array => preg_match_all('/data-backup="([^"]+)"/', $html, $m) > 0 ? array_map('html_entity_decode', $m[1]) : [];
    $r74mSignIn = static function (array &$jar, string $user, string $password, string $mfa) use ($r74mHttp, $r74mToken): int {
        $jar = [];
        $login = $r74mHttp($jar, '/admin.php?p=backups');
        return $r74mHttp($jar, '/admin.php', ['admin_login' => '1', 'csrf_token' => $r74mToken($login['body']), 'return_to' => '/admin.php?p=backups',
            'admin_username' => $user, 'admin_password' => $password, 'admin_mfa' => $mfa])['status'];
    };
    $r74mPost = static function (array &$jar, string $page, string $action, array $fields) use ($r74mHttp, $r74mToken): array {
        return $r74mHttp($jar, "/admin.php?p={$page}&action={$action}", ['csrf_token' => $r74mToken($r74mHttp($jar, "/admin.php?p={$page}")['body'])] + $fields);
    };
    $r74mEnrolled = static fn(string $html): string => preg_match('/data-my-account-enrollment>.*?<code>([A-Z2-7]{16,})<\/code>/s', $html, $m) === 1 ? $m[1] : '';
    $r74mOwner = [];
    $r74mEvil = [];
    $r74mOpsJar = [];
    $r74mPw = 'R74-owner-password-2026';

    $r74mIn = $r74mSignIn($r74mOwner, 'r74-owner', $r74mPw, Totp::code($r74mSecret, time() - 30));

    // Low 9: the window a failed `php cli/restore.php` leaves (no admin sign-in record): the database session restores
    // nothing with the password alone (was: no code asked while any window was open).
    $r74mPoints = count($r74mRows($r74mHttp($r74mOwner, '/admin.php?p=backups')['body']));
    file_put_contents($r74mShop . '/.maintenance', json_encode(['failed' => true, 'reason' => 'cli/restore.php X was interrupted before it finished (R74 test)',
        'restore_scope' => 'files', 'since' => gmdate('c')]));
    $r74mWindow = $r74mHttp($r74mOwner, '/admin.php?p=backups');
    $r74mPost($r74mOwner, 'backups', 'restore', ['path' => $r74mLive, 'confirm_restore' => '1', 'current_password' => $r74mPw]);
    @unlink($r74mShop . '/.maintenance');
    $r74mAfter = $r74mHttp($r74mOwner, '/admin.php?p=backups')['body'];
    assert_equals([200, true, $r74mPoints], [$r74mWindow['status'], str_contains($r74mWindow['body'], 'name="current_mfa"'), count($r74mRows($r74mAfter))],
        'R74 low 9: in a command-line restore\'s window the database session is asked the code and restores nothing with the password alone (was: restored)');

    $r74mSignIn($r74mOwner, 'r74-owner', $r74mPw, Totp::code($r74mSecret)); // (signed out by the restore the old code ran)

    // Low 8: the password of an owner without a second factor is set only with the actor's code too (was: the password).
    $r74mUsers = $r74mHttp($r74mOwner, '/admin.php?p=admin_users')['body'];
    $r74mPost($r74mOwner, 'admin_users', 'password', ['account_id' => $r74mOps, 'password' => 'Attacker-chosen-pw-2026', 'current_password' => $r74mPw]);
    $r74mOpsIn = $r74mSignIn($r74mOpsJar, 'r74-ops', 'Attacker-chosen-pw-2026', '');
    $r74mOpsPage = $r74mHttp($r74mOpsJar, '/admin.php?p=backups');
    assert_equals([true, false], [preg_match('/action=password.*?name="current_mfa"/s', $r74mUsers) === 1, str_contains($r74mOpsPage['body'], 'data-backups="list"')],
        'R74 low 8: setting the password of an account without a second factor asks the actor\'s code; with the password alone it is not set (was: set, then a backup with no code)');
    $r74mPost($r74mOwner, 'admin_users', 'password', ['account_id' => $r74mOps, 'password' => 'Owner-chosen-pw-2026', 'current_password' => $r74mPw, 'current_mfa' => $r74mCodes[0]]);
    assert_equals(302, $r74mSignIn($r74mOpsJar, 'r74-ops', 'Owner-chosen-pw-2026', ''), 'R74 low 8: with the password and the code the owner sets it');

    // The owner uploads and restores the attacker's bundle (R73's chain), with codes.
    $r74mHttp($r74mOwner, '/admin.php?p=backups&action=upload', ['csrf_token' => $r74mToken($r74mHttp($r74mOwner, '/admin.php?p=backups')['body']),
        'current_password' => $r74mPw, 'current_mfa' => $r74mCodes[2]], ['bundle', $r74mBase . '/evil.tar']);
    $r74mPost($r74mOwner, 'backups', 'restore', ['path' => $r74mOld, 'confirm_restore' => '1', 'current_password' => $r74mPw, 'current_mfa' => Totp::code($r74mSecret, time() + 30)]);
    assert_equals('active', $r74mQuery("SELECT status FROM admin_accounts WHERE username='r74-evil'"), 'R74 medium 1: the owner restores the bundle with the code');

    // Medium 1 (part 2): the restored owner without a second factor sets one up for itself (allowed: it has none) and
    // still downloads no backup from before the restore with its own code (was: application/x-tar).
    $r74mEvilIn = $r74mSignIn($r74mEvil, 'r74-evil', 'R74-evil-password-2026', '');
    $r74mListed = $r74mRows($r74mHttp($r74mEvil, '/admin.php?p=backups')['body']);
    $r74mSnapshot = array_values(array_diff($r74mListed, [$r74mLive, $r74mOld]))[0] ?? '';
    $r74mMfaPost = $r74mPost($r74mEvil, 'my_account', 'mfa', ['current_password' => 'R74-evil-password-2026']);
    $r74mEvilPage = $r74mHttp($r74mEvil, '/admin.php?p=my_account');
    $r74mEvilSecret = $r74mEnrolled($r74mEvilPage['body']);
    if ($r74mEvilSecret === '') {
        throw new RuntimeException("no TOTP set up for the restored account (sign-in {$r74mEvilIn}, mfa post {$r74mMfaPost['status']}, page {$r74mEvilPage['status']}): "
            . substr(trim(preg_replace('/\s+/', ' ', strip_tags(preg_match('/<main\b.*<\/main>/s', $r74mEvilPage['body'], $m) === 1 ? $m[0] : $r74mEvilPage['body'])) ?? ''), 0, 400)
            . ' | server.log: ' . substr((string)@file_get_contents($r74mBase . '/server.log'), -600));
    }
    $r74mGot = [];
    foreach ([$r74mSnapshot, $r74mLive] as $r74mI => $r74mPath) {
        $r74mGot[] = $r74mPost($r74mEvil, 'backups', 'download', ['path' => $r74mPath, 'current_password' => 'R74-evil-password-2026',
            'current_mfa' => Totp::code($r74mEvilSecret, time() + 30 * ($r74mI - 1))])['type'];
    }
    assert_equals([true, true, ['text/html', 'text/html']], [$r74mSnapshot !== '', $r74mEvilSecret !== '', $r74mGot],
        'R74 medium 1: a restored account that set up its own TOTP downloads neither the pre-restore snapshot nor an older backup (was: application/x-tar)');

    // The owner downloads the snapshot with a code of the authenticator it had before the restore.
    $r74mSignIn($r74mOwner, 'r74-owner', $r74mPw, Totp::code($r74mSecret, time() - 30));
    $r74mGot = $r74mPost($r74mOwner, 'backups', 'download', ['path' => $r74mSnapshot, 'current_password' => $r74mPw, 'current_mfa' => Totp::code($r74mSecret, time() + 30)]);
    assert_equals('application/x-tar', $r74mGot['type'], 'R74 medium 1: the owner downloads the pre-restore snapshot with a code of its pre-restore second factor');

    // Medium 1 (part 1): My account mints no new TOTP with the password alone for an account that has one.
    $r74mPost($r74mOwner, 'my_account', 'mfa', ['current_password' => $r74mPw]);
    $r74mMine = $r74mHttp($r74mOwner, '/admin.php?p=my_account')['body'];
    assert_equals(['', true], [$r74mEnrolled($r74mMine), str_contains($r74mMine, 'name="current_mfa"')],
        'R74 medium 1: My account asks the current code and with the password alone shows no new secret (was: a new TOTP of the attacker\'s)');

    // My account with the password and a code (here a recovery code) still sets up a new authenticator.
    $r74mPost($r74mOwner, 'my_account', 'mfa', ['current_password' => $r74mPw, 'current_mfa' => $r74mCodes[3]]);
    assert_true($r74mEnrolled($r74mHttp($r74mOwner, '/admin.php?p=my_account')['body']) !== '', 'R74 medium 1: with the password and a code My account shows the new secret');
} catch (Throwable $e) {
    assert_true(false, 'R74 medium 1 (backup second factor): ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($r74mServer !== null) test_stop_server($r74mServer, $r74mPipes);
    if (getenv('R74M_KEEP') === false) $r74mRm($r74mBase);
}

<?php
// R71 #15 verification: the TOTP code of the admin's last normal sign-in is refused by the restore sign-in record (arm()).
// usage: php recovery_totp_reuse.php SHOP   (uses account r73owner with TOTP enrolled by r72/recovery_setup.php)
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$secret = trim(file_get_contents(__DIR__ . '/../out/r73owner.totp'));
$code = Totp::code($secret);
$s = AdminIdentity::authenticate('r73owner', 'R73-owner-password', $code, '198.51.100.7', 'r73');
echo 'normal sign-in with code: ', $s ? 'ok' : 'refused', "\n";
$acc = AdminIdentity::accountByUsername('r73owner');
$_SESSION = ['admin_authenticated' => true, 'admin_identity_id' => (int)$acc['id'], 'admin_user' => 'r73owner', 'admin_role' => 'owner', 'admin_store_permissions' => ['default' => ['*']]];
AdminRecoveryLogin::arm(getcwd());
file_put_contents(getcwd() . '/.maintenance', json_encode(['failed' => true, 'reason' => 'restore import failed (simulated)', 'restore_scope' => 'db', 'since' => gmdate('c')]));
echo 'recovery sign-in, same code: ', AdminRecoveryLogin::signIn(getcwd(), 'r73owner', 'R73-owner-password', $code) ? 'ACCEPTED (reuse)' : 'refused', "\n";
echo 'recovery sign-in, next step code: ', AdminRecoveryLogin::signIn(getcwd(), 'r73owner', 'R73-owner-password', Totp::code($secret, time() + 30)) ? 'accepted' : 'refused', "\n";
echo "record: ", file_get_contents(AdminRecoveryLogin::path(getcwd())), "\n"; AdminRecoveryLogin::clear(getcwd()); unlink(getcwd() . '/.maintenance');
// debug: counters
$acc = AdminIdentity::accountByUsername('r73owner');
echo 'account totp_last_counter=', $acc['totp_last_counter'], ' now counter=', intdiv(time(), 30), "\n";

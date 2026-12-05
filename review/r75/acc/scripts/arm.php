<?php
// php arm.php APPDIR accountId : simulate an admin restore that failed: the sign-in record of account N and a failed maintenance window
chdir($argv[1]); require $argv[1] . '/src/autoload.php'; $cfg = require $argv[1] . '/config.php'; Bootstrap::initStoreContext('/', '', 'default');
$a = AdminIdentity::accountById((int)$argv[2]);
$_SESSION = ['admin_authenticated' => true, 'admin_identity_id' => (int)$a['id'], 'admin_user' => $a['username'], 'admin_role' => $a['role'], 'admin_store_permissions' => (new ReflectionMethod(AdminIdentity::class, 'storePermissions'))->invoke(null, (int)$a['id'], (string)$a['role'])];
AdminRecoveryLogin::arm($argv[1], $cfg);
file_put_contents($argv[1] . '/.maintenance', json_encode(['failed' => true, 'reason' => 'admin restore interrupted (simulated R75)', 'restore_scope' => 'db', 'since' => gmdate('c')]));
echo "armed ", AdminRecoveryLogin::path($argv[1], $cfg), "\n";

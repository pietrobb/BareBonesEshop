<?php
// Puts the disposable shop in a failed-restore window with an admin restore sign-in record (as Admin -> Backups leaves it).
chdir(__DIR__ . '/../shop');
require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$acc = AdminIdentity::accountByUsername('r73owner');
$enr = AdminIdentity::enrollTotp((int)$acc['id']);
$_SESSION = ['admin_authenticated' => true, 'admin_identity_id' => (int)$acc['id'], 'admin_user' => 'r73owner', 'admin_role' => 'owner', 'admin_store_permissions' => ['default' => ['*']]];
AdminRecoveryLogin::arm(getcwd());
file_put_contents(getcwd() . '/.maintenance', json_encode(['failed' => true, 'reason' => 'restore import failed (simulated)', 'restore_scope' => 'db', 'since' => gmdate('c')]));
file_put_contents(__DIR__ . '/../out/r73owner.totp', $enr['secret']);
echo "armed; totp secret saved\n";

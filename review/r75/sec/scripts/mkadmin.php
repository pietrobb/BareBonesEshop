<?php
// usage: php mkadmin.php SHOPDIR username password role store1[:perm,perm] store2...   (no MFA)
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
[$_, $_d, $u, $p, $role] = $argv;
$existing = AdminIdentity::accountByUsername($u);
$id = $existing ? (int)$existing['id'] : AdminIdentity::create($u, $p, $role, false);
foreach (array_slice($argv, 5) as $spec) { [$store, $perms] = array_pad(explode(':', $spec, 2), 2, '*'); AdminIdentity::grantStore($id, $store, explode(',', $perms)); }
echo "id=$id\n";

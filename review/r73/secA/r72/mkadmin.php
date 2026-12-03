<?php
// usage: php mkadmin.php username password role store1[:perm,perm] store2...
chdir(__DIR__ . '/../shop');
require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
[$_, $u, $p, $role] = $argv;
$existing = AdminIdentity::accountByUsername($u);
$id = $existing ? (int)$existing['id'] : AdminIdentity::create($u, $p, $role, false);
foreach (array_slice($argv, 4) as $spec) {
    [$store, $perms] = array_pad(explode(':', $spec, 2), 2, '*');
    AdminIdentity::grantStore($id, $store, explode(',', $perms));
}
echo "id=$id\n";

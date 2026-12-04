<?php
// usage: php mkowner.php SHOPDIR username password role mfa(0|1) OUTSECRETFILE  -- grants '*' in every store
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
[$_, $_d, $u, $p, $role, $mfa] = $argv; $out = $argv[6] ?? '';
$a = AdminIdentity::accountByUsername($u);
$id = $a ? (int)$a['id'] : AdminIdentity::create($u, $p, $role, $mfa === '1');
foreach (array_keys(Bootstrap::stores()['stores'] ?? []) as $s) AdminIdentity::grantStore($id, (string)$s, ['*']);
if ($mfa === '1') { $e = AdminIdentity::enrollTotp($id); file_put_contents($out, $e['secret']); }
echo "id=$id stores=", implode(',', array_keys(Bootstrap::stores()['stores'] ?? [])), "\n";

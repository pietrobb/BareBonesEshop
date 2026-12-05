<?php
// php mkadmin.php APPDIR username password role mfa(0|1) -> prints id (and TOTP secret when mfa)
chdir($argv[1]); require $argv[1] . '/src/autoload.php'; $config = require $argv[1] . '/config.php'; Bootstrap::initStoreContext('/', '', 'default');
$id = AdminIdentity::create($argv[2], $argv[3], $argv[4], $argv[5] === '1');
foreach (array_keys(Bootstrap::stores()['stores'] ?? ['default' => 1]) as $s) AdminIdentity::grantStore($id, $s, ['*']);
$secret = $argv[5] === '1' ? AdminIdentity::enrollTotp($id)['secret'] : null; AdminIdentity::setStatus($id, 'active');
echo json_encode(['id' => $id, 'username' => $argv[2], 'password' => $argv[3], 'secret' => $secret]), "\n";

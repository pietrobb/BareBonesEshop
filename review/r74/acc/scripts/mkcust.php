<?php
// php mkcust.php APPDIR email password [store] [locale]: a verified customer
chdir($argv[1]); require $argv[1] . '/src/autoload.php'; $config = require $argv[1] . '/config.php';
Bootstrap::initStoreContext('/', '', $argv[4] ?? 'default');
[$ok, $id, $err] = Customers::register($argv[2], $argv[3], 'Test ' . $argv[2], ['locale' => $argv[5] ?? 'sk', 'phone' => '+421900000099']);
if (!$ok) { echo "ERR $err\n"; exit(1); }
Db::get()->prepare('UPDATE customers SET email_verified_at = ' . Db::now() . ' WHERE id = ?')->execute([(int)$id]);
echo "customer $id\n";

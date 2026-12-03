<?php
// php bundle.php <shopRoot> download <remotePath|newest> <out.tar> | import <tar>
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
if ($argv[2] === 'download') { $pts = BackupAdmin::restorePoints(); $p = $argv[3] === 'newest' ? $pts[0]['path'] : $argv[3];
  $out = fopen($argv[4], 'wb'); var_dump(BackupAdmin::sendBundle($p, 'ops', $out)); fclose($out); echo "bundle of $p: ", filesize($argv[4]), " bytes\n"; }
if ($argv[2] === 'import') { echo "imported as ", BackupAdmin::import($argv[3], 'ops'), "\n"; }

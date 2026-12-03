<?php
// php glob.php <shopRoot> <G>: restoreLeftovers / sweepRestoreTemps / sweepStaging on shop[1] paths next to shop1
[$_, $root, $G] = $argv; require $root . '/src/autoload.php';
echo "leftovers shop[1]:\n  ", implode("\n  ", BackupService::restoreLeftovers("$G/shop[1]/rec", "$G/shop[1]/db/shop.sqlite")), "\n";
$m = new ReflectionMethod('BackupService', 'sweepRestoreTemps'); $m->invoke(null, "$G/shop[1]/db/shop.sqlite", null);
putenv("TMPDIR=$G/tmp[1]"); echo "tmp: ", sys_get_temp_dir(), "\n";
$m = new ReflectionMethod('BackupService', 'sweepStaging'); $m->invoke(null);
$c = (new ReflectionClass('SqliteMaintenance'));
foreach ($c->getMethods() as $mm) if (stripos($mm->getName(), 'rollback') !== false || stripos($mm->getName(), 'copies') !== false) echo "SqliteMaintenance::", $mm->getName(), "\n";

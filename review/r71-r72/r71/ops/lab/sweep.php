<?php
// php sweep.php <shopRoot>: run BackupService::sweepStaging() (private) in TMPDIR
chdir($argv[1]); require $argv[1] . '/src/autoload.php';
echo 'posix: ', function_exists('posix_geteuid') ? 'yes' : 'no', ' tmp: ', sys_get_temp_dir(), "\n";
$m = new ReflectionMethod('BackupService', 'sweepStaging'); $m->invoke(null);

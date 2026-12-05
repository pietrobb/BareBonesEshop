<?php
// php sweeptime.php <tree>: time BackorderAllocation::sweep() (the worker runs it per store on every run)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
for ($i = 0; $i < 3; $i++) { $t = microtime(true); $n = BackorderAllocation::sweep(); printf("sweep: %d units in %.2fs\n", $n, microtime(true) - $t); }

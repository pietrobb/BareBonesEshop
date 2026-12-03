<?php
// compat.php <root> : run UpdaterCompat findings for each recorded release
require $argv[1] . '/cli/tests/UpdaterCompat.php';
$f = json_decode(file_get_contents($argv[1] . '/cli/tests/fixtures/updater-preloaded-api.json'), true);
$c = new UpdaterCompat($argv[1]);
foreach ($f['releases'] as $v => $r) { $x = $c->findings($r); echo "$v: ", count($x), "\n"; foreach (array_slice($x, 0, 5) as $l) echo "  $l\n"; }

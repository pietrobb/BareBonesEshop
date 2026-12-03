<?php
// apidiff.php <root> : members of preloaded classes in <root> that each recorded release lacks
$f = json_decode(file_get_contents($argv[1] . '/cli/tests/fixtures/updater-preloaded-api.json'), true);
require $argv[1] . '/src/autoload.php';
foreach ($f['releases'] as $v => $rel) {
  foreach ($rel['classes'] as $c => $api) {
    $r = new ReflectionClass($c);
    $m = array_map(fn($x) => $x->getName(), array_filter($r->getMethods(), fn($x) => !$x->isPrivate() && !$x->getDeclaringClass()->isInternal()));
    $k = array_map(fn($x) => $x->getName(), array_filter($r->getReflectionConstants(), fn($x) => !$x->getDeclaringClass()->isInternal()));
    $p = array_map(fn($x) => $x->getName(), array_filter($r->getProperties(), fn($x) => !$x->isPrivate() && !$x->getDeclaringClass()->isInternal()));
    $nm = array_diff($m, $api['methods']); $nk = array_diff($k, $api['constants']); $np = array_diff($p, $api['props'] ?? []);
    if ($nm || $nk || $np) echo "$v $c: methods[" . implode(',', $nm) . "] const[" . implode(',', $nk) . "] props[" . implode(',', $np) . "]\n";
  }
}

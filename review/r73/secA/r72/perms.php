<?php
$req = file_get_contents('src/Entrypoints/Admin/Request.php');
preg_match_all("/'([a-z_]+):([a-z_]+)'\s*=>\s*(\w+)\(/", $req, $m, PREG_SET_ORDER);
$perms = require 'src/Entrypoints/Admin/Permissions.php';
$src = '';
foreach (glob('src/Entrypoints/Admin/*.php') as $f) $src .= file_get_contents($f) . "\n";
foreach ($m as [$all, $page, $action, $fn]) {
    if (!preg_match('/function ' . $fn . '\([^)]*\)[^{]*\{(.*?)\n\}/s', $src, $b)) { echo "$page:$action $fn NOTFOUND\n"; continue; }
    preg_match_all("/(adminRequire|adminCan|canEvery\w*)\(\s*'?([a-z._*]*)/", $b[1], $r, PREG_SET_ORDER);
    $checks = implode(',', array_map(fn($x) => $x[1] . '(' . $x[2] . ')', array_slice($r, 0, 4)));
    printf("%-34s page=%-16s %s\n", "$page:$action", $perms[$page] ?? '?', $checks);
}

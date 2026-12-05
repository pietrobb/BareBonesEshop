<?php
// php runscan.php <tree> <file>...: run the tree's AuditRound73Php85Regression source scan ($r73pScan) over each file.
$tree = $argv[1];
$src = (string)file_get_contents($tree . '/cli/tests/scenarios/AuditRound73Php85Regression.php');
$start = strpos($src, '$r73pScan = static function');
$end = strpos($src, "\n};\n", $start);
if ($start === false || $end === false) die("scan not found\n");
eval(substr($src, $start, $end - $start + 3));
foreach (array_slice($argv, 2) as $file) {
    $found = array_filter($r73pScan((string)file_get_contents($file), basename($file)));
    echo basename($file), ': ', json_encode($found, JSON_UNESCAPED_SLASHES), "\n";
}

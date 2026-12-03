<?php
// usage: php sqlscan.php <tree>
$root = $argv[1];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/cli/tests/') || str_contains($p, '/vendor/') || str_contains($p, '/tests/')) continue;
    if (!preg_match('#/(src|cli|migrations)/#', $p)) continue;
    $src = file_get_contents($p);
    // 1093: UPDATE t ... (SELECT ... FROM t   /  DELETE FROM t ... (SELECT ... FROM t
    if (preg_match_all('/\b(UPDATE|DELETE\s+FROM)\s+([a-z_]+)\b/', $src, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[2] as $i => [$t, $off]) {
            $chunk = substr($src, $off, 900);
            // end at statement end heuristics
            $end = preg_match('/("\)|\'\)|\);|";|\';)/', $chunk, $mm, PREG_OFFSET_CAPTURE) ? $mm[0][1] : 900;
            $stmt = substr($chunk, 0, $end);
            if (preg_match('/\(\s*SELECT[^;]*\bFROM\s+' . preg_quote($t) . '\b/s', $stmt)) {
                $line = substr_count(substr($src, 0, $off), "\n") + 1;
                echo "1093? $p:$line: " . preg_replace('/\s+/', ' ', substr($stmt, 0, 300)) . "\n";
            }
        }
    }
    // LIMIT inside IN( SELECT
    if (preg_match_all('/\bIN\s*\(\s*SELECT\b/', $src, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [$x, $off]) {
            // find matching paren
            $depth = 0; $j = strpos($src, '(', $off); $k = $j;
            for (; $k < strlen($src) && $k < $j + 3000; $k++) { if ($src[$k] === '(') $depth++; elseif ($src[$k] === ')') { $depth--; if ($depth === 0) break; } }
            $sub = substr($src, $j, $k - $j + 1);
            if (preg_match('/\bLIMIT\b/', $sub)) { $line = substr_count(substr($src, 0, $off), "\n") + 1; echo "LIMIT-IN? $p:$line: " . preg_replace('/\s+/', ' ', substr($sub, 0, 300)) . "\n"; }
        }
    }
    // SQLite-only functions outside driver branch: report lines
    foreach (['datetime\(', 'strftime\(', 'julianday\(', 'IFNULL\(', 'GROUP_CONCAT\(', 'group_concat\(', 'instr\(', 'substr\(', 'printf\(', 'json_extract\(', 'json_each', 'DATE_SUB\(', 'DATE_ADD\(', 'NOW\(\)', 'UNIX_TIMESTAMP', 'FROM_UNIXTIME', 'CONCAT\(', 'TIMESTAMPDIFF', 'DATEDIFF', 'CURDATE', 'last_insert_rowid', 'rowid', 'LOCATE\(', 'IF\(', 'FIELD\(', 'REGEXP', 'GLOB ', 'ESCAPE', 'COLLATE', 'LIKE BINARY', 'FOR UPDATE', 'LOCK IN SHARE', 'NULLS (FIRST|LAST)', 'RETURNING'] as $fn) {
        if (preg_match_all('/' . $fn . '/', $src, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$x, $off]) { $line = substr_count(substr($src, 0, $off), "\n") + 1; $l = explode("\n", $src)[$line - 1]; echo "FN[$fn] $p:$line: " . trim(substr($l, 0, 220)) . "\n"; }
        }
    }
}

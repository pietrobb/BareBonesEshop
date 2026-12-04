<?php

// R73 (review round 31, medium 9): the CI job of PHP 8.5 ran with the production ini (E_ALL & ~E_DEPRECATED), so no
// deprecation failed it; under E_ALL the suite stopped on them. What 8.5 deprecates, kept out of the code and the tests:
// - PDO::SQLITE_* / PDO::MYSQL_* (Pdo\Sqlite / Pdo\Mysql where PHP has them; was: StagingClone::openOwnSqlite() on every
//   staging restore and BackupService's root SQLite backup);
// - ReflectionProperty/ReflectionMethod::setAccessible() (no effect since 8.1, the oldest PHP supported: 49 calls in tests);
// - str_getcsv()/fgetcsv()/fputcsv() without $escape (its default changes);
// - reading the magic $http_response_header (compile-time; `?? null` for HttpResponseHeaders::last() is not a read).
echo "\n--- R73 medium 9: nothing PHP 8.5 deprecates in src/, cli/ and tests; the 8.5 CI job runs E_ALL ---\n";
$r73pRoot = dirname(TEST_CLI_DIR);
$r73pFiles = [];
foreach (['src', 'cli', 'adapters', 'extensions', 'themes', 'tests'] as $r73pDir) {
    if (!is_dir($r73pRoot . '/' . $r73pDir)) continue;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r73pRoot . '/' . $r73pDir, FilesystemIterator::SKIP_DOTS)) as $r73pEntry) {
        if ($r73pEntry->isFile() && str_ends_with($r73pEntry->getFilename(), '.php') && !str_contains($r73pEntry->getPathname(), '/node_modules/')) $r73pFiles[] = $r73pEntry->getPathname();
    }
}
foreach (glob($r73pRoot . '/*.php') ?: [] as $r73pTop) $r73pFiles[] = $r73pTop;
// R74 (review round 32, low 21): one scan of a file's code, also for \PDO::SQLITE_*, ?->setAccessible(), \str_getcsv(),
// SplFileObject::fgetcsv()/fputcsv()/setCsvControl() without $escape, the non-canonical casts and the backtick operator, and
// a named escape: argument counts (was: missed, and str_getcsv($l, escape: '') reported).
$r73pScan = static function (string $code, string $label): array {
    $found = ['pdo' => [], 'setAccessible' => [], 'csv' => [], 'http_response_header' => [], 'cast' => [], 'backtick' => []];
    $escapeArg = ['str_getcsv' => 4, 'fgetcsv' => 5, 'fputcsv' => 5];
    $escapeMethodArg = ['fgetcsv' => 3, 'fputcsv' => 4, 'setcsvcontrol' => 3];
    $tokens = array_values(array_filter(token_get_all($code), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $at = static fn(int $i): string => $label . ':' . ($tokens[$i][2] ?? '?');
    $text = static fn(int $i): string => is_array($tokens[$i] ?? null) ? $tokens[$i][1] : (string)($tokens[$i] ?? '');
    // A name as written, without the leading backslash of a fully qualified one (\PDO, \str_getcsv).
    $name = static fn(int $i): string => is_array($tokens[$i] ?? null) && in_array($tokens[$i][0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) ? ltrim($tokens[$i][1], '\\') : '';
    // Whether the call opened at $open passes $need arguments or names escape:.
    $passes = static function (int $open, int $need) use ($tokens, $text): bool {
        $depth = 0;
        $args = 1;
        for ($j = $open; isset($tokens[$j]); $j++) {
            $t = $text($j);
            if (in_array($t, ['(', '[', '{'], true) || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
            elseif (in_array($t, [')', ']', '}'], true) && --$depth === 0) break;
            elseif ($t === ',' && $depth === 1) $args++;
            elseif ($depth === 1 && strcasecmp($t, 'escape') === 0 && $text($j + 1) === ':' && in_array($text($j - 1), ['(', ','], true)) return true;
        }
        return $args >= $need;
    };
    foreach ($tokens as $i => $token) {
        if ($token === '`') {
            $found['backtick'][] = $at($i - 1);
            continue;
        }
        if (!is_array($token)) continue;
        // PDO::SQLITE_x / PDO::MYSQL_x as code (a constant('PDO::…') fallback string is fine).
        if (strcasecmp($name($i), 'PDO') === 0 && $text($i + 1) === '::' && preg_match('/^(SQLITE|MYSQL)_/', $text($i + 2))) {
            $found['pdo'][] = $at($i) . ' PDO::' . $text($i + 2);
        }
        $previous = $text($i - 1);
        $method = in_array($previous, ['->', '?->'], true);
        if ($token[0] === T_STRING && $token[1] === 'setAccessible' && $method) $found['setAccessible'][] = $at($i);
        // CSV functions: called without $escape, or passed as a callable string.
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING && isset($escapeArg[ltrim(trim($token[1], '\'"'), '\\')]) && $previous === '('
            && $name($i - 2) !== '') $found['csv'][] = $at($i) . ' ' . $token[1] . ' as a callable';
        $called = strtolower($name($i));
        if ($called !== '' && $text($i + 1) === '(') {
            $need = $method ? ($escapeMethodArg[$called] ?? null) : (!in_array($previous, ['::', 'function'], true) ? ($escapeArg[$called] ?? null) : null);
            if ($need !== null && !$passes($i + 1, $need)) $found['csv'][] = $at($i) . ' ' . ($method ? '->' : '') . $name($i) . '() without $escape';
        }
        // The long cast names (integer, boolean, double, binary): deprecated in PHP 8.5 for (int), (bool), (float), (string).
        if (in_array($token[0], [T_INT_CAST, T_BOOL_CAST, T_DOUBLE_CAST, T_STRING_CAST], true)
            && in_array(trim(strtolower(preg_replace('/\s+/', '', $token[1])), '()'), ['integer', 'boolean', 'double', 'binary'], true)) $found['cast'][] = $at($i) . ' ' . $token[1];
        // $http_response_header read (not `?? …`, not `[…] ?? …`).
        if ($token[0] === T_VARIABLE && $token[1] === '$http_response_header') {
            $j = $i + 1;
            if ($text($j) === '[') {
                for ($depth = 0; isset($tokens[$j]); $j++) {
                    if ($text($j) === '[') $depth++;
                    elseif ($text($j) === ']' && --$depth === 0) break;
                }
                $j++;
            }
            if ($text($j) !== '??') $found['http_response_header'][] = $at($i);
        }
    }
    return $found;
};
$r73pNone = ['pdo' => [], 'setAccessible' => [], 'csv' => [], 'http_response_header' => [], 'cast' => [], 'backtick' => []];
$r73pFound = $r73pNone;
foreach ($r73pFiles as $r73pFile) {
    $r73pFound = array_merge_recursive($r73pFound, $r73pScan((string)file_get_contents($r73pFile), substr($r73pFile, strlen($r73pRoot) + 1)));
}
$r73pProbe = static fn(string $code): array => array_keys(array_filter($r73pScan("<?php\n" . $code, 'probe')));
assert_equals([['pdo'], ['setAccessible'], ['csv'], ['csv'], ['csv'], ['cast'], ['cast'], ['backtick'], [], [], [], []],
    [$r73pProbe('$a = \PDO::SQLITE_ATTR_OPEN_FLAGS;'), $r73pProbe('$p?->setAccessible(true);'), $r73pProbe('\str_getcsv($l);'),
     $r73pProbe('$f->fgetcsv(",");'), $r73pProbe('$f->setCsvControl(";", "\"");'), $r73pProbe('$n = (inte' . 'ger)$v;'), $r73pProbe('$b = (boo' . 'lean) $v;'),
     $r73pProbe('$o = `ls`;'), $r73pProbe('str_getcsv($l, escape: "");'), $r73pProbe('$f->fgetcsv(",", "\"", "");'), $r73pProbe('$n = (int)$v;'),
     $r73pProbe('$h = $http_response_header ?? null;')],
    'R74 low 21: the scan finds \PDO::SQLITE_*, ?->setAccessible(), \str_getcsv(), SplFileObject CSV methods without $escape, the long cast names and backticks; a named escape: passes (was: missed, and the named one reported)');
assert_true(count($r73pFiles) > 500, 'R73 medium 9: the scan reads the code and the tests (' . count($r73pFiles) . ' files)');
assert_equals($r73pNone, $r73pFound,
    'R73 medium 9: no PDO::SQLITE_*/MYSQL_* constant, setAccessible(), CSV call without $escape or $http_response_header read (all deprecated in PHP 8.5)');

// The 8.5 job reports deprecations: its setup-php step sets error_reporting=E_ALL.
$r73pCi = (string)file_get_contents($r73pRoot . '/.github/workflows/ci.yml');
assert_true((bool)preg_match("/php: \[[^\]]*'8\.5'[^\]]*\].*?ini-values: \\$\{\{ matrix\.php == '8\.5' && 'error_reporting=E_ALL'/s", $r73pCi),
    'R73 medium 9: the CI job of PHP 8.5 runs with error_reporting=E_ALL (was: the production ini without E_DEPRECATED)');

// Where PHP has Pdo\Sqlite, the SQLite open flags are taken from it (no deprecation under the suite's strict handler).
try {
    $r73pDir = test_fixture_path('r73-php85');
    @mkdir($r73pDir, 0700, true);
    $r73pDb = $r73pDir . '/ro.sqlite';
    (new PDO('sqlite:' . $r73pDb))->exec('CREATE TABLE IF NOT EXISTS t (id INTEGER)');
    $r73pSqlite = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite::' : 'PDO::SQLITE_';
    $r73pRo = new PDO('sqlite:' . $r73pDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, constant($r73pSqlite . 'ATTR_OPEN_FLAGS') => constant($r73pSqlite . 'OPEN_READONLY')]);
    $r73pRefused = false;
    try {
        $r73pRo->exec('INSERT INTO t (id) VALUES (1)');
    } catch (PDOException) {
        $r73pRefused = true;
    }
    assert_true($r73pRefused, 'R73 medium 9: the read-only open flag (Pdo\Sqlite where present) still opens read-only');
} catch (Throwable $e) {
    assert_true(false, 'R73 medium 9 open flags (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

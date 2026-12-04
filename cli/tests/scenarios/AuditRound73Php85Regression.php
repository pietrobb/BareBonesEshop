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
foreach (['index.php', 'admin.php', 'account.php', 'api.php', 'install.php'] as $r73pTop) if (is_file($r73pRoot . '/' . $r73pTop)) $r73pFiles[] = $r73pRoot . '/' . $r73pTop;
$r73pFound = ['pdo' => [], 'setAccessible' => [], 'csv' => [], 'http_response_header' => []];
$r73pEscapeArg = ['str_getcsv' => 4, 'fgetcsv' => 5, 'fputcsv' => 5];
foreach ($r73pFiles as $r73pFile) {
    $r73pTokens = array_values(array_filter(token_get_all((string)file_get_contents($r73pFile)), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $r73pAt = static fn(int $i): string => substr($r73pFile, strlen($r73pRoot) + 1) . ':' . ($r73pTokens[$i][2] ?? '?');
    $r73pText = static fn(int $i): string => is_array($r73pTokens[$i] ?? null) ? $r73pTokens[$i][1] : (string)($r73pTokens[$i] ?? '');
    foreach ($r73pTokens as $r73pI => $r73pToken) {
        if (!is_array($r73pToken)) continue;
        // PDO::SQLITE_x / PDO::MYSQL_x as code (a constant('PDO::…') fallback string is fine).
        if ($r73pToken[0] === T_STRING && strcasecmp($r73pToken[1], 'PDO') === 0 && $r73pText($r73pI + 1) === '::' && preg_match('/^(SQLITE|MYSQL)_/', $r73pText($r73pI + 2))) {
            $r73pFound['pdo'][] = $r73pAt($r73pI) . ' PDO::' . $r73pText($r73pI + 2);
        }
        if ($r73pToken[0] === T_STRING && $r73pToken[1] === 'setAccessible' && $r73pText($r73pI - 1) === '->') $r73pFound['setAccessible'][] = $r73pAt($r73pI);
        // CSV functions: called without $escape, or passed as a callable string.
        if ($r73pToken[0] === T_CONSTANT_ENCAPSED_STRING && isset($r73pEscapeArg[trim($r73pToken[1], '\'"')]) && $r73pText($r73pI - 1) === '('
            && is_array($r73pTokens[$r73pI - 2] ?? null) && $r73pTokens[$r73pI - 2][0] === T_STRING) $r73pFound['csv'][] = $r73pAt($r73pI) . ' ' . $r73pToken[1] . ' as a callable';
        if ($r73pToken[0] === T_STRING && isset($r73pEscapeArg[strtolower($r73pToken[1])]) && $r73pText($r73pI + 1) === '(' && !in_array($r73pText($r73pI - 1), ['->', '::', 'function'], true)) {
            $r73pDepth = 0;
            $r73pArgs = 1;
            for ($r73pJ = $r73pI + 1; isset($r73pTokens[$r73pJ]); $r73pJ++) {
                $r73pT = $r73pText($r73pJ);
                if (in_array($r73pT, ['(', '[', '{'], true) || (is_array($r73pTokens[$r73pJ]) && in_array($r73pTokens[$r73pJ][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $r73pDepth++;
                elseif (in_array($r73pT, [')', ']', '}'], true) && --$r73pDepth === 0) break;
                elseif ($r73pT === ',' && $r73pDepth === 1) $r73pArgs++;
            }
            if ($r73pArgs < $r73pEscapeArg[strtolower($r73pToken[1])]) $r73pFound['csv'][] = $r73pAt($r73pI) . " {$r73pToken[1]}() with {$r73pArgs} arguments";
        }
        // $http_response_header read (not `?? …`, not `[…] ?? …`).
        if ($r73pToken[0] === T_VARIABLE && $r73pToken[1] === '$http_response_header') {
            $r73pJ = $r73pI + 1;
            if ($r73pText($r73pJ) === '[') {
                for ($r73pDepth = 0; isset($r73pTokens[$r73pJ]); $r73pJ++) {
                    if ($r73pText($r73pJ) === '[') $r73pDepth++;
                    elseif ($r73pText($r73pJ) === ']' && --$r73pDepth === 0) break;
                }
                $r73pJ++;
            }
            if ($r73pText($r73pJ) !== '??') $r73pFound['http_response_header'][] = $r73pAt($r73pI);
        }
    }
}
assert_true(count($r73pFiles) > 500, 'R73 medium 9: the scan reads the code and the tests (' . count($r73pFiles) . ' files)');
assert_equals(['pdo' => [], 'setAccessible' => [], 'csv' => [], 'http_response_header' => []], $r73pFound,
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

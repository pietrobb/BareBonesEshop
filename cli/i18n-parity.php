<?php
require_once __DIR__ . '/cli-only.php';

/**
 * i18n Parity Check
 * Verifies that all lang/{locale}.php files have identical keys.
 * Exits non-zero on any missing key, so it can gate CI / pre-commit.
 *
 * Usage:  php cli/i18n-parity.php
 */

$langDir = __DIR__ . '/../lang';
$files = glob($langDir . '/*.php');
if (!$files) {
    fwrite(STDERR, "ERROR: no lang files found in {$langDir}\n");
    exit(1);
}

/**
 * Idea #46: a key written twice in one array literal is silently won by the later value; list them per file.
 * @return list<string>
 */
function i18nDuplicateKeys(string $file): array
{
    $tokens = token_get_all((string)file_get_contents($file));
    $stack = [];
    $duplicates = [];
    foreach ($tokens as $i => $token) {
        if ($token === '[') { $stack[] = []; continue; }
        if ($token === ']') { array_pop($stack); continue; }
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING || $stack === []) continue;
        $next = $i + 1;
        while (is_array($tokens[$next] ?? null) && in_array($tokens[$next][0], [T_WHITESPACE, T_COMMENT], true)) $next++;
        if (!is_array($tokens[$next] ?? null) || $tokens[$next][0] !== T_DOUBLE_ARROW) continue;
        $key = stripcslashes(substr($token[1], 1, -1));
        $top = array_key_last($stack);
        if (isset($stack[$top][$key])) $duplicates[] = "'{$key}' (lines {$stack[$top][$key]} and {$token[2]})";
        $stack[$top][$key] = $token[2];
    }
    return $duplicates;
}

$duplicateFailures = [];
foreach ($files as $f) {
    $duplicates = i18nDuplicateKeys($f);
    if ($duplicates !== []) $duplicateFailures[] = basename($f) . ': ' . implode(', ', $duplicates);
}

$locales = [];
$catalogs = [];
foreach ($files as $f) {
    $code = basename($f, '.php');
    $arr = require $f;
    if (!is_array($arr)) {
        fwrite(STDERR, "ERROR: {$f} did not return an array\n");
        exit(1);
    }
    $locales[$code] = array_keys($arr);
    $catalogs[$code] = $arr;
}

// Every catalog is array_replace(en.php, overrides), so key parity alone always passes. A locale is
// only complete when its values are translated: count word-like values still identical to English
// (brand names, "IBAN", "Email" ... legitimately stay, hence the small budget).
const I18N_ENGLISH_FALLBACK_BUDGET = 0.05;
$untranslated = [];
foreach ($catalogs as $code => $catalog) {
    if ($code === 'en' || !isset($catalogs['en'])) continue;
    $same = 0;
    foreach ($catalog as $key => $value) {
        if (is_string($value) && ($catalogs['en'][$key] ?? null) === $value && preg_match('/\p{L}{3}/u', $value)) $same++;
    }
    $untranslated[$code] = $same;
}

if (empty($locales)) {
    fwrite(STDERR, "ERROR: no parseable locale files\n");
    exit(1);
}

// Union of all keys across locales
$all = [];
foreach ($locales as $keys) {
    foreach ($keys as $k) $all[$k] = true;
}
$universe = array_keys($all);
sort($universe);

// Per-locale missing keys
$failed = false;
$report = [];
foreach ($locales as $code => $keys) {
    $missing = array_values(array_diff($universe, $keys));
    $extra   = array_values(array_diff($keys, $universe));
    $report[$code] = ['count' => count($keys), 'missing' => $missing, 'extra' => $extra];
    if ($missing) $failed = true;
}

// Output
echo "i18n parity report\n";
echo str_repeat('=', 40) . "\n";
echo "Universe: " . count($universe) . " unique keys across " . count($locales) . " locales\n\n";
foreach ($report as $code => $r) {
    $status = empty($r['missing']) ? 'OK' : 'FAIL';
    echo sprintf("  [%s] %s: %d keys", $status, $code, $r['count']);
    if ($r['missing']) echo ", missing: " . implode(', ', $r['missing']);
    echo "\n";
}
foreach ($untranslated as $code => $same) {
    $share = $same / max(1, count($catalogs[$code]));
    $ok = $share <= I18N_ENGLISH_FALLBACK_BUDGET;
    if (!$ok) $failed = true;
    echo sprintf("  [%s] %s: %d values still English (%.1f%%, budget %d%%)\n", $ok ? 'OK' : 'FAIL', $code, $same, $share * 100, I18N_ENGLISH_FALLBACK_BUDGET * 100);
}

// R73 (review round 31, low 19): a literal key the code asks for that no catalog has shows raw on the page
// ("admin.backups.reason_detail" under every failed backup). I18n:: calls with any literal; an entrypoint's local
// $t/$fmt/$format closure only with a dotted one (a bare word there is a page-local prefix, e.g. 'telegram').
$undefinedKeys = [];
$srcFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS));
foreach ($srcFiles as $srcFile) {
    if (!str_ends_with((string)$srcFile, '.php')) continue;
    $src = (string)file_get_contents((string)$srcFile);
    preg_match_all("/I18n::(?:t|format|tIn|formatIn)\\(\\s*'([a-z0-9_]+(?:\\.[a-z0-9_]+)*)'\\s*[,)]"
        . "|\\$(?:t|fmt|format)\\(\\s*'([a-z0-9_]+(?:\\.[a-z0-9_]+)+)'\\s*[,)]/", $src, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($matches as $match) {
        [$key, $offset] = ($match[2][0] ?? '') !== '' ? $match[2] : $match[1];
        if (isset($catalogs['en']) && !array_key_exists($key, $catalogs['en'])) {
            $undefinedKeys[] = basename((string)$srcFile) . ':' . (substr_count(substr($src, 0, $offset), "\n") + 1) . " {$key}";
        }
    }
}
foreach ($undefinedKeys as $line) {
    $failed = true;
    echo "  [FAIL] key used in src/ but in no catalog: {$line}\n";
}

foreach ($duplicateFailures as $line) {
    $failed = true;
    echo "  [FAIL] duplicate keys in {$line}\n";
}

if ($failed) {
    echo "\nFAIL: parity broken\n";
    exit(1);
}

echo "\nAll locales are in parity.\n";
exit(0);

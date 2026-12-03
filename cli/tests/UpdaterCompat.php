<?php
/**
 * R62 (review round 27, high 1): a signed update runs this release's migrations inside the updater of the installed
 * release. The classes that updater had loaded before it swapped the files (DataOverrides, Db, Security, ...) keep their
 * old code for the rest of the process, so a migration that reaches a method or constant they gained later dies with
 * "Call to undefined method" and the update rolls back on every shop (Bootstrap::stores() → DataOverrides::readStores()).
 *
 * The static half of the guard: from every migration a release has not applied yet, and (R63) from each call the old
 * updater's own code makes into a class it loads only after the swap (after_entries: Migrator::apply()), follow the calls
 * (Class::method(), \Class::method(), self::/static::, $this->method(), new X(), $x = new X() and (new X())->method()
 * with $x->method()) through src/ and report each use of a member that the release's
 * preloaded version of a class lacks. A use is guarded when a function on the way checks it first
 * (method_exists('Class', 'member'), defined('Class::CONSTANT')). Calls through other objects are not followed: the real
 * update from each released tree (cli/test-release-upgrade.php) covers what this cannot see.
 *
 * Fixture: cli/tests/fixtures/updater-preloaded-api.json, written by
 * php cli/test-release-upgrade.php --from=vX.Y.Z --record-preloaded=cli/tests/fixtures/updater-preloaded-api.json
 */
final class UpdaterCompat
{
    /** @var array<string, array{class: ?string, calls: list<array{0: string, 1: int}>, guards: array<string, true>, file: string}> */
    private array $functions = [];

    public function __construct(private string $root)
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!str_ends_with($file->getFilename(), '.php')) continue;
            $this->functions += self::functionsOf($file->getPathname());
            $source = (string)file_get_contents($file->getPathname());
            if (preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|trait|interface|enum)\s+(\w+)(?:\s+extends\s+\\\\?(\w+))?/m', $source, $m, PREG_SET_ORDER)) {
                foreach ($m as $set) $this->classes[$set[1]] = ['source' => $source, 'parent' => $set[2] ?? ''];
            }
        }
    }

    /** @var array<string, array{source: string, parent: string}> class => its file's source and the class it extends */
    private array $classes = [];

    /** Whether this release's src/ declares Class::member (a method, constant or enum case, also through its parents). */
    private function declares(string $entry): bool
    {
        [$class, $member] = explode('::', $entry, 2);
        for ($depth = 0; $depth < 10; $depth++) {
            if (isset($this->functions["{$class}::{$member}"])) return true;
            $info = $this->classes[$class] ?? null;
            // A class src/ does not declare: gone when it is the entry's own, unknown (PHP's, a library's) as a parent.
            if ($info === null) return $depth > 0;
            if (in_array(strtolower($member), ['class', '__construct'], true)) return true;
            if (preg_match('/\b(?:const\s+(?:\w+\s+)?|case\s+)' . preg_quote($member, '/') . '\s*[=;]/', $info['source']) === 1) return true;
            if ($info['parent'] === '') return false;
            $class = $info['parent'];
        }
        return false;
    }

    /**
     * @param array{migrations: list<string>, classes: array<string, array{methods: list<string>, constants: list<string>, props?: list<string>}>, after_entries?: list<string>} $release
     * @return list<string> "file:line Class::member via chain" of every unguarded use
     */
    public function findings(array $release): array
    {
        $applied = array_flip($release['migrations']);
        $preloaded = $release['classes'];
        $findings = [];
        $visited = [];
        foreach (glob($this->root . '/migrations/*.php') ?: [] as $migration) {
            if (isset($applied[basename($migration, '.php')])) continue;
            foreach (self::functionsOf($migration, 'migration ' . basename($migration, '.php')) as $key => $info) {
                $this->functions[$key] = $info;
                $this->walk($key, [], [$key], $preloaded, $visited, $findings);
            }
        }
        // R63 (review round 28, finding 9): what the old updater's own code calls in a class it loads after the swap runs
        // this release's code (Migrator::apply(): its lock reached \FileSystem::noFileLocks(), which the preloaded 2.1.x
        // FileSystem lacks). Each such call is a start too.
        foreach ($release['after_entries'] ?? [] as $entry) {
            if (isset($preloaded[explode('::', $entry, 2)[0]])) continue; // its self:: calls would be read against the old API
            // R71 (review round 30, R63 h): an entry this release no longer has (a method renamed or removed, a class gone)
            // is the old updater's "Call to undefined method" after the swap. Was: skipped without a word.
            if (!$this->declares($entry)) {
                $findings[] = "{$entry} is called by the old updater after the swap but this release does not declare it";
                continue;
            }
            $this->walk($entry, [], ["the {$entry} call of the old updater"], $preloaded, $visited, $findings);
        }
        return array_values(array_unique($findings));
    }

    /**
     * @param array<string, true> $guards
     * @param list<string> $chain
     * @param array<string, array{methods: list<string>, constants: list<string>, props?: list<string>}> $preloaded
     * @param array<string, true> $visited
     * @param list<string> $findings
     */
    private function walk(string $key, array $guards, array $chain, array $preloaded, array &$visited, array &$findings): void
    {
        $info = $this->functions[$key] ?? null;
        if ($info === null) return;
        $guards += $info['guards'];
        ksort($guards);
        $state = $key . '|' . implode(',', array_keys($guards));
        if (isset($visited[$state])) return;
        $visited[$state] = true;
        foreach ($info['calls'] as [$target, $line]) {
            [$class, $member] = explode('::', $target, 2);
            if (isset($preloaded[$class])) {
                // The preloaded class runs its own (old) code; only what it lacks matters.
                $api = $preloaded[$class];
                $known = in_array($member, $api['methods'], true) || in_array($member, $api['constants'], true)
                    || in_array($member, $api['props'] ?? [], true) || in_array(strtolower($member), ['class', '__construct'], true);
                if (!$known && !isset($guards[strtolower($target)]) && !isset($guards[strtolower($class) . '::*'])) {
                    $findings[] = substr($info['file'], strlen($this->root) + 1) . ":{$line} {$target} via " . implode(' <- ', array_reverse($chain));
                }
                continue;
            }
            if (isset($this->functions[$target]) && count($chain) < 40) {
                $this->walk($target, $guards, [...$chain, $target], $preloaded, $visited, $findings);
            }
        }
    }

    /**
     * Functions of one file (methods as "Class::name", a migration's methods under $forcedClass) with their static calls
     * and the members they check with method_exists() / defined() first.
     * @return array<string, array{class: ?string, calls: list<array{0: string, 1: int}>, guards: array<string, true>, file: string}>
     */
    public static function functionsOf(string $file, ?string $forcedClass = null): array
    {
        $tokens = array_values(array_filter(token_get_all((string)file_get_contents($file)),
            static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $out = [];
        $class = $forcedClass;
        $depth = 0;
        $classDepth = null;
        $function = null;
        $functionDepth = null;
        $expectClass = false;
        $expectFunction = false;
        /** @var array<string, array<string, string>> $vars function => variable => class it was made with */
        $vars = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                if ($token === '{') {
                    $depth++;
                    $expectClass = false;
                    if ($class !== null && $classDepth === null) $classDepth = $depth;
                    if ($function !== null && $functionDepth === null) $functionDepth = $depth;
                } elseif ($token === '}') {
                    if ($function !== null && $depth === $functionDepth) [$function, $functionDepth] = [null, null];
                    if ($classDepth !== null && $depth === $classDepth) {
                        $classDepth = null;
                        if ($forcedClass === null) $class = null;
                    }
                    $depth--;
                } elseif ($token === ';' && $function !== null && $functionDepth === null) {
                    $function = null; // abstract or interface method
                }
                continue;
            }
            [$id, $text, $line] = $token;
            if (in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
                continue;
            }
            if (($id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE || $id === T_ENUM) && $forcedClass === null
                && !(is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_DOUBLE_COLON)) {
                $expectClass = true;
                continue;
            }
            if ($id === T_STRING && $expectClass) {
                $class = $text;
                $expectClass = false;
                continue;
            }
            if ($id === T_FUNCTION) {
                $expectFunction = true;
                continue;
            }
            if ($expectFunction) {
                $expectFunction = false;
                if ($id === T_STRING && $function === null) {
                    $function = ($class ?? '{main}') . '::' . $text;
                    $out[$function] = ['class' => $class ?? '{main}', 'calls' => [], 'guards' => [], 'file' => $file];
                    continue;
                }
            }
            // R63 (review round 28, finding 9): code outside a class (the old updater's cli/update.php) counts as {main}.
            if ($function === null && $class !== null) continue;
            $fn = $function ?? '{main}::{main}';
            $owner = $class ?? '{main}';
            if (!isset($out[$fn])) $out[$fn] = ['class' => $owner, 'calls' => [], 'guards' => [], 'file' => $file];
            if (!isset($vars[$fn])) $vars = [$fn => []];
            $next = $tokens[$i + 1] ?? null;
            // R63 (review round 28, finding 9): \FileSystem::noFileLocks() is one T_NAME_FULLY_QUALIFIED token, and was missed.
            if ($id === T_NAME_FULLY_QUALIFIED) $text = ltrim($text, '\\');
            if (in_array($id, [T_STRING, T_STATIC, T_NAME_FULLY_QUALIFIED], true) && is_array($next) && $next[0] === T_DOUBLE_COLON) {
                $member = $tokens[$i + 2] ?? null;
                if (is_array($member) && in_array($member[0], [T_STRING, T_CLASS], true)) {
                    $target = in_array(strtolower($text), ['self', 'static'], true) ? $owner : $text;
                    if (strtolower($text) !== 'parent') $out[$fn]['calls'][] = [$target . '::' . $member[1], $member[2]];
                }
                continue;
            }
            // R63: new X(...) runs X's constructor; $x = new X(...) and (new X(...)) are followed into X's methods.
            if ($id === T_NEW && is_array($next) && in_array($next[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_STATIC], true)) {
                $created = ltrim($next[1], '\\');
                if (in_array(strtolower($created), ['self', 'static'], true)) $created = $owner;
                $out[$fn]['calls'][] = [$created . '::__construct', $next[2]];
                $before = $tokens[$i - 1] ?? null;
                if ($before === '=' && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][0] === T_VARIABLE) {
                    $vars[$fn][$tokens[$i - 2][1]] = $created;
                } elseif ($before === '(') {
                    $j = $i + 2;
                    if (($tokens[$j] ?? null) === '(') $j = self::closing($tokens, $j) + 1;
                    if (($tokens[$j] ?? null) === ')' && is_array($tokens[$j + 1] ?? null) && $tokens[$j + 1][0] === T_OBJECT_OPERATOR
                        && is_array($tokens[$j + 2] ?? null) && $tokens[$j + 2][0] === T_STRING && ($tokens[$j + 3] ?? null) === '(') {
                        $out[$fn]['calls'][] = [$created . '::' . $tokens[$j + 2][1], $tokens[$j + 2][2]];
                    }
                }
                continue;
            }
            if ($id === T_VARIABLE && ($text === '$this' || isset($vars[$fn][$text])) && is_array($next) && $next[0] === T_OBJECT_OPERATOR
                && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_STRING && ($tokens[$i + 3] ?? null) === '(') {
                $receiver = $text === '$this' ? $owner : $vars[$fn][$text];
                $out[$fn]['calls'][] = [$receiver . '::' . $tokens[$i + 2][1], $tokens[$i + 2][2]];
                continue;
            }
            if (in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && in_array(strtolower($text), ['method_exists', 'defined', 'property_exists'], true) && ($next ?? null) === '(') {
                $first = $tokens[$i + 2] ?? null;
                $second = $tokens[$i + 4] ?? null;
                if (is_array($first) && $first[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $a = trim($first[1], '\'"');
                    if (strtolower($text) === 'defined') {
                        $out[$fn]['guards'][strtolower($a)] = true;
                    } elseif (($tokens[$i + 3] ?? null) === ',') {
                        // method_exists('Db', $method) in a loop over the names: every member of the class counts as checked.
                        $member = is_array($second) && $second[0] === T_CONSTANT_ENCAPSED_STRING ? trim($second[1], '\'"') : '*';
                        $out[$fn]['guards'][strtolower($a . '::' . $member)] = true;
                    }
                }
            }
        }
        return $out;
    }

    /** @param list<mixed> $tokens  @return int the index of the ")" that closes the "(" at $open */
    private static function closing(array $tokens, int $open): int
    {
        $level = 0;
        for ($k = $open, $n = count($tokens); $k < $n; $k++) {
            if ($tokens[$k] === '(') $level++;
            elseif ($tokens[$k] === ')' && --$level === 0) return $k;
        }
        return $n;
    }
}

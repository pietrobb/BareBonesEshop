<?php
declare(strict_types=1);

/**
 * R68 (review round 27, medium M1/M2/M3): the live shop's own record of every staging copy it made
 * (StagingClone::run()), kept in live's private directory (staging-copies/, mode 0700, never copied to a staging copy).
 * Live maintains and deletes a copy only by what it recorded here: its web root, private directory, database and expiry,
 * and the copy's config as live wrote it (<id>.config.php, which live's own cli/staging-erasures.php runs on). Before,
 * live took those from the copy's marker and config.php, which the staging site can write: a planted private
 * directory made live's daily maintenance delete live's own database and backups, and live executed the copy's
 * config.php and cli/staging-erasures.php with its own rights and environment. A copy no longer depends on the
 * outcome of the last request in the admin either: every recorded copy is maintained until it has expired.
 */
final class StagingRegistry
{
    public const DIR = 'staging-copies';
    private const LOCK = '.lock';
    /** Largest config.php read as data (StagingRegistry::configData()). */
    private const CONFIG_MAX_BYTES = 4194304;
    private static int $locked = 0;

    public static function dir(string $livePrivate): string
    {
        return rtrim(str_replace('\\', '/', $livePrivate), '/') . '/' . self::DIR;
    }

    public static function id(string $target): string
    {
        return substr(hash('sha256', rtrim(str_replace('\\', '/', $target), '/')), 0, 20);
    }

    /** The config of the copy in $target as live recorded it (what cli/staging-erasures.php --config= runs on). */
    public static function configFile(string $livePrivate, string $target): string
    {
        return self::dir($livePrivate) . '/' . self::id($target) . '.config.php';
    }

    /** The record of the copy in $target, or null when live made none (a copy from before R68, or none). */
    public static function find(string $livePrivate, string $target): ?array
    {
        $record = self::readJson(self::dir($livePrivate) . '/' . self::id($target) . '.json');
        return $record !== null && (string)($record['target'] ?? '') === rtrim(str_replace('\\', '/', $target), '/') ? $record : null;
    }

    /** @return list<array<string, mixed>> every copy live recorded, the oldest clone first */
    public static function all(string $livePrivate): array
    {
        $records = [];
        foreach (glob(PathPattern::quote(self::dir($livePrivate)) . '/*.json') ?: [] as $file) {
            $record = self::readJson($file);
            if ($record !== null && basename($file) === self::id((string)($record['target'] ?? '')) . '.json') $records[] = $record;
        }
        usort($records, static fn(array $a, array $b): int => strcmp((string)($a['cloned_at'] ?? ''), (string)($b['cloned_at'] ?? '')));
        return $records;
    }

    /** Stores the record of a copy (and, with $config, the copy's config as live wrote it). */
    public static function save(string $livePrivate, array $record, ?array $config = null): void
    {
        $dir = self::ensureDir($livePrivate);
        $id = self::id((string)$record['target']);
        if ($config !== null) {
            $php = "<?php\n// The staging copy in {$record['target']} as the live shop made it (StagingRegistry). Not the copy's own config.php.\nreturn "
                . var_export($config, true) . ";\n";
            if (!DataOverrides::atomicWrite($dir . '/' . $id . '.config.php', $php, 0600)) throw new RuntimeException("Cannot write {$dir}/{$id}.config.php");
        }
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (!DataOverrides::atomicWrite($dir . '/' . $id . '.json', $json, 0600)) throw new RuntimeException("Cannot write {$dir}/{$id}.json");
    }

    /**
     * R68 (review round 27, low L6): the password hash of a clone queued in the admin waits here for the worker, not
     * in the job's payload (jobs/completed/*.json kept it for a week).
     */
    public static function stashPasswordHash(string $livePrivate, string $target, string $hash): void
    {
        $file = self::ensureDir($livePrivate) . '/' . self::id($target) . '.request.json';
        if (!DataOverrides::atomicWrite($file, (string)json_encode(['password_hash' => $hash, 'at' => gmdate('c')]) . "\n", 0600)) throw new RuntimeException("Cannot write {$file}");
    }

    /** The stashed hash for $target ('' when none). */
    public static function stashedPasswordHash(string $livePrivate, string $target): string
    {
        return (string)(self::readJson(self::dir($livePrivate) . '/' . self::id($target) . '.request.json')['password_hash'] ?? '');
    }

    public static function dropPasswordHash(string $livePrivate, string $target): void
    {
        $file = self::dir($livePrivate) . '/' . self::id($target) . '.request.json';
        if (is_file($file) || is_link($file)) @unlink($file);
    }

    /**
     * R68 (review round 27, low L3): one clone or maintenance of this shop's copies at a time (a clone racing the daily
     * maintenance deleted or erased in a copy being written). Nested calls in this process run inside the held lock.
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function withLock(string $livePrivate, callable $work): mixed
    {
        if (self::$locked > 0) {
            return $work();
        }
        $file = self::ensureDir($livePrivate) . '/' . self::LOCK;
        if (is_link($file)) throw new RuntimeException("{$file} is a symbolic link: refused");
        $handle = @fopen($file, 'c') ?: @fopen($file, 'r');
        if ($handle === false) throw new RuntimeException("Cannot open {$file}");
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another staging clone or maintenance of this shop is running: try again once it has finished');
            }
            self::$locked++;
            try {
                return $work();
            } finally {
                self::$locked--;
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * A config.php read as data, never run: the literal array var_export() writes (arrays, strings, numbers, true, false,
     * null). Anything else (a call, a constant, a variable, a heredoc) is not data: null. R68 (review round 27, medium M2):
     * live used to `require` the copy's config.php, which the staging site can change, with live's rights.
     */
    public static function configData(string $file): ?array
    {
        if (is_link($file) || !is_file($file)) return null;
        $source = DataOverrides::readRegularFile($file, self::CONFIG_MAX_BYTES);
        if ($source === null) return null;
        $tokens = array_values(array_filter(token_get_all($source), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $i = 0;
        if (!is_array($tokens[$i] ?? null) || $tokens[$i][0] !== T_OPEN_TAG) return null;
        $i++;
        if (!is_array($tokens[$i] ?? null) || $tokens[$i][0] !== T_RETURN) return null;
        $i++;
        try {
            $value = self::literal($tokens, $i);
        } catch (UnexpectedValueException) {
            return null;
        }
        if (($tokens[$i] ?? null) !== ';') return null;
        $i++;
        if (isset($tokens[$i]) && !(is_array($tokens[$i]) && $tokens[$i][0] === T_CLOSE_TAG && !isset($tokens[$i + 1]))) return null;
        return is_array($value) ? $value : null;
    }

    /** @param list<string|array{0: int, 1: string, 2: int}> $tokens */
    private static function literal(array $tokens, int &$i): mixed
    {
        $token = $tokens[$i] ?? null;
        if ($token === '[' || (is_array($token) && $token[0] === T_ARRAY)) {
            $close = $token === '[' ? ']' : ')';
            if ($token !== '[' && ($tokens[++$i] ?? null) !== '(') throw new UnexpectedValueException('array');
            $i++;
            $out = [];
            while (($tokens[$i] ?? null) !== $close) {
                $first = self::literal($tokens, $i);
                if (is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_DOUBLE_ARROW) {
                    $i++;
                    if (!is_int($first) && !is_string($first)) throw new UnexpectedValueException('key');
                    $out[$first] = self::literal($tokens, $i);
                } else {
                    $out[] = $first;
                }
                if (($tokens[$i] ?? null) === ',') $i++;
                elseif (($tokens[$i] ?? null) !== $close) throw new UnexpectedValueException('separator');
            }
            $i++;
            return $out;
        }
        $negative = false;
        if ($token === '-') {
            $negative = true;
            $token = $tokens[++$i] ?? null;
        }
        if (!is_array($token)) throw new UnexpectedValueException('token');
        $i++;
        if ($token[0] === T_LNUMBER || $token[0] === T_DNUMBER) {
            if (!preg_match($token[0] === T_LNUMBER ? '/^\d+$/D' : '/^(?:\d+\.\d*|\.\d+|\d+)(?:[eE][+-]?\d+)?$/D', $token[1])) throw new UnexpectedValueException('number');
            $number = $token[0] === T_LNUMBER ? (int)$token[1] : (float)$token[1];
            return $negative ? -$number : $number;
        }
        if ($negative) throw new UnexpectedValueException('minus');
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $quoted = $token[1];
            $inner = substr($quoted, 1, -1);
            if ($quoted[0] === "'") return (string)preg_replace('/\\\\([\\\\\'])/', '$1', $inner);
            if (str_contains($inner, '\\') || str_contains($inner, '$')) throw new UnexpectedValueException('escape');
            return $inner;
        }
        if ($token[0] === T_STRING || (defined('T_NAME_FULLY_QUALIFIED') && $token[0] === T_NAME_FULLY_QUALIFIED)) {
            return match (strtolower(ltrim($token[1], '\\'))) {
                'true' => true, 'false' => false, 'null' => null,
                default => throw new UnexpectedValueException('constant'),
            };
        }
        throw new UnexpectedValueException('token');
    }

    private static function readJson(string $file): ?array
    {
        if (is_link($file) || !is_file($file)) return null;
        $data = json_decode((string)DataOverrides::readRegularFile($file), true);
        return is_array($data) ? $data : null;
    }

    private static function ensureDir(string $livePrivate): string
    {
        $dir = self::dir($livePrivate);
        if (is_link($dir)) throw new RuntimeException("{$dir} is a symbolic link: refused");
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException("Cannot create {$dir}");
        @chmod($dir, 0700);
        return $dir;
    }
}

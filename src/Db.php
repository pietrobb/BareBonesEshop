<?php
/**
 * BareBones Shop — Database abstraction
 * Unified PDO wrapper for SQLite and MySQL/MariaDB.
 */
class Db {
    private static ?PDO $pdo = null;
    private static string $driver = '';
    /** Nesting of retryDeadlocks() inside a caller's transaction: each level its own savepoint name. */
    private static int $retryDepth = 0;
    private static ?string $configPath = null;
    /** @var WeakMap<PDO, array<string, list<string>>>|null Column lists of existing tables, per connection. */
    private static ?WeakMap $schemaCache = null;

    public static function get(): PDO {
        if (self::$pdo) return self::$pdo;

        $cfg = require self::$configPath ?? AppConfig::path(dirname(__DIR__));
        self::$driver = strtolower(trim((string)($cfg['db_driver'] ?? '')));
        if (!in_array(self::$driver, ['sqlite', 'mysql'], true)) {
            throw new RuntimeException('Unsupported db_driver; expected sqlite or mysql');
        }

        $pdoClass = !empty($cfg['benchmark_query_count']) ? QueryCountingPDO::class : ShopPDO::class;
        if (self::$driver === 'mysql') {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $cfg['db_host'], $cfg['db_port'], $cfg['db_name'], $cfg['db_charset']);
            self::$pdo = new $pdoClass($dsn, $cfg['db_user'], $cfg['db_password'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            self::$pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'");
            self::$pdo->exec("SET SESSION time_zone='+00:00'");
        } else {
            $sqlitePath = (string)($cfg['db_sqlite_path'] ?? '');
            $absolute = str_starts_with($sqlitePath, '/')
                || str_starts_with($sqlitePath, '\\\\')
                || preg_match('/^[A-Za-z]:[\\\\\/]/', $sqlitePath) === 1;
            if (!$absolute || preg_match('/[\x00-\x1F\x7F]/', $sqlitePath) || str_contains($sqlitePath, ':memory:')) {
                throw new RuntimeException('db_sqlite_path must be a safe absolute filesystem path');
            }
            $dbDir = dirname($sqlitePath);
            if (!is_dir($dbDir) || !is_writable($dbDir)) {
                throw new RuntimeException("SQLite directory must exist and be writable: {$dbDir}");
            }
            SqliteMaintenance::assertOpen($sqlitePath);
            // Only the CLI (install, seed, migrate) may create the database; a web request would silently serve a new empty one.
            if (PHP_SAPI !== 'cli' && !is_file($sqlitePath)) {
                throw new RuntimeException("SQLite database file does not exist: {$sqlitePath}");
            }
            // R41 (low 10): as root (a step that keeps root) the path is checked before anything opens it, and the
            // connection does not switch the database to WAL: that write reached another account's database before the
            // backup refused it. The web user's own connection switches it.
            $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
            // R42 (review round 16, finding 2): the check below and the open are two steps the owner of the directory can
            // get between. cli/update.php, which keeps root for the tree, opens the database as that owner (PrivateOwner).
            if (class_exists('PrivateOwner', false) && PrivateOwner::rootOutside()) {
                throw new RuntimeException('SQLite database refused as root: open it as the owner of the private directory (PrivateOwner::run)');
            }
            if ($asRoot && ($refused = BackupService::rootOpenRefusal($sqlitePath)) !== null) {
                throw new RuntimeException("SQLite database refused as root: {$refused}");
            }
            self::$pdo = new $pdoClass('sqlite:' . $sqlitePath, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $journalMode = strtolower((string)self::$pdo->query('PRAGMA journal_mode')->fetchColumn());
            if ($journalMode !== 'wal' && !$asRoot) self::$pdo->exec('PRAGMA journal_mode = WAL');
            self::$pdo->exec('PRAGMA busy_timeout = 5000');
            self::$pdo->exec('PRAGMA synchronous = NORMAL');
            self::$pdo->exec('PRAGMA cache_size = -64000');
            self::$pdo->exec('PRAGMA temp_store = MEMORY');
            self::$pdo->exec('PRAGMA mmap_size = 268435456');
            self::$pdo->exec('PRAGMA foreign_keys = ON');
            self::registerSqliteFunctions(self::$pdo);
        }

        return self::$pdo;
    }

    /**
     * R72 (review round 31, low 14): lower-case $expression for a case-insensitive search. SQLite's LOWER() folds only
     * ASCII, so "Š" never matched "š" there; on SQLite this is unicode_lower() (registerSqliteFunctions), on MySQL LOWER().
     */
    public static function lower(string $expression): string {
        return self::isSqlite() ? "unicode_lower({$expression})" : "LOWER({$expression})";
    }

    private static function registerSqliteFunctions(PDO $pdo): void {
        $lower = static fn(mixed $value): ?string => $value === null ? null : mb_strtolower((string)$value);
        $deterministic = defined('Pdo\Sqlite::DETERMINISTIC') ? constant('Pdo\Sqlite::DETERMINISTIC') : constant('PDO::SQLITE_DETERMINISTIC');
        // Pdo\Sqlite (PHP 8.4+) has createFunction(); a plain PDO on SQLite (new PDO('sqlite:…'), or a PDO subclass)
        // only has sqliteCreateFunction(), which PHP 8.5 deprecates without a replacement for that object — ignore just
        // that deprecation for this one call.
        if (method_exists($pdo, 'createFunction')) {
            $pdo->createFunction('unicode_lower', $lower, 1, $deterministic);
            return;
        }
        set_error_handler(static fn(): bool => true, E_DEPRECATED);
        try {
            $pdo->sqliteCreateFunction('unicode_lower', $lower, 1, $deterministic);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Connect with another installation's config.php (a trusted release's cli/update.php run with --installed):
     * the next get() opens that shop's database.
     */
    public static function useConfig(string $configPath): void {
        self::$configPath = $configPath;
        self::$pdo = null;
    }

    /**
     * R50: a restore onto a new MySQL/MariaDB server (disaster recovery) could not even connect: db_name did not exist
     * ("Unknown database"). Creates it empty for cli/restore.php to import into (the restore recreates it with the
     * backup's character set). False when it exists or the driver is SQLite.
     */
    public static function createMissingMysqlDatabase(): bool {
        $cfg = require self::$configPath ?? AppConfig::path(dirname(__DIR__));
        if (strtolower(trim((string)($cfg['db_driver'] ?? ''))) !== 'mysql') return false;
        $name = (string)($cfg['db_name'] ?? '');
        if (preg_match('/\A[A-Za-z0-9_$]{1,64}\z/', $name) !== 1) throw new RuntimeException('db_name is not a plain MySQL database name');
        $server = new PDO(sprintf('mysql:host=%s;port=%d;charset=%s', $cfg['db_host'], $cfg['db_port'], $cfg['db_charset']),
            $cfg['db_user'], $cfg['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $exists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $exists->execute([$name]);
        if ((int)$exists->fetchColumn() > 0) return false;
        $server->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        self::$pdo = null;
        return true;
    }

    /** Whether $e is MySQL's "Unknown database" (1049) on connect. */
    public static function isUnknownDatabase(\Throwable $e): bool {
        return $e instanceof PDOException && ((int)$e->getCode() === 1049 || str_contains($e->getMessage(), '[1049]'));
    }

    /** MySQL/MariaDB rolled the transaction back as a deadlock victim (1213, SQLSTATE 40001): it may simply run again. */
    public static function deadlocked(\Throwable $e): bool {
        return $e instanceof PDOException && self::isMysql() && ((string)$e->getCode() === '40001' || (int)($e->errorInfo[1] ?? 0) === 1213);
    }

    /**
     * R66 (review round 26, M5): between the batches of a long SQLite writer (feed sync, CSV import, bulk stock). Writers
     * waiting for the lock sleep in SQLite's busy handler (up to 100 ms between tries), so a writer that begins its next
     * batch right after the commit keeps the lock: with a 30 000-item feed 3 of 10 other writes gave up after busy_timeout.
     * A pause longer than that sleep lets them in. Not inside a caller's transaction (it keeps the lock anyway), not on MySQL.
     */
    public static function yieldWriteLock(): void {
        if (self::driver() !== 'sqlite' || self::transactionOpen()) return;
        // R68 (review round 27, low): the pause only when a writer waits (one took the lock in a short gap), else at least
        // every WRITE_YIELD_SLICE seconds for a writer in a long busy-handler sleep (≤ 100 ms), so none waits longer than
        // about a second. Was: 120 ms after every batch, waited or not (a 30 000-item feed took 52 s instead of 31 s).
        $now = microtime(true);
        if (self::$lastWriteYield === 0.0) self::$lastWriteYield = $now;
        if ($now - self::$lastWriteYield < self::WRITE_YIELD_SLICE && !self::writerWaiting()) return;
        usleep(120_000);
        self::$lastWriteYield = microtime(true);
    }

    /** R68: seconds a long SQLite writer may go between full pauses (yieldWriteLock()). */
    public const WRITE_YIELD_SLICE = 0.5;
    private static float $lastWriteYield = 0.0;

    /** R68: after a few milliseconds outside a transaction another connection holds the write lock: a writer was waiting. */
    private static function writerWaiting(): bool {
        usleep(5_000);
        $db = self::get();
        $timeout = (int)$db->query('PRAGMA busy_timeout')->fetchColumn();
        $db->exec('PRAGMA busy_timeout = 0');
        try {
            if ($db->exec('BEGIN IMMEDIATE') === false) return true;
            $db->exec('ROLLBACK');
            return false;
        } catch (PDOException $e) {
            // SQLITE_BUSY (5) / SQLITE_LOCKED (6): another connection writes now.
            if (in_array((int)($e->errorInfo[1] ?? 0), [5, 6], true)) return true;
            throw $e;
        } finally {
            $db->exec('PRAGMA busy_timeout = ' . $timeout);
        }
    }

    /**
     * $fn() in its own transaction, run again (up to three times) when MySQL picked it as a deadlock victim: the server
     * rolled the whole transaction back, so a savepoint is gone and only the whole transaction can run again. Inside a
     * caller's transaction it runs once in a savepoint (the caller owns the retry). $fn may roll back itself (nothing is
     * committed then).
     * R65 (review round 25, M2): shared by the stock paths outside checkout (shipments, returns, feeds, imports, expiry).
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function retryDeadlocks(callable $fn, ?PDO $db = null): mixed {
        $db ??= self::get();
        if (self::transactionOpen($db)) {
            // In a caller's transaction a failure undoes $fn's writes only (a savepoint); a deadlock took the whole
            // transaction with the savepoint (1305), so it goes to the caller as it is.
            $savepoint = 'retry_deadlocks_' . (++self::$retryDepth);
            $db->exec('SAVEPOINT ' . $savepoint);
            try {
                $result = $fn();
                if (self::transactionOpen($db)) $db->exec('RELEASE SAVEPOINT ' . $savepoint);
                return $result;
            } catch (\Throwable $e) {
                if (!self::deadlocked($e) && self::transactionOpen($db)) {
                    $db->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $db->exec('RELEASE SAVEPOINT ' . $savepoint);
                }
                throw $e;
            } finally {
                self::$retryDepth--;
            }
        }
        for ($attempt = 1; ; $attempt++) {
            $db->beginTransaction();
            try {
                $result = $fn();
                if ($db->inTransaction()) $db->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                if ($attempt >= 3 || !self::deadlocked($e)) throw $e;
                usleep(random_int(5_000, 40_000) * $attempt);
            }
        }
    }

    /** Initialize with an existing PDO (for testing) */
    public static function init(PDO $pdo, string $driver = 'sqlite'): void {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $pdo->exec("SET SESSION time_zone='+00:00'");
        else self::registerSqliteFunctions($pdo);
        self::$pdo = $pdo;
        self::$driver = $driver;
        self::forgetSchema($pdo);
    }

    /** Whether this request already opened the shared connection (get() would otherwise connect). */
    public static function connected(): bool {
        return self::$pdo !== null;
    }

    /** Reset connection (for testing) */
    public static function reset(): void {
        self::$pdo = null;
        self::$driver = '';
        self::$schemaCache = null;
    }

    /** Drops the shared connection if it holds the SQLite file $sqlitePath (restore/rollback replaces that file). */
    public static function releaseSqliteFile(string $sqlitePath): bool {
        if (!self::$pdo || !SqliteMaintenance::sameFile(self::$pdo, $sqlitePath)) return false;
        self::reset();
        return true;
    }

    public static function resetQueryCount(): void {
        if (self::$pdo instanceof QueryCountingPDO) self::$pdo->resetQueryCount();
    }

    public static function queryCount(): ?int {
        return self::$pdo instanceof QueryCountingPDO ? self::$pdo->queryCount() : null;
    }

    public static function driver(): string {
        if (!self::$driver && !self::$pdo) self::get();
        return self::$driver;
    }

    public static function isSqlite(): bool { return self::driver() === 'sqlite'; }
    public static function isMysql(): bool  { return self::driver() === 'mysql'; }

    /**
     * Prepare and execute a statement whose rows stream from the server, so a large export never holds the whole
     * result in PHP memory (SQLite always steps row by row). MySQL native prepares ignore the buffered-query option
     * on prepare() and read the connection's setting at execute(): it is switched off for this execute only and
     * restored at once, so every other query stays buffered. Read the statement to the end (or closeCursor())
     * before running another query on the connection.
     */
    public static function executeUnbuffered(string $sql, array $params = []): PDOStatement {
        $pdo = self::get();
        if (!self::isMysql()) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        }
        $attribute = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        $buffered = $pdo->getAttribute($attribute);
        $pdo->setAttribute($attribute, false);
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } finally {
            $pdo->setAttribute($attribute, $buffered);
        }
    }

    /**
     * Runs "$statement WHERE <key> IN (next batch of keys) AND (<where>)" until no row matches <where>: a retention
     * purge of millions of rows becomes many short statements (each its own commit outside a transaction) instead
     * of one that holds the SQLite write lock for half a minute while checkouts give up after busy_timeout.
     * $statement is "DELETE FROM t" or "UPDATE t SET ..." (its own named parameters in $statementParams); every
     * placeholder appears once per statement (MySQL native prepares). Returns the rows written.
     */
    public static function writeInBatches(string $table, string $statement, string $where, array $params = [],
        array $statementParams = [], string $key = 'id', int $batch = 1000, ?PDO $db = null): int {
        $db ??= self::get();
        $batch = max(1, $batch);
        $total = 0;
        do {
            $select = $db->prepare("SELECT {$key} FROM {$table} WHERE {$where} ORDER BY {$key} LIMIT {$batch}");
            $select->execute($params);
            $keys = $select->fetchAll(PDO::FETCH_COLUMN);
            $select->closeCursor(); // an open read keeps a stale WAL snapshot: the write would fail once another request committed
            if (!$keys) break;
            $keyParams = [];
            foreach (array_values($keys) as $i => $value) $keyParams[":batch_key{$i}"] = $value;
            $write = $db->prepare("{$statement} WHERE {$key} IN (" . implode(', ', array_keys($keyParams)) . ") AND ({$where})");
            $write->execute($statementParams + $params + $keyParams);
            $written = $write->rowCount();
            $total += $written;
        } while (count($keys) === $batch && $written > 0);
        return $total;
    }

    /**
     * Literal text for a `LIKE ... ESCAPE '!'` pattern: user-typed % and _ stay characters on
     * SQLite and MySQL alike ("!" avoids MySQL's backslash string-literal rules).
     */
    public static function likeLiteral(string $value): string {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /** Persisted machine timestamps are UTC; PHP's display timezone is unchanged. */
    public static function now(): string {
        return self::isSqlite() ? "datetime('now')" : 'NOW()';
    }

    /**
     * INSERT prefix that silently skips duplicate-key rows.
     * SQLite: INSERT OR IGNORE / MySQL: INSERT IGNORE.
     * MySQL caveat: INSERT IGNORE downgrades some non-dup errors to warnings —
     * only use where the insert is a pure "create if missing" on a unique key.
     */
    public static function insertIgnore(): string {
        return self::isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    }

    /**
     * Driver-aware upsert clause appended after INSERT ... VALUES (...).
     * SQLite emits ON CONFLICT(<target>) DO UPDATE SET <updatesSqlite>
     * (use excluded.col to reference the rejected row); MySQL emits
     * ON DUPLICATE KEY UPDATE <updatesMysql> (use VALUES(col)).
     * MySQL ignores the conflict target — it matches on ANY unique key,
     * so the table must have exactly one relevant unique constraint.
     */
    public static function upsertClause(string $conflictTarget, string $updatesSqlite, ?string $updatesMysql = null): string {
        return self::isSqlite()
            ? "ON CONFLICT({$conflictTarget}) DO UPDATE SET {$updatesSqlite}"
            : 'ON DUPLICATE KEY UPDATE ' . ($updatesMysql ?? $updatesSqlite);
    }

    /**
     * Driver-aware "<field> + <seconds> seconds" datetime expression.
     * $seconds may be a column name or a numeric SQL expression.
     */
    public static function dateAddSeconds(string $field, string $seconds): string {
        return self::isSqlite()
            ? "datetime({$field}, '+' || {$seconds} || ' seconds')"
            : "DATE_ADD({$field}, INTERVAL {$seconds} SECOND)";
    }

    /**
     * Column names of $table (empty when the table does not exist), always read from the schema.
     * Errors other than "missing table" (connection loss, privileges) propagate.
     *
     * @return list<string>
     */
    public static function tableColumns(string $table, ?PDO $db = null): array {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table)) throw new InvalidArgumentException('Invalid table name');
        $db ??= self::get();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $columns = array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        } else {
            $stmt = $db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
            $stmt->execute([$table]);
            $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        $columns = array_values(array_map('strval', $columns));
        if ($columns !== []) {
            self::$schemaCache ??= new WeakMap();
            $tables = self::$schemaCache[$db] ?? [];
            $tables[$table] = $columns;
            self::$schemaCache[$db] = $tables;
        }
        return $columns;
    }

    /**
     * Probes for optional code paths, so a schema whose migrations are not applied yet degrades
     * instead of failing. A hit is cached per connection; a miss is probed again next time (a
     * migration may have added it meanwhile). Migrator::apply() and forgetSchema() drop the cache.
     */
    public static function tableExists(string $table, ?PDO $db = null): bool {
        $db ??= self::get();
        if (isset(self::$schemaCache[$db][$table])) return true;
        return self::tableColumns($table, $db) !== [];
    }

    public static function hasColumn(string $table, string $column, ?PDO $db = null): bool {
        $db ??= self::get();
        if (in_array($column, self::$schemaCache[$db][$table] ?? [], true)) return true;
        return in_array($column, self::tableColumns($table, $db), true);
    }

    /** @var WeakMap<PDO, array<string, true>>|null indexes found by forceIndex(), per connection */
    private static ?WeakMap $indexCache = null;

    /**
     * R50 (review round 20, low): " FORCE INDEX ($index)" to put after "FROM $table [alias]" on MySQL/MariaDB when the
     * index exists, else ''. At 500 000 orders MySQL took a store-wide index for a list ordered by created_at and sorted
     * every order of the store. SQLite picks the right one by itself. A hit is cached per connection.
     */
    public static function forceIndex(string $table, string $index, ?PDO $db = null): string {
        $db ??= self::get();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') return '';
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $index)) throw new InvalidArgumentException('Invalid index name');
        if (!isset(self::$indexCache[$db][$table . '.' . $index])) {
            $stmt = $db->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
            $stmt->execute([$table, $index]);
            if ($stmt->fetchColumn() === false) return '';
            self::$indexCache ??= new WeakMap();
            self::$indexCache[$db] = (self::$indexCache[$db] ?? []) + [$table . '.' . $index => true];
        }
        return " FORCE INDEX ({$index})";
    }

    /**
     * R50: whether every listed column (table => columns) compares case-insensitively with "=": MySQL/MariaDB columns in
     * a *_ci collation. False on SQLite (its = is case-sensitive) and when a column is missing or _bin/_cs.
     * @param array<string, list<string>> $columns
     */
    public static function caseInsensitiveColumns(array $columns, ?PDO $db = null): bool {
        $db ??= self::get();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' || $columns === []) return false;
        $found = 0;
        $stmt = $db->prepare('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        foreach ($columns as $table => $names) {
            foreach ($names as $name) {
                $stmt->execute([$table, $name]);
                $collation = $stmt->fetchColumn();
                if (!is_string($collation) || !str_ends_with(strtolower($collation), '_ci')) return false;
                $found++;
            }
        }
        return $found > 0;
    }

    /**
     * The connection can write: a no-op UPDATE still fails on a read-only SQLite database, a read_only
     * MySQL server and a user without write grants (SELECT 1 succeeds on all of them).
     * SQLite: a database another connection is writing (backup, import, GDPR gc) is busy, not read-only —
     * the probe does not wait for that writer (SQLITE_READONLY is reported before any lock is taken).
     */
    public static function writable(?PDO $db = null): bool {
        $db ??= self::get();
        $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $timeout = $sqlite ? (int)$db->query('PRAGMA busy_timeout')->fetchColumn() : 0;
        if ($sqlite) $db->exec('PRAGMA busy_timeout = 0');
        try {
            return $db->exec('UPDATE orders SET id = id WHERE 1 = 0') !== false;
        } catch (Throwable $e) {
            // SQLITE_BUSY (5) / SQLITE_LOCKED (6): another connection holds the write lock.
            return $sqlite && $e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [5, 6], true);
        } finally {
            if ($sqlite) $db->exec('PRAGMA busy_timeout = ' . $timeout);
        }
    }

    /**
     * Whether a transaction is open on $db, also one opened with exec('BEGIN'): PDO does not track that
     * on SQLite before PHP 8.4 (inTransaction() is false). pdo_mysql's inTransaction() reads the server's
     * in-transaction status flag, so it already sees a raw BEGIN on MySQL and MariaDB (@@in_transaction is
     * MariaDB-only). SQLite refuses BEGIN only while a transaction is open.
     * @phpstan-impure
     */
    public static function transactionOpen(?PDO $db = null): bool {
        $db ??= self::get();
        if ($db->inTransaction()) return true;
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' || PHP_VERSION_ID >= 80400) return false;
        $mode = $db->getAttribute(PDO::ATTR_ERRMODE);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            $began = $db->exec('BEGIN') !== false;
        } finally {
            $db->setAttribute(PDO::ATTR_ERRMODE, $mode);
        }
        if ($began) $db->exec('ROLLBACK');
        return !$began;
    }

    /** Roll back the open transaction, also one PDO does not track (see transactionOpen()). */
    public static function rollBackOpen(?PDO $db = null): bool {
        $db ??= self::get();
        return $db->inTransaction() ? $db->rollBack() : $db->exec('ROLLBACK') !== false;
    }

    /** Forget cached table probes (after DDL), for one connection or all of them. */
    public static function forgetSchema(?PDO $db = null): void {
        if ($db === null) {
            self::$schemaCache = null;
            self::$indexCache = null;
        } else {
            if (self::$schemaCache !== null) unset(self::$schemaCache[$db]);
            if (self::$indexCache !== null) unset(self::$indexCache[$db]);
        }
    }

    /**
     * Refresh SQLite planner statistics after schema changes or bulk writes (cheap: only re-analyzes
     * what changed). No-op on MySQL/MariaDB; never fails the caller.
     */
    public static function optimize(?PDO $db = null): void {
        $db ??= self::get();
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') return;
        try {
            $db->exec('PRAGMA optimize');
        } catch (\Throwable $e) {
            Logger::phpLog('[Db] PRAGMA optimize failed: ' . $e->getMessage());
        }
    }
}

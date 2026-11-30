<?php

final class MysqlUpdateDatabaseBackup implements UpdateDatabaseBackup
{
    /** Exception code of a restoreBackupDump() failure after the live database was dropped: keep the rollback dump. */
    public const RESTORE_FAILED_AFTER_DROP = 4201;

    private string $host;
    private int $port;
    private string $database;
    private string $user;
    private string $password;
    private string $charset;
    private string $probeDatabase;
    private string $dumpBinary;
    private string $clientBinary;

    public function __construct(
        string $host,
        int $port,
        string $database,
        string $user,
        string $password,
        string $charset,
        string $probeDatabase,
        string $dumpBinary = 'mysqldump',
        string $clientBinary = 'mysql'
    ) {
        foreach ([$database, $probeDatabase] as $name) {
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
                throw new InvalidArgumentException('MySQL update database names may contain only letters, digits, and underscores');
            }
        }
        if ($database === $probeDatabase || !str_ends_with(strtolower($probeDatabase), '_update_probe')) {
            throw new InvalidArgumentException('MySQL update probe database must be different from the live database and end with _update_probe');
        }
        if ($host === '' || $user === '' || $port < 1 || $port > 65535 || str_contains($host, ';')
            || str_contains($password, "\0")
            || preg_match('/[\x00-\x1F\x7F]/', $host . $user . $dumpBinary . $clientBinary)) {
            throw new InvalidArgumentException('Invalid MySQL update backup connection or binary configuration');
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $charset)) {
            throw new InvalidArgumentException('Invalid MySQL character set');
        }
        if ($dumpBinary === '' || $clientBinary === '') {
            throw new InvalidArgumentException('MySQL dump and client binaries must be configured');
        }

        $this->host = $host;
        $this->port = $port;
        $this->database = $database;
        $this->user = $user;
        $this->password = $password;
        $this->charset = $charset;
        $this->probeDatabase = $probeDatabase;
        $this->dumpBinary = $dumpBinary;
        $this->clientBinary = $clientBinary;
    }

    public function database(): string
    {
        return $this->database;
    }

    public function probe(string $workingDirectory): array
    {
        return $this->create($workingDirectory);
    }

    public function create(string $snapshotDirectory): array
    {
        if (!is_dir($snapshotDirectory) || is_link($snapshotDirectory)) {
            throw new RuntimeException('MySQL update snapshot directory is unavailable');
        }

        $server = $this->serverConnection();
        $this->assertSchemaExists($server, $this->database);
        $schema = $this->schemaSettings($server, $this->database);
        $this->assertTransactionalTables($server, $this->database);

        $dumpPath = $snapshotDirectory . DIRECTORY_SEPARATOR . 'database.sql';
        if (file_exists($dumpPath)) {
            throw new RuntimeException('MySQL update dump path already exists');
        }
        // The dump is a --single-transaction snapshot of one instant while the live data keeps
        // moving (worker heartbeats, orders): live row counts or CHECKSUM TABLE read afterwards
        // describe a different instant. The data expectation is therefore derived from the dump
        // itself (rows per table); only the schema, which writers do not change, is read from the
        // live database — before and after the dump, which proves no DDL ran in between.
        $schemaBefore = $this->schemaInventory($server, $this->database);
        $this->assertDumpClientFits();
        $this->dump($dumpPath);
        if (!is_file($dumpPath) || filesize($dumpPath) === 0) {
            throw new RuntimeException('MySQL update dump was not created');
        }
        @chmod($dumpPath, 0600);

        $expected = $this->schemaInventory($server, $this->database);
        if (!hash_equals(hash('sha256', json_encode($schemaBefore, JSON_THROW_ON_ERROR)), hash('sha256', json_encode($expected, JSON_THROW_ON_ERROR)))) {
            throw new RuntimeException('MySQL schema changed while the update dump was taken; retry when no migration or DDL is running');
        }
        $expected['row_counts'] = $this->expectedRowCounts($expected, self::countDumpRows($dumpPath));
        // The probe's content checksums describe the very bytes snapshotted; a rollback must reproduce them.
        $inventory = $this->verifyDisposableRestore($dumpPath, $schema, $expected);
        $hash = hash_file('sha256', $dumpPath);
        if (!is_string($hash)) {
            throw new RuntimeException('Cannot checksum MySQL update dump');
        }

        return [
            'driver' => 'mysql',
            'database' => $this->database,
            'sha256' => $hash,
            'size_bytes' => filesize($dumpPath),
            'character_set' => $schema['character_set'],
            'collation' => $schema['collation'],
            'inventory' => $inventory,
            'verified_restore' => true,
            'verified_at' => gmdate('c'),
        ];
    }

    /**
     * Consistent single-transaction dump of the live database to $dumpPath (scheduled backups).
     * Unlike create() it does not need the disposable probe schema.
     */
    public function dumpTo(string $dumpPath): array
    {
        if (file_exists($dumpPath)) {
            throw new RuntimeException('MySQL backup dump path already exists');
        }
        $server = $this->serverConnection();
        $this->assertSchemaExists($server, $this->database);
        $schema = $this->schemaSettings($server, $this->database);
        $this->assertTransactionalTables($server, $this->database);
        $this->assertDumpClientFits();
        $this->dump($dumpPath);
        if (!is_file($dumpPath) || filesize($dumpPath) === 0) {
            throw new RuntimeException('MySQL backup dump was not created');
        }
        @chmod($dumpPath, 0600);
        return ['database' => $this->database] + $schema;
    }

    /**
     * R64: a staging copy of the live database in a second database on the same server (cli/staging-clone.php): a
     * single-transaction dump of live, imported into $database with live's character set. An existing $database is
     * replaced only with $replace (a refresh of the same staging); it is never the live database.
     */
    public function copyInto(string $database, string $workingDirectory, bool $replace, ?callable $mayReplace = null): void
    {
        // R66 (review 26, medium 7): $mayReplace(server, database) throws unless the database is the staging copy's own.
        if ($replace && $mayReplace === null) throw new InvalidArgumentException('Replacing a MySQL database needs the check that it is the staging copy');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) || strcasecmp($database, $this->database) === 0 || strcasecmp($database, $this->probeDatabase) === 0) {
            throw new InvalidArgumentException('The staging database must be a plain name other than the live database');
        }
        $dumpPath = $workingDirectory . DIRECTORY_SEPARATOR . 'staging-clone-' . bin2hex(random_bytes(6)) . '.sql';
        try {
            $schema = $this->dumpTo($dumpPath);
            $server = $this->serverConnection();
            if ($this->schemaExists($server, $database)) {
                if (!$replace) throw new RuntimeException("MySQL database {$database} already exists (refresh an existing staging with --refresh)");
                $mayReplace($server, $database);
                $server->exec('DROP DATABASE ' . $this->quoteIdentifier($database));
            }
            $this->createSchema($server, $database, $schema);
            $server = null;
            $this->import($dumpPath, $database);
        } finally {
            @unlink($dumpPath);
        }
    }

    /**
     * Update rollback: replaces the live database with the verified snapshot dump. Like
     * restoreBackupDump() it is refused while any other session uses the live database (web
     * traffic, workers, cron — only $ignoredSessionIds, the caller's own, are allowed), and it first
     * dumps live into the snapshot directory (pre-rollback-*.sql). That copy is re-imported and
     * verified if replacing live fails, and is kept afterwards: it holds every write the rollback discards.
     */
    public function restore(string $snapshotDirectory, array $metadata, array $ignoredSessionIds = []): void
    {
        if (($metadata['driver'] ?? null) !== 'mysql' || ($metadata['database'] ?? null) !== $this->database
            || empty($metadata['verified_restore']) || !is_array($metadata['inventory'] ?? null)) {
            throw new RuntimeException('MySQL rollback metadata is invalid or belongs to another database');
        }
        $dumpPath = $snapshotDirectory . DIRECTORY_SEPARATOR . 'database.sql';
        $expectedHash = (string)($metadata['sha256'] ?? '');
        if (!is_file($dumpPath) || !preg_match('/^[0-9a-f]{64}$/', $expectedHash)
            || !hash_equals($expectedHash, (string)hash_file('sha256', $dumpPath))) {
            throw new RuntimeException('MySQL rollback dump failed integrity verification');
        }
        $schema = [
            'character_set' => (string)($metadata['character_set'] ?? ''),
            'collation' => (string)($metadata['collation'] ?? ''),
        ];
        $this->validateSchemaSettings($schema);

        // Re-prove that the stored dump is confined to one database and can be restored before touching live.
        self::countDumpRows($dumpPath);
        $this->verifyDisposableRestore($dumpPath, $schema, $metadata['inventory']);

        $server = $this->serverConnection();
        $this->assertSchemaExists($server, $this->database);
        $this->assertNoOtherSessions($server, $ignoredSessionIds, 'roll back');

        $safetyPath = $snapshotDirectory . DIRECTORY_SEPARATOR . 'pre-rollback-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.sql';
        $this->dump($safetyPath);
        if (!is_file($safetyPath) || filesize($safetyPath) === 0) {
            throw new RuntimeException('MySQL pre-rollback safety dump was not created; the live database was not touched');
        }
        @chmod($safetyPath, 0600);
        $safetyRows = self::countDumpRows($safetyPath);
        // The dump took time: a writer that connected meanwhile would lose its writes to the drop.
        $this->assertNoOtherSessions($server, $ignoredSessionIds, 'roll back');

        $this->replaceLive($server, $dumpPath, $schema, $metadata['inventory'], 'rollback', $safetyPath, $safetyRows);
    }

    private function assertNoOtherSessions(PDO $server, array $ignoredSessionIds, string $action): void
    {
        $others = $this->otherSessions($server, $this->database, $ignoredSessionIds);
        if ($others > 0) {
            throw new RuntimeException("Refusing to {$action} the live MySQL database: {$others} other session(s) are connected to it; "
                . 'stop web traffic (maintenance page), workers and cron first');
        }
    }

    /**
     * Verified restore of a scheduled backup dump (cli/restore.php). The dump is imported into the
     * disposable $scratchDatabase first, which must hold exactly the rows the dump carries; only
     * then is the live database replaced and proven identical to the scratch copy. MySQL cannot
     * rename a database and RENAME TABLE cannot move triggers, views, routines or events across
     * schemas, so live is replaced by drop + import rather than swapped. If that import or its
     * verification fails, $rollbackDumpPath (a dump of live taken just before) is imported back and
     * proven to hold the live schema and exactly the rows that dump carries. Any failure after live
     * was dropped throws with code RESTORE_FAILED_AFTER_DROP: the caller must keep $rollbackDumpPath.
     * Both dumps must be confined to one database (see countDumpRows()). Every writer must be stopped by the caller; sessions the server shows on the live database
     * are refused, except the caller's own $ignoredSessionIds (without the PROCESS privilege only
     * this user's own sessions are visible).
     */
    public function restoreBackupDump(string $dumpPath, string $scratchDatabase, string $rollbackDumpPath, ?array $schema = null, array $ignoredSessionIds = [],
        string $scratchMarkerPath = ''): array
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $scratchDatabase) || $scratchDatabase === $this->database
            || $scratchDatabase === $this->probeDatabase || !str_ends_with(strtolower($scratchDatabase), '_restore_scratch')) {
            throw new InvalidArgumentException('MySQL restore scratch database must be a separate database whose name ends with _restore_scratch');
        }
        foreach ([$dumpPath, $rollbackDumpPath] as $path) {
            if (!is_file($path) || is_link($path) || filesize($path) === 0) {
                throw new RuntimeException('MySQL restore dump is missing or empty');
            }
        }
        $server = $this->serverConnection();
        $this->assertSchemaExists($server, $this->database);
        $schema ??= $this->schemaSettings($server, $this->database);
        $this->validateSchemaSettings($schema);
        $dumpRows = self::countDumpRows($dumpPath);
        $rollbackRows = self::countDumpRows($rollbackDumpPath);
        // R60 (review round 25, low): a restore killed before it dropped its scratch database left it, and every later
        // restore refused to run. $scratchMarkerPath is written before the scratch is created and removed once it is
        // dropped: a scratch with its marker is one this code left behind and is dropped; any other still refuses.
        if ($this->schemaExists($server, $scratchDatabase)) {
            if ($scratchMarkerPath === '' || !is_file($scratchMarkerPath) || is_link($scratchMarkerPath)
                || trim((string)@file_get_contents($scratchMarkerPath)) !== $scratchDatabase) {
                throw new RuntimeException("Refusing to overwrite existing MySQL scratch database {$scratchDatabase}; drop it once you have checked it holds nothing you need");
            }
            $server->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdentifier($scratchDatabase));
        }
        if ($scratchMarkerPath !== '' && (is_link($scratchMarkerPath) || @file_put_contents($scratchMarkerPath, $scratchDatabase . "\n", LOCK_EX) === false)) {
            throw new RuntimeException("Cannot write the MySQL scratch marker {$scratchMarkerPath}");
        }
        if ($scratchMarkerPath !== '') @chmod($scratchMarkerPath, 0600);

        $created = false;
        try {
            // 1. Scratch restore: the dump imports cleanly and every table holds exactly its dumped rows.
            $this->createSchema($server, $scratchDatabase, $schema);
            $created = true;
            $this->import($dumpPath, $scratchDatabase);
            $scratch = $this->inventory($server, $scratchDatabase);
            if ($scratch['row_counts'] !== $this->expectedRowCounts($scratch, $dumpRows)) {
                throw new RuntimeException('MySQL scratch restore row counts do not match the rows in the backup dump');
            }

            // 2. No other session may still use the live database.
            $this->assertNoOtherSessions($server, $ignoredSessionIds, 'replace');

            // 3. Replace live and prove it equals the verified scratch copy, else re-import the previous database.
            $this->replaceLive($server, $dumpPath, $schema, $scratch, 'restore', $rollbackDumpPath, $rollbackRows);

            $migrations = null;
            if (array_key_exists('schema_migrations', $scratch['row_counts'])) {
                $migrations = array_map('strval', $server->query('SELECT name FROM ' . $this->quoteIdentifier($this->database) . '.'
                    . $this->quoteIdentifier('schema_migrations'))->fetchAll(PDO::FETCH_COLUMN));
            }
            return [
                'database' => $this->database,
                'tables' => count($scratch['row_counts']),
                'rows' => array_sum($scratch['row_counts']),
                'row_counts' => $scratch['row_counts'],
                'migrations' => $migrations,
            ];
        } finally {
            if ($created) {
                $server->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdentifier($scratchDatabase));
            }
            // Kept when the scratch may be there (its creation failed, or the drop threw): the next restore drops it.
            if ($scratchMarkerPath !== '' && $created) @unlink($scratchMarkerPath);
        }
    }

    /**
     * Drops the live database, imports $dumpPath and proves live matches $expectedInventory. On any
     * failure $rollbackDumpPath (a dump of live taken just before, holding $rollbackRows) is imported
     * back and proven to hold the previous schema and exactly those rows. Every failure after the drop
     * throws RESTORE_FAILED_AFTER_DROP: the caller must keep $rollbackDumpPath.
     */
    private function replaceLive(PDO $server, string $dumpPath, array $schema, array $expectedInventory, string $operation,
        string $rollbackDumpPath, array $rollbackRows): void
    {
        $previousSchema = $this->schemaInventory($server, $this->database);
        $previousCharset = $this->schemaSettings($server, $this->database);
        $server->exec('DROP DATABASE ' . $this->quoteIdentifier($this->database));
        try {
            $this->createSchema($server, $this->database, $schema);
            $this->import($dumpPath, $this->database);
            $live = $this->inventory($server, $this->database);
            $this->assertMatchingInventory($expectedInventory, $live, 'live ' . $operation);
        } catch (Throwable $restoreError) {
            try {
                $server->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdentifier($this->database));
                $this->createSchema($server, $this->database, $previousCharset);
                $this->import($rollbackDumpPath, $this->database);
                // The re-imported database must be the previous one: same schema, exactly the dumped rows.
                $reimported = $this->inventory($server, $this->database);
                $this->assertMatchingInventory($previousSchema, array_intersect_key($reimported, $previousSchema), 'rollback re-import schema');
                if ($reimported['row_counts'] !== $this->expectedRowCounts($reimported, $rollbackRows)) {
                    throw new RuntimeException("MySQL rollback re-import row counts do not match the rows in the pre-{$operation} dump");
                }
            } catch (Throwable $rollbackError) {
                throw new RuntimeException("MySQL {$operation} failed (" . $restoreError->getMessage() . ') and re-importing the previous database also failed ('
                    . $rollbackError->getMessage() . "); import {$rollbackDumpPath} manually", self::RESTORE_FAILED_AFTER_DROP, $restoreError);
            }
            throw new RuntimeException("MySQL {$operation} failed; the previous database was re-imported and verified (its pre-{$operation} copy is kept at {$rollbackDumpPath}): "
                . $restoreError->getMessage(),
                self::RESTORE_FAILED_AFTER_DROP, $restoreError);
        }
    }

    /**
     * Rows per table in a mysqldump/mariadb-dump file, counted from its INSERT statements (one value
     * tuple is one row). Strings, quoted identifiers and comments are skipped with the dump's quoting
     * and backslash escapes, and statements inside DELIMITER blocks (routine and trigger bodies) are
     * not data.
     *
     * The same scan proves the dump stays inside the database it is imported into: a top-level USE,
     * CONNECT, CREATE/ALTER/DROP DATABASE|SCHEMA, a mysql client command (SOURCE, SYSTEM, \u, \!, ...)
     * or any backslash outside a string is refused, so nothing is imported from such a dump.
     */
    public static function countDumpRows(string $dumpPath): array
    {
        $handle = @fopen($dumpPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Cannot read MySQL dump');
        }
        $counts = [];
        $delimiter = ';';
        $table = null;          // INSERT target while inside a data statement
        $statementStart = true; // the next significant character starts a statement
        $depth = 0;
        $quote = null;          // ', " or ` while inside a quoted string/identifier
        $escaped = false;
        $blockComment = false;
        $lineNumber = 0;
        try {
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                if ($statementStart && !$blockComment && $quote === null
                    && preg_match('/^DELIMITER\s+(\S+)/i', $line, $match) === 1) {
                    $delimiter = $match[1];
                    continue;
                }
                $length = strlen($line);
                for ($i = 0; $i < $length; $i++) {
                    $char = $line[$i];
                    if ($blockComment) {
                        if ($char === '*' && ($line[$i + 1] ?? '') === '/') {
                            $blockComment = false;
                            $i++;
                        }
                        continue;
                    }
                    if ($quote !== null) {
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($char === '\\' && $quote !== '`') {
                            $escaped = true;
                        } elseif ($char === $quote) {
                            $quote = null;
                        }
                        continue;
                    }
                    if ($char === '#' || ($char === '-' && ($line[$i + 1] ?? '') === '-' && ctype_space($line[$i + 2] ?? "\n"))) {
                        break; // comment to the end of the line
                    }
                    // /*! ... */ and MariaDB's /*M! ... */ are executed, not comments.
                    if ($char === '/' && ($line[$i + 1] ?? '') === '*' && ($line[$i + 2] ?? '') !== '!'
                        && !(($line[$i + 2] ?? '') === 'M' && ($line[$i + 3] ?? '') === '!')) {
                        $blockComment = true;
                        $i++;
                        continue;
                    }
                    if ($statementStart) {
                        if (ctype_space($char)) {
                            continue;
                        }
                        $rest = substr($line, $i);
                        if (preg_match('/^\/\*M!999999\\\\- enable the sandbox mode \*\/\s*$/', $rest) === 1) {
                            break; // mariadb-dump's first line: the mariadb client's sandbox mode (no client commands)
                        }
                        $statementStart = false;
                        if (preg_match('/^(?:\/\*M?!\d*\s*)?(?:USE|CONNECT|SOURCE|SYSTEM|(?:CREATE|ALTER|DROP)\s+(?:DATABASE|SCHEMA))\b/i', $rest) === 1) {
                            throw new RuntimeException("MySQL dump line {$lineNumber} switches or changes databases (USE / CREATE DATABASE / client command); "
                                . 'refusing to import a dump that is not confined to one database');
                        }
                        if ($delimiter === ';' && preg_match('/^INSERT INTO `((?:[^`]|``)+)`(?: \([^)]*\))? VALUES ?/', $rest, $match) === 1) {
                            $table = str_replace('``', '`', $match[1]);
                            $counts[$table] ??= 0;
                            $i += strlen($match[0]) - 1;
                            continue;
                        }
                    }
                    if ($char === '\\') {
                        throw new RuntimeException("MySQL dump line {$lineNumber} holds a backslash outside a string (mysql client command); refusing to import it");
                    }
                    if ($char === "'" || $char === '"' || $char === '`') {
                        $quote = $char;
                    } elseif ($table !== null && $char === '(') {
                        if ($depth === 0) {
                            $counts[$table]++;
                        }
                        $depth++;
                    } elseif ($table !== null && $char === ')') {
                        $depth--;
                    } elseif ($depth === 0 && $char === $delimiter[0] && substr_compare($line, $delimiter, $i, strlen($delimiter)) === 0) {
                        $table = null;
                        $statementStart = true;
                        $i += strlen($delimiter) - 1;
                    }
                }
            }
        } finally {
            fclose($handle);
        }
        if ($table !== null || $depth !== 0 || $quote !== null) {
            throw new RuntimeException('MySQL dump ends inside an INSERT statement or a quoted string (truncated dump)');
        }
        ksort($counts);
        return $counts;
    }

    /** Rows per base table the dump must restore: a table without INSERTs is empty; rows for an unknown table are an error. */
    private function expectedRowCounts(array $schemaInventory, array $dumpRows): array
    {
        $expected = [];
        foreach ($schemaInventory['tables'] as $table) {
            if (($table['TABLE_TYPE'] ?? null) === 'BASE TABLE') {
                $name = (string)$table['TABLE_NAME'];
                $expected[$name] = (int)($dumpRows[$name] ?? 0);
                unset($dumpRows[$name]);
            }
        }
        if ($dumpRows !== []) {
            throw new RuntimeException('MySQL dump holds rows for tables missing from the schema: ' . implode(', ', array_keys($dumpRows)));
        }
        ksort($expected);
        return $expected;
    }

    /**
     * Sessions using $database other than this one and the caller's own ($ignoredSessionIds).
     * Fails closed: if the process list cannot be read, the restore is refused.
     */
    private function otherSessions(PDO $server, string $database, array $ignoredSessionIds): int
    {
        try {
            $statement = $server->prepare('SELECT ID FROM information_schema.PROCESSLIST WHERE DB = ? AND ID <> CONNECTION_ID()');
            $statement->execute([$database]);
            $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            throw new RuntimeException('Refusing to replace the live MySQL database: cannot read the session list to prove no other session uses it ('
                . $e->getMessage() . ')', 0, $e);
        }
        $ignored = array_map('intval', $ignoredSessionIds);
        return count(array_filter($ids, static fn($id): bool => !in_array((int)$id, $ignored, true)));
    }

    /**
     * Imports the dump into the disposable probe database and returns the probe's full inventory;
     * every part $expectedInventory names (schema, row counts, checksums when known) must match.
     */
    private function verifyDisposableRestore(string $dumpPath, array $schema, array $expectedInventory): array
    {
        $server = $this->serverConnection();
        if ($this->schemaExists($server, $this->probeDatabase)) {
            // R28 (low): an update or rollback killed while it verified a dump leaves the probe behind; say what to do.
            throw new RuntimeException("Refusing to overwrite existing MySQL probe database {$this->probeDatabase}: an update or"
                . ' rollback killed while it verified a dump leaves it behind. It holds only a copy of a dump; once no update'
                . " runs, drop it (DROP DATABASE `{$this->probeDatabase}`) and run the command again");
        }

        $created = false;
        try {
            $this->createSchema($server, $this->probeDatabase, $schema);
            $created = true;
            $this->import($dumpPath, $this->probeDatabase);
            $actual = $this->inventory($server, $this->probeDatabase);
            $this->assertMatchingInventory($expectedInventory, array_intersect_key($actual, $expectedInventory), 'disposable restore');
            return $actual;
        } finally {
            if ($created) {
                try {
                    $server->exec('DROP DATABASE ' . $this->quoteIdentifier($this->probeDatabase));
                } catch (Throwable $e) {
                    throw new RuntimeException("Cannot remove MySQL update probe database {$this->probeDatabase}: " . $e->getMessage(), 0, $e);
                }
            }
        }
    }

    /** Why the configured dump client cannot back up this database (it cannot be run), or null. */
    public function dumpClientProblem(): ?string
    {
        try {
            $this->dumpClientVersion();
        } catch (Throwable $e) {
            return "The MySQL dump client {$this->dumpBinary} cannot be run: " . $e->getMessage();
        }
        return null;
    }

    /**
     * R17/R46: a warning when the dump client is MariaDB's (the Debian/Ubuntu default) and the server is MySQL. Its
     * dumps carry the values of generated columns, which MySQL refuses on restore (ERROR 3105); the shop's own dumps
     * are rewritten (dump()), but a dump taken outside the shop with that client is not.
     */
    public function dumpClientWarning(): ?string
    {
        $server = $this->serverConnection();
        return self::clientProblem($this->dumpClientVersion(), (string)$server->query('SELECT VERSION()')->fetchColumn(),
            self::generatedColumns($server, $this->database));
    }

    private ?string $dumpClientVersion = null;

    private function dumpClientVersion(): string
    {
        return $this->dumpClientVersion ??= $this->run([$this->dumpBinary, '--version']);
    }

    /** MariaDB's dump client against a MySQL server: it writes generated-column values MySQL refuses on restore. */
    public static function clientWritesGeneratedValues(string $clientVersion, string $serverVersion): bool
    {
        return stripos($serverVersion, 'mariadb') === false && stripos($clientVersion, 'mariadb') !== false;
    }

    /**
     * "table.column" of the generated (VIRTUAL or STORED) columns of $database. R18: MySQL 8 also marks every column
     * with an expression default (DEFAULT CURRENT_TIMESTAMP) DEFAULT_GENERATED in EXTRA: matching any "GENERATED"
     * listed 184 columns where the schema has 2.
     * @return list<string>
     */
    public static function generatedColumns(PDO $server, string $database): array
    {
        $generated = $server->prepare("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = :db AND (EXTRA LIKE '%VIRTUAL GENERATED%' OR EXTRA LIKE '%STORED GENERATED%')
            ORDER BY TABLE_NAME, COLUMN_NAME");
        $generated->execute([':db' => $database]);
        return array_values(array_map('strval', $generated->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param list<string> $generatedColumns "table.column" of the live schema */
    public static function clientProblem(string $clientVersion, string $serverVersion, array $generatedColumns): ?string
    {
        if ($generatedColumns === [] || !self::clientWritesGeneratedValues($clientVersion, $serverVersion)) return null;
        return 'The dump client is MariaDB\'s (' . trim(strtok($clientVersion, "\n")) . ') but the server is MySQL ' . $serverVersion
            . ': it writes the generated columns ' . implode(', ', $generatedColumns) . ' into the dump, which MySQL refuses on restore'
            . ' (ERROR 3105). The shop\'s update snapshots and backups write DEFAULT for them, but a dump you take yourself with this'
            . ' client cannot be restored. Install the MySQL client (mysqldump and mysql 8.x) and set update_mysql_dump_binary and'
            . ' update_mysql_client_binary in config.php to them (docs/AI_UPDATE_RUNBOOK.md).';
    }

    private function assertDumpClientFits(): void
    {
        $problem = $this->dumpClientProblem();
        if ($problem !== null) throw new RuntimeException($problem);
    }

    /**
     * Per table, the 0-based positions of its generated columns in a dumped row (SELECT * order: invisible columns are
     * not dumped). Only tables that have one.
     * @return array<string, list<int>>
     */
    public static function generatedPositions(PDO $server, string $database): array
    {
        $columns = $server->prepare("SELECT TABLE_NAME, EXTRA FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = :db AND EXTRA NOT LIKE '%INVISIBLE%' ORDER BY TABLE_NAME, ORDINAL_POSITION");
        $columns->execute([':db' => $database]);
        $positions = [];
        $next = [];
        foreach ($columns->fetchAll(PDO::FETCH_NUM) as [$table, $extra]) {
            $position = $next[$table] = ($next[$table] ?? -1) + 1;
            if (stripos((string)$extra, 'VIRTUAL GENERATED') !== false || stripos((string)$extra, 'STORED GENERATED') !== false) {
                $positions[(string)$table][] = $position;
            }
        }
        return $positions;
    }

    /**
     * R46 (#36): replaces the values of generated columns in the dump's INSERT rows with DEFAULT, which MySQL accepts
     * and recomputes (mariadb-dump writes the values, MySQL refuses them with ERROR 3105). Strings, comments and
     * DELIMITER blocks (routine and trigger bodies) are scanned like countDumpRows(). Returns the values replaced.
     * @param array<string, list<int>> $generated table => positions, see generatedPositions()
     */
    public static function defaultGeneratedValues(string $dumpPath, array $generated): int
    {
        $in = @fopen($dumpPath, 'rb');
        $tmpPath = $dumpPath . '.generated-' . bin2hex(random_bytes(4));
        $out = $in === false ? false : @fopen($tmpPath, 'xb');
        if ($in === false || $out === false) {
            if ($in !== false) fclose($in);
            throw new RuntimeException('Cannot rewrite the generated columns of the MySQL dump');
        }
        $delimiter = ';';
        $statementStart = true;
        $quote = null;
        $escaped = false;
        $blockComment = false;
        $positions = null; // generated positions (as keys) of the current INSERT's table
        $depth = 0;
        $index = 0;
        $skip = false;     // inside a generated value that is being replaced
        $replaced = 0;
        try {
            while (($line = fgets($in)) !== false) {
                if ($statementStart && !$blockComment && $quote === null && preg_match('/^DELIMITER\s+(\S+)/i', $line, $match) === 1) {
                    $delimiter = $match[1];
                    fwrite($out, $line);
                    continue;
                }
                $buffer = '';
                $length = strlen($line);
                for ($i = 0; $i < $length; $i++) {
                    $char = $line[$i];
                    if ($blockComment) {
                        $buffer .= $char;
                        if ($char === '*' && ($line[$i + 1] ?? '') === '/') {
                            $buffer .= '/';
                            $blockComment = false;
                            $i++;
                        }
                        continue;
                    }
                    if ($quote !== null) {
                        if (!$skip) $buffer .= $char;
                        if ($escaped) {
                            $escaped = false;
                        } elseif ($char === '\\' && $quote !== '`') {
                            $escaped = true;
                        } elseif ($char === $quote) {
                            $quote = null;
                        }
                        continue;
                    }
                    if ($char === '#' || ($char === '-' && ($line[$i + 1] ?? '') === '-' && ctype_space($line[$i + 2] ?? "\n"))) {
                        $buffer .= substr($line, $i);
                        break;
                    }
                    if ($char === '/' && ($line[$i + 1] ?? '') === '*' && ($line[$i + 2] ?? '') !== '!'
                        && !(($line[$i + 2] ?? '') === 'M' && ($line[$i + 3] ?? '') === '!')) {
                        $buffer .= '/*';
                        $blockComment = true;
                        $i++;
                        continue;
                    }
                    if ($statementStart) {
                        if (ctype_space($char)) {
                            $buffer .= $char;
                            continue;
                        }
                        $statementStart = false;
                        $positions = null;
                        if ($delimiter === ';' && preg_match('/^INSERT INTO `((?:[^`]|``)+)`(?: \([^)]*\))? VALUES ?/', substr($line, $i), $match) === 1) {
                            $table = str_replace('``', '`', $match[1]);
                            $positions = isset($generated[$table]) ? array_flip($generated[$table]) : null;
                            $depth = 0;
                            $buffer .= $match[0];
                            $i += strlen($match[0]) - 1;
                            continue;
                        }
                    }
                    if ($positions !== null && $depth === 1 && ($char === ',' || $char === ')')) {
                        $skip = false;
                        $buffer .= $char;
                        if ($char === ')') {
                            $depth = 0;
                        } elseif (isset($positions[++$index])) {
                            $buffer .= 'DEFAULT';
                            $skip = true;
                            $replaced++;
                        }
                        continue;
                    }
                    if ($positions !== null && $char === '(' && $depth === 0) {
                        $buffer .= $char;
                        $depth = 1;
                        $index = 0;
                        if (isset($positions[0])) {
                            $buffer .= 'DEFAULT';
                            $skip = true;
                            $replaced++;
                        }
                        continue;
                    }
                    if ($char === "'" || $char === '"' || $char === '`') {
                        $quote = $char;
                    } elseif ($positions !== null && $char === '(') {
                        $depth++;
                    } elseif ($positions !== null && $char === ')') {
                        $depth--;
                    } elseif ($depth === 0 && $char === $delimiter[0] && substr_compare($line, $delimiter, $i, strlen($delimiter)) === 0) {
                        $positions = null;
                        $statementStart = true;
                        $buffer .= $delimiter;
                        $i += strlen($delimiter) - 1;
                        continue;
                    }
                    if (!$skip) $buffer .= $char;
                }
                fwrite($out, $buffer);
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        if ($replaced === 0) {
            @unlink($tmpPath);
            return 0;
        }
        @chmod($tmpPath, 0600);
        if (!@rename($tmpPath, $dumpPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Cannot replace the MySQL dump with its generated columns rewritten');
        }
        return $replaced;
    }

    private function dump(string $dumpPath): void
    {
        $server = $this->serverConnection();
        $generated = self::clientWritesGeneratedValues($this->dumpClientVersion(), (string)$server->query('SELECT VERSION()')->fetchColumn())
            ? self::generatedPositions($server, $this->database)
            : [];
        $server = null;
        $this->withDefaultsFile(function (string $defaultsFile) use ($dumpPath): void {
            $this->run([
                $this->dumpBinary,
                '--defaults-extra-file=' . $defaultsFile,
                '--protocol=TCP',
                '--single-transaction',
                '--quick',
                '--routines',
                '--events',
                '--triggers',
                '--hex-blob',
                '--no-tablespaces',
                '--default-character-set=' . $this->charset,
                '--result-file=' . $dumpPath,
                $this->database,
            ]);
        });
        if ($generated !== []) self::defaultGeneratedValues($dumpPath, $generated);
    }

    private function import(string $dumpPath, string $database): void
    {
        $this->withDefaultsFile(function (string $defaultsFile) use ($dumpPath, $database): void {
            $this->run([
                $this->clientBinary,
                '--defaults-extra-file=' . $defaultsFile,
                '--protocol=TCP',
                '--default-character-set=' . $this->charset,
                '--database=' . $database,
            ], $dumpPath);
        });
    }

    private function run(array $command, ?string $stdinPath = null): string
    {
        $descriptors = [
            0 => $stdinPath === null ? ['pipe', 'r'] : ['file', $stdinPath, 'rb'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start MySQL backup command');
        }
        if ($stdinPath === null) {
            fclose($pipes[0]);
        }
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            $detail = trim((string)$stderr);
            if ($detail === '') {
                $detail = trim((string)$stdout);
            }
            throw new RuntimeException('MySQL backup command failed with exit code ' . $exitCode
                . ($detail !== '' ? ': ' . substr($detail, 0, 4000) : ''));
        }
        return (string)$stdout;
    }

    private function withDefaultsFile(callable $callback): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bb-update-mysql-');
        if ($path === false) {
            throw new RuntimeException('Cannot create temporary MySQL client configuration');
        }
        $content = "[client]\n"
            . 'host=' . $this->optionValue($this->host) . "\n"
            . 'port=' . $this->port . "\n"
            . 'user=' . $this->optionValue($this->user) . "\n"
            . 'password=' . $this->optionValue($this->password) . "\n";
        try {
            if (file_put_contents($path, $content, LOCK_EX) === false) {
                throw new RuntimeException('Cannot write temporary MySQL client configuration');
            }
            @chmod($path, 0600);
            $callback($path);
        } finally {
            @unlink($path);
        }
    }

    private function optionValue(string $value): string
    {
        return '"' . str_replace(
            ["\\", "\"", "\n", "\r", "\t"],
            ["\\\\", "\\\"", "\\n", "\\r", "\\t"],
            $value
        ) . '"';
    }

    private function serverConnection(): PDO
    {
        return new PDO(
            sprintf('mysql:host=%s;port=%d;charset=%s', $this->host, $this->port, $this->charset),
            $this->user,
            $this->password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    private function schemaSettings(PDO $server, string $database): array
    {
        $statement = $server->prepare(
            'SELECT DEFAULT_CHARACTER_SET_NAME AS character_set, DEFAULT_COLLATION_NAME AS collation '
            . 'FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
        );
        $statement->execute([$database]);
        $row = $statement->fetch();
        if (!is_array($row)) {
            throw new RuntimeException("MySQL database does not exist: {$database}");
        }
        $schema = [
            'character_set' => (string)$row['character_set'],
            'collation' => (string)$row['collation'],
        ];
        $this->validateSchemaSettings($schema);
        return $schema;
    }

    private function validateSchemaSettings(array $schema): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', (string)($schema['character_set'] ?? ''))
            || !preg_match('/^[A-Za-z0-9_]{1,64}$/', (string)($schema['collation'] ?? ''))) {
            throw new RuntimeException('MySQL database character set metadata is invalid');
        }
    }

    private function createSchema(PDO $server, string $database, array $schema): void
    {
        $this->validateSchemaSettings($schema);
        $server->exec('CREATE DATABASE ' . $this->quoteIdentifier($database)
            . ' CHARACTER SET ' . $schema['character_set'] . ' COLLATE ' . $schema['collation']);
    }

    private function assertTransactionalTables(PDO $server, string $database): void
    {
        $statement = $server->prepare(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'"
        );
        $statement->execute([$database]);
        $rows = $statement->fetchAll();
        if ($rows) {
            $names = array_map(static fn(array $row): string => (string)$row['TABLE_NAME'] . ' (' . (string)$row['ENGINE'] . ')', $rows);
            throw new RuntimeException('MySQL update snapshots require InnoDB tables for transactional consistency: ' . implode(', ', $names));
        }
    }

    private function schemaInventory(PDO $server, string $database): array
    {
        $queries = [
            'tables' => 'SELECT TABLE_NAME, TABLE_TYPE, COALESCE(ENGINE, \'\') AS ENGINE, TABLE_COLLATION, CREATE_OPTIONS FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            'columns' => 'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE, COLUMN_TYPE, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
            'indexes' => 'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
            'constraints' => 'SELECT TABLE_NAME, CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, CONSTRAINT_NAME',
            'key_columns' => 'SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, ORDINAL_POSITION, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
            'references' => 'SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? ORDER BY TABLE_NAME, CONSTRAINT_NAME',
            'views' => 'SELECT TABLE_NAME, VIEW_DEFINITION, CHECK_OPTION, IS_UPDATABLE, SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
            'triggers' => 'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_ORDER, ACTION_CONDITION, ACTION_STATEMENT, ACTION_ORIENTATION, ACTION_TIMING, SQL_MODE, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
            'routines' => 'SELECT ROUTINE_NAME, ROUTINE_TYPE, DTD_IDENTIFIER, ROUTINE_DEFINITION, IS_DETERMINISTIC, SQL_DATA_ACCESS, SECURITY_TYPE, SQL_MODE, DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_NAME, ROUTINE_TYPE',
            'events' => 'SELECT EVENT_NAME, EVENT_TYPE, EVENT_DEFINITION, INTERVAL_VALUE, INTERVAL_FIELD, STATUS, ON_COMPLETION, SQL_MODE, DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME',
        ];
        $inventory = [];
        foreach ($queries as $key => $sql) {
            $statement = $server->prepare($sql);
            $statement->execute([$database]);
            $inventory[$key] = $statement->fetchAll(PDO::FETCH_ASSOC);
        }
        return $inventory;
    }

    private function inventory(PDO $server, string $database): array
    {
        $inventory = $this->schemaInventory($server, $database);
        $inventory['row_counts'] = [];
        $inventory['table_checksums'] = [];
        foreach ($inventory['tables'] as $table) {
            if (($table['TABLE_TYPE'] ?? null) !== 'BASE TABLE') {
                continue;
            }
            $name = (string)$table['TABLE_NAME'];
            $qualified = $this->quoteIdentifier($database) . '.' . $this->quoteIdentifier($name);
            $count = $server->query('SELECT COUNT(*) FROM ' . $qualified)->fetchColumn();
            $checksumRow = $server->query('CHECKSUM TABLE ' . $qualified . ' EXTENDED')->fetch(PDO::FETCH_ASSOC);
            $checksum = is_array($checksumRow) ? ($checksumRow['Checksum'] ?? $checksumRow['CHECKSUM'] ?? null) : null;
            if ($checksum === null) {
                throw new RuntimeException("MySQL cannot calculate a content checksum for table {$name}");
            }
            $inventory['row_counts'][$name] = (int)$count;
            $inventory['table_checksums'][$name] = (string)$checksum;
        }
        ksort($inventory['row_counts']);
        ksort($inventory['table_checksums']);
        return $inventory;
    }

    private function assertMatchingInventory(array $expected, array $actual, string $context): void
    {
        $expectedJson = json_encode($expected, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $actualJson = json_encode($actual, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (!hash_equals(hash('sha256', $expectedJson), hash('sha256', $actualJson))) {
            throw new RuntimeException("MySQL {$context} inventory does not match the live snapshot source");
        }
    }

    private function schemaExists(PDO $server, string $database): bool
    {
        $statement = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $statement->execute([$database]);
        return (int)$statement->fetchColumn() === 1;
    }

    private function assertSchemaExists(PDO $server, string $database): void
    {
        if (!$this->schemaExists($server, $database)) {
            throw new RuntimeException("MySQL database does not exist: {$database}");
        }
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}

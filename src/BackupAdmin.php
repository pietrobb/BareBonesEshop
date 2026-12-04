<?php
declare(strict_types=1);

/**
 * R69 (review round 28, low): Admin → Backups. A merchant without a command line could neither make a backup nor take
 * one off the server (only cli/backup.php could). The admin makes one at once, in the request itself (not the worker's
 * time-limited pass).
 *
 * R70 (review round 29, mediums 1 and 2): a download is the whole backup in one file (BackupBundle: database, files
 * archive and their metadata), streamed from the storage; it was the database or the files archive alone, which
 * cli/restore.php refused, copied in full to the temporary directory first, where an interrupted download left it. The
 * admin also restores a listed backup (RestoreRun, as cli/restore.php) and stores an uploaded bundle (a new server).
 */
final class BackupAdmin
{
    /** Backups listed on the page (newest first). */
    public const LISTED = 20;

    /** @var array{0: PDO|string, 1: array, 2: string}|null tests: another database (or its SQLite file), backup config and shop root */
    private static ?array $override = null;

    /** Tests: $db a connection, or a SQLite file opened afresh at each use (a restore must be able to close it). */
    public static function useBackups(PDO|string|null $db, array $config = [], string $root = ''): void
    {
        self::$override = $db === null ? null : [$db, $config, $root];
    }

    private static function init(): void
    {
        [$db, $config, $root] = self::$override ?? [Db::get(), null, dirname(__DIR__)];
        if (is_string($db)) $db = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        BackupService::init($db, $config, $root);
    }

    private static function root(): string
    {
        return self::$override[2] ?? dirname(__DIR__);
    }

    /** Null when a backup can be made, else why not (in English, as the doctor says it). */
    public static function unavailable(): ?string
    {
        self::init();
        if (!BackupService::isEnabled()) return 'Backups are switched off (backup.enabled in config.php).';
        return self::$override === null ? BackupService::mysqlDumpProblem(Security::config()) : null;
    }

    /**
     * The newest restore points (no .gz companion): path, time, label, size, files archive path and size.
     * @return list<array{path: string, time: int, label: string, size: int, files: string, files_size: int}>
     */
    public static function restorePoints(): array
    {
        self::init();
        // R70 (review round 29, low): only a complete backup — its metadata written and the file as long as it says. A
        // storage that writes in place (not the local one, which renames) listed one still being written for download.
        $complete = static fn(array $row): bool => !BackupService::isCompressedCopy($row) && is_array($row['meta'] ?? null)
            && is_int($row['meta']['size_bytes'] ?? null) && (int)($row['size'] ?? -1) === $row['meta']['size_bytes'];
        $rows = array_values(array_filter(BackupService::list(), $complete));
        return array_map(static fn(array $row): array => [
            'path' => (string)$row['path'], 'time' => BackupService::rowTime($row), 'label' => (string)($row['meta']['label'] ?? ''),
            'size' => (int)($row['size'] ?? 0), 'files' => (string)($row['meta']['files_archive'] ?? ''), 'files_size' => (int)($row['files_size'] ?? 0),
        ], array_slice($rows, 0, self::LISTED));
    }

    /**
     * Makes a backup now, labelled "manual" (kept by the rotation). Throws with the reason when it cannot.
     * @return array<string, mixed> BackupService::create()'s metadata
     */
    public static function create(string $actor): array
    {
        $refusal = self::unavailable();
        if ($refusal !== null) throw new RuntimeException($refusal);
        if (BackupService::busy()) throw new RuntimeException('Another backup or restore is running; try again in a few minutes.');
        // The request makes the backup itself: no worker time limit, and a closed browser tab does not cut it off.
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);
        self::releaseSession();
        try {
            $meta = BackupService::create(['label' => 'manual', 'trigger' => 'manual']);
        } finally {
            self::resumeSession();
        }
        AuditLog::log('backup', 0, null, ['remote_path' => (string)$meta['remote_path'], 'size_bytes' => (int)($meta['size_bytes'] ?? 0)], 'Backup made in the admin by ' . $actor);
        return $meta;
    }

    /** Whether releaseSession() closed the admin's session (resumeSession() opens it again). */
    private static bool $released = false;

    /**
     * R70 (review round 29, low): the admin's session is written and unlocked while a backup is made, downloaded or
     * restored. Was: held for the whole run, so every other admin tab of that admin waited (PHP's session file lock).
     */
    private static function releaseSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) return;
        session_write_close();
        self::$released = true;
    }

    /** Opens the session releaseSession() closed (for the message the page shows next); nothing once output is sent. */
    public static function resumeSession(): void
    {
        if (!self::$released) return;
        self::$released = false;
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();
    }

    /** $requested when it is a listed backup (exactly as listed), else null. */
    public static function downloadable(string $requested): ?string
    {
        if ($requested === '') return null;
        foreach (self::restorePoints() as $point) {
            if ($requested === $point['path']) return $requested;
        }
        return null;
    }

    /**
     * Sends the bundle of the listed backup $remotePath to $out (default: the response, with its headers). Nothing is
     * copied to the temporary directory for local storage; another adapter's staged copy is removed also when the
     * download is cut off (a shutdown function; its private directory is swept if the process is killed).
     * @param resource|null $out
     */
    public static function sendBundle(string $remotePath, string $actor, $out = null): bool
    {
        self::init();
        self::releaseSession(); // a download of gigabytes does not hold the admin's other tabs
        BackupService::sweepDownloadCopies();
        $members = BackupBundle::open($remotePath);
        $closed = false;
        $close = static function () use (&$closed, $members): void {
            if ($closed) return;
            $closed = true;
            BackupBundle::close($members);
        };
        register_shutdown_function($close);
        try {
            // R70 (review round 29, low): logged as a download (was: "Created", told from the old and new values).
            AuditLog::log('backup', 0, null, ['remote_path' => $remotePath], 'Backup downloaded in the admin by ' . $actor, 'download');
            if ($out === null) {
                while (ob_get_level() > 0) ob_end_clean();
                header('Content-Type: application/x-tar');
                header('Content-Disposition: attachment; filename="' . BackupBundle::filename($remotePath) . '"');
                header('Content-Length: ' . BackupBundle::length($members));
                header('Cache-Control: no-store, private');
                $out = fopen('php://output', 'wb');
            }
            return BackupBundle::write($members, $out);
        } finally {
            $close();
        }
    }

    /**
     * Restores the listed backup $remotePath (with its files archive when $withFiles) as cli/restore.php does, in this
     * request: the shop is closed (503) meanwhile, a pre-restore snapshot is taken first, and an older backup's schema
     * is migrated to the code's. Returns the exit code (RestoreRun::run()) and what the run reported.
     * @return array{code: int, lines: list<string>, id: string}
     */
    public static function restore(string $remotePath, bool $withFiles, string $actor): array
    {
        self::init();
        if (!BackupService::isEnabled()) throw new RuntimeException('Backups are switched off (backup.enabled in config.php).');
        if (BackupService::busy()) throw new RuntimeException('Another backup or restore is running; try again in a few minutes.');
        $space = BackupService::restoreSpaceProblem(BackupService::stored($remotePath) ?? []);
        if ($space !== null) throw new RuntimeException($space);
        if (function_exists('set_time_limit')) @set_time_limit(0);
        ignore_user_abort(true);
        $lines = [];
        $collect = static function (string $line) use (&$lines): void {
            foreach (preg_split('/\R/', rtrim($line)) ?: [] as $part) if ($part !== '') $lines[] = $part;
        };
        // R70 (capability review run 772): the admin's sign-in, kept outside the database the restore replaces: a restore that
        // leaves it empty or partial (MySQL: import and rollback failed, or killed mid-import) is still run again from here.
        $appCfg = self::$override === null ? Security::config() : null;
        AdminRecoveryLogin::arm(self::root(), $appCfg);
        $mfaBefore = self::liveMfaSecrets();
        // The maintenance window keeps out web traffic and the worker, which a MySQL restore needs stopped.
        self::releaseSession();
        try {
            $code = RestoreRun::run(self::root(), $remotePath, self::restoreOptions($withFiles), $collect, $collect);
        } finally {
            self::resumeSession();
            if (!MaintenanceMode::failed(self::root())) AdminRecoveryLogin::clear(self::root(), $appCfg);
            if ($mfaBefore !== null) self::raiseMfaFloor(time(), $mfaBefore);
        }
        try {
            AuditLog::log('backup', 0, null, ['remote_path' => $remotePath, 'files' => $withFiles, 'exit_code' => $code],
                ($code === 0 ? 'Backup restored in the admin by ' : 'Backup restore failed in the admin, by ') . $actor, 'restore');
        } catch (Throwable $e) {
            $lines[] = 'Audit log not written: ' . $e->getMessage();
        }
        BackupService::log("ADMIN RESTORE path={$remotePath} files=" . ($withFiles ? 'yes' : 'no') . " exit={$code} by={$actor}");
        // R71 (review round 30, low 15): the restored database has the sessions of the backup's time, so the admin is signed
        // out and the session's message with the result and warnings (files set aside) was lost. Kept on disk for the page.
        $id = bin2hex(random_bytes(8));
        try {
            AdminRecoveryLogin::writeJson(self::resultPath(), ['id' => $id, 'time' => time(), 'path' => $remotePath, 'code' => $code,
                'lines' => array_slice($lines, -self::RESULT_LINES)]);
        } catch (Throwable $e) {
            Logger::exception('backup.admin_restore_result_unsaved', $e);
        }
        return ['code' => $code, 'lines' => $lines, 'id' => $id];
    }

    /**
     * R73 (review round 31, medium 1): a restore replaces the admin accounts, a backup made before it holds the ones it
     * replaced. Was: the second factor of a download was the restored account's, so a restored bundle with an owner
     * without one downloaded the "before restore" snapshot (every customer, the TOTP secrets, config.php) with no code.
     * Kept outside the database, as the restore's sign-in: the time of the last restore while an admin had a second factor.
     */
    private static function mfaFloorPath(): string
    {
        return dirname(self::resultPath()) . DIRECTORY_SEPARATOR . 'mfa-floor.json';
    }

    /**
     * R74 (review round 32, medium 1): the encrypted TOTP secrets of the live database's active admins with a second factor,
     * null when none has one. Was: only whether one had, and any account that had one when downloading passed — a restored
     * account without one enrolled a TOTP of its own in My account (password only) and downloaded the snapshot.
     * @return list<string>|null
     */
    private static function liveMfaSecrets(): ?array
    {
        try {
            $secrets = AdminIdentity::activeMfaSecrets();
            return $secrets === [] ? null : $secrets;
        } catch (Throwable $e) {
            Logger::exception('backup.admin_mfa_unknown', $e);
            return []; // unknown counts as a second factor in force that no code matches: the stricter download rule
        }
    }

    /** Restores kept in the floor file (their pre-restore secrets): older backups answer to the oldest kept. */
    private const MFA_FLOOR_RESTORES = 20;

    private static function raiseMfaFloor(int $time, array $secrets): void
    {
        $floor = self::readMfaFloor();
        if ($time <= (int)($floor['time'] ?? 0)) return;
        $restores = is_array($floor['restores'] ?? null) ? $floor['restores'] : [];
        $restores[] = ['time' => $time, 'secrets' => array_values($secrets)];
        try {
            AdminRecoveryLogin::writeJson(self::mfaFloorPath(), ['time' => $time, 'restores' => array_slice($restores, -self::MFA_FLOOR_RESTORES)]);
        } catch (Throwable $e) {
            Logger::exception('backup.admin_mfa_floor_unsaved', $e);
        }
    }

    /** @return array<string, mixed> */
    private static function readMfaFloor(): array
    {
        $path = self::mfaFloorPath();
        if (is_link($path) || !is_file($path)) return [];
        $floor = json_decode((string)@file_get_contents($path), true);
        return is_array($floor) && is_int($floor['time'] ?? null) ? $floor : [];
    }

    /** The time of the last admin restore while an active admin signed in with a second factor; 0 if none. */
    public static function mfaFloor(): int
    {
        return (int)(self::readMfaFloor()['time'] ?? 0);
    }

    /**
     * R74 (review round 32, medium 1): the second factors a download of the backup $remotePath (one downloadNeedsMfa()) takes
     * a code of: the encrypted TOTP secrets the live database had before the first admin restore after it was made. Null
     * when the floor file predates R74 (no secrets kept): the downloading account's own second factor then.
     * @return list<string>|null
     */
    public static function preRestoreSecrets(string $remotePath): ?array
    {
        $restores = self::readMfaFloor()['restores'] ?? null;
        if (!is_array($restores) || $restores === []) return null;
        $time = PHP_INT_MAX;
        foreach (self::restorePoints() as $point) {
            if ($point['path'] === $remotePath) $time = $point['time'];
        }
        foreach ($restores as $restore) {
            if (is_array($restore) && (int)($restore['time'] ?? 0) >= $time) return array_values(array_filter((array)($restore['secrets'] ?? []), 'is_string'));
        }
        return [];
    }

    /** Whether downloading the listed backup $remotePath needs an account that signs in with a second factor. */
    public static function downloadNeedsMfa(string $remotePath): bool
    {
        $floor = self::mfaFloor();
        if ($floor === 0) return false;
        foreach (self::restorePoints() as $point) {
            if ($point['path'] === $remotePath) return $point['time'] <= $floor;
        }
        return true;
    }

    /**
     * R73 (review round 31, medium 1): the second factor of every backup action that hands over or replaces the data — a
     * download, a restore ($download null) and an upload (was: the download only; an upload and a restore of a bundle with an
     * owner of the attacker's, then that owner downloading the "before restore" snapshot, took everything with the password
     * alone). A restore run from the recovery window is exempt: its sign-in took a fresh code from the record kept outside the
     * database. R74 (review round 32, medium 1): a backup made before a restore while admins had a second factor takes a code
     * of one the live database had before that restore (preRestoreSecrets()); was: of the downloading account's, which a
     * restored account set up for itself in My account. Low 9: the exemption is the record's sign-in only
     * (AdminRecoveryLogin::signedIn()); was: any session while a window was open — the database session after a failed
     * command-line restore (no record) restored with the password. Null when the action may go on, else the message's key.
     */
    public static function secondFactorRefusal(int $accountId, ?string $download, string $code): ?string
    {
        if ($download === null && AdminRecoveryLogin::signedIn()) return null;
        if ($download !== null && self::downloadNeedsMfa($download)) {
            $before = self::preRestoreSecrets($download);
            if ($accountId === 0 || ($before === null && !AdminIdentity::mfaRequired($accountId))) return 'admin.backups.download_mfa_setup';
            if ($before !== null) return AdminIdentity::confirmMfaWith($accountId, $before, $code) ? null : 'admin.backups.download_mfa_setup';
        }
        return $accountId > 0 && !AdminIdentity::confirmMfa($accountId, $code) ? 'admin.backups.download_mfa_invalid' : null;
    }

    /** Whether the backup forms ask the signed-in account $accountId a code (secondFactorRefusal()). */
    public static function asksSecondFactor(int $accountId): bool
    {
        return $accountId > 0 && !AdminRecoveryLogin::signedIn() && (AdminIdentity::mfaRequired($accountId) || self::mfaFloor() > 0);
    }

    /** Lines of a restore's report kept for the page (lastRestore()); it is shown for RESULT_SHOWN seconds. */
    public const RESULT_LINES = 40;
    public const RESULT_SHOWN = 86400;

    private static function resultPath(): string
    {
        return dirname(AdminRecoveryLogin::path(self::root(), self::$override === null ? Security::config() : null)) . DIRECTORY_SEPARATOR . 'last-restore.json';
    }

    /**
     * The last admin restore of the past day: id, time, path, exit code and report lines; null if none.
     * @return array{id: string, time: int, path: string, code: int, lines: list<string>}|null
     */
    public static function lastRestore(): ?array
    {
        $path = self::resultPath();
        if (is_link($path) || !is_file($path)) return null;
        $result = json_decode((string)@file_get_contents($path), true);
        if (!is_array($result) || !is_int($result['time'] ?? null) || $result['time'] < time() - self::RESULT_SHOWN) return null;
        return ['id' => (string)($result['id'] ?? ''), 'time' => $result['time'], 'path' => (string)($result['path'] ?? ''), 'code' => (int)($result['code'] ?? 1),
            'lines' => array_values(array_map('strval', (array)($result['lines'] ?? [])))];
    }

    /** R71 (review round 30, low 15): what killed restores left (BackupService::leftoverFiles()), by file name. @return list<string> */
    public static function leftovers(): array
    {
        self::init();
        AdminRecoveryLogin::sweep(self::root(), self::$override === null ? Security::config() : null);
        return array_map('basename', BackupService::leftoverFiles());
    }

    /** Deletes them; returns how many. */
    public static function removeLeftovers(string $actor): int
    {
        self::init();
        $removed = BackupService::removeLeftovers();
        AuditLog::log('backup', 0, null, ['removed' => $removed], 'Restore leftovers deleted in the admin by ' . $actor, 'delete');
        return $removed;
    }

    /** RestoreRun's options of an admin restore (tests: the same run, killed half-way). */
    private static function restoreOptions(bool $withFiles): array
    {
        return ['files' => $withFiles, 'writers_stopped' => true, 'migrate' => true, 'admin' => true];
    }

    /** Stores the backup of the uploaded bundle $tarPath (BackupBundle::import()); returns its storage path. */
    public static function import(string $tarPath, string $actor): string
    {
        self::init();
        if (!BackupService::isEnabled()) throw new RuntimeException('Backups are switched off (backup.enabled in config.php).');
        $space = BackupService::uploadSpaceProblem((int)@filesize($tarPath));
        if ($space !== null) throw new RuntimeException($space);
        $path = BackupBundle::import($tarPath);
        AuditLog::log('backup', 0, null, ['remote_path' => $path], 'Backup uploaded in the admin by ' . $actor, 'upload');
        return $path;
    }
}

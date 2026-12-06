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
        // R75 (review round 33, low 3): the floor is recorded before the restore runs, which is refused when it cannot be (was:
        // after it, and a failed write — a full disk — was only logged: the snapshot of the replaced database then downloaded
        // with a code of the restored accounts).
        self::openMfaFloor(time(), self::liveMfaSecrets());
        try {
            AdminRecoveryLogin::arm(self::root(), $appCfg);
        } catch (Throwable $e) {
            self::closeMfaFloor(time());
            throw $e;
        }
        // The maintenance window keeps out web traffic and the worker, which a MySQL restore needs stopped.
        self::releaseSession();
        try {
            $code = RestoreRun::run(self::root(), $remotePath, self::restoreOptions($withFiles), $collect, $collect);
        } finally {
            self::resumeSession();
            if (!MaintenanceMode::failed(self::root())) AdminRecoveryLogin::clear(self::root(), $appCfg);
            self::closeMfaFloor(time());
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

    /**
     * Restores kept in the floor file (their pre-restore secrets). R75 (review round 33, low 3): a backup older than the
     * oldest kept takes no code (dropped_until); was: the secrets of the oldest kept restore, a later one than its own.
     */
    private const MFA_FLOOR_RESTORES = 20;

    /** Wrong codes against the pre-restore second factors before each further one locks them (as AdminRecoveryLogin). */
    private const MFA_FLOOR_ATTEMPTS = 5;

    /**
     * Before an admin restore: the second factors of the live database ($secrets; null when no admin has one) as a restore
     * not yet ended, which every backup up to its end answers to (a restore whose end was not recorded ends at the next
     * one's start). Throws when it cannot be written: the restore is then refused.
     */
    private static function openMfaFloor(int $time, ?array $secrets): void
    {
        self::withMfaFloorLock(static function () use ($time, $secrets): void {
            $floor = self::readMfaFloor();
            $restores = [];
            $closed = false;
            foreach ($floor['restores'] as $restore) {
                $closed = $closed || $restore['open'];
                $restores[] = $restore['open'] ? ['time' => $time, 'open' => false] + $restore : $restore;
            }
            if ($secrets !== null) $restores[] = ['time' => $time, 'secrets' => array_values(array_filter($secrets, 'is_string')), 'open' => true];
            // An unreadable floor: what any backup made before this restore needs is unknown, so none takes a code.
            $floor['dropped_until'] = min($floor['dropped_until'], $time - 1);
            $floor['time'] = $secrets !== null || $closed ? $time : min($floor['time'], max(0, $time - 1));
            $floor['restores'] = $restores;
            self::writeMfaFloor(self::forgetUnneededMfaSecrets($floor));
        });
    }

    /** After the restore: its end. Not written (a full disk), it stays open: every backup until the next restore takes its code. */
    private static function closeMfaFloor(int $time): void
    {
        try {
            self::withMfaFloorLock(static function () use ($time): void {
                $floor = self::readMfaFloor();
                $closed = false;
                foreach ($floor['restores'] as $i => $restore) {
                    if (!$restore['open']) continue;
                    $floor['restores'][$i] = ['time' => $time, 'open' => false] + $restore;
                    $closed = true;
                }
                if (!$closed) return;
                $floor['time'] = max($floor['time'], $time);
                self::writeMfaFloor($floor);
            });
        } catch (Throwable $e) {
            Logger::exception('backup.admin_mfa_floor_unsaved', $e);
        }
    }

    private static function withMfaFloorLock(Closure $work): mixed
    {
        $path = self::mfaFloorPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException("Cannot create {$dir}");
        $lock = is_link($path . '.lock') ? false : @fopen($path . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            throw new RuntimeException("Cannot lock {$path}");
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * R75 (review round 33, low 3): read fail-closed. Was: a floor file missing, a link, damaged or without its time read as no
     * restore at all, so the snapshot of a replaced database downloaded with the restored accounts' codes. Now one that is
     * there but unreadable is a floor no code passes; a missing one, while a snapshot an admin restore took is listed, is the
     * newest such snapshot's restore with its second factors unknown; R74's file (no restores) knows none either.
     * @return array{time: int, restores: list<array{time: int, secrets: list<string>, open: bool}>, dropped_until: int,
     *     mfa_failures: int, mfa_locked_until: int, totp_counter: int}
     */
    private static function readMfaFloor(): array
    {
        $path = self::mfaFloorPath();
        clearstatcache(true, $path);
        $floor = ['time' => 0, 'restores' => [], 'dropped_until' => 0, 'mfa_failures' => 0, 'mfa_locked_until' => 0, 'totp_counter' => -1];
        if (!is_link($path) && !file_exists($path)) {
            $restored = self::newestAdminRestoreSnapshot();
            return $restored === 0 ? $floor : ['time' => $restored, 'dropped_until' => $restored] + $floor;
        }
        $unknown = ['time' => PHP_INT_MAX, 'dropped_until' => PHP_INT_MAX] + $floor;
        $file = is_link($path) || !is_file($path) ? null : json_decode((string)@file_get_contents($path), true);
        if (!is_array($file) || !is_int($file['time'] ?? null) || (array_key_exists('restores', $file) && !is_array($file['restores']))) return $unknown;
        foreach ((array)($file['restores'] ?? []) as $restore) {
            if (!is_array($restore) || !is_int($restore['time'] ?? null) || !is_array($restore['secrets'] ?? null)) return $unknown;
            $floor['restores'][] = ['time' => $restore['time'], 'secrets' => array_values(array_filter($restore['secrets'], 'is_string')),
                'open' => ($restore['open'] ?? false) === true];
        }
        $floor['time'] = $file['time'];
        $floor['dropped_until'] = array_key_exists('restores', $file) ? (int)($file['dropped_until'] ?? 0) : $file['time'];
        foreach (['mfa_failures', 'mfa_locked_until', 'totp_counter'] as $key) {
            if (is_int($file[$key] ?? null)) $floor[$key] = $file[$key];
        }
        return $floor;
    }

    private static function writeMfaFloor(array $floor): void
    {
        AdminRecoveryLogin::writeJson(self::mfaFloorPath(), $floor);
    }

    /** The time of the newest pre-restore snapshot an admin restore took (BackupService::ADMIN_RESTORE_TRIGGER); 0 if none. */
    private static function newestAdminRestoreSnapshot(): int
    {
        self::init();
        $newest = 0;
        foreach (BackupService::list() as $row) {
            if (BackupService::isCompressedCopy($row) || ($row['meta']['label'] ?? '') !== BackupService::SNAPSHOT_LABEL
                || ($row['meta']['trigger'] ?? '') !== BackupService::ADMIN_RESTORE_TRIGGER) continue;
            $newest = max($newest, BackupService::rowTime($row));
        }
        return $newest;
    }

    /**
     * R75 (review round 33, low 3): the pre-restore secrets no stored backup answers to are forgotten (was: kept for good,
     * those of deleted admins too), and of the restores past MFA_FLOOR_RESTORES the oldest are dropped.
     */
    private static function forgetUnneededMfaSecrets(array $floor): array
    {
        self::init();
        $times = [];
        foreach (BackupService::list() as $row) {
            if (!BackupService::isCompressedCopy($row)) $times[] = BackupService::rowTime($row);
        }
        $after = $floor['dropped_until'];
        foreach ($floor['restores'] as $i => $restore) {
            $end = $restore['open'] ? PHP_INT_MAX : $restore['time'];
            $needed = array_filter($times, static fn(int $t): bool => $t > $after && $t <= $end) !== [];
            if (!$needed && !$restore['open']) $floor['restores'][$i]['secrets'] = [];
            $after = max($after, $end);
        }
        while ($floor['restores'] !== [] && (count($floor['restores']) > self::MFA_FLOOR_RESTORES || ($floor['restores'][0]['secrets'] === [] && !$floor['restores'][0]['open']))) {
            $gone = array_shift($floor['restores']);
            $floor['dropped_until'] = max($floor['dropped_until'], $gone['open'] ? $floor['time'] : $gone['time']);
        }
        return $floor;
    }

    /** Page view: forgets the pre-restore secrets no stored backup answers to any more (forgetUnneededMfaSecrets()). */
    private static function sweepMfaFloor(): void
    {
        $path = self::mfaFloorPath();
        if (is_link($path) || !is_file($path)) return;
        try {
            self::withMfaFloorLock(static function (): void {
                $floor = self::readMfaFloor();
                if ($floor['time'] === PHP_INT_MAX) return;
                $swept = self::forgetUnneededMfaSecrets($floor);
                if ($swept !== $floor) self::writeMfaFloor($swept);
            });
        } catch (Throwable $e) {
            Logger::exception('backup.admin_mfa_floor_unsaved', $e);
        }
    }

    /**
     * The time up to which a backup was made before an admin restore while an admin had a second factor; 0 if none.
     * R75: an unreadable floor or a restore not yet ended (or whose end was not recorded) covers every backup.
     */
    public static function mfaFloor(): int
    {
        $floor = self::readMfaFloor();
        foreach ($floor['restores'] as $restore) {
            if ($restore['open']) return PHP_INT_MAX;
        }
        return $floor['time'];
    }

    /**
     * R74 (review round 32, medium 1): the second factors a download of the backup $remotePath (one downloadNeedsMfa()) takes
     * a code of: the encrypted TOTP secrets the live database had before the first admin restore after it was made.
     * R75 (review round 33, low 3): none when they are not known (an unreadable or missing floor, R74's file, a restore
     * dropped or its secrets forgotten); was: null for R74's file, and the downloading account's own second factor then.
     * @return list<string>
     */
    public static function preRestoreSecrets(string $remotePath): array
    {
        $floor = self::readMfaFloor();
        $time = PHP_INT_MAX;
        foreach (self::restorePoints() as $point) {
            if ($point['path'] === $remotePath) $time = $point['time'];
        }
        if ($time <= $floor['dropped_until']) return [];
        foreach ($floor['restores'] as $restore) {
            if (($restore['open'] ? PHP_INT_MAX : $restore['time']) >= $time) return $restore['secrets'];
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
     * R75 (review round 33, low 3): a TOTP code of $secrets (preRestoreSecrets()), counted in the floor file under its lock as
     * AdminRecoveryLogin counts the recovery sign-in's: from the fifth wrong one on, each locks them for 1, 2, 4 … 60 minutes,
     * and a code is used once. Was: counted on the signed-in account and IP in the restored database, which a new sign-in or
     * a password set there cleared. 'ok', 'wrong', 'used', 'locked' or 'unavailable' (the floor not locked or written).
     */
    private static function confirmPreRestoreCode(array $secrets, string $code): string
    {
        if ($secrets === [] || trim($code) === '') return 'wrong';
        try {
            return (string)self::withMfaFloorLock(static fn(): string => self::claimPreRestoreCode($secrets, $code));
        } catch (Throwable $e) {
            Logger::exception('backup.admin_mfa_floor_unsaved', $e);
            return 'unavailable';
        }
    }

    /** confirmPreRestoreCode() under the floor's lock. */
    private static function claimPreRestoreCode(array $secrets, string $code): string
    {
        $floor = self::readMfaFloor();
        if ($floor['time'] === PHP_INT_MAX) return 'wrong';
        if ($floor['mfa_locked_until'] > time()) return 'locked';
        $used = false;
        foreach ($secrets as $encrypted) {
            $counter = AdminIdentity::totpCounter((string)$encrypted, $code);
            if ($counter === null) continue;
            if ($counter <= $floor['totp_counter']) {
                $used = true;
                continue;
            }
            self::writeMfaFloor(['totp_counter' => $counter, 'mfa_failures' => 0, 'mfa_locked_until' => 0] + $floor);
            return 'ok';
        }
        // R76 (review round 34, low 10): a valid code used already is no guess; it does not count towards the lock.
        if ($used) return 'used';
        $floor['mfa_failures']++;
        if ($floor['mfa_failures'] >= self::MFA_FLOOR_ATTEMPTS) {
            $floor['mfa_locked_until'] = time() + min(3600, 60 * (2 ** min(6, $floor['mfa_failures'] - self::MFA_FLOOR_ATTEMPTS)));
        }
        self::writeMfaFloor($floor);
        Logger::warning('admin.mfa_confirm_failed', ['before_restore' => true]);
        return 'wrong';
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
     * command-line restore (no record) restored with the password. R75 (review round 33, low 10): a mistyped code is told
     * so; the restored account's own code or a recovery code is told which code it takes (was: one message for all).
     * Null when the action may go on, else the message's key.
     */
    public static function secondFactorRefusal(int $accountId, ?string $download, string $code): ?string
    {
        if ($download === null && AdminRecoveryLogin::signedIn()) return null;
        if ($download !== null && self::downloadNeedsMfa($download)) {
            if ($accountId === 0) return 'admin.backups.download_mfa_setup';
            $before = self::preRestoreSecrets($download);
            if ($before === []) return 'admin.backups.download_mfa_unknown';
            // R76 (review round 34, low 10): a used code and any digits typed (a typo, "123 456") are told the code is wrong or
            // used, a floor that cannot be locked or written that the code was not checked; only the restored account's own
            // code or a recovery code is told which code this backup takes (was: all of them that message).
            $result = self::confirmPreRestoreCode($before, $code);
            if ($result === 'ok') return null;
            if ($result === 'locked') return 'admin.backups.download_mfa_locked';
            if ($result === 'unavailable') return 'admin.backups.download_mfa_unavailable';
            if ($result === 'used') return 'admin.backups.download_mfa_invalid';
            $own = (string)(AdminIdentity::accountById($accountId)['totp_secret_encrypted'] ?? '');
            $ownCode = $own !== '' && AdminIdentity::totpCounter($own, $code) !== null;
            $digits = preg_match('/^\d+$/', (string)preg_replace('/\s+/', '', $code)) === 1;
            return !$ownCode && $digits ? 'admin.backups.download_mfa_invalid' : 'admin.backups.download_mfa_setup';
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
        self::sweepMfaFloor();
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

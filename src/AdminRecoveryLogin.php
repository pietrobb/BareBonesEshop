<?php
declare(strict_types=1);

/**
 * R70 (capability review run 772): the sign-in of the admin who runs a restore from Admin → Backups, kept outside the
 * database that restore replaces. On MySQL/MariaDB a restore drops live and imports into it: one whose import and automatic
 * rollback both failed, or that was killed mid-import, left live empty or partial — admin_accounts too — and the sign-in,
 * read from that database, answered 503, while the window named Admin → Backups. While a window only restores left failed
 * (MaintenanceMode::restoreRecovery()) and this record is there, that admin signs in with it (password and, with MFA, a
 * TOTP code), reaches Admin → Backups only, and confirms the restore with that password. A 0600 file in the private
 * restore-recovery directory; an admin restore that ends with the window lifted, or a command-line restore, removes it.
 */
final class AdminRecoveryLogin
{
    public const FILE = 'admin-sign-in.json';

    public static function path(string $root, ?array $appCfg = null): string
    {
        if ($appCfg === null) {
            $file = AppConfig::path($root);
            $appCfg = is_file($file) ? (array)(require $file) : [];
        }
        return rtrim(RestoreRecovery::directory($appCfg, $root), '/\\') . DIRECTORY_SEPARATOR . self::FILE;
    }

    /**
     * Before an admin restore: the record of the admin signed in to this session, who stays signed in with it. Nothing
     * when no admin is signed in (the command line), or this session already signed in with the record of this window.
     * Throws when it cannot be written: the restore would then be able to lock that admin out.
     */
    public static function arm(string $root, ?array $appCfg = null): void
    {
        if (empty($_SESSION['admin_authenticated']) || self::session($root, $appCfg) !== null) return;
        $accountId = (int)($_SESSION['admin_identity_id'] ?? 0);
        $record = [
            'account_id' => $accountId, 'username' => (string)($_SESSION['admin_user'] ?? ''), 'role' => (string)($_SESSION['admin_role'] ?? 'owner'),
            'store_permissions' => is_array($_SESSION['admin_store_permissions'] ?? null) ? $_SESSION['admin_store_permissions'] : [],
            'password_hash' => '', 'totp_secret_encrypted' => '', 'totp_counter' => -1, 'nonce' => bin2hex(random_bytes(16)), 'created' => gmdate('c'),
        ];
        if ($accountId > 0) {
            $account = AdminIdentity::accountById($accountId);
            if ($account === null) throw new RuntimeException('The signed-in admin account was not found; sign in again before restoring');
            $record['username'] = (string)$account['username'];
            $record['password_hash'] = (string)$account['password_hash'];
            if ((int)$account['mfa_required'] === 1) {
                $record['totp_secret_encrypted'] = (string)($account['totp_secret_encrypted'] ?? '');
                if ($record['totp_secret_encrypted'] === '') throw new RuntimeException('The signed-in admin account requires MFA but has none enrolled');
                // R71 (review round 30, low 15): the code used at the last sign-in is spent here too (was: -1, so the code of
                // the sign-in just before the restore signed in again with the record).
                if ($account['totp_last_counter'] !== null) $record['totp_counter'] = (int)$account['totp_last_counter'];
            }
        } else {
            $record['password_hash'] = self::legacyHash($record['username']);
        }
        if ($record['password_hash'] === '') throw new RuntimeException('The signed-in admin has no password to sign in with while the restore runs');
        self::writeJson(self::path($root, $appCfg), $record);
        $_SESSION['admin_recovery'] = $record['nonce'];
    }

    /** Whether the window of $root is one restores alone left failed and an admin restore left its record. */
    public static function present(string $root, ?array $appCfg = null): bool
    {
        return self::record($root, $appCfg) !== null;
    }

    /**
     * The admin this session signed in as with the record, or null.
     * @return array{account_id: int, username: string, role: string, store_permissions: array, nonce: string}|null
     */
    public static function session(string $root, ?array $appCfg = null): ?array
    {
        $record = self::record($root, $appCfg);
        $nonce = $_SESSION['admin_recovery'] ?? null;
        return $record !== null && is_string($nonce) && hash_equals($record['nonce'], $nonce) ? self::identity($record) : null;
    }

    /** TOTP codes checked before the record's sign-in locks (as AdminIdentity::claimMfaAttempt()). */
    public const MFA_ATTEMPTS = 5;

    /**
     * Signs in with the record: its username and password, and with MFA a TOTP code newer than the last one used.
     * R72 (review round 30, low 11): the codes are counted in the record, as the database sign-in counts them: from the
     * fifth wrong one on, each locks it for 1, 2, 4 … 60 minutes (was: unlimited, ~9 600 guesses a day with the password).
     * @return array{account_id: int, username: string, role: string, store_permissions: array, nonce: string}|null
     */
    public static function signIn(string $root, string $username, string $password, string $mfaCode, ?array $appCfg = null): ?array
    {
        $record = self::record($root, $appCfg);
        if ($record === null) return null;
        $valid = password_verify($password, $record['password_hash']);
        if (!$valid || !hash_equals(strtolower((string)$record['username']), strtolower(trim($username)))) return null;
        if ((string)$record['totp_secret_encrypted'] === '') return self::identity($record);
        $path = self::path($root, $appCfg);
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false || is_link($path . '.lock') || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            return null;
        }
        try {
            $record = self::record($root, $appCfg); // read again under the lock: concurrent guesses each count
            if ($record === null || (int)($record['mfa_locked_until'] ?? 0) > time()) return null;
            $counter = AdminIdentity::totpCounter((string)$record['totp_secret_encrypted'], $mfaCode);
            if ($counter === null || $counter <= (int)$record['totp_counter']) {
                $failures = (int)($record['mfa_failures'] ?? 0) + 1;
                $record['mfa_failures'] = $failures;
                if ($failures >= self::MFA_ATTEMPTS) $record['mfa_locked_until'] = time() + min(3600, 60 * (2 ** min(6, $failures - self::MFA_ATTEMPTS)));
                self::writeJson($path, $record);
                return null;
            }
            $record['totp_counter'] = $counter;
            $record['mfa_failures'] = 0;
            $record['mfa_locked_until'] = 0;
            self::writeJson($path, $record);
            return self::identity($record);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Whether this admin request signed in with the record (adminAuth() in the window MaintenanceMode::gate() let through).
     * R74 (review round 32, low 9): the record's nonce, not only one in the session: the session that armed an admin restore
     * keeps it, and after a failed command-line restore (a window with no record) it signed in to the database as usual.
     */
    public static function signedIn(): bool
    {
        return MaintenanceMode::recovery() !== [] && !empty($_SESSION['admin_recovery'])
            && self::session(dirname(__DIR__), Security::config()) !== null;
    }

    /** The restore's confirmation in that window: the record's password (5 tries per 15 minutes, fail-closed). */
    public static function confirm(string $password): bool
    {
        $root = dirname(__DIR__);
        $record = self::record($root, Security::config());
        return $record !== null && self::session($root, Security::config()) !== null
            && Security::rateLimit('admin_recovery_reauth', 5, 900, false, true) && password_verify($password, $record['password_hash']);
    }

    public static function clear(string $root, ?array $appCfg = null): void
    {
        $path = self::path($root, $appCfg);
        foreach ([$path, $path . '.lock'] as $file) {
            if (is_file($file) && !is_link($file)) @unlink($file);
        }
    }

    /**
     * R71 (review round 30, low 15): the record (password hash, encrypted TOTP secret) of an admin restore killed before its
     * window opened stayed on disk for good. Removed once no window is open and it is older than any restore's start.
     */
    public static function sweep(string $root, ?array $appCfg = null): void
    {
        $path = self::path($root, $appCfg);
        clearstatcache(true, $path);
        if (is_file($path) && (int)@filemtime($path) < time() - self::SWEEP_AFTER && !MaintenanceMode::active($root)) self::clear($root, $appCfg);
    }

    /** Seconds between arm() and the restore's window opening, at most (sweep()). */
    public const SWEEP_AFTER = 600;

    /** @return array<string, mixed>|null */
    private static function record(string $root, ?array $appCfg): ?array
    {
        if (!MaintenanceMode::restoreRecovery($root)) return null;
        $path = self::path($root, $appCfg);
        if (is_link($path) || !is_file($path)) return null;
        $record = json_decode((string)@file_get_contents($path), true);
        return is_array($record) && is_string($record['nonce'] ?? null) && $record['nonce'] !== ''
            && is_string($record['password_hash'] ?? null) && $record['password_hash'] !== '' ? $record : null;
    }

    private static function identity(array $record): array
    {
        return ['account_id' => (int)($record['account_id'] ?? 0), 'username' => (string)($record['username'] ?? ''), 'role' => (string)($record['role'] ?? ''),
            'store_permissions' => is_array($record['store_permissions'] ?? null) ? $record['store_permissions'] : [], 'nonce' => (string)$record['nonce']];
    }

    /** The password hash of a config admin (admin-roles.json, else config.php's admin_password). */
    private static function legacyHash(string $username): string
    {
        $rolesFile = dirname(__DIR__) . '/admin-roles.json';
        $users = is_file($rolesFile) ? (array)((json_decode((string)file_get_contents($rolesFile), true) ?: [])['users'] ?? []) : [];
        if (is_string($users[$username]['password'] ?? null)) return $users[$username]['password'];
        $cfg = Security::config();
        return $username === (string)($cfg['admin_user'] ?? 'admin') ? (string)($cfg['admin_password'] ?? '') : '';
    }

    /** A 0600 JSON file in the private restore-recovery directory, replaced at once, never written through a link. */
    public static function writeJson(string $path, array $record): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException("Cannot create {$dir}");
        if (is_link($dir) || is_link($path)) throw new RuntimeException("Refusing to write through a link: {$path}");
        $temp = $dir . DIRECTORY_SEPARATOR . '.' . basename($path) . '.' . bin2hex(random_bytes(6));
        $mask = umask(0077);
        try {
            $written = @file_put_contents($temp, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), LOCK_EX) !== false;
        } finally {
            umask($mask);
        }
        if (!$written || !@chmod($temp, 0600) || !@rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException("Cannot write {$path}");
        }
    }
}

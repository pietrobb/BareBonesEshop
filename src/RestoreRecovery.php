<?php
declare(strict_types=1);

/**
 * R62 (review round 27, findings 9 and 11): what restores set aside in the private recovery directory, for the code that
 * must not act as if it were not there (GdprService::salt()) and for the doctor.
 */
final class RestoreRecovery
{
    /** One-file sources a restore sets aside where the live shop lacks them (BackupService::defaultFileSources()). */
    public const FILE_SOURCES = ['gdpr_salt', 'stores', 'shipping', 'mail'];

    /**
     * R63 (review round 28, finding 11): directory sources whose files a restore sets aside where the live shop lacks them
     * (BackupService::ASIDE_SOURCES). Not themes or uploads: what they set aside is quarantined scripts, never to be moved in.
     */
    public const DIRECTORY_SOURCES = ['legal', 'jobs'];

    /** R63 (review round 28, finding 3): next to the live GDPR salt, readable by the web user: <gdpr_salt>.pending. */
    public const PENDING_SUFFIX = '.pending';

    /** backup_recovery_dir, else <private_runtime_dir>/restore-recovery, as BackupService::init() uses it. */
    public static function directory(array $appCfg, string $rootDir): string
    {
        $dir = (string)($appCfg['backup_recovery_dir'] ?? '');
        if ($dir !== '') return $dir;
        $private = (string)($appCfg['private_runtime_dir'] ?? '') ?: dirname($rootDir) . '/bareboneseshop-private';
        return rtrim($private, '/\\') . '/restore-recovery';
    }

    /**
     * The copies of a one-file source (by the live file's name: gdpr_salt, stores.json, ...) the restores set aside in
     * <recovery>/from-backup/<time>-<random>/, newest first. Only real directories and regular files, never through a link.
     * @return list<string>
     */
    public static function asideCopies(string $recoveryDir, string $basename, bool $directory = false): array
    {
        if ($recoveryDir === '' || $basename === '') return [];
        $root = rtrim(str_replace('\\', '/', $recoveryDir), '/') . '/from-backup';
        if (is_link($root) || !is_dir($root)) return [];
        $copies = [];
        foreach (@scandir($root) ?: [] as $entry) {
            if (preg_match('/^\d{8}-\d{6}-[0-9a-f]{12}$/D', $entry) !== 1) continue;
            $run = $root . '/' . $entry;
            $copy = $run . '/' . $basename;
            if (is_link($run) || !is_dir($run) || is_link($copy) || !($directory ? is_dir($copy) : is_file($copy))) continue;
            $copies[$entry] = $copy;
        }
        krsort($copies, SORT_STRING);
        return array_values($copies);
    }

    /**
     * The one-file sources the live shop lacks while a restore set the backup's copy aside (a restore onto a new server):
     * name => ['copy' => the newest copy, 'live' => where the shop reads it].
     * @param array<string, string> $sources BackupService::defaultFileSources()
     * @return array<string, array{copy: string, live: string, files?: int}>
     */
    public static function missingLive(string $recoveryDir, array $sources): array
    {
        $missing = [];
        foreach (self::FILE_SOURCES as $name) {
            $live = (string)($sources[$name] ?? '');
            if ($live === '' || file_exists($live) || is_link($live)) continue;
            $copy = self::asideCopies($recoveryDir, basename($live))[0] ?? null;
            if ($copy !== null) $missing[$name] = ['copy' => $copy, 'live' => $live];
        }
        // R63 (review round 28, finding 11): the legal texts and queued jobs set aside where the live shop lacks them. Was:
        // only one-file sources were listed, so a restore onto a new server named 3 of its 6 copies.
        foreach (self::DIRECTORY_SOURCES as $name) {
            $live = rtrim(str_replace('\\', '/', (string)($sources[$name] ?? '')), '/');
            if ($live === '') continue;
            foreach (self::asideCopies($recoveryDir, $name, true) as $copy) {
                $absent = self::absentBelow($copy, $live, $name === 'jobs');
                if ($absent > 0) {
                    $missing[$name] = ['copy' => $copy, 'live' => $live, 'files' => $absent];
                    break;
                }
            }
        }
        return $missing;
    }

    /** JobQueue's file states: a job moves between them by name (pending -> processing -> completed or failed). */
    private const JOB_STATES = ['pending', 'processing', 'completed', 'failed'];

    /**
     * The regular files below $copy (not through links) that $live lacks, counted.
     * R65 (review round 25, low): of a jobs copy, a job the live queue has in any state counts as there. Was: a job moved
     * in (or already run on this server) left pending/ once it ran, so backup.set_aside failed for good.
     */
    private static function absentBelow(string $copy, string $live, bool $jobs = false): int
    {
        $absent = 0;
        $pending = [''];
        while ($pending !== []) {
            $relative = array_pop($pending);
            foreach (@scandir($copy . $relative) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') continue;
                // R71 (review round 30, R63 b): the backup's completed/ and failed/ jobs are history, never put back. Was:
                // one the live queue no longer had (cleaned up, a new server) failed backup.set_aside for good.
                if ($jobs && $relative === '' && in_array($entry, ['completed', 'failed'], true)) continue;
                $path = $copy . $relative . '/' . $entry;
                if (is_link($path)) continue;
                if (is_dir($path)) $pending[] = $relative . '/' . $entry;
                elseif (is_file($path) && !file_exists($live . $relative . '/' . $entry)
                    && !($jobs && self::jobQueued($live, $entry))) $absent++;
            }
        }
        return $absent;
    }

    private static function jobQueued(string $live, string $file): bool
    {
        foreach (self::JOB_STATES as $state) {
            if (file_exists($live . '/' . $state . '/' . $file)) return true;
        }
        return false;
    }

    /**
     * R63 (review round 28, finding 3): the part of the recovery directory this user cannot list (the directory itself,
     * from-backup or a restore's run), or null. A restore run as another user (root, a deploy user) leaves its 0700
     * directories closed to the web user, which then saw no copy and started a new GDPR salt.
     */
    public static function unlistable(string $recoveryDir): ?string
    {
        if ($recoveryDir === '') return null;
        $dir = rtrim(str_replace('\\', '/', $recoveryDir), '/');
        $root = $dir . '/from-backup';
        foreach ([$dir, $root] as $path) {
            if (is_link($path) || !is_dir($path)) return null;
            if (@scandir($path) === false) return $path;
        }
        foreach (@scandir($root) ?: [] as $entry) {
            if (preg_match('/^\d{8}-\d{6}-[0-9a-f]{12}$/D', $entry) !== 1) continue;
            $run = $root . '/' . $entry;
            if (!is_link($run) && is_dir($run) && @scandir($run) === false) return $run;
        }
        return null;
    }

    /** The copy a restore named in <live>.pending (a regular file, not a link), or null when there is none. */
    public static function pendingCopy(string $live): ?string
    {
        $marker = $live . self::PENDING_SUFFIX;
        if (is_link($marker) || !is_file($marker)) return null;
        $copy = trim((string)@file_get_contents($marker, false, null, 0, 4096));
        return $copy !== '' ? $copy : $marker;
    }

    /**
     * Records next to a missing live file which copy the restore set aside (<live>.pending, 0644), for a shop running as
     * another user than the restore. False when the live file's directory is missing or not writable here.
     */
    public static function markPending(string $live, string $copy): bool
    {
        $marker = $live . self::PENDING_SUFFIX;
        $dir = dirname($live);
        if (file_exists($live) || is_link($marker) || is_link($dir) || !is_dir($dir) || !is_writable($dir)) return false;
        $temp = $dir . '/.' . basename($marker) . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temp, $copy . "\n", LOCK_EX) === false) return false;
        @chmod($temp, 0644);
        if (!@rename($temp, $marker)) {
            @unlink($temp);
            return false;
        }
        return true;
    }
}

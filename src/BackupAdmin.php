<?php
declare(strict_types=1);

/**
 * R69 (review round 28, low): Admin → Backups. A merchant without a command line could neither make a backup nor take
 * one off the server (only cli/backup.php could). The admin makes one at once, in the request itself (not the worker's
 * time-limited pass), and downloads the database and files archive of any listed backup. Restore stays on the command
 * line (cli/restore.php): it swaps the live database.
 */
final class BackupAdmin
{
    /** Backups listed on the page (newest first). */
    public const LISTED = 20;

    /** @var array{0: PDO, 1: array, 2: string}|null tests: another database, backup config and shop root */
    private static ?array $override = null;

    public static function useBackups(?PDO $db, array $config = [], string $root = ''): void
    {
        self::$override = $db === null ? null : [$db, $config, $root];
    }

    private static function init(): void
    {
        [$db, $config, $root] = self::$override ?? [Db::get(), null, dirname(__DIR__)];
        BackupService::init($db, $config, $root);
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
        $rows = array_values(array_filter(BackupService::list(), static fn(array $row): bool => !BackupService::isCompressedCopy($row)));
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
        $meta = BackupService::create(['label' => 'manual', 'trigger' => 'manual']);
        AuditLog::log('backup', 0, null, ['remote_path' => (string)$meta['remote_path'], 'size_bytes' => (int)($meta['size_bytes'] ?? 0)], 'Backup made in the admin by ' . $actor);
        return $meta;
    }

    /** $requested when it is a listed backup or its files archive (exactly as listed), else null. */
    public static function downloadable(string $requested): ?string
    {
        if ($requested === '') return null;
        foreach (self::restorePoints() as $point) {
            if ($requested === $point['path'] || $requested === $point['files']) return $requested;
        }
        return null;
    }

    /** A private local copy of the stored object $remotePath (downloadable()); the caller sends and deletes it. */
    public static function fetch(string $remotePath, string $actor): string
    {
        self::init();
        $local = tempnam(sys_get_temp_dir(), 'bbe-backup-');
        if ($local === false) throw new RuntimeException('No temporary file for the download');
        @chmod($local, 0600);
        try {
            BackupService::storage()->get($remotePath, $local);
        } catch (Throwable $e) {
            @unlink($local);
            throw $e;
        }
        AuditLog::log('backup', 0, null, ['remote_path' => $remotePath], 'Backup downloaded in the admin by ' . $actor);
        return $local;
    }
}

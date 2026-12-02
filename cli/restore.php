<?php
require_once __DIR__ . '/cli-only.php';

/**
 * BareBones Shop — Restore the database (SQLite or MySQL/MariaDB) and stored files from a backup
 *
 * Usage:
 *   php cli/restore.php <remote_path>            Restore from backup at remote_path (relative to the backup storage, as
 *                                                --list prints it; an absolute path to a file in it is accepted too)
 *   php cli/restore.php --latest                 Restore from newest backup (never a pre-restore-snapshot)
 *   php cli/restore.php --list                   List available backups (newest first)
 *   php cli/restore.php --import=<bundle.tar>    Store a backup downloaded from Admin → Backups (checked against its
 *                                                metadata), then restore it (add --files for its files archive too)
 *   php cli/restore.php <path> --skip-snapshot   Don't take a pre-restore-snapshot (DANGEROUS; SQLite only)
 *   php cli/restore.php <path> --quiet           Minimal output (still asks for confirmation without --yes)
 *   php cli/restore.php <path> --yes             Skip interactive confirmation
 *   php cli/restore.php <path> --i-stopped-writers
 *                                                Required for a MySQL/MariaDB (.sql) restore: confirms web
 *                                                traffic, workers and cron are stopped (db_name is dropped
 *                                                and re-imported; anything written meanwhile is lost)
 *   php cli/restore.php <path> --files           Also restore the backup's invoices/uploads/GDPR-salt archive
 *   php cli/restore.php <path> --files-only      Restore only that files archive, not the database
 *   php cli/restore.php <path> --files --force   Overwrite live files whose content differs from the backup
 *
 * Safety: the backup is verified (identity, size, sha256) before anything changes. SQLite is checked
 *         with integrity_check and swapped under the exclusive maintenance gate. MySQL is imported into
 *         the scratch database (backup_mysql_restore_scratch_database) and checked row-for-row first.
 *         A `pre-restore-snapshot` backup of the current database is taken unless --skip-snapshot
 *         (retained, max 5 newest). Files are extracted into a private staging directory by a strict
 *         reader (regular files only, no absolute/../link entries); differing live files are only
 *         overwritten with --force, and files missing from the backup are kept. config.php, themes and
 *         the job queue are never overwritten: a differing file (and a theme file the live themes lack)
 *         goes to this restore's own <backup_recovery_dir>/from-backup/<time>-<random>/.
 */
require_once __DIR__ . '/../src/autoload.php';

$argvLocal = $argv ?? [];
array_shift($argvLocal); // drop script name

$flags = [];
$positional = [];
foreach ($argvLocal as $a) {
    if (str_starts_with($a, '--')) {
        $eq = strpos($a, '=');
        if ($eq !== false) {
            $flags[substr($a, 2, $eq - 2)] = substr($a, $eq + 1);
        } else {
            $flags[substr($a, 2)] = true;
        }
    } else {
        $positional[] = $a;
    }
}

$quiet = isset($flags['quiet']);
$skipSnapshot = isset($flags['skip-snapshot']);
$yes = isset($flags['yes']);
$filesOnly = isset($flags['files-only']);
$withFiles = $filesOnly || isset($flags['files']);
$force = isset($flags['force']);
$writersStopped = isset($flags['i-stopped-writers']);
$emit = static function (string $s) use ($quiet) { if (!$quiet) echo $s . "\n"; };

try {
    // No local reference: restore() must be able to close every connection of this process
    // before the maintenance gate proves no other process holds the SQLite file.
    // R42 (review round 16): started as root in a tree root owns, the backups, the database and the restored files are the
    // private directory owner's work (PrivateOwner::run()); the maintenance window in the application root stays root's.
    try {
        PrivateOwner::run(static fn() => BackupService::init(Db::get()));
    } catch (\Throwable $e) {
        // R50: a restore onto a new MySQL/MariaDB server: db_name is created empty and the backup imported into it.
        if (!Db::isUnknownDatabase($e) || isset($flags['list']) || $filesOnly) throw $e;
        // R51 (low): nothing is created before the refusals and the confirmation below (was: an empty db_name stayed on
        // the server after "no" or a refused run). A missing database is a MySQL/MariaDB restore, so their rules apply.
        if (!$writersStopped || $skipSnapshot) {
            fwrite(STDERR, "REFUSED: db_name does not exist on this MySQL/MariaDB server. A restore into it needs --i-stopped-writers\n"
                . "(stop web traffic, workers and cron first) and keeps the pre-restore-snapshot (no --skip-snapshot).\n");
            exit(1);
        }
        // R53 (review round 53, low): --quiet only shortens the output; only --yes skips the confirmation (a --quiet run
        // created the database and restored into it unasked).
        if (!$yes) {
            echo "db_name does not exist on this MySQL/MariaDB server. Create it empty and restore "
                . ($positional[0] ?? 'the latest backup') . " into it? Type 'yes' to continue: ";
            if (strtolower(trim((string)fgets(STDIN))) !== 'yes') { fwrite(STDERR, "Aborted.\n"); exit(1); }
            $yes = true;
        }
        if (!Db::createMissingMysqlDatabase()) throw $e;
        $emit('Created the empty database db_name on this MySQL/MariaDB server for the restore.');
        PrivateOwner::run(static fn() => BackupService::init(Db::get()));
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Init failed: ' . $e->getMessage() . "\n");
    exit(3);
}

if (isset($flags['list'])) {
    $rows = PrivateOwner::run(static fn(): array => BackupService::list());
    if (!$rows) { $emit('No backups found.'); exit(0); }
    foreach ($rows as $r) {
        $label = (string)($r['meta']['label'] ?? '?');
        // R53 (review round 53, low): the full SHA-256 (the runbook's list to compare before a restore), and the files
        // archive's path, size and SHA-256 too.
        $sha   = (string)($r['meta']['sha256'] ?? '');
        $size  = (int)($r['size'] ?? 0);
        $files = '';
        if (!empty($r['meta']['files_archive'])) {
            $files = isset($r['files_sha256'])
                ? sprintf("\n    files=%s  size=%d  sha256=%s", (string)$r['meta']['files_archive'], (int)$r['files_size'], (string)$r['files_sha256'])
                : sprintf("\n    files=%s  MISSING from the backup storage", (string)$r['meta']['files_archive']);
        }
        $emit(sprintf('%s  size=%d  sha256=%s  label=%s%s', $r['path'], $size, $sha, $label, $files));
    }
    exit(0);
}

$remotePath = null;
if (isset($flags['import'])) {
    // R70 (review round 29, medium 1): a bundle downloaded from Admin → Backups is checked and stored, then restored.
    try {
        $remotePath = PrivateOwner::run(static fn(): string => BackupBundle::import((string)$flags['import']));
    } catch (\Throwable $e) {
        fwrite(STDERR, 'IMPORT FAILED: ' . $e->getMessage() . "\n");
        exit(1);
    }
    $emit("Imported into the backup storage: {$remotePath}");
} elseif (isset($flags['latest'])) {
    // The newest restore point: never a .gz companion and never a pre-restore snapshot (a copy of an earlier live).
    $latest = PrivateOwner::run(static fn(): ?array => BackupService::latestRestorePoint());
    if ($latest === null) { fwrite(STDERR, "No backups available (pre-restore snapshots are restored only by explicit path).\n"); exit(2); }
    $remotePath = (string)$latest['path'];
} else {
    $remotePath = $positional[0] ?? null;
}

if (!$remotePath) {
    fwrite(STDERR, "Usage: php cli/restore.php <remote_path>|--latest|--list|--import=<bundle.tar> [--skip-snapshot] [--quiet] [--yes] [--i-stopped-writers] [--files|--files-only] [--force]\n");
    exit(1);
}
try {
    $remotePath = PrivateOwner::run(static fn(): string => BackupService::storagePath($remotePath));
} catch (\Throwable $e) {
    fwrite(STDERR, 'REFUSED: ' . $e->getMessage() . "\n");
    exit(1);
}
$isMysqlDump = preg_match('/\.sql(?:\.gz)?$/', $remotePath) === 1;
if (!$filesOnly && $isMysqlDump && !$writersStopped) {
    fwrite(STDERR, "REFUSED: a MySQL/MariaDB restore drops and re-imports db_name, discarding anything written while it runs.\n"
        . "Stop web traffic (maintenance page), workers and cron, then re-run with --i-stopped-writers.\n");
    exit(1);
}
if (!$filesOnly && $isMysqlDump && $skipSnapshot) {
    fwrite(STDERR, "REFUSED: --skip-snapshot is not supported for a MySQL/MariaDB restore; the pre-restore-snapshot is the stored copy\n"
        . "of the current database if the restore and its automatic rollback both fail.\n");
    exit(1);
}

$emit("Restoring from: {$remotePath}" . ($filesOnly ? ' (files archive only)' : ($withFiles ? ' (database + files archive)' : '')));
if (!$filesOnly) {
    $emit('Live DB: ' . ($isMysqlDump ? '(MySQL/MariaDB db_name, verified in the scratch database first)' : (PrivateOwner::run(static fn() => BackupService::livePath()) ?: '(unknown)')));
}
if ($skipSnapshot && !$filesOnly) {
    $emit('WARNING: --skip-snapshot — pre-restore-snapshot will NOT be taken.');
}
if ($withFiles && $force) {
    $emit('WARNING: --force — live files that differ from the backup will be overwritten.');
}

if (!$yes) {
    echo "Type 'yes' to continue: ";
    $line = trim((string)fgets(STDIN));
    if (strtolower($line) !== 'yes') { fwrite(STDERR, "Aborted.\n"); exit(1); }
}

// R70 (review round 29, medium 1): the maintenance window, the database and the files archive are one RestoreRun, which
// Admin → Backups runs too.
exit(RestoreRun::run(dirname(__DIR__), $remotePath, [
    'skip_snapshot' => $skipSnapshot, 'files' => $withFiles, 'files_only' => $filesOnly, 'force' => $force, 'writers_stopped' => $writersStopped,
], $emit, static function (string $s): void { fwrite(STDERR, $s); }));

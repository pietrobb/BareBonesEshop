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
if (isset($flags['latest'])) {
    // The newest restore point: never a .gz companion and never a pre-restore snapshot (a copy of an earlier live).
    $latest = PrivateOwner::run(static fn(): ?array => BackupService::latestRestorePoint());
    if ($latest === null) { fwrite(STDERR, "No backups available (pre-restore snapshots are restored only by explicit path).\n"); exit(2); }
    $remotePath = (string)$latest['path'];
} else {
    $remotePath = $positional[0] ?? null;
}

if (!$remotePath) {
    fwrite(STDERR, "Usage: php cli/restore.php <remote_path>|--latest|--list [--skip-snapshot] [--quiet] [--yes] [--i-stopped-writers] [--files|--files-only] [--force]\n");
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

// R23: the shop (503) and the worker stay closed while the database and files are replaced, as during an update. A
// window that an update or migration holds is not taken over; a failed one stays after the restore (it is not fixed).
// Whether that step still runs is told by its lock, not the failed flag: a running step marks its window failed (arm())
// before its first change, so only a failed window that no process holds was left by a dead one.
$root = dirname(__DIR__);
// R24: the step lock first (MaintenanceMode::claim()): checked and entered apart, an update or migration could start in between.
// R26: a step lock that cannot be opened safely (a link, no usable permissions) refuses the restore with its reason; it
// ended in an uncaught exception (exit 255).
try {
    $claimed = MaintenanceMode::claim($root);
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}
if (!$claimed || MaintenanceMode::heldElsewhere($root) || (MaintenanceMode::active($root) && !MaintenanceMode::failed($root))) {
    fwrite(STDERR, 'REFUSED: another maintenance window is open (' . MaintenanceMode::busy($root)
        . "); wait until that update or migration ends, then retry.\n");
    exit(1);
}
$priorMarker = MaintenanceMode::failed($root) ? MaintenanceMode::marker($root) : null;
// R25: the command a failed window names is run again as it was: without --force a killed files restore refused the
// files it had half-written, without --i-stopped-writers a MySQL restore was refused.
$restoreCommand = 'php cli/restore.php ' . escapeshellarg($remotePath) . ($filesOnly ? ' --files-only' : ($withFiles ? ' --files' : ''))
    . ($withFiles && $force ? ' --force' : '') . (!$filesOnly && $writersStopped ? ' --i-stopped-writers' : '');
// R24: a failed window that an interrupted or half-done restore left records what it was replacing (restore_scope: db,
// files or both). A restore of any backup that replaces at least that completes it: it puts back the whole database
// (and files), also from another backup or the pre-restore-snapshot. Less (the database after files) or another step's
// failure (a migration, an update; capability review run 375) stays, carried on under this run's window (pending_other).
// R25: matched on those fields of every failure the window carries (MaintenanceMode::failures()), not its reason text.
$scope = $filesOnly ? 'files' : ($withFiles ? 'both' : 'db');
$covers = static fn(string $done, array $failure): bool => isset($failure['restore_scope'])
    && ($done === 'both' || $done === $failure['restore_scope']);
$prior = $priorMarker !== null ? MaintenanceMode::failures($priorMarker) : [];
$others = array_values(array_filter($prior, static fn(array $f): bool => !isset($f['restore_scope'])));
// A failure of this run must not hide what an earlier restore still left half-done: its window covers that too.
$failScope = $scope;
foreach ($prior as $failure) {
    if (isset($failure['restore_scope']) && !$covers($scope, $failure)) $failScope = 'both';
}
$earlier = $prior !== [] ? '; earlier: ' . implode('; ', array_column($prior, 'reason')) : '';
$failAbout = MaintenanceMode::about(['restore_scope' => $failScope], $others);
MaintenanceMode::enter($root, 'cli/restore.php ' . $remotePath);
// Killed from here on, the shop stays closed with what to run (no finally runs).
MaintenanceMode::arm($root, "cli/restore.php {$remotePath} was interrupted before it finished; check the database and files, then run {$restoreCommand} again"
    . $earlier, $failAbout);
/**
 * End the window. $done: what this run replaced completely (db, files, both; null: nothing). $halfDone: it left something
 * half-replaced. R25: a run that replaced nothing (a corrupt backup, refused files) puts back the window it found, as it
 * was: lifting the earlier restore failure there (same scope) opened the shop on a half-restored database or files.
 */
$endWindow = static function (?string $done, ?string $halfDone, int $pendingMigrations = 0) use ($root, $remotePath, $prior, $priorMarker, $covers, $earlier, $failAbout): void {
    if ($halfDone !== null) {
        MaintenanceMode::fail($root, $halfDone . $earlier, $failAbout);
        fwrite(STDERR, "The shop stays in maintenance (503) until that is resolved.\n");
        return;
    }
    if (!MaintenanceMode::owned($root)) {
        MaintenanceMode::unclaim($root); // another step took the window over meanwhile; it is that step's to lift
        return;
    }
    if ($done === null) {
        if ($priorMarker !== null) {
            MaintenanceMode::restore($root, $priorMarker);
            fwrite(STDERR, "Nothing was replaced; the shop stays in maintenance (503) for: " . (string)($priorMarker['reason'] ?? '') . "\n");
        } else {
            MaintenanceMode::leave($root);
        }
        return;
    }
    $open = array_values(array_filter($prior, static fn(array $f): bool => !$covers($done, $f)));
    // R25: a database older than the code (pending migrations) does not reopen the shop: the code would run on that schema.
    if ($pendingMigrations > 0) {
        $open[] = ['reason' => "cli/migrate.php: the database restored from {$remotePath} has {$pendingMigrations} pending migration(s) — run php cli/migrate.php apply"];
    }
    MaintenanceMode::settle($root, $open);
    if ($open !== []) fwrite(STDERR, 'The shop stays in maintenance (503) for: ' . implode('; ', array_column($open, 'reason')) . "\n");
};
/** Whether a failed restore left something half-replaced (its own automatic rollback failed, or some files are written). */
$leftHalfDone = static fn(Throwable $e): bool => $e->getCode() === MysqlUpdateDatabaseBackup::RESTORE_FAILED_AFTER_DROP
    || str_contains($e->getMessage(), 'automatic rollback failed')
    || preg_match('/\d+ file\(s\) were already written/', $e->getMessage()) === 1;

if (!$filesOnly) {
    try {
        $res = PrivateOwner::run(static fn(): array => BackupService::restore($remotePath, [
            'skip_snapshot'   => $skipSnapshot,
            'writers_stopped' => $writersStopped,
        ]));
    } catch (\Throwable $e) {
        fwrite(STDERR, 'RESTORE FAILED: ' . $e->getMessage() . "\n");
        $endWindow(null, $leftHalfDone($e) ? "cli/restore.php {$remotePath} failed half-way ({$e->getMessage()}); fix the cause and run {$restoreCommand} again" : null);
        exit(4);
    }

    $emit('OK');
    $emit('  integrity:    ' . $res['integrity']);
    $emit('  snapshot:     ' . ($res['snapshot'] ?? '(skipped)'));
    $emit('  applied:      ' . $res['applied_count']);
    $emit('  pending:      ' . $res['pending_count']);
    foreach ([...$res['schema_warnings'], ...($res['numbering_warnings'] ?? [])] as $w) {
        fwrite(STDERR, 'WARNING: ' . $w . "\n");
    }
}

if ($withFiles) {
    try {
        $files = PrivateOwner::run(static fn(): array => BackupService::restoreFiles($remotePath, ['force' => $force]));
    } catch (\Throwable $e) {
        fwrite(STDERR, 'FILES RESTORE FAILED: ' . $e->getMessage() . "\n");
        // The database of a database + files run is replaced already: what it completes is lifted, the files are not.
        $endWindow($filesOnly ? null : 'db', $leftHalfDone($e) ? "cli/restore.php {$remotePath} failed half-way ({$e->getMessage()}); fix the cause and run {$restoreCommand} again" : null,
            $filesOnly ? 0 : (int)$res['pending_count']);
        exit(5);
    }
    $emit('FILES OK ' . $files['archive']);
    $emit('  written:      ' . $files['written']);
    $emit('  unchanged:    ' . $files['unchanged']);
    $emit('  overwritten:  ' . count($files['overwritten']));
    $emit('  set aside:    ' . (count($files['set_aside']) + count($files['quarantined'])));
    $emit('  kept live:    ' . count($files['kept_live']));
    // R65 (review round 25, medium 7): an issued invoice PDF or a sold download that differs from the backup stays, also with --force.
    if ($files['kept_live'] !== []) {
        fwrite(STDERR, 'WARNING: ' . count($files['kept_live']) . ' invoice PDF(s) or downloadable file(s) differ from the backup. The live ones were kept'
            . ($force ? ' (also with --force)' : '') . ': customers and the tax office already have them. The backup\'s copies are in '
            . $files['aside_dir'] . '; replace a live file by hand only if you know it is damaged:' . "\n");
        foreach ($files['kept_live'] as $entry) {
            $where = $files['destinations'][$entry] ?? null;
            fwrite(STDERR, '  ' . ($where === null ? $entry : $where['aside'] . ' -> ' . $where['live']) . "\n");
        }
    }
    // R61 (review round 26, low): each copy with the place the shop reads it from (was: a count and the directory).
    if ($files['set_aside'] !== []) {
        fwrite(STDERR, 'WARNING: ' . count($files['set_aside']) . " file(s) of config.php, stores.json (stores, sellers, IBAN), the shipping settings"
            . " (shipping-methods.json), the e-mail settings (mail.json), the GDPR salt, legal texts, themes or the job queue differ from the live ones or are missing there, and were written to the private directory "
            . $files['aside_dir'] . ", not into the shop. Check where the backup came from, compare them and move in by hand only what you recognise"
            . " (a job runs as soon as it is in the queue; a stores.json sets the bank account of every bank-transfer instruction; a legal"
            . " text is shown unescaped). On a new server the shop refuses to hash personal data until the GDPR salt is moved in:\n");
        foreach ($files['set_aside'] as $entry) {
            $where = $files['destinations'][$entry] ?? null;
            fwrite(STDERR, '  ' . ($where === null ? $entry : $where['aside'] . ' -> ' . $where['live']) . "\n");
        }
    }
    if ($files['quarantined'] !== []) {
        fwrite(STDERR, 'WARNING: ' . count($files['quarantined']) . ' script(s) or server config file(s) in themes/ or uploads/ (' . implode(', ', array_slice($files['quarantined'], 0, 5))
            . (count($files['quarantined']) > 5 ? ', ...' : '') . ') were not restored into the web root but into ' . $files['aside_dir']
            . ". A shop's themes and uploads hold none: check where the backup came from.\n");
    }
    foreach ($files['skipped_sources'] as $name) {
        fwrite(STDERR, "WARNING: files source '{$name}' is not configured here; its archived files were not restored\n");
    }
}
$endWindow($scope, null, $filesOnly ? 0 : (int)$res['pending_count']);
exit(0);

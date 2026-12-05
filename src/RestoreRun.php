<?php
declare(strict_types=1);

/**
 * R70 (review round 29, medium 1): one restore run — the maintenance window, the database, the files archive and what the
 * window says afterwards — for cli/restore.php and Admin → Backups alike (a merchant without a command line had no way to
 * restore). BackupService is initialised by the caller; the refusals and the confirmation stay with the caller too.
 */
final class RestoreRun
{
    /**
     * @param array{skip_snapshot?: bool, files?: bool, files_only?: bool, force?: bool, writers_stopped?: bool, migrate?: bool, admin?: bool} $opts
     *        migrate: apply the pending migrations of an older backup in the same window (the admin: no cli/migrate.php);
     *        admin: run from Admin → Backups (a failed window names that action as well)
     * @param Closure(string): void $emit progress (stdout of the CLI; without a trailing newline)
     * @param Closure(string): void $warn warnings and errors (stderr of the CLI; with a trailing newline)
     * @return int the CLI's exit code: 0 done, 1 refused, 4 database restore failed, 5 files restore failed
     */
    public static function run(string $root, string $remotePath, array $opts, Closure $emit, Closure $warn): int
    {
        $skipSnapshot = (bool)($opts['skip_snapshot'] ?? false);
        $filesOnly = (bool)($opts['files_only'] ?? false);
        $withFiles = $filesOnly || (bool)($opts['files'] ?? false);
        $force = (bool)($opts['force'] ?? false);
        $writersStopped = (bool)($opts['writers_stopped'] ?? false);
        $migrate = (bool)($opts['migrate'] ?? false);

        // R23: the shop (503) and the worker stay closed while the database and files are replaced, as during an update. A
        // window that an update or migration holds is not taken over; a failed one stays after the restore (it is not fixed).
        // Whether that step still runs is told by its lock, not the failed flag: a running step marks its window failed (arm())
        // before its first change, so only a failed window that no process holds was left by a dead one.
        // R24: the step lock first (MaintenanceMode::claim()): checked and entered apart, an update or migration could start in between.
        // R26: a step lock that cannot be opened safely (a link, no usable permissions) refuses the restore with its reason; it
        // ended in an uncaught exception (exit 255).
        try {
            $claimed = MaintenanceMode::claim($root);
        } catch (\Throwable $e) {
            $warn('ERROR: ' . $e->getMessage() . "\n");
            return 1;
        }
        if (!$claimed || MaintenanceMode::heldElsewhere($root) || (MaintenanceMode::active($root) && !MaintenanceMode::failed($root))) {
            $warn('REFUSED: another maintenance window is open (' . MaintenanceMode::busy($root)
                . "); wait until that update or migration ends, then retry.\n");
            return 1;
        }
        // R70 (capability review run 772): the window of a command-line restore is no admin's to finish from Admin → Backups.
        if (!(bool)($opts['admin'] ?? false)) AdminRecoveryLogin::clear($root);
        $priorMarker = MaintenanceMode::failed($root) ? MaintenanceMode::marker($root) : null;
        // R25: the command a failed window names is run again as it was: without --force a killed files restore refused the
        // files it had half-written, without --i-stopped-writers a MySQL restore was refused.
        $restoreCommand = 'php cli/restore.php ' . escapeshellarg($remotePath) . ($filesOnly ? ' --files-only' : ($withFiles ? ' --files' : ''))
            . ($withFiles && $force ? ' --force' : '') . (!$filesOnly && $writersStopped ? ' --i-stopped-writers' : '');
        // R70 (capability review run 770): a run from Admin → Backups names that too (the admin reaches it in this window).
        if ((bool)($opts['admin'] ?? false)) {
            $restoreCommand .= " (or, without a command line: Admin → Backups, restore {$remotePath}" . ($withFiles ? ' with its files' : '') . ')';
        }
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
        $endWindow = static function (?string $done, ?string $halfDone, int $pendingMigrations = 0) use ($root, $remotePath, $prior, $priorMarker, $covers, $earlier, $failAbout, $warn): void {
            if ($halfDone !== null) {
                MaintenanceMode::fail($root, $halfDone . $earlier, $failAbout);
                $warn("The shop stays in maintenance (503) until that is resolved.\n");
                return;
            }
            if (!MaintenanceMode::owned($root)) {
                MaintenanceMode::unclaim($root); // another step took the window over meanwhile; it is that step's to lift
                return;
            }
            if ($done === null) {
                if ($priorMarker !== null) {
                    MaintenanceMode::restore($root, $priorMarker);
                    $warn("Nothing was replaced; the shop stays in maintenance (503) for: " . (string)($priorMarker['reason'] ?? '') . "\n");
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
            if ($open !== []) $warn('The shop stays in maintenance (503) for: ' . implode('; ', array_column($open, 'reason')) . "\n");
        };
        /** Whether a failed restore left something half-replaced (its own automatic rollback failed, or some files are written). */
        $leftHalfDone = static fn(Throwable $e): bool => $e->getCode() === MysqlUpdateDatabaseBackup::RESTORE_FAILED_AFTER_DROP
            || str_contains($e->getMessage(), 'automatic rollback failed')
            || preg_match('/\d+ file\(s\) were already written/', $e->getMessage()) === 1;

        $pending = 0;
        if (!$filesOnly) {
            try {
                $res = PrivateOwner::run(static fn(): array => BackupService::restore($remotePath, [
                    'skip_snapshot'   => $skipSnapshot,
                    'writers_stopped' => $writersStopped,
                    'snapshot_trigger' => (bool)($opts['admin'] ?? false) ? BackupService::ADMIN_RESTORE_TRIGGER : 'auto',
                ]));
            } catch (\Throwable $e) {
                $warn('RESTORE FAILED: ' . $e->getMessage() . "\n");
                $endWindow(null, $leftHalfDone($e) ? "cli/restore.php {$remotePath} failed half-way ({$e->getMessage()}); fix the cause and run {$restoreCommand} again" : null);
                return 4;
            }

            $emit('OK');
            $emit('  integrity:    ' . $res['integrity']);
            $emit('  snapshot:     ' . ($res['snapshot'] ?? '(skipped)'));
            $emit('  applied:      ' . $res['applied_count']);
            $emit('  pending:      ' . $res['pending_count']);
            $pending = (int)$res['pending_count'];
            // R70: the admin brings an older backup's schema up to the code here; a migration that fails keeps the window
            // with what to run, as a restore from the command line leaves it.
            if ($migrate && $pending > 0) {
                try {
                    $applied = PrivateOwner::run(static fn(): array => (new Migrator())->apply());
                    $emit('  migrated:     ' . count($applied));
                    $pending = 0;
                } catch (\Throwable $e) {
                    $warn('MIGRATION FAILED: ' . $e->getMessage() . "\n");
                }
            }
            foreach ([...$res['schema_warnings'], ...($res['numbering_warnings'] ?? [])] as $w) {
                if ($pending === 0 && str_starts_with((string)$w, 'Restored DB has older schema')) continue;
                $warn('WARNING: ' . $w . "\n");
            }
        }

        if ($withFiles) {
            try {
                $files = PrivateOwner::run(static fn(): array => BackupService::restoreFiles($remotePath, ['force' => $force]));
            } catch (\Throwable $e) {
                $warn('FILES RESTORE FAILED: ' . $e->getMessage() . "\n");
                // The database of a database + files run is replaced already: what it completes is lifted, the files are not.
                $endWindow($filesOnly ? null : 'db', $leftHalfDone($e) ? "cli/restore.php {$remotePath} failed half-way ({$e->getMessage()}); fix the cause and run {$restoreCommand} again" : null,
                    $pending);
                return 5;
            }
            $emit('FILES OK ' . $files['archive']);
            $emit('  written:      ' . $files['written']);
            $emit('  unchanged:    ' . $files['unchanged']);
            $emit('  overwritten:  ' . count($files['overwritten']));
            $emit('  set aside:    ' . (count($files['set_aside']) + count($files['quarantined'])));
            $emit('  kept live:    ' . count($files['kept_live']));
            // R65 (review round 25, medium 7): an issued invoice PDF or a sold download that differs from the backup stays, also with --force.
            if ($files['kept_live'] !== []) {
                $warn('WARNING: ' . count($files['kept_live']) . ' invoice PDF(s) or downloadable file(s) differ from the backup. The live ones were kept'
                    . ($force ? ' (also with --force)' : '') . ': customers and the tax office already have them. The backup\'s copies are in '
                    . $files['aside_dir'] . '; replace a live file by hand only if you know it is damaged:' . "\n");
                foreach ($files['kept_live'] as $entry) {
                    $where = $files['destinations'][$entry] ?? null;
                    $warn('  ' . ($where === null ? $entry : $where['aside'] . ' -> ' . $where['live']) . "\n");
                }
            }
            // R61 (review round 26, low): each copy with the place the shop reads it from (was: a count and the directory).
            if ($files['set_aside'] !== []) {
                $warn('WARNING: ' . count($files['set_aside']) . " file(s) of config.php, stores.json (stores, sellers, IBAN), the shipping settings"
                    . " (shipping-methods.json), the e-mail settings (mail.json), the GDPR salt, legal texts, themes or the job queue differ from the live ones or are missing there, and were written to the private directory "
                    . $files['aside_dir'] . ", not into the shop. Check where the backup came from, compare them and move in by hand only what you recognise"
                    . " (a job runs as soon as it is in the queue; a stores.json sets the bank account of every bank-transfer instruction; a legal"
                    . " text is shown unescaped). On a new server the shop refuses to hash personal data until the GDPR salt is moved in:\n");
                foreach ($files['set_aside'] as $entry) {
                    $where = $files['destinations'][$entry] ?? null;
                    $warn('  ' . ($where === null ? $entry : $where['aside'] . ' -> ' . $where['live']) . "\n");
                }
            }
            if ($files['quarantined'] !== []) {
                $warn('WARNING: ' . count($files['quarantined']) . ' script(s) or server config file(s) in themes/ or uploads/ (' . implode(', ', array_slice($files['quarantined'], 0, 5))
                    . (count($files['quarantined']) > 5 ? ', ...' : '') . ') were not restored into the web root but into ' . $files['aside_dir']
                    . ". A shop's themes and uploads hold none: check where the backup came from.\n");
            }
            foreach ($files['skipped_sources'] as $name) {
                $warn("WARNING: files source '{$name}' is not configured here; its archived files were not restored\n");
            }
        }
        $endWindow($scope, null, $pending);
        return 0;
    }
}

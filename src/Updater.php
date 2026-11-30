<?php

final class Updater
{
    private const STATE_FILE = 'installed.json';
    // stores.json is the merchant's (since 2.1 git tracks only stores.example.json): no package may write or delete it.
    private const PROTECTED_FILES = ['.env', 'config.php', '.barebones-version.json', 'stores.json', MaintenanceMode::LOCK_FILE . MaintenanceMode::HELD_SUFFIX, MaintenanceMode::FILE, MaintenanceMode::LOCK_FILE];
    private const PROTECTED_PREFIXES = [
        '.git/', '.worktrees/', '.claude/', '.playwright-mcp/',
        'cache/', 'db/', 'extensions/', 'jobs/', 'logs/', 'storage/', 'uploads/',
    ];

    /** Tables whose MAX(id) at snapshot time shows what a database rollback throws away. */
    // R15: invoices (credit notes are invoices of type credit_note) and refunds are counted too: a rollback discarding
    // them must say so, and their numbers must not be issued again (see numberingHighWater()).
    // R16: customers too (accounts registered during the update vanish with the rollback). Each snapshot records the
    // list it tracked (high_water_tables), so a table an older snapshot never tracked is reported unknown, not skipped.
    private const HIGH_WATER_TABLES = ['orders', 'payment_transactions', 'invoices', 'order_refunds', 'customers'];
    /** Document number series: the current one, and the legacy one the migration window still numbers from. */
    private const NUMBERING_TABLES = [
        'invoice_number_counters' => ['store_id', 'type', 'year', 'prefix'],
        'invoice_counters' => ['year', 'prefix'],
    ];

    private string $root;
    private string $stateDirectory;
    private ?PDO $database;
    private $migrationRunner;
    private ?UpdateDatabaseBackup $databaseBackup;
    private ?ThemeUpgradeGate $themeGate;
    /** config.php of the installation; check() and apply() refuse what doctor() reports as FAIL in it (R17). */
    private ?array $config;
    private $lockHandle = null;
    private ?string $finisher = null;

    public function __construct(
        string $root,
        string $stateDirectory,
        ?PDO $database = null,
        ?callable $migrationRunner = null,
        ?UpdateDatabaseBackup $databaseBackup = null,
        ?ThemeUpgradeGate $themeGate = null,
        ?array $config = null
    ) {
        $realRoot = realpath($root);
        if ($realRoot === false || !is_dir($realRoot) || is_link($realRoot)) {
            throw new InvalidArgumentException("Application root not found: {$root}");
        }
        $this->root = rtrim($realRoot, DIRECTORY_SEPARATOR);
        $this->stateDirectory = $this->absolutePath($stateDirectory);
        $asRoot = PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid') && posix_geteuid() === 0 && function_exists('cli_not_root_only');
        if ($asRoot) self::assertRootMayCreate($this->stateDirectory);
        $this->ensureDirectory($this->stateDirectory, 0750);
        $realStateDirectory = realpath($this->stateDirectory);
        if ($realStateDirectory === false || is_link($this->stateDirectory)) {
            throw new RuntimeException('Update state directory cannot be resolved safely');
        }
        $this->stateDirectory = rtrim($realStateDirectory, DIRECTORY_SEPARATOR);
        if ($this->isInside($this->stateDirectory, $this->root)) {
            throw new RuntimeException('Update state directory must be outside the public application root');
        }
        self::assertStateAccessible($this->stateDirectory);
        // R28 (finding 5): root keeps root only in a tree no other account can change (cli/cli-only.php), but the update
        // directory was not checked: in the private directory the web user writes (SQLite), it put code into a snapshot,
        // a rollback installed it root:root and the next step ran it as root. Root needs that directory to be root's too.
        if ($asRoot) {
            $why = cli_not_root_only($this->stateDirectory);
            if ($why !== null) {
                throw new RuntimeException("REFUSED: this step runs as root, but the update directory is not root's alone: {$why},"
                    . ' and root would install the files it holds. Run the step as the owner of the application root, or set'
                    . ' update_storage_dir to a directory only root can write (not under a directory the web user writes).');
            }
        }
        $this->database = $database;
        $this->migrationRunner = $migrationRunner;
        $this->databaseBackup = $databaseBackup;
        $this->themeGate = $themeGate;
        $this->config = $config;
    }

    public static function isProtectedPath(string $path): bool
    {
        $comparable = strtolower(str_replace('\\', '/', $path));
        if (in_array($comparable, self::PROTECTED_FILES, true)) {
            return true;
        }
        foreach (self::PROTECTED_PREFIXES as $prefix) {
            if (str_starts_with($comparable, $prefix)) {
                return true;
            }
        }
        return false;
    }

    public function hasInstalledState(): bool
    {
        return is_file($this->statePath());
    }

    /**
     * R66 (review 26, low): the release a tree is, by its CHANGELOG.md — the version of the first "## X.Y.Z — date" heading
     * when no "## Unreleased" comes before it (a release archive); null for a development tree or no changelog. A shop
     * installed over the web from a plain release recorded no version, and its first update stopped at "run baseline".
     */
    public static function treeReleaseVersion(string $root): ?string
    {
        $handle = @fopen($root . '/CHANGELOG.md', 'rb');
        if ($handle === false) return null;
        try {
            for ($i = 0; $i < 200 && ($line = fgets($handle)) !== false; $i++) {
                if (!str_starts_with($line, '## ')) continue;
                return preg_match('/^## v?([0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.+-]*) +(?:—|-) /u', $line, $m) === 1 ? $m[1] : null;
            }
            return null;
        } finally {
            fclose($handle);
        }
    }

    public function baseline(string $version): array
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\-]{0,63}$/', $version)) {
            throw new InvalidArgumentException('Invalid baseline version');
        }
        $this->lock();
        try {
            if (is_file($this->statePath())) {
                throw new RuntimeException('Installed version state already exists; baseline cannot overwrite it');
            }
            $state = [
                'version' => $version,
                'baselined_at' => gmdate('c'),
            ];
            $this->writeJsonAtomic($this->statePath(), $state);
            return $state;
        } finally {
            $this->unlock();
        }
    }

    public function check(UpdatePackage $package): array
    {
        $ready = [];
        $current = [];
        $conflicts = [];
        $blockers = [];
        $warnings = [];

        $state = $this->readState();
        $installedVersion = is_string($state['version'] ?? null) ? $state['version'] : null;
        $baseVersion = $package->baseVersion();
        // R66: no recorded version, but the tree is the very release the package updates: taken from its CHANGELOG.md
        // (the files are still checked against the package's hashes below).
        if ($installedVersion === null && $baseVersion !== null && self::treeReleaseVersion($this->root) === $baseVersion) {
            $installedVersion = $baseVersion;
            $warnings[] = "Installed version {$baseVersion} taken from CHANGELOG.md (no version was recorded at install)";
        }
        if ($installedVersion !== null && $baseVersion !== null && $installedVersion !== $baseVersion) {
            $blockers[] = "Installed version {$installedVersion} does not match package base version {$baseVersion}";
        } elseif ($installedVersion === null && $baseVersion !== null) {
            $blockers[] = "Installed version is unknown; run baseline --version={$baseVersion} only after identifying the deployed release";
        } elseif ($installedVersion === null) {
            $warnings[] = 'Package and installation are unversioned; file hashes are the only compatibility check';
        }

        if ($package->runsMigrations()) {
            if ($this->database === null) {
                $blockers[] = 'Package contains migrations but no database connection is available';
            } else {
                $driver = (string)$this->database->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'mysql' && $this->databaseBackup === null) {
                    $blockers[] = 'MySQL migration packages require a configured dump/restore adapter and disposable probe database';
                } elseif (!in_array($driver, ['sqlite', 'mysql'], true)) {
                    $blockers[] = "Migration packages do not support database driver {$driver}";
                }
                if ($this->migrationRunner === null) {
                    $blockers[] = 'Package contains migrations but no migration runner is configured';
                }
                $dumpProblem = $driver === 'mysql' && $this->databaseBackup instanceof MysqlUpdateDatabaseBackup ? $this->databaseBackup->dumpClientProblem() : null;
                if ($dumpProblem !== null) $blockers[] = $dumpProblem;
                elseif ($driver === 'mysql' && $this->databaseBackup instanceof MysqlUpdateDatabaseBackup
                    && ($dumpWarning = $this->databaseBackup->dumpClientWarning()) !== null) $warnings[] = $dumpWarning;
            }
        }

        // R17: what doctor reports as FAIL in config.php (private paths in the web root, a v1.x stores.json without
        // private_runtime_dir) blocks check and apply too; its warnings are shown with them.
        foreach ($this->config === null ? [] : $this->configChecks($this->config) as $configCheck) {
            if ($configCheck['level'] === 'fail') $blockers[] = 'Doctor FAIL (' . $configCheck['name'] . '): ' . $configCheck['message'];
            elseif ($configCheck['level'] === 'warn') $warnings[] = $configCheck['message'];
        }

        // New core + installed themes/stores.json/store overrides, rendered before anything changes.
        $themeContract = null;
        if ($this->themeGate === null) {
            $warnings[] = 'Theme checkout contract was not verified: this updater instance has no theme gate';
        } else {
            $themeContract = $this->themeGate->evaluate($this->root, $package);
            if ($themeContract['status'] !== 'GO') {
                foreach ($themeContract['failures'] as $failure) {
                    $blockers[] = 'Theme checkout contract: ' . $failure;
                }
                // R29: a probe that could not check (not started, refused root, no verdict) is not a theme that breaks checkout.
                $blockers[] = $themeContract['verdict'] === false
                    ? 'Theme checkout contract not verified: the probe of ' . $package->version() . ' could not check the themes'
                        . ' (reason above, not a theme problem). Fix that, then rerun check'
                    : 'Theme checkout contract NO-GO: the installed theme/store blocks named above would break checkout with '
                        . $package->version() . '. Update them in the installation (or ship the fix in the package), then rerun check';
            }
        }

        foreach ($package->entries() as $entry) {
            $path = $entry['path'];
            if (self::isProtectedPath($path)) {
                $conflicts[$path] = 'protected deployment path';
                continue;
            }
            try {
                $target = $this->targetPath($path, true);
            } catch (Throwable $e) {
                $conflicts[$path] = $e->getMessage();
                continue;
            }
            $exists = is_file($target) && !is_link($target);
            $actual = $exists ? hash_file('sha256', $target) : null;
            if ($actual === false) {
                $conflicts[$path] = 'cannot hash installed file';
                continue;
            }
            if (file_exists($target) && !$exists) {
                $conflicts[$path] = 'installed path is not a regular file';
                continue;
            }

            $previous = $entry['previous_sha256'] ?? null;
            if ($entry['action'] === 'write') {
                if ($actual !== null && hash_equals($entry['sha256'], $actual)) {
                    $current[] = $path;
                } elseif (($previous === null && $actual === null)
                    || ($previous !== null && $actual !== null && hash_equals($previous, $actual))) {
                    $ready[] = $path;
                } else {
                    $conflicts[$path] = $actual === null
                        ? 'installed file is missing but package expects the base file'
                        : 'installed file was locally modified';
                }
            } else {
                if ($actual === null) {
                    $current[] = $path;
                } elseif ($previous !== null && hash_equals($previous, $actual)) {
                    $ready[] = $path;
                } else {
                    $conflicts[$path] = 'installed file was locally modified';
                }
            }
        }

        return [
            'version' => $package->version(),
            'base_version' => $baseVersion,
            'installed_version' => $installedVersion,
            'ready' => $ready,
            'current' => $current,
            'conflicts' => $conflicts,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'theme_contract' => $themeContract,
            'can_apply' => !$conflicts && !$blockers,
        ];
    }

    public function backup(UpdatePackage $package): array
    {
        $this->lock();
        try {
            $report = $this->check($package);
            $this->assertApplicable($report);
            // R27: a manual backup taken during a failed window holds what that failure left half-done, like an update's.
            return $this->createSnapshot($package, $report, 'manual-backup', MaintenanceMode::failures(MaintenanceMode::marker($this->root)));
        } finally {
            $this->unlock();
        }
    }

    public function apply(UpdatePackage $package): array
    {
        $this->lock();
        $snapshot = null;
        $staged = [];
        $mutated = false;
        $halfDone = null;
        $entered = false;
        $installed = false;
        $keepClosed = null;
        $finish = '';
        $this->claimStep();
        $prior = $this->priorMaintenance();
        try {
            $report = $this->check($package);
            $this->assertApplicable($report);
            // From the snapshot on, no web request or worker writes: the snapshot stays consistent and nobody runs
            // a mix of old and new files against a half-migrated database (T20).
            MaintenanceMode::enter($this->root, 'update ' . $package->version());
            $entered = true;
            $snapshot = $this->createSnapshot($package, $report, 'pre-update', self::openFailures($prior));
            $report = $this->check($package);
            $this->assertApplicable($report);

            // The package was verified when it was opened, possibly minutes ago (the MySQL dump
            // runs in between). Stage every write and re-hash the staged copy against the signed
            // manifest before touching a single installed file.
            $ready = array_values(array_filter(
                $package->entries(),
                static fn(array $entry): bool => in_array($entry['path'], $report['ready'], true)
            ));
            foreach ($ready as $entry) {
                $this->assertEntryStillApplicable($entry);
                if ($entry['action'] === 'write') {
                    $staged[$entry['path']] = $this->stageVerifiedFile(
                        $package->payloadPath($entry['path']),
                        $this->targetPath($entry['path'], false),
                        $entry['sha256'],
                        $entry['path']
                    );
                }
            }

            // R23: an updater killed from here on (no finally runs) leaves the shop closed with the rollback to run.
            // R25: on top of a failed window (a migration stopped half-way) that failure is carried on under this one: the
            // rollback this marker names restores code only for an update without migrations and must not reopen the shop.
            $finish = $this->finisherCommand((string)$snapshot['id'], true);
            MaintenanceMode::arm($this->root, "update {$package->version()} was interrupted before it finished; run {$finish}",
                self::carry($prior, $snapshot['id'], true));
            $mutated = true;
            foreach ($ready as $entry) {
                if ($entry['action'] === 'write') {
                    $this->commitStagedFile($staged[$entry['path']], $this->targetPath($entry['path'], false));
                    unset($staged[$entry['path']]);
                } else {
                    $this->deleteFile($entry['path']);
                }
            }

            if ($package->runsMigrations()) {
                // R65 (review round 25, low): the jobs the migrations queue (a file queue lives outside the database) are
                // recorded with the snapshot, so a rollback of its database discards those still waiting. Was: a rolled
                // back update left e.g. sales_daily_build queued for a schema without its tables.
                $waiting = self::pendingJobs();
                try {
                    ($this->migrationRunner)();
                } finally {
                    $queued = $waiting !== null ? array_values(array_diff(self::pendingJobs() ?? [], $waiting)) : [];
                    if ($queued !== []) $this->recordQueuedJobs((string)$snapshot['id'], $queued);
                }
            }

            $state = [
                'version' => $package->version(),
                'base_version' => $package->baseVersion(),
                'installed_at' => gmdate('c'),
                'snapshot' => $snapshot['id'],
            ];
            $this->writeJsonAtomic($this->statePath(), $state);
            $this->setSnapshotStatus($snapshot['id'], 'applied');
            $result = [
                'version' => $package->version(),
                'snapshot' => $snapshot['id'],
                'changed' => count($report['ready']),
                'already_current' => count($report['current']),
                'retired' => $this->retireObsoleteFiles($snapshot['id']),
            ];
            // R19: a failed window found before (a migration stopped half-way) is lifted only by an update that ran the
            // migrations; one of code only left the schema as it was and keeps the shop closed for what the marker says.
            $keepClosed = self::windowKept($prior, null, $package->runsMigrations());
            if ($keepClosed !== []) $result['still_closed'] = $keepClosed[0]['reason'];
            $installed = true;
            return $result;
        } catch (Throwable $e) {
            foreach ($staged as $temporary) {
                @unlink($temporary);
            }
            if (is_array($snapshot) && isset($snapshot['id']) && !$mutated) {
                // Nothing installed and no migration ran: restoring files or a database dump
                // over an untouched installation would only add risk.
                $this->setSnapshotStatus($snapshot['id'], 'aborted', $e->getMessage());
            } elseif (is_array($snapshot) && isset($snapshot['id'])) {
                // Counted before the restore wipes them: writes since the snapshot that the rollback discards.
                $discarded = $this->discardedWrites($snapshot);
                $numbering = $this->numberingHighWater();
                try {
                    $restored = $this->restoreSnapshot($snapshot['id'], true, $numbering);
                    $this->setSnapshotStatus($snapshot['id'], 'auto-rolled-back', $e->getMessage(), $discarded);
                } catch (Throwable $rollbackError) {
                    $halfDone = "update {$package->version()} failed and its automatic rollback failed; run {$finish}";
                    throw new RuntimeException(
                        'Update failed: ' . $e->getMessage() . '; automatic rollback also failed: ' . $rollbackError->getMessage()
                            . "; once that is resolved run: {$finish}",
                        0,
                        $e
                    );
                }
                $notice = $this->reportDiscardedWrites($discarded, 'automatic rollback', $restored['numbering_raised']);
                if ($notice !== null) {
                    throw new RuntimeException($e->getMessage() . '; ' . $notice, 0, $e);
                }
            }
            throw $e;
        } finally {
            // R17: files or schema left half-way keep the shop closed until a rollback or update succeeds.
            // R18: only a successful update lifts the window. One refused before maintenance leaves the marker
            // alone; one that changed nothing (or was rolled back) restores the window there was before (a failed one,
            // or the fresh marker of an updater killed half-way) or none.
            if ($halfDone !== null) {
                MaintenanceMode::fail($this->root, $halfDone, self::carry($prior, (string)$snapshot['id'], true));
            } elseif ($entered && !MaintenanceMode::owned($this->root)) {
                // R23: another step took the window over meanwhile; it is that step's to lift.
            } elseif ($installed) {
                MaintenanceMode::settle($this->root, $keepClosed ?? []);
            } elseif ($entered) {
                $this->restoreMaintenance($prior);
            }
            if ($halfDone === null) $this->dropFinisher(); // killed, or the rollback failed: .maintenance names it
            MaintenanceMode::unclaim($this->root);
            $this->unlock();
        }
    }

    /**
     * R24: the step lock update, rollback, cli/migrate.php apply and cli/restore.php share, taken before the window is
     * looked at: checked and entered apart, a migration could enter between and lift the window of this running update.
     */
    private function claimStep(): void
    {
        try {
            $claimed = MaintenanceMode::claim($this->root);
        } catch (Throwable $e) {
            $this->unlock();
            throw $e;
        }
        if (!$claimed) {
            $this->unlock();
            throw new RuntimeException('Another maintenance window is open (' . MaintenanceMode::busy($this->root)
                . '); wait until that step ends, then retry');
        }
    }

    /**
     * The window that keeps the shop closed before this step: a failed one, or the fresh marker of an updater killed
     * half-way (its files may be half-written). Null when the shop is open.
     * @return array{marker: array}|null
     */
    private function priorMaintenance(): ?array
    {
        if (!MaintenanceMode::active($this->root)) return null;
        // R23: a window another process holds open (cli/migrate.php running) is not taken over: lifted at the end of
        // this step, it opened the shop while that migration still ran. Held is held, failed-marked or not: a running
        // step marks its window failed (arm()) before its first change; only an unheld failed window is a dead run's.
        if (MaintenanceMode::heldElsewhere($this->root)) {
            MaintenanceMode::unclaim($this->root);
            $this->unlock();
            throw new RuntimeException('Another maintenance window is open (' . (string)(MaintenanceMode::marker($this->root)['reason'] ?? '')
                . '); wait until that step ends, then retry');
        }
        return ['marker' => MaintenanceMode::marker($this->root)];
    }

    /**
     * The failures of a failed window found before a successful update or rollback ($snapshotId) that this step leaves
     * open ([] when it lifts the window). A migration stopped half-way is lifted by a step that ran the migrations or
     * restored the database ($resetsSchema); one of code only left that schema as it was. R21: a half-done update or
     * rollback is lifted only by the rollback of the snapshot the marker names: a rollback of code only of another
     * snapshot opened a shop whose files and database were still half-restored.
     * R25: every failure the window carries counts (MaintenanceMode::failures()), matched on its fields: a restore's reason
     * that quoted "; earlier: … --snapshot=X" let a rollback of code only of X lift a half-restored database. A restore
     * left half-done is completed by a restore only.
     * @return list<array{reason: string}>
     */
    private static function windowKept(?array $prior, ?string $snapshotId, bool $resetsSchema): array
    {
        $failures = $prior !== null ? MaintenanceMode::failures($prior['marker']) : [];
        return array_values(array_filter($failures, static fn(array $f): bool => isset($f['restore_scope'])
            || (isset($f['rollback_snapshot']) ? $f['rollback_snapshot'] !== $snapshotId
                : !$resetsSchema || in_array($snapshotId, $f['before_snapshots'] ?? [], true))));
    }

    /**
     * R25: the marker fields of this step's failed window (rollback $snapshotId), carrying the failures of the window found
     * before it (but the one this rollback runs again): arm() replaced that marker and dropped them, so the rollback the
     * new one names reopened the shop over a schema a migration had stopped half-way on.
     */
    private static function carry(?array $prior, string $snapshotId, bool $takenAfter = false): array
    {
        $failures = $prior !== null ? MaintenanceMode::failures($prior['marker']) : [];
        $carried = [];
        foreach ($failures as $f) {
            if (($f['rollback_snapshot'] ?? null) === $snapshotId) continue;
            // An update's snapshot ($takenAfter) was taken over this failed migration: its database holds that schema, so
            // its rollback does not complete the migration (windowKept()).
            if ($takenAfter && !isset($f['restore_scope']) && !isset($f['rollback_snapshot'])) {
                $f['before_snapshots'] = array_values(array_unique(array_merge($f['before_snapshots'] ?? [], [$snapshotId])));
            }
            $carried[] = $f;
        }
        return MaintenanceMode::about(['rollback_snapshot' => $snapshotId], $carried);
    }

    /** Back to the window there was before a step that changed nothing: any window that kept the shop closed stays. */
    private function restoreMaintenance(?array $prior): void
    {
        if ($prior !== null) {
            MaintenanceMode::restore($this->root, $prior['marker']);
        } else {
            MaintenanceMode::leave($this->root);
        }
    }

    /**
     * Delete all but the newest $keep (at least 1) 'pre-update' snapshots with a database copy or dump, and as many of
     * those of code only: they would otherwise pile up with every update (and keep erased personal data forever).
     * The snapshot of the installed release is never deleted; 'manual-backup' snapshots are kept the same way.
     * @return list<string> ids of the deleted snapshots
     */
    public function pruneSnapshots(int $keep): array
    {
        $this->lock();
        try {
            $installed = (string)($this->readJson($this->statePath())['snapshot'] ?? '');
            // R22: the snapshot whose rollback a failed window names stays; deleted, the shop could never reopen.
            // R25: also those the failed window carries under its own.
            $due = array_column(MaintenanceMode::failures(MaintenanceMode::marker($this->root)), 'rollback_snapshot');
            $kept = [];
            $prunable = [];
            $chain = [];
            foreach ($this->listSnapshots() as $snapshot) { // newest first
                $id = (string)($snapshot['id'] ?? '');
                // Manual `update.php backup` snapshots are full copies too: the newest $keep of each kind stay.
                $reason = (string)($snapshot['reason'] ?? '');
                if (!in_array($reason, ['pre-update', 'manual-backup'], true) || !preg_match('/^\d{14}-[0-9a-f]{12}$/', $id)) continue;
                // R21: snapshots of updates of code only hold no database; counted with the others, three such updates
                // (or their rollbacks) deleted the only database snapshot. The newest $keep with a database stay too.
                $kind = $reason . (is_array($snapshot['database'] ?? null) ? ':database' : ':files');
                $kept[$kind] = ($kept[$kind] ?? 0) + 1;
                $prunable[$id] = $kept[$kind] > max(1, $keep) && $id !== $installed && !in_array($id, $due, true);
                if ($reason === 'pre-update' && in_array($snapshot['status'] ?? '', ['prepared', 'applied'], true)) $chain[] = $id;
            }
            // R23: a rollback restores only its own update's files, newest first. Deleting a code-only snapshot between
            // two kept ones left the older rollback reachable, and the deleted update's files stayed: a mix of releases.
            // Every still-installed update newer than the oldest kept one stays.
            $keepNewer = false;
            foreach (array_reverse($chain) as $id) { // oldest first
                $keepNewer = $keepNewer || !$prunable[$id];
                if ($keepNewer) $prunable[$id] = false;
            }
            $deleted = array_keys(array_filter($prunable));
            foreach ($deleted as $id) $this->removeTree($this->snapshotDirectory($id));
            // R29: copies of the updater left by a step killed while making one, or of a snapshot that is gone. R30 (low): a
            // step killed after making its copy but before .maintenance named it, or after it completed but before it
            // dropped it, left one for good. Every step makes its copy under this lock, so only the copies .maintenance
            // names (the command that finishes a half-done step) are still needed.
            $marker = (string)@file_get_contents(MaintenanceMode::path($this->root));
            foreach (glob(self::globQuote($this->finishersDirectory()) . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $copy) {
                $id = substr(basename($copy), 0, 27);
                $stale = str_ends_with($copy, '.partial') || !is_dir($this->snapshotDirectory($id)) || !str_contains($marker, basename($copy));
                if ($stale && !$this->isInside((string)realpath(dirname(__DIR__)), $copy)) $this->removeTree($copy);
            }
            return $deleted;
        } finally {
            $this->unlock();
        }
    }

    /**
     * Restores code and, for a migration update, the database snapshot. That discards every database write since
     * the snapshot (orders, payments, customers, stock), so it is refused unless $acceptDataLoss confirms it.
     */
    public function rollback(string $snapshotId, bool $force = false, bool $acceptDataLoss = false): array
    {
        $this->lock();
        $entered = false;
        $touched = false;
        $restored = false;
        $halfDone = null;
        $stillClosed = null;
        $this->claimStep();
        $prior = $this->priorMaintenance();
        try {
            $metadata = $this->snapshotMetadata($snapshotId);
            $this->assertNoLaterUpdate($metadata);
            $databaseAt = is_array($metadata['database'] ?? null) ? (string)$metadata['created_at'] : null;
            if ($databaseAt !== null && !$acceptDataLoss) {
                throw new RuntimeException(self::dataLossWarning($databaseAt)
                    . ' Stop all writers, export or reconcile those records, then re-run with --accept-data-loss.');
            }
            MaintenanceMode::enter($this->root, 'rollback ' . $snapshotId);
            $entered = true;
            $discarded = $databaseAt !== null ? $this->discardedWrites($metadata) : null;
            $finish = $this->finisherCommand($snapshotId, $databaseAt !== null);
            MaintenanceMode::arm($this->root, "rollback {$snapshotId} was interrupted before it finished; run {$finish}", self::carry($prior, $snapshotId));
            try {
                $result = $this->restoreSnapshot($snapshotId, $force, $databaseAt !== null ? $this->numberingHighWater() : [], $touched);
            } catch (Throwable $e) {
                $halfDone = "rollback {$snapshotId} failed half-way ({$e->getMessage()}); fix the cause and run {$finish}";
                throw $e;
            }
            $restored = true;
            $this->setSnapshotStatus($snapshotId, 'rolled-back', null, $discarded);
            $notice = $this->reportDiscardedWrites($discarded, 'manual rollback', $result['numbering_raised']);
            // R20: as for an update of code only, a rollback that restored no database left a schema a migration stopped
            // half-way on as it was, so the shop stays closed for what the marker says (it was opened).
            $stillClosed = self::windowKept($prior, $snapshotId, $databaseAt !== null);
            // R26: a database snapshot taken over a migration stopped half-way puts that migration back as it was. R27: and a
            // snapshot taken over a restore or a rollback left half-done puts those back (restoredFailures()).
            foreach (self::restoredFailures($metadata, $databaseAt !== null) as $failure) {
                if (!in_array($failure['reason'], array_column($stillClosed, 'reason'), true)) $stillClosed[] = $failure;
            }
            return $result + ['database_restored_to' => $databaseAt, 'discarded_writes' => $discarded, 'notice' => $notice,
                'still_closed' => $stillClosed[0]['reason'] ?? null];
        } finally {
            // R18: only a completed restore lifts the window. A refused rollback (no --accept-data-loss, unknown
            // snapshot, changed files) puts back the window it found — failed, or the fresh one of an updater killed
            // half-way — or none; one that stopped after changing files or the database keeps the shop closed (no mix
            // of old and new files) and says what to run.
            if (!$restored && $entered && $touched && $halfDone !== null) {
                MaintenanceMode::fail($this->root, $halfDone, self::carry($prior, $snapshotId));
            } elseif ($entered && !MaintenanceMode::owned($this->root)) {
                // R23: another step took the window over meanwhile; it is that step's to lift.
            } elseif ($restored) {
                // R25: what it did not complete stays, the first shown and the rest carried under it.
                MaintenanceMode::settle($this->root, $stillClosed ?? []);
            } elseif ($entered) {
                $this->restoreMaintenance($prior);
            }
            // A copy this run made goes unless .maintenance names it (a half-done rollback); the one it runs from stays until it completes.
            if ($restored || (!$touched && !$this->isInside((string)realpath(dirname(__DIR__)), $this->finishersDirectory()))) $this->dropFinisher();
            MaintenanceMode::unclaim($this->root);
            $this->unlock();
        }
    }

    public function listSnapshots(): array
    {
        $directory = $this->stateDirectory . DIRECTORY_SEPARATOR . 'snapshots';
        if (!is_dir($directory)) {
            return [];
        }
        $rows = [];
        foreach (glob(self::globQuote($directory) . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $path) {
            $meta = $this->readJson($path . DIRECTORY_SEPARATOR . 'snapshot.json');
            if ($meta) {
                $rows[] = $meta;
            }
        }
        usort($rows, static fn(array $a, array $b): int => self::snapshotOrder($b, $a));
        return $rows;
    }

    /** Older first: by created_at, then by created_us within the same second (a snapshot before R22 has none). */
    private static function snapshotOrder(array $a, array $b): int
    {
        return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''))
            ?: ((int)($a['created_us'] ?? 0) <=> (int)($b['created_us'] ?? 0));
    }

    /**
     * R22: a rollback restores only the files its update changed. Rolled back while a later update is still installed
     * (or half-applied, after a failed automatic rollback) it left that update's other files in place: a mix of
     * releases, and after a failed later update the only command .maintenance allowed then mixed them again. The later
     * updates are rolled back first, newest first.
     */
    private function assertNoLaterUpdate(array $metadata): void
    {
        foreach ($this->listSnapshots() as $snapshot) { // newest first
            $id = (string)($snapshot['id'] ?? '');
            if ($id === (string)$metadata['id'] || self::snapshotOrder($snapshot, $metadata) <= 0) continue;
            if (($snapshot['reason'] ?? '') !== 'pre-update' || !in_array($snapshot['status'] ?? '', ['prepared', 'applied'], true)) continue;
            $version = (string)($snapshot['package_version'] ?? '?');
            throw new RuntimeException("Rollback refused: the update to {$version} (snapshot {$id}) came after this snapshot and is"
                . " still installed; rolling this one back would leave a mix of releases. Run php cli/update.php rollback"
                . " --snapshot={$id} first, then this rollback");
        }
    }

    /** config.php paths the current release refuses inside the application root (v1.x shipped them there). */
    private const PRIVATE_PATH_SETTINGS = ['jobs_dir', 'invoice_storage_dir', 'private_cache_dir', 'gdpr_salt_file', 'update_storage_dir'];

    public function doctor(?string $publicKey = null, ?UpdatePackage $package = null, bool $probeDatabaseBackup = true, ?array $config = null): array
    {
        $checks = [];
        $add = static function (string $level, string $name, string $message) use (&$checks): void {
            $checks[] = compact('level', 'name', 'message');
        };

        foreach (($config ?? $this->config) === null ? [] : $this->configChecks($config ?? $this->config) as $configCheck) {
            $add($configCheck['level'], $configCheck['name'], $configCheck['message']);
        }

        // The release running this doctor may have no config.php of its own (--installed): read the shop's.
        [$senderLevel, $senderMessage] = UpgradeChecks::mailSender($config ?? []);
        $add($senderLevel, 'mail_from', $senderMessage);
        $add(PHP_VERSION_ID >= 80100 ? 'ok' : 'fail', 'php', 'PHP ' . PHP_VERSION . ' (8.1+ required)');
        $add(PHP_SAPI === 'cli' ? 'ok' : 'fail', 'sapi', 'Update command is running under ' . PHP_SAPI);

        $hasSodium = function_exists('sodium_crypto_sign_verify_detached');
        $add($hasSodium ? 'ok' : 'fail', 'sodium', $hasSodium
            ? 'Ed25519 signature verification is available'
            : 'PHP sodium extension is missing; signed production updates cannot be verified');
        if ($publicKey === null || trim($publicKey) === '') {
            $add('fail', 'public_key', 'No production update public key is configured');
        } elseif ($hasSodium) {
            try {
                UpdatePackage::decodeKey(trim($publicKey), SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'update public key');
                UpdateKeyRotation::assertNotRevoked($publicKey, $this->stateDirectory);
                $add('ok', 'public_key', 'Configured Ed25519 public key is valid (' . UpdateKeyRotation::fingerprint($publicKey) . ')');
            } catch (Throwable $e) {
                $add('fail', 'public_key', $e->getMessage());
            }
        } else {
            $add('fail', 'public_key', 'Public key cannot be validated without sodium');
        }

        $runtimeConfig = $config ?? $this->config;
        if ($runtimeConfig !== null) {
            foreach (PrivateOwner::run(fn(): array => $this->privateRuntimePathChecks($runtimeConfig)) as [$level, $name, $message]) {
                $add($level, $name, $message);
            }
        }

        $add(is_writable($this->stateDirectory) ? 'ok' : 'fail', 'state_directory',
            is_writable($this->stateDirectory)
                ? 'Private update state directory is writable'
                : 'Private update state directory is not writable');
        try {
            $this->lock();
            $add('ok', 'update_lock', 'Exclusive update lock can be acquired');
        } catch (Throwable $e) {
            $add('fail', 'update_lock', $e->getMessage());
        } finally {
            $this->unlock();
        }

        if ($this->database === null) {
            $add('fail', 'database', 'No database connection is available for readiness verification');
        } else {
            try {
                PrivateOwner::run(fn() => $this->database->query('SELECT 1')->fetchColumn());
                $driver = (string)$this->database->getAttribute(PDO::ATTR_DRIVER_NAME);
                $add(in_array($driver, ['sqlite', 'mysql'], true) ? 'ok' : 'fail', 'database',
                    "Database connection is healthy ({$driver})");

                if ($probeDatabaseBackup && in_array($driver, ['sqlite', 'mysql'], true)) {
                    $probeDirectory = $this->stateDirectory . DIRECTORY_SEPARATOR . '.doctor-' . bin2hex(random_bytes(6));
                    try {
                        $this->ensureDirectory($probeDirectory, 0750);
                        if ($driver === 'sqlite') {
                            $metadata = $this->snapshotSqliteDatabase($probeDirectory);
                            $backupPath = $probeDirectory . DIRECTORY_SEPARATOR . 'database.sqlite';
                            $probe = new PDO('sqlite:' . $backupPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                            $integrity = (string)$probe->query('PRAGMA integrity_check')->fetchColumn();
                            $probe = null;
                            if ($integrity !== 'ok' || !hash_equals((string)$metadata['sha256'], (string)hash_file('sha256', $backupPath))) {
                                throw new RuntimeException("SQLite backup probe failed integrity verification: {$integrity}");
                            }
                            $add('ok', 'database_backup', 'SQLite snapshot creation, checksum, and integrity probe passed');
                        } elseif ($this->databaseBackup === null) {
                            $level = $package !== null && $package->runsMigrations() ? 'fail' : 'warn';
                            $add($level, 'database_backup', 'MySQL dump/restore adapter is not configured; it is required only for migration packages');
                        } else {
                            $this->databaseBackup->probe($probeDirectory);
                            $add('ok', 'database_backup', 'MySQL dump, disposable restore, schema, row-count, and content-checksum comparison passed');
                            if ($this->databaseBackup instanceof MysqlUpdateDatabaseBackup) {
                                $dumpWarning = $this->databaseBackup->dumpClientWarning();
                                if ($dumpWarning !== null) $add('warn', 'dump_client', $dumpWarning);
                            }
                        }
                    } catch (Throwable $e) {
                        $add('fail', 'database_backup', $e->getMessage());
                    } finally {
                        $this->removeTree($probeDirectory);
                    }
                } elseif ($driver === 'sqlite') {
                    $add('fail', 'database_backup', 'SQLite backup capability was not verified because the probe was skipped');
                } elseif ($driver === 'mysql') {
                    $level = $package !== null && $package->runsMigrations() ? 'fail' : 'warn';
                    $add($level, 'database_backup', 'MySQL backup capability was not verified because the probe was skipped');
                }
            } catch (Throwable $e) {
                $add('fail', 'database', 'Database readiness check failed: ' . $e->getMessage());
            }
        }

        $preflight = null;
        if ($package === null) {
            $add('warn', 'package', 'No package supplied; package signature and installed-file compatibility were not checked');
        } else {
            $preflight = $this->check($package);
            $add($preflight['can_apply'] ? 'ok' : 'fail', 'package', $preflight['can_apply']
                ? 'Package signature, payload, version, and installed-file preflight passed'
                : 'Package preflight failed with ' . count($preflight['blockers']) . ' blocker(s) and '
                    . count($preflight['conflicts']) . ' conflict(s)');
        }

        $counts = ['ok' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($checks as $check) {
            $counts[$check['level']]++;
        }
        return [
            'status' => $counts['fail'] === 0 ? 'READY' : 'NOT_READY',
            'counts' => $counts,
            'checks' => $checks,
            'package_preflight' => $preflight,
        ];
    }

    /**
     * The config.php checks of doctor() (R17: shared with check(), which refuses their FAILs).
     * @return list<array{level: string, name: string, message: string}>
     */
    private function configChecks(array $config): array
    {
        $checks = [];
        $add = static function (string $level, string $name, string $message) use (&$checks): void {
            $checks[] = compact('level', 'name', 'message');
        };
        $inside = [];
        foreach (self::PRIVATE_PATH_SETTINGS as $setting) {
            $path = trim((string)($config[$setting] ?? ''));
            if ($path !== '' && $this->isInsideRoot($path)) $inside[] = "{$setting} ({$path})";
        }
        $add($inside === [] ? 'ok' : 'fail', 'config', $inside === []
            ? 'config.php keeps private runtime paths outside the application root'
            : 'config.php points ' . implode(', ', $inside) . ' inside the application root (or uses a relative path), which this release refuses'
                . ' (the admin, workers and cron fail); move them outside the web root (default: ../bareboneseshop-private/…)'
                . ' and move their contents before the update');
        // R47 (review round 17, low): stores.json in private_runtime_dir is the owner's file: root reads it as the owner,
        // like it writes it, so a symlink there cannot make root read (and answer yes/no about) a file the owner may not.
        if (PrivateOwner::run(fn(): bool => DataOverrides::storesNeedUpgrade($this->root, $config))) {
            $hasDataDirectory = DataOverrides::dir($config) !== null;
            $add($hasDataDirectory ? 'warn' : 'fail', 'stores', $hasDataDirectory
                ? 'stores.json is in the v1.x format (no default_store); apply writes the upgraded copy to private_runtime_dir/stores.json'
                    . ' (the main store becomes "default") and keeps the old file for a rollback'
                : 'stores.json is in the v1.x format (no default_store) and no private_runtime_dir is configured for the upgraded copy;'
                    . ' this release would answer 503: set private_runtime_dir first');
        }
        // R47 (review round 17, low 6): R44 ignores public trusted_proxies ranges wider than IPv4 /16 (IPv6 /32), among them
        // Cloudflare's published 104.16.0.0/13, 104.24.0.0/14, 162.158.0.0/15 and 2a06:98c0::/29. Only setup.php doctor
        // said so, after the update; the update went through and every request via them counted as the proxy's address.
        if ((array)($config['trusted_proxies'] ?? []) !== []) {
            $wideProxies = Security::tooWideTrustedProxies($config);
            $add($wideProxies === [] ? 'ok' : 'fail', 'trusted_proxies', $wideProxies === []
                ? 'trusted_proxies holds no public range wider than IPv4 /16 or IPv6 /32'
                : 'trusted_proxies ranges ' . implode(', ', $wideProxies) . ' are wider than this release trusts (a public range is at most'
                    . ' IPv4 /16 or IPv6 /32) and would be ignored: requests through them would count as the proxy\'s own address'
                    . ' (rate limits, the buyer\'s IP and IP country). List each as its /16 (IPv6 /32) parts in config.php, e.g.'
                    . ' 104.16.0.0/13 as 104.16.0.0/16 … 104.23.0.0/16; older releases accept them too');
        }
        // The deny rules and the carrier-webhook default of the release running this doctor (CHANGELOG upgrade notes).
        $missingDenies = UpgradeChecks::nginxMissingDenies($config, dirname(__DIR__));
        if ($missingDenies !== null) {
            $add($missingDenies === [] ? 'ok' : 'warn', 'nginx_denies', $missingDenies === []
                ? 'nginx (operations.nginx_config) has every deny rule of deploy/nginx.conf'
                : 'nginx (operations.nginx_config) lacks deny rule(s) of deploy/nginx.conf, so those files are served: ' . implode(' | ', $missingDenies)
                    . '; copy the missing lines and reload nginx');
        }
        $bodyOnly = UpgradeChecks::carrierWebhooksTimestampDefault($config);
        if ($bodyOnly !== []) {
            $add('warn', 'shipping_webhook_timestamp', 'shipping_webhook_require_timestamp is not set, so it defaults to true: webhooks of '
                . implode(', ', $bodyOnly) . ' without a signed X-Shipping-Timestamp are refused; confirm the carrier signs it and set the option explicitly');
        }
        // R17: 2.1.0 removed api.php; a gateway still posting to it gets a 404 and its payments stay pending.
        if (is_file($this->root . '/api.php')) {
            $add('warn', 'payment_webhooks', 'api.php is still installed (a release before 2.1.0): this update removes it, so payment and carrier'
                . ' webhooks must move to /api/v1/webhooks/payment/<provider> and /api/v1/webhooks/shipping/<carrier>. Change the URL in the'
                . ' Stripe (Developers → Webhooks) and Comgate portals and in every carrier webhook when you deploy (CHANGELOG 2.1.0 upgrade notes)');
        }
        return $checks;
    }

    /**
     * Idea #7: the job queue, the rate-limit cache and the GDPR salt are created on first use; a private directory the web
     * server user cannot write turns into a 500 or a worker fatal only then. Paths inside the application root are the
     * config check's FAIL already.
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function privateRuntimePathChecks(array $config): array
    {
        $private = dirname($this->root) . '/bareboneseshop-private';
        $nearestExisting = static function (string $path): string {
            while (!file_exists($path) && !is_link($path) && dirname($path) !== $path) $path = dirname($path);
            return $path;
        };
        $checks = [];
        foreach (['jobs_dir' => $private . '/jobs', 'private_cache_dir' => $private . '/cache'] as $setting => $default) {
            $dir = trim((string)($config[$setting] ?? '')) ?: $default;
            if ($this->isInsideRoot($dir)) continue;
            clearstatcache();
            if (is_dir($dir)) {
                $checks[] = self::canCreateIn($dir)
                    ? ['ok', $setting, "{$setting} {$dir} is a writable directory outside the application root"]
                    : ['fail', $setting, "{$setting} {$dir} is not writable by the shop; the worker and the shop fail on first use (chown it to the web server user)"];
                continue;
            }
            $existing = $nearestExisting($dir);
            $checks[] = file_exists($dir) || is_link($dir)
                ? ['fail', $setting, "{$setting} {$dir} is not a directory"]
                : (self::canCreateIn($existing)
                    ? ['ok', $setting, "{$setting} {$dir} does not exist yet and will be created on first use"]
                    : ['fail', $setting, "{$setting} {$dir} does not exist and {$existing} is not a writable directory to create it in"]);
        }
        if (trim((string)($config['gdpr_hash_salt'] ?? '')) !== '') {
            $checks[] = ['ok', 'gdpr_salt_file', 'gdpr_hash_salt is configured; no salt file is used'];
            return $checks;
        }
        $salt = trim((string)($config['gdpr_salt_file'] ?? '')) ?: $private . '/secrets/gdpr_salt';
        if ($this->isInsideRoot($salt)) return $checks;
        clearstatcache();
        if (is_link($salt) || (file_exists($salt) && !is_file($salt))) {
            $checks[] = ['fail', 'gdpr_salt_file', "gdpr_salt_file {$salt} is not a regular file (a link or a directory is refused)"];
        } elseif (is_file($salt)) {
            $stored = is_readable($salt) ? trim((string)@file_get_contents($salt, false, null, 0, 128)) : '';
            $checks[] = preg_match('/^[0-9a-f]{64}$/', $stored) === 1
                ? ['ok', 'gdpr_salt_file', "gdpr_salt_file {$salt} holds a valid salt"]
                : ['fail', 'gdpr_salt_file', "gdpr_salt_file {$salt} is unreadable, empty or corrupt; restore it from a backup (a new salt breaks existing GDPR hash matches)"];
        } else {
            $existing = $nearestExisting(dirname($salt));
            $checks[] = self::canCreateIn($existing)
                ? ['ok', 'gdpr_salt_file', "gdpr_salt_file {$salt} does not exist yet and will be created on first use"]
                : ['fail', 'gdpr_salt_file', "gdpr_salt_file {$salt} does not exist and {$existing} is not a writable directory to create it in"];
        }
        return $checks;
    }

    /**
     * R44 (review round 16, low 2): is_writable() asks access(), which goes by the real user: root's also inside
     * PrivateOwner::run(), where only the effective user is the owner's, so the doctor run by root said "writable" for
     * any mode. Creating and deleting a file there is what the kernel lets the effective user do.
     */
    private static function canCreateIn(string $dir): bool
    {
        clearstatcache();
        if (!is_dir($dir)) return false;
        $probe = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.bbe-doctor-' . bin2hex(random_bytes(6));
        $handle = @fopen($probe, 'x');
        if ($handle === false) return false;
        fclose($handle);
        @unlink($probe);
        return true;
    }

    /** Mirrors the runtime checks (JobQueue::validatePrivateDir): a relative path is refused as well. */
    private function isInsideRoot(string $path): bool
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
        if (!$absolute) return true;
        $probe = $path;
        $suffix = [];
        while (!file_exists($probe) && dirname($probe) !== $probe) {
            array_unshift($suffix, basename($probe));
            $probe = dirname($probe);
        }
        $candidate = realpath($probe) ?: $probe;
        foreach ($suffix as $segment) {
            if ($segment === '.' || $segment === '') continue;
            $candidate = $segment === '..' ? dirname($candidate) : $candidate . '/' . $segment;
        }
        $normalize = static fn(string $value): string => rtrim(DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('\\', '/', $value)) : $value, '/');
        $candidate = $normalize($candidate);
        $root = $normalize(realpath($this->root) ?: $this->root);
        return $candidate === $root || str_starts_with($candidate, $root . '/');
    }

    /**
     * R26: the failures of the window before an update, recorded with its snapshot: the snapshot holds what they left
     * half-done. R27: all of them, not only a migration stopped half-way: also a restore or a rollback left half-done.
     * @return list<array{reason: string, restore_scope?: string, rollback_snapshot?: string, before_snapshots?: list<string>}>
     */
    private static function openFailures(?array $prior): array
    {
        return $prior !== null ? MaintenanceMode::failures($prior['marker']) : [];
    }

    /**
     * R26: the failures a rollback of $metadata's snapshot puts back: what was half-done when it was taken (openFailures()).
     * Was: a step that completed them lifted the window, and the later rollback of that snapshot reopened the shop over the
     * half-done state it restored. A migration stopped half-way and a restore half-done of the database come back with its
     * database ($databaseRestored); a rollback half-done (its files, its database) comes back with either. A restore of
     * uploads only (scope files) does not: the snapshot holds no uploads.
     * @return list<array{reason: string, restore_scope?: string, rollback_snapshot?: string, before_snapshots?: list<string>}>
     */
    private static function restoredFailures(array $metadata, bool $databaseRestored): array
    {
        $id = (string)($metadata['id'] ?? '');
        $recorded = $metadata['open_failures'] ?? $metadata['database']['schema_failures'] ?? []; // R26 wrote the latter
        $marker = ['failed' => true, 'reason' => 'snapshot', 'pending_other' => is_array($recorded) ? $recorded : []];
        $restored = [];
        foreach (array_slice(MaintenanceMode::failures($marker), 1) as $f) {
            if (isset($f['rollback_snapshot'])) {
                $restored[] = $f;
            } elseif (!$databaseRestored) {
                continue;
            } elseif (isset($f['restore_scope'])) {
                if ($f['restore_scope'] === 'files') continue;
                $restored[] = ['restore_scope' => 'db'] + $f;
            } else {
                $f['before_snapshots'] = array_values(array_unique(array_merge($f['before_snapshots'] ?? [], [$id])));
                $restored[] = $f;
            }
        }
        return $restored;
    }

    private function createSnapshot(UpdatePackage $package, array $report, string $reason, array $openFailures = []): array
    {
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
        $snapshotDirectory = $this->snapshotDirectory($id);
        $filesDirectory = $snapshotDirectory . DIRECTORY_SEPARATOR . 'files';
        $this->ensureDirectory($filesDirectory, 0750);

        $metadata = [
            'id' => $id,
            'created_at' => gmdate('c'),
            // R22: orders snapshots taken in the same second (created_at has whole seconds).
            'created_us' => (int)floor(microtime(true) * 1000000),
            'reason' => $reason,
            'status' => 'prepared',
            'package_version' => $package->version(),
            'files' => [],
            'database' => null,
            'state_existed' => is_file($this->statePath()),
        ] + ($openFailures !== [] ? ['open_failures' => $openFailures] : []);

        try {
            foreach ($package->entries() as $entry) {
                $target = $this->targetPath($entry['path'], true);
                $exists = is_file($target) && !is_link($target);
                $row = [
                    'path' => $entry['path'],
                    'existed' => $exists,
                    'before_sha256' => $exists ? hash_file('sha256', $target) : null,
                    'after_sha256' => $entry['action'] === 'write' ? $entry['sha256'] : null,
                ];
                if ($exists) {
                    $backupPath = $filesDirectory . DIRECTORY_SEPARATOR
                        . str_replace('/', DIRECTORY_SEPARATOR, $entry['path']);
                    $this->ensureDirectory(dirname($backupPath), 0750);
                    if (!copy($target, $backupPath)) {
                        throw new RuntimeException("Cannot snapshot file: {$entry['path']}");
                    }
                    @chmod($backupPath, fileperms($target) & 0777);
                }
                $metadata['files'][] = $row;
            }

            $statePath = $this->statePath();
            if ($metadata['state_existed'] && !copy($statePath, $snapshotDirectory . DIRECTORY_SEPARATOR . 'version-state.json')) {
                throw new RuntimeException('Cannot snapshot installed version state');
            }

            if ($package->runsMigrations()) {
                $driver = (string)$this->database?->getAttribute(PDO::ATTR_DRIVER_NAME);
                // Read before the dump, so a row written while it runs counts as "since the snapshot" (over-, never under-reported).
                $highWater = $this->highWaterMarks();
                $metadata['database'] = $driver === 'mysql'
                    ? $this->databaseBackup?->create($snapshotDirectory)
                    : $this->snapshotSqliteDatabase($snapshotDirectory);
                if (!is_array($metadata['database'])) {
                    throw new RuntimeException('Database migration snapshot was not created');
                }
                $metadata['database']['high_water'] = $highWater;
                $metadata['database']['high_water_tables'] = self::HIGH_WATER_TABLES;
            }
            $this->writeJsonAtomic($snapshotDirectory . DIRECTORY_SEPARATOR . 'snapshot.json', $metadata);
            return $metadata;
        } catch (Throwable $e) {
            $this->removeTree($snapshotDirectory);
            throw $e;
        }
    }

    private function snapshotSqliteDatabase(string $snapshotDirectory): array
    {
        if ($this->database === null || $this->database->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            throw new RuntimeException('A SQLite database connection is required for migration snapshot');
        }
        $backupPath = $snapshotDirectory . DIRECTORY_SEPARATOR . 'database.sqlite';
        // R42 (review round 16, finding 2): root updating a tree whose private directory the web user owns vacuums the
        // database as that owner into a file next to it, opened as the owner too, and copies what it reads into its own
        // snapshot directory (the owner cannot enter it). Root never opens a path in the private directory.
        $copy = PrivateOwner::rootOutside() ? '' : null;
        $livePath = '';
        $handle = PrivateOwner::run(function () use ($backupPath, &$copy, &$livePath) {
            $row = $this->database->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC);
            $livePath = is_array($row) ? (string)($row['file'] ?? '') : '';
            if ($livePath === '' || $livePath === ':memory:' || !is_file($livePath)) {
                throw new RuntimeException('Cannot resolve the live SQLite database path');
            }
            if ($copy !== null) $copy = dirname($livePath) . '/.' . basename($livePath) . '.update-snapshot-' . bin2hex(random_bytes(6)) . '.tmp';
            $quoted = str_replace("'", "''", $copy ?? $backupPath);
            $this->database->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $this->database->exec("VACUUM INTO '{$quoted}'");
            if ($copy === null) return null;
            $in = @fopen($copy, 'rb');
            @unlink($copy);
            if ($in === false) throw new RuntimeException('SQLite update snapshot was not created');
            return $in;
        });
        if (is_resource($handle)) {
            $out = @fopen($backupPath, 'xb');
            $copied = $out !== false && stream_copy_to_stream($handle, $out) !== false && fflush($out);
            fclose($handle);
            if ($out !== false) fclose($out);
            if (!$copied) throw new RuntimeException('SQLite update snapshot was not created');
        }
        if (!is_file($backupPath)) {
            throw new RuntimeException('SQLite update snapshot was not created');
        }
        @chmod($backupPath, 0600);
        return [
            'driver' => 'sqlite',
            'live_path' => $livePath,
            'sha256' => hash_file('sha256', $backupPath),
            'size_bytes' => filesize($backupPath),
        ];
    }

    public static function dataLossWarning(string $snapshotCreatedAt): string
    {
        $age = max(0, time() - (int)strtotime($snapshotCreatedAt));
        return sprintf('WARNING: rollback replaces the live database with the snapshot taken at %s (%dh %02dm ago).'
            . ' Every order, payment, customer, stock movement and other change written since then is permanently lost.',
            $snapshotCreatedAt, intdiv($age, 3600), intdiv($age % 3600, 60));
    }

    /**
     * The files that run `php cli/update.php` and decide when the shop reopens, in the order a rollback restores them:
     * after every other file, the command itself last.
     */
    private const UPDATER_FILES = ['cli/cli-only.php', 'src/autoload.php', 'src/UpgradeChecks.php', 'src/UpdateKeyRotation.php',
        'src/UpdatePackage.php', 'src/UpdateDatabaseBackup.php', 'src/MysqlUpdateDatabaseBackup.php', 'src/MaintenanceMode.php', 'src/Updater.php', 'cli/update.php'];

    /**
     * R22: a rollback stopped half-way had put back the old release's updater first; the next rollback then ran that
     * updater, which knew nothing of the window and opened the half-restored shop. The updater's own files go last, after
     * every other file, the version state and the SQLite database, so until the rest is back the updater that wrote the
     * window finishes the rollback.
     * @param list<array> $rows snapshot file rows
     * @return list<array>
     */
    private static function updaterFilesLast(array $rows): array
    {
        $rank = array_flip(self::UPDATER_FILES);
        $indexed = [];
        foreach ($rows as $i => $row) {
            // R28: removals of files the old release lacks come after every replacement (the new updater needs them).
            $indexed[] = [empty($row['existed']) ? 1 : 0, $rank[(string)($row['path'] ?? '')] ?? -1, $i, $row];
        }
        usort($indexed, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_column($indexed, 3);
    }

    /**
     * R28 (review round 28, finding 3): only UPDATER_FILES waited for the end, not what they load. A 2.1.3 rollback
     * removed AppConfig.php and FileOwnership.php (new in 2.1.3) first; stopped half-way, the command .maintenance names
     * failed with 'Class "AppConfig" not found' and so did every update.php. Everything the updater can load waits:
     * all of src/ (autoloaded on demand, also in error paths), the updater's files and every file this process loaded.
     */
    private function updaterRuntimeFiles(): array
    {
        $paths = array_fill_keys(self::UPDATER_FILES, true);
        foreach (get_included_files() as $file) {
            $real = realpath($file);
            if ($real !== false && $this->isInside($real, $this->root)) {
                $paths[str_replace('\\', '/', substr($real, strlen($this->root) + 1))] = true;
            }
        }
        return $paths;
    }

    /**
     * R29 (review round 29, finding 2): ordering the restore cannot keep the updater whole. src/ came back before
     * src/Updater.php, so a rollback of 2.1.3 killed in that stretch left the 2.1.3 updater with the 2.1.2 FileSystem, and
     * the command .maintenance named failed on FileSystem::tryLock() every time (503 for good); killed a little later, the
     * 2.1.2 updater ran it and opened the shop with files still of 2.1.3. Before the first change an update or rollback now
     * copies the updater it runs (src/, cli/update.php, cli/cli-only.php) into the update directory, and .maintenance names
     * that copy (with --installed=<shop>): the updater that started the step finishes it, whatever the shop's files are.
     * A step run from such a copy keeps using it. The copy goes once the step completes.
     */
    private function finisherCommand(string $snapshotId, bool $acceptDataLoss): string
    {
        return 'php ' . escapeshellarg($this->finisher($snapshotId) . '/cli/update.php') . ' rollback --installed=' . escapeshellarg($this->root)
            . " --snapshot={$snapshotId} --force" . ($acceptDataLoss ? ' --accept-data-loss' : '');
    }

    private function finishersDirectory(): string
    {
        return $this->stateDirectory . DIRECTORY_SEPARATOR . 'finishers';
    }

    private function finisher(string $snapshotId): string
    {
        if ($this->finisher !== null) return $this->finisher;
        $code = (string)realpath(dirname(__DIR__));
        if ($this->isInside($code, $this->finishersDirectory())) return $this->finisher = $code;
        $target = $this->finishersDirectory() . DIRECTORY_SEPARATOR . $snapshotId . '-' . bin2hex(random_bytes(4));
        $partial = $target . '.partial';
        $files = ['cli/update.php', 'cli/cli-only.php'];
        $source = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($code . DIRECTORY_SEPARATOR . 'src', FilesystemIterator::SKIP_DOTS));
        foreach ($source as $item) {
            if ($item->isFile() && !$item->isLink()) $files[] = 'src/' . str_replace('\\', '/', substr($item->getPathname(), strlen($code . DIRECTORY_SEPARATOR . 'src') + 1));
        }
        try {
            foreach ($files as $relative) {
                $to = $partial . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0700, true) && !is_dir(dirname($to))) throw new RuntimeException('cannot create ' . dirname($to));
                if (!@copy($code . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative), $to)) throw new RuntimeException("cannot copy {$relative}");
                @chmod($to, 0600);
            }
            if (!@rename($partial, $target)) throw new RuntimeException("cannot rename {$partial}");
        } catch (Throwable $e) {
            $this->removeTree($partial);
            throw new RuntimeException('Cannot prepare the copy of the updater that finishes an interrupted update or rollback in '
                . $this->finishersDirectory() . ' (nothing was changed): ' . $e->getMessage(), 0, $e);
        }
        return $this->finisher = $target;
    }

    /** The step completed: its copy of the updater goes (the one this process runs from, once it ends). */
    private function dropFinisher(): void
    {
        if ($this->finisher === null) return;
        $directory = $this->finisher;
        $this->finisher = null;
        if ($this->isInside((string)realpath(dirname(__DIR__)), $directory)) {
            register_shutdown_function(fn() => $this->removeTree($directory));
            return;
        }
        $this->removeTree($directory);
    }

    private function snapshotMetadata(string $snapshotId): array
    {
        if (!preg_match('/^\d{14}-[0-9a-f]{12}$/', $snapshotId)) {
            throw new InvalidArgumentException('Invalid update snapshot ID');
        }
        $metadata = $this->readJson($this->snapshotDirectory($snapshotId) . DIRECTORY_SEPARATOR . 'snapshot.json');
        if (!$metadata || ($metadata['id'] ?? null) !== $snapshotId || !is_array($metadata['files'] ?? null)) {
            throw new RuntimeException("Update snapshot not found or invalid: {$snapshotId}");
        }
        return $metadata;
    }

    /**
     * @param array|string $numbering numberingHighWater() read before the restore: raised again on the restored database.
     * @param bool $touched set once the restore has changed an installed file or the live database (R18): a failure
     *                      before that left the installation as it was
     */
    private function restoreSnapshot(string $snapshotId, bool $force, array|string $numbering = [], bool &$touched = false): array
    {
        $numberingRaised = is_string($numbering) ? $numbering : null;
        if (is_string($numbering)) $numbering = [];
        $metadata = $this->snapshotMetadata($snapshotId);
        $directory = $this->snapshotDirectory($snapshotId);

        if (!$force) {
            foreach ($metadata['files'] as $row) {
                $target = $this->targetPath((string)$row['path'], true);
                $actual = is_file($target) && !is_link($target) ? hash_file('sha256', $target) : null;
                $expected = $row['after_sha256'] ?? null;
                if (($expected === null && $actual !== null)
                    || ($expected !== null && ($actual === null || !hash_equals((string)$expected, (string)$actual)))) {
                    throw new RuntimeException("Rollback refused because {$row['path']} changed after the update; use --force only after review");
                }
            }
        }

        $database = is_array($metadata['database'] ?? null) ? $metadata['database'] : null;
        $isMysql = $database !== null && ($database['driver'] ?? null) === 'mysql';
        if ($database === null) $numberingRaised = null; // code-only rollback: the counters stay as they are
        if ($isMysql && $this->databaseBackup === null) {
            throw new RuntimeException('MySQL rollback requires the configured dump/restore adapter');
        }
        $sqliteSource = $database !== null && !$isMysql ? $this->verifiedSqliteSnapshot($directory, $database) : null;
        // R19: every source is checked before the first change, so a snapshot missing one changed nothing and the shop
        // gets back the window it had (it was marked failed, closed until an operator acted).
        foreach ($metadata['files'] as $row) {
            if (empty($row['existed'])) continue;
            $source = $directory . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string)$row['path']);
            if (!is_file($source) || is_link($source)) {
                throw new RuntimeException("Snapshot file missing: {$row['path']}");
            }
        }
        if (!empty($metadata['state_existed']) && !is_file($directory . DIRECTORY_SEPARATOR . 'version-state.json')) {
            throw new RuntimeException('Snapshot version state is missing');
        }
        // R27 (capability review run 397): run as the owner of the application root, the rollback cannot give the database
        // back to the web user that owns it; refused before the first change instead of leaving it a database it cannot open.
        // R42: as the private directory's owner when root updates a tree whose private directory the web user owns.
        $keep = PrivateOwner::run(static function () use ($sqliteSource, $database): ?string {
            $live = $sqliteSource !== null ? @stat((string)$database['live_path']) : false;
            return is_array($live) ? FileOwnership::cannotKeep((string)$database['live_path'], (int)$live['uid'], (int)$live['gid']) : null;
        });
        if ($keep !== null) {
            throw new RuntimeException("Rollback refused, nothing was changed: {$keep}");
        }

        $restore = function () use ($metadata, $directory, $database, $isMysql, $sqliteSource, $numbering, &$numberingRaised, &$touched): void {
            if ($isMysql) {
                // First, so that a refused rollback (other sessions still connected) leaves code and database untouched.
                $this->database = null;
                if (class_exists('Db', false)) {
                    Db::reset();
                }
                try {
                    $this->databaseBackup->restore($directory, $database);
                } catch (Throwable $e) {
                    // Refused before the drop: nothing changed. After it, the live database was replaced or re-imported.
                    if ($e->getCode() === MysqlUpdateDatabaseBackup::RESTORE_FAILED_AFTER_DROP) $touched = true;
                    throw $e;
                }
                $touched = true;
            }
            // R19: touched once a file actually changed (it was set before the first one, so a failure there closed the shop).
            $restoreFiles = function (array $rows) use ($directory, &$touched): void {
                foreach ($rows as $row) {
                    $path = (string)$row['path'];
                    if (!empty($row['existed'])) {
                        $this->installFile($directory . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR
                            . str_replace('/', DIRECTORY_SEPARATOR, $path), $path);
                    } else {
                        $this->deleteFile($path);
                    }
                    $touched = true;
                }
            };
            $ordered = self::updaterFilesLast($metadata['files']);
            $runtime = $this->updaterRuntimeFiles();
            $isUpdaterFile = static function (array $row) use ($runtime): bool {
                $path = (string)($row['path'] ?? '');
                return isset($runtime[$path]) || str_starts_with($path, 'src/');
            };
            $restoreFiles(array_values(array_filter($ordered, static fn(array $row): bool => !$isUpdaterFile($row))));

            if ($sqliteSource !== null) {
                $touched = true;
                $livePath = (string)$database['live_path'];
                // R42: root opens its snapshot; the owner of the private directory writes it in place of the live file.
                $source = PrivateOwner::rootOutside() ? @fopen($sqliteSource, 'rb') : $sqliteSource;
                if ($source === false) throw new RuntimeException('Cannot open the SQLite rollback snapshot');
                try {
                    PrivateOwner::run(function () use ($source, $livePath, $numbering, &$numberingRaised): void {
                        @unlink($livePath . '-wal');
                        @unlink($livePath . '-shm');
                        $this->installAbsoluteFile($source, $livePath, true);
                        @unlink($livePath . '-wal');
                        @unlink($livePath . '-shm');
                        if ($numbering !== []) {
                            $numberingRaised = self::tryRaiseNumbering(static fn(): PDO => new PDO('sqlite:' . $livePath, null, null,
                                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]), $numbering);
                        }
                    });
                } finally {
                    if (is_resource($source)) fclose($source);
                }
            }

            // After the SQLite database: what the updater runs (cli/update.php last of the replacements, then the removals).
            $restoreFiles(array_values(array_filter($ordered, $isUpdaterFile)));

            // R28 (low): the version state last. Written before the updater's files, a rollback killed in between said
            // "2.1.2" over a 2.1.3 updater, and the next apply of the 2.1.3 package mixed the releases.
            $statePath = $this->statePath();
            if (!empty($metadata['state_existed'])) {
                $this->installAbsoluteFile($directory . DIRECTORY_SEPARATOR . 'version-state.json', $statePath);
                $touched = true;
            } elseif (is_file($statePath)) {
                if (!unlink($statePath)) throw new RuntimeException('Cannot remove installed version state during rollback');
                $touched = true;
            }
        };

        if ($sqliteSource === null) {
            $restore();
        } else {
            // Code and database roll back together, only once no other process holds the live file.
            $livePath = (string)$database['live_path'];
            // R42: closing a connection deletes its -wal and -shm by name: as the private directory's owner.
            PrivateOwner::run(function () use ($livePath): void {
                $this->database = null;
                if (class_exists('Db', false)) {
                    Db::releaseSqliteFile($livePath);
                }
                gc_collect_cycles();
            });
            // R42: the maintenance marker and the wait for other connections in the private directory as its owner; the
            // tree and the update directory as root.
            PrivateOwner::run(static fn() => SqliteMaintenance::exclusive($livePath, 'update rollback', static fn() => PrivateOwner::asRoot($restore)));
        }
        if ($isMysql && $numbering !== [] && class_exists('Db', false)) {
            $numberingRaised = self::tryRaiseNumbering(static fn(): PDO => Db::get(), $numbering); // reconnects after Db::reset()
        }
        // R65: with the database the update migrated gone, so go the jobs its migrations queued that no worker took yet.
        $queued = $database !== null ? array_values(array_filter((array)($metadata['queued_jobs'] ?? []), 'is_string')) : [];
        $discarded = 0;
        try {
            if ($queued !== [] && class_exists('JobQueue')) {
                $discarded = (int)PrivateOwner::run(static fn(): int => JobQueue::discardPending($queued));
            }
        } catch (Throwable $e) {
            // The rollback itself completed; a job left queued fails in the worker and is reported there.
            if (class_exists('Logger')) Logger::exception('update.rollback_discard_jobs_failed', $e);
        }
        return ['snapshot' => $snapshotId, 'restored_files' => count($metadata['files']), 'numbering_raised' => $numberingRaised,
            'discarded_jobs' => $discarded];
    }

    private function verifiedSqliteSnapshot(string $snapshotDirectory, array $database): string
    {
        if (($database['driver'] ?? null) !== 'sqlite') {
            throw new RuntimeException('Unsupported database snapshot driver');
        }
        $source = $snapshotDirectory . DIRECTORY_SEPARATOR . 'database.sqlite';
        $expected = (string)($database['sha256'] ?? '');
        if ((string)($database['live_path'] ?? '') === '' || !is_file($source) || !preg_match('/^[0-9a-f]{64}$/', $expected)
            || !hash_equals($expected, (string)hash_file('sha256', $source))) {
            throw new RuntimeException('SQLite rollback snapshot failed integrity verification');
        }
        return $source;
    }

    private function assertEntryStillApplicable(array $entry): void
    {
        $target = $this->targetPath((string)$entry['path'], true);
        $actual = is_file($target) && !is_link($target) ? hash_file('sha256', $target) : null;
        $previous = $entry['previous_sha256'] ?? null;
        $matches = $previous === null
            ? $actual === null
            : is_string($actual) && hash_equals((string)$previous, $actual);
        if (!$matches) {
            throw new RuntimeException("Installed file changed during update: {$entry['path']}");
        }
    }

    private function installFile(string $source, string $relativePath): void
    {
        $target = $this->targetPath($relativePath, false);
        $this->installAbsoluteFile($source, $target);
    }

    /**
     * State file or live SQLite database (rollback): an existing target keeps its mode, owner and group (www-data must
     * still write the database). R14 #5: the directory may be writable by the web user, who can swap the staged name
     * for a symlink to /etc/shadow between two calls; run as root, chmod/chown by path followed it. The staged file is
     * now created exclusively with its mode, and handed over with lchown/lchgrp on the inode this call created.
     */
    /** @param string|resource $source */
    private function installAbsoluteFile(mixed $source, string $target, bool $keepOwner = false): void
    {
        $existing = is_file($target) && !is_link($target) ? @stat($target) : false;
        // Only root can hand the file to another owner (cli/update.php run as root); otherwise the mode carries the access.
        // R23 G5: through the open descriptor, so a hard link swapped in under the staged name is never chowned.
        // R27 (run 397): the live database ($keepOwner) also as another user: its group, or a failure, never silently skipped.
        $handOver = is_array($existing) && function_exists('posix_geteuid') && (posix_geteuid() === 0 || $keepOwner)
            ? static function ($handle) use ($existing, $target): void {
                $staged = fstat($handle);
                $uid = (int)$existing['uid'] !== (int)$staged['uid'] ? (int)$existing['uid'] : null;
                $gid = (int)$existing['gid'] !== (int)$staged['gid'] ? (int)$existing['gid'] : null;
                if ($uid !== null || $gid !== null) FileOwnership::handOver($handle, "the staged {$target}", $uid, $gid);
            }
            : null;
        [$temporary, $inode] = $this->stageExclusive($source, $target, is_array($existing) ? (int)$existing['mode'] & 0777 : null, $handOver);
        try {
            if ($handOver !== null) self::assertStagedInode($temporary, $inode);
        } catch (Throwable $e) {
            @unlink($temporary);
            throw $e;
        }
        $this->commitStagedFile($temporary, $target);
    }

    /**
     * Stages $source next to $target. Release files get 0644, or 0755 when the payload marks them
     * executable — never the package's own mode bits (a 0666 .php in a package was installed world-writable).
     */
    private function stageFile(string $source, string $target): string
    {
        return $this->stageExclusive($source, $target, null)[0];
    }

    /**
     * Copy $source to a new name next to $target, created exclusively ('x': never through a name or link someone put
     * there) with $mode from the umask; returns the path and its inode. fopen cannot create execute bits and chmod
     * follows links, so those are added by path only in a directory nobody but this user can write to. $whileOpen gets
     * the still open staged file.
     * @return array{0: string, 1: int}
     */
    private function stageExclusive(mixed $source, string $target, ?int $mode, ?Closure $whileOpen = null): array
    {
        // R42: an open stream too (the SQLite snapshot root opened, copied in by the private directory's owner).
        $stream = is_resource($source);
        if (!$stream && (!is_string($source) || !is_file($source) || is_link($source))) {
            throw new RuntimeException('Update source is not a regular file: ' . (is_string($source) ? $source : 'stream'));
        }
        $this->ensureDirectory(dirname($target), 0755);
        $mode = ($mode ?? ($stream ? 0640 : ((fileperms($source) & 0111) !== 0 ? 0755 : 0644))) & 0777;
        $temporary = dirname($target) . DIRECTORY_SEPARATOR . '.' . basename($target)
            . '.update-' . bin2hex(random_bytes(6)) . '.tmp';
        $previous = umask(~$mode & 0777);
        try {
            $in = $stream ? $source : @fopen($source, 'rb');
            $out = $in ? @fopen($temporary, 'xb') : false;
            $copied = $in && $out && stream_copy_to_stream($in, $out) !== false && fflush($out);
            $stat = $copied ? fstat($out) : false;
            if (is_array($stat) && $whileOpen !== null) $whileOpen($out);
        } catch (Throwable $e) {
            @unlink($temporary);
            throw $e;
        } finally {
            if (!$stream && !empty($in)) fclose($in);
            if (!empty($out)) fclose($out);
            umask($previous);
        }
        if (!is_array($stat)) {
            if ($out) @unlink($temporary);
            throw new RuntimeException("Cannot stage update file: {$target}");
        }
        $inode = (int)$stat['ino'];
        if (($mode & 0111) !== 0 && self::onlyWritableByMe(dirname($temporary))) {
            @chmod($temporary, $mode);
        }
        return [$temporary, $inode];
    }

    /** No other account can rename, replace or link names in $directory. */
    private static function onlyWritableByMe(string $directory): bool
    {
        if (!function_exists('posix_geteuid')) return true;
        $stat = @lstat($directory);
        return is_array($stat) && ((int)$stat['mode'] & 0170000) === 0040000 && (int)$stat['uid'] === posix_geteuid() && ((int)$stat['mode'] & 0022) === 0;
    }

    /**
     * $path is still the regular file with one link that stageExclusive created; returns its lstat.
     * @return array<int|string, int>
     */
    private static function assertStagedInode(string $path, int $inode): array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!is_array($stat) || ((int)$stat['mode'] & 0170000) !== 0100000 || (int)$stat['ino'] !== $inode || (int)$stat['nlink'] !== 1) {
            throw new RuntimeException("Staged update file {$path} was replaced; refusing");
        }
        return $stat;
    }

    /** Stages a payload file and proves the staged bytes — the ones that will be installed — match the signed hash. */
    private function stageVerifiedFile(string $source, string $target, string $expectedSha256, string $relativePath): string
    {
        $temporary = $this->stageFile($source, $target);
        $actual = hash_file('sha256', $temporary);
        if (!is_string($actual) || !hash_equals($expectedSha256, $actual)) {
            @unlink($temporary);
            throw new RuntimeException("Payload checksum mismatch at install time: {$relativePath}");
        }
        return $temporary;
    }

    private function commitStagedFile(string $temporary, string $target): void
    {
        try {
            if (file_exists($target) && (!is_file($target) || is_link($target))) {
                throw new RuntimeException("Update target is not a regular file: {$target}");
            }
            // One rename replaces the target in place (rename(2) on POSIX, MoveFileEx with
            // REPLACE_EXISTING on Windows). Moving the old file aside first left a window in
            // which live requests found no file at all; on failure the old file stays intact.
            // Windows refuses the replace while a request briefly holds the target open: retry.
            for ($attempt = 1; !@rename($temporary, $target); $attempt++) {
                if (DIRECTORY_SEPARATOR !== '\\' || $attempt >= 40) {
                    throw new RuntimeException("Cannot atomically install update file: {$target}");
                }
                usleep(25000);
            }
        } finally {
            @unlink($temporary);
        }
    }

    private function deleteFile(string $relativePath): void
    {
        $target = $this->targetPath($relativePath, true);
        if (!file_exists($target)) {
            return;
        }
        if (!is_file($target) || is_link($target) || !unlink($target)) {
            throw new RuntimeException("Cannot delete update target: {$relativePath}");
        }
    }

    /**
     * Moves generated files that no release tracks (so no package can delete them by hash) into
     * the snapshot's "retired" directory. Best effort: a file that cannot be moved stays in place
     * and does not fail an update that has already been applied.
     */
    private function retireObsoleteFiles(string $snapshotId): array
    {
        $retired = [];
        foreach (ObsoleteAdminForms::find($this->root) as $relativePath) {
            try {
                $target = $this->targetPath($relativePath, true);
                $destination = $this->snapshotDirectory($snapshotId) . DIRECTORY_SEPARATOR . 'retired'
                    . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
                $this->ensureDirectory(dirname($destination), 0750);
                if (copy($target, $destination) && unlink($target)) {
                    $retired[] = $relativePath;
                }
            } catch (Throwable) {
                continue;
            }
        }
        return $retired;
    }

    private function targetPath(string $relativePath, bool $allowMissingParent): string
    {
        $relativePath = UpdatePackage::normalizePath($relativePath);
        $current = $this->root;
        $parts = explode('/', $relativePath);
        foreach ($parts as $index => $part) {
            $current .= DIRECTORY_SEPARATOR . $part;
            if (is_link($current)) {
                throw new RuntimeException("Symlink is not allowed in installed path: {$relativePath}");
            }
            if ($index < count($parts) - 1 && file_exists($current) && !is_dir($current)) {
                throw new RuntimeException("Installed parent is not a directory: {$relativePath}");
            }
            if (!$allowMissingParent && $index < count($parts) - 1 && !file_exists($current)) {
                $this->ensureDirectory($current, 0755);
            }
        }
        return $current;
    }

    private function statePath(): string
    {
        return $this->stateDirectory . DIRECTORY_SEPARATOR . self::STATE_FILE;
    }

    private function readState(): array
    {
        return $this->readJson($this->statePath()) ?? [];
    }

    private function readJson(string $path): ?array
    {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Cannot read JSON file: {$path}");
        }
        try {
            $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Invalid JSON file: {$path}", 0, $e);
        }
        if (!is_array($value)) {
            throw new RuntimeException("JSON file must contain an object: {$path}");
        }
        return $value;
    }

    private function writeJsonAtomic(string $path, array $value): void
    {
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $temporary = dirname($path) . DIRECTORY_SEPARATOR . '.' . basename($path)
            . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $json, LOCK_EX) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Cannot atomically write JSON file: {$path}");
        }
        @chmod($path, 0640);
    }

    /** The file queue's waiting jobs (JobQueue::pendingFileNames()), or null: another backend, or none to read. */
    private static function pendingJobs(): ?array
    {
        if (!class_exists('JobQueue')) return null;
        try {
            return PrivateOwner::run(static fn(): ?array => JobQueue::pendingFileNames());
        } catch (Throwable $e) {
            if (class_exists('Logger')) Logger::exception('update.pending_jobs_unreadable', $e);
            return null;
        }
    }

    /** R65: the jobs the update's migrations queued, in its snapshot, for the rollback of its database (restoreSnapshot()). */
    private function recordQueuedJobs(string $id, array $names): void
    {
        $path = $this->snapshotDirectory($id) . DIRECTORY_SEPARATOR . 'snapshot.json';
        $metadata = $this->readJson($path);
        if (!$metadata) return;
        $metadata['queued_jobs'] = $names;
        $this->writeJsonAtomic($path, $metadata);
    }

    private function setSnapshotStatus(string $id, string $status, ?string $error = null, ?array $discardedWrites = null): void
    {
        $path = $this->snapshotDirectory($id) . DIRECTORY_SEPARATOR . 'snapshot.json';
        $metadata = $this->readJson($path);
        if (!$metadata) {
            throw new RuntimeException("Snapshot metadata missing: {$id}");
        }
        $metadata['status'] = $status;
        $metadata['updated_at'] = gmdate('c');
        if ($error !== null) {
            $metadata['error'] = $error;
        }
        if ($discardedWrites !== null) {
            $metadata['discarded_writes'] = $discardedWrites;
        }
        $this->writeJsonAtomic($path, $metadata);
    }

    /**
     * R42 (review round 16, finding 2): the database root updates reads and writes only as the owner of the private
     * directory (PrivateOwner; a no-op unless root updates a tree whose private directory the web user owns).
     */
    private function highWaterMarks(): array
    {
        return PrivateOwner::run(fn(): array => $this->readHighWaterMarks());
    }

    private function discardedWrites(array $snapshot): ?array
    {
        return PrivateOwner::run(fn(): ?array => $this->countDiscardedWrites($snapshot));
    }

    private function numberingHighWater(): array|string
    {
        return PrivateOwner::run(fn(): array|string => $this->readNumberingHighWater());
    }

    /** Highest id per tracked table (0 when empty); a table that cannot be read is left out. */
    private function readHighWaterMarks(): array
    {
        $marks = [];
        if ($this->database === null) {
            return $marks;
        }
        foreach (self::HIGH_WATER_TABLES as $table) {
            if (!self::tableExists($this->database, $table)) continue; // not created yet on this installation
            try {
                $marks[$table] = (int)$this->database->query("SELECT COALESCE(MAX(id), 0) FROM {$table}")->fetchColumn();
            } catch (Throwable $e) {
                $marks[$table] = null; // exists but unreadable: unknown, never zero
            }
        }
        return $marks;
    }

    /**
     * Rows each tracked table gained since the snapshot's high-water mark: what restoring the
     * snapshot throws away. A count that cannot be read is null (unknown, never assumed zero).
     * Returns null for a snapshot without a database, or when this instance has no connection
     * (cli/update.php rollback, where --accept-data-loss already acknowledged the loss).
     */
    private function countDiscardedWrites(array $snapshot): ?array
    {
        if (!is_array($snapshot['database'] ?? null) || $this->database === null) {
            return null;
        }
        $marks = $snapshot['database']['high_water'] ?? null;
        $tracked = $snapshot['database']['high_water_tables'] ?? null;
        $counts = [];
        foreach (self::HIGH_WATER_TABLES as $table) {
            if (is_array($marks) && !array_key_exists($table, $marks)) {
                // Tracked by the snapshot but absent: the table did not exist then. Not tracked (a snapshot taken by
                // v2.1.0 or older): its rows written since are unknown, unless the table does not exist now either.
                if (is_array($tracked) && in_array($table, $tracked, true)) continue;
                if (!self::tableExists($this->database, $table)) continue;
                $counts[$table] = null;
                continue;
            }
            $mark = is_array($marks) ? $marks[$table] : null;
            if (!is_int($mark)) {
                $counts[$table] = null;
                continue;
            }
            try {
                $statement = $this->database->prepare("SELECT COUNT(*) FROM {$table} WHERE id > ?");
                $statement->execute([$mark]);
                $counts[$table] = (int)$statement->fetchColumn();
            } catch (Throwable $e) {
                $counts[$table] = null;
            }
        }
        return $counts;
    }

    /**
     * The last number of every document series (invoices, credit notes), read before a rollback restores the database.
     * Documents numbered after the snapshot were already sent; the restored counters would hand their numbers out again.
     * Never throws (it runs right before an automatic rollback): an unreadable counter is returned as the error text.
     * @return array<string, list<array<string, int|string>>>|string table => rows (key columns + last_number), or the error
     */
    private function readNumberingHighWater(): array|string
    {
        $marks = [];
        if ($this->database === null) {
            return $marks;
        }
        try {
            foreach (self::NUMBERING_TABLES as $table => $key) {
                if (!self::tableExists($this->database, $table)) continue; // not created (yet) on this installation
                $columns = implode(', ', $key);
                $marks[$table] = $this->database->query("SELECT {$columns}, MAX(last_number) AS last_number FROM {$table}
                    GROUP BY {$columns}")->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
        return $marks;
    }

    private static function tableExists(PDO $database, string $table): bool
    {
        $statement = $database->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $database->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?")
            : $database->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $statement->execute([$table]);
        return $statement->fetchColumn() !== false;
    }

    /**
     * raiseNumbering() on the restored database. The database is already restored, so a failure here is reported
     * (the error text instead of the count), not thrown as a failed rollback.
     */
    private static function tryRaiseNumbering(Closure $connect, array $numbering): int|string
    {
        try {
            return self::raiseNumbering($connect(), $numbering);
        } catch (Throwable $e) {
            return get_class($e) . ': ' . $e->getMessage();
        }
    }

    /**
     * Raises the restored counters back to $marks (never lowers one), so the next document continues after the last
     * number issued before the rollback. Returns how many series were raised.
     */
    private static function raiseNumbering(PDO $database, array $marks): int
    {
        if (isset($marks['invoice_number_counters']) && !self::tableExists($database, 'invoice_number_counters')) {
            // Rolled back to before the per-seller series existed: the legacy (year, prefix) series numbers again.
            $legacy = [];
            foreach (array_merge($marks['invoice_counters'] ?? [], $marks['invoice_number_counters']) as $row) {
                $id = $row['year'] . "\0" . $row['prefix'];
                $legacy[$id] = ['year' => $row['year'], 'prefix' => $row['prefix'],
                    'last_number' => max((int)($legacy[$id]['last_number'] ?? 0), (int)$row['last_number'])];
            }
            $marks['invoice_counters'] = array_values($legacy);
            unset($marks['invoice_number_counters']);
        }
        $raised = 0;
        foreach ($marks as $table => $rows) {
            $key = self::NUMBERING_TABLES[$table] ?? null;
            if ($key === null || !self::tableExists($database, $table)) continue;
            $where = implode(' AND ', array_map(static fn(string $column): string => "{$column} = :{$column}", $key));
            $current = $database->prepare("SELECT MAX(last_number) FROM {$table} WHERE {$where}");
            // R16: each named placeholder once; MySQL native prepares (Db.php) reject a repeated one with HY093.
            $update = $database->prepare("UPDATE {$table} SET last_number = :n WHERE {$where} AND last_number < :below");
            $insert = $database->prepare("INSERT INTO {$table} (" . implode(', ', $key) . ', last_number) VALUES (:'
                . implode(', :', $key) . ', :n)');
            foreach ($rows as $row) {
                $params = [];
                foreach ($key as $column) $params[":{$column}"] = $row[$column];
                $current->execute($params);
                $restored = $current->fetchColumn();
                $issued = (int)$row['last_number'];
                if ($restored !== null && $restored !== false && (int)$restored >= $issued) continue;
                $restored === null || $restored === false
                    ? $insert->execute($params + [':n' => $issued])
                    : $update->execute($params + [':n' => $issued, ':below' => $issued]);
                $raised++;
            }
        }
        return $raised;
    }

    /**
     * Makes a rollback that discards data loud: logs and raises a critical incident when rows were
     * (or may have been) written since the snapshot. Returns the operator notice, or null when the
     * rollback provably discarded no tracked rows.
     */
    private function reportDiscardedWrites(?array $discarded, string $context, int|string|null $numberingRaised = null): ?string
    {
        // The counters could not be raised: the next invoice or credit note may repeat a number already sent.
        $numberingNotice = is_string($numberingRaised)
            ? "; the invoice/credit note counters could not be raised past the numbers issued before the rollback ({$numberingRaised}):"
                . ' raise invoice_number_counters by hand before the shop issues another document'
            : '';
        if ($numberingNotice !== '' && class_exists('IncidentMonitor')) {
            IncidentMonitor::report('update.rollback_numbering', 'update', 'critical', ['error' => $numberingRaised]);
        }
        if ($discarded === null) {
            return $numberingNotice !== '' ? $context . ' restored the database' . $numberingNotice : null;
        }
        $known = array_filter($discarded, static fn($count): bool => is_int($count));
        $total = array_sum($known);
        $unknown = array_keys(array_diff_key($discarded, $known));
        if ($total === 0 && $unknown === []) {
            return $numberingNotice !== '' ? $context . ' restored the database' . $numberingNotice : null;
        }
        $parts = [];
        foreach ($known as $table => $count) {
            if ($count > 0) $parts[] = "{$count} {$table} row(s)";
        }
        if ($unknown !== []) $parts[] = 'an unknown number of ' . implode('/', $unknown) . ' rows';
        $notice = "{$context} discarded " . implode(' and ', $parts) . ' written after the update snapshot;'
            . ' recover them from the pre-update data (orders, customers, payments, payment provider records) before reopening the shop'
            . (($known['invoices'] ?? 0) > 0 || in_array('invoices', $unknown, true)
                ? '; discarded invoices and credit notes were already issued' . ($numberingNotice === '' ? ': their numbers are not issued again' : '')
                    . ', re-enter them from the sent PDFs'
                : '')
            . $numberingNotice;
        if (class_exists('IncidentMonitor')) {
            IncidentMonitor::report('update.rollback_discarded_writes', 'update', 'critical', ['count' => $total]);
        }
        return $notice;
    }

    private function assertApplicable(array $report): void
    {
        if (!empty($report['blockers'])) {
            throw new RuntimeException('Update blocked: ' . implode('; ', $report['blockers']));
        }
        if (!empty($report['conflicts'])) {
            $details = [];
            foreach ($report['conflicts'] as $path => $reason) {
                $details[] = "{$path}: {$reason}";
            }
            throw new RuntimeException('Update conflicts: ' . implode('; ', $details));
        }
    }

    private function snapshotDirectory(string $id): string
    {
        return $this->stateDirectory . DIRECTORY_SEPARATOR . 'snapshots' . DIRECTORY_SEPARATOR . $id;
    }

    /**
     * R28 (review round 28, finding 6): an update once run as root (the 2.1.2 updater, which kept root) left the state
     * directory, installed.json or snapshots owned by root. The next step runs as the owner of the application root and
     * read nothing there: it reported "version unknown" and "no snapshots" instead of the cause. Refuse with the fix.
     */
    private static function assertStateAccessible(string $directory): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid') || posix_geteuid() === 0) return;
        $pending = [$directory];
        while ($pending !== []) {
            $path = array_pop($pending);
            $isDirectory = is_dir($path) && !is_link($path);
            $usable = $isDirectory ? is_readable($path) && is_writable($path) && is_executable($path) : is_readable($path);
            if (!$usable) {
                clearstatcache(true, $path);
                $owner = @fileowner($path);
                $ownerName = $owner === false ? '?' : (string)((posix_getpwuid($owner) ?: [])['name'] ?? $owner);
                $self = posix_geteuid();
                $selfName = (string)((posix_getpwuid($self) ?: [])['name'] ?? $self);
                throw new RuntimeException("The update state {$path} belongs to {$ownerName} and this step's user {$selfName}"
                    . " (uid {$self}) cannot " . ($isDirectory ? 'list and write' : 'read') . ' it (an update run as root leaves'
                    . " it so). As root run: chown -R {$selfName}: " . escapeshellarg($directory)
                    . ", then run this step again as {$selfName}, never as root.");
            }
            if ($isDirectory) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') $pending[] = $path . DIRECTORY_SEPARATOR . $entry;
                }
            }
        }
    }

    /**
     * R44 (review round 16, low 3): root created a missing update directory first (root's, in the private directory the
     * web user writes) and refused it only afterwards, leaving it behind. Root creates it only where cli_not_root_only()
     * accepts it: the nearest existing directory and every one above it root's, written by no one else (sticky aside).
     */
    private static function assertRootMayCreate(string $path): void
    {
        clearstatcache();
        if (file_exists($path) || is_link($path)) return;
        $existing = $path;
        while (!file_exists($existing) && !is_link($existing) && dirname($existing) !== $existing) $existing = dirname($existing);
        for ($dir = $existing; ; $dir = dirname($dir)) {
            $s = @stat($dir);
            if (!is_array($s) || ((int)$s['mode'] & 0170000) !== 0040000 || (int)$s['uid'] !== 0
                || (((int)$s['mode'] & 0022) !== 0 && ((int)$s['mode'] & 01000) === 0)) {
                throw new RuntimeException("REFUSED: this step runs as root, but the update directory {$path} does not exist and {$dir} is not root's alone,"
                    . ' so root would create it where another account can change it (nothing was created). Run the step as the owner of the'
                    . ' application root, or set update_storage_dir to a directory only root can write (not under a directory the web user writes).');
            }
            if ($dir === dirname($dir)) break;
        }
    }

    private function ensureDirectory(string $path, int $mode): void
    {
        if (is_link($path)) {
            throw new RuntimeException("Directory cannot be a symlink: {$path}");
        }
        if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException("Cannot create directory: {$path}");
        }
    }

    private function lock(): void
    {
        $path = $this->stateDirectory . DIRECTORY_SEPARATOR . '.update.lock';
        $this->lockHandle = fopen($path, 'c');
        if (!is_resource($this->lockHandle) || !FileSystem::tryLock($this->lockHandle, $path)) {
            if (is_resource($this->lockHandle)) {
                fclose($this->lockHandle);
            }
            $this->lockHandle = null;
            throw new RuntimeException('Another update process is already running');
        }
    }

    private function unlock(): void
    {
        if (is_resource($this->lockHandle)) {
            @flock($this->lockHandle, LOCK_UN);
            @fclose($this->lockHandle);
        }
        $this->lockHandle = null;
    }

    private function absolutePath(string $path): string
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException('Update state directory is invalid');
        }
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\\\')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $path);
        if (!$absolute) {
            $path = $this->root . DIRECTORY_SEPARATOR . $path;
        }
        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    private function isInside(string $candidate, string $parent): bool
    {
        $candidate = strtolower(rtrim(str_replace('\\', '/', $candidate), '/'));
        $parent = strtolower(rtrim(str_replace('\\', '/', $parent), '/'));
        return $candidate === $parent || str_starts_with($candidate . '/', $parent . '/');
    }

    private function removeTree(string $path): void
    {
        FileSystem::removeTree($path);
    }

    /**
     * R63 (review round 28, finding 8): a path quoted for glob(). Kept here rather than PathPattern: the 2.1.x updater
     * may run this file after the swap and roll back to a tree without that class.
     */
    private static function globQuote(string $literal): string
    {
        if (DIRECTORY_SEPARATOR === '\\') return $literal;
        return (string)preg_replace('/[\\\\*?\[\]{}]/', '\\\\$0', $literal);
    }
}

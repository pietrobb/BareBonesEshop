<?php
$pdo ??= test_commerce_fixture();

// Review round 25 (R65), low findings.
echo "\n--- R65 lows: suite data directory, ... ---\n";

$r65lApp = dirname(TEST_CLI_DIR);
$r65lFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R65 lows {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
/** Run PHP in a fresh temp directory; returns [exit, output, the suite directories left in it]. */
$r65lInTemp = static function (array $args, ?int $signal = null, array $preexisting = []) use ($r65lApp): array {
    $temp = sys_get_temp_dir() . '/r65l-tmp-' . bin2hex(random_bytes(4));
    mkdir($temp, 0700);
    foreach ($preexisting as $dir) mkdir($temp . '/' . $dir, 0700);
    $env = getenv();
    foreach (['TMPDIR', 'TEMP', 'TMP'] as $name) $env[$name] = $temp;
    $process = proc_open(array_merge([PHP_BINARY], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $r65lApp, $env);
    fclose($pipes[0]);
    $out = '';
    if ($signal !== null) { // wait until the harness is loaded, then send the signal (as `timeout` or Ctrl-C does)
        while (!str_contains($out, "\n") && ($line = fgets($pipes[1])) !== false) $out .= $line;
        proc_terminate($process, $signal);
    }
    $out .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $left = glob($temp . '/' . AppConfig::SUITE_DIR_PREFIX . '*') ?: [];
    FileSystem::removeTree($temp);
    return [$exit, $out, array_map('basename', $left)];
};

// 1. Every run of the suite left its barebones-suite-data-* directory (~135 MB) in /tmp: over 5000 filled the disk.
try {
    $r65lHarness = var_export($r65lApp . '/cli/tests/TestHarness.php', true);
    $r65lEnd = [
        'normal' => '',
        'exception' => 'throw new RuntimeException("r65l probe");',
        'fatal' => 'r65l_no_such_function();',
        'exit' => 'exit(3);',
    ];
    foreach ($r65lEnd as $r65lCase => $r65lCode) {
        [$exit, $out, $left] = $r65lInTemp(['-d', 'log_errors=0', '-d', 'display_errors=1', '-r', "require {$r65lHarness}; echo 'R65LDIR=' . (is_dir(TEST_DATA_DIR) ? basename(TEST_DATA_DIR) : 'missing') . \"\\n\"; {$r65lCode}"]);
        assert_true(preg_match('~R65LDIR=' . preg_quote(AppConfig::SUITE_DIR_PREFIX, '~') . '~', $out) === 1 && $left === [],
            "R65 lows suite data ({$r65lCase}): the suite's data directory exists during the run and is removed when it ends (exit {$exit}, left: "
            . json_encode($left) . ($left === [] ? '' : ', ' . substr(trim($out), 0, 200)) . ')');
    }
    // Killed by a signal: no shutdown function ran without a handler (`timeout` sends SIGTERM, Ctrl-C SIGINT).
    if (function_exists('posix_kill')) {
        foreach (['sigterm' => SIGTERM, 'sigint' => SIGINT, 'sighup' => SIGHUP] as $r65lCase => $r65lSignal) {
            [$exit, $out, $left] = $r65lInTemp(['-r', "require {$r65lHarness}; echo 'R65LDIR=' . basename(TEST_DATA_DIR) . \"\\n\"; sleep(30);"], $r65lSignal);
            assert_true(str_contains($out, 'R65LDIR=' . AppConfig::SUITE_DIR_PREFIX) && $left === [] && $exit === 128 + $r65lSignal,
                "R65 lows suite data ({$r65lCase}): a run ended by the signal removes its data directory (exit {$exit}, left: " . json_encode($left) . ')');
        }
        // Killed outright (SIGKILL, out of memory): the next run removes the directory of a process that is gone, and
        // leaves a live run's directory and the directories other scenarios name differently.
        $r65lGone = proc_open([PHP_BINARY, '-r', ''], [], $r65lGonePipes);
        $r65lGonePid = (int)proc_get_status($r65lGone)['pid'];
        proc_close($r65lGone);
        $r65lLive = AppConfig::SUITE_DIR_PREFIX . getmypid() . '-cafebabe';
        $r65lOther = AppConfig::SUITE_DIR_PREFIX . 'r65l-0badf00d';
        [$exit, $out, $left] = $r65lInTemp(['-r', "require {$r65lHarness};"], null, [AppConfig::SUITE_DIR_PREFIX . $r65lGonePid . '-deadbeef', $r65lLive, $r65lOther]);
        sort($left);
        assert_true($exit === 0 && $left === [$r65lLive, $r65lOther],
            "R65 lows suite data (killed run): the next run removes a dead run's directory and keeps the others (exit {$exit}, left: " . json_encode($left) . ')');
    }
    // The real runner aborting before its summary (exit() inside its shutdown report skips later shutdown functions).
    [$exit, $out, $left] = $r65lInTemp(['cli/test.php', '--only=R65LowsNoSuchScenario.php']);
    assert_true($exit !== 0 && str_contains($out, 'TEST SUITE ABORTED') && $left === [],
        "R65 lows suite data (aborted run): cli/test.php removes its data directory also when the run aborts (exit {$exit}, left: " . json_encode($left) . ')');
} catch (Throwable $e) {
    $r65lFail('suite data directory', $e);
}

// 2. Checkout retried an order-number collision with the same failed statement, which SQLite refuses to run again
//    ("21 bad parameter or other API misuse"): the order failed instead of taking the next number (Orders.php:211).
try {
    Bootstrap::initStoreContext('/', '', 'default');
    $r65lCategory = (int)$pdo->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, 'R65L-NUM', 'r65l-num', 'R65 Lows Number', 900, 5, 'active')")
        ->execute([$r65lCategory ?: null]);
    $r65lProduct = (int)$pdo->query("SELECT id FROM products WHERE sku = 'R65L-NUM'")->fetchColumn();
    $r65lWarehouse = (int)$pdo->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($r65lWarehouse > 0) $pdo->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) VALUES (?, 'R65L-NUM', 5, 0)")->execute([$r65lWarehouse]);
    $r65lTaken = 'ORD-R65L-' . strtoupper(bin2hex(random_bytes(3)));
    $r65lFresh = 'ORD-R65L-' . strtoupper(bin2hex(random_bytes(3)));
    $r65lPlace = static function (array $numbers, string $email) use ($r65lProduct, &$r65lTried): array {
        $r65lTried = [];
        Orders::setOrderNumberGeneratorForTesting(static function () use (&$r65lTried, $numbers): string {
            return $r65lTried[] = $numbers[min(count($r65lTried), count($numbers) - 1)];
        });
        try {
            return [Orders::create([['product_id' => $r65lProduct, 'variant_id' => null, 'qty' => 1, 'price' => 900, 'sku' => 'R65L-NUM', 'name' => 'R65 Lows Number', 'variant_name' => '']],
                ['name' => 'R65L Number', 'email' => $email, 'phone' => '+421900000065', 'currency' => 'eur', 'shipping_cost' => 0, 'tax_amount' => 0,
                 'address' => ['street' => 'Cislo 1', 'city' => 'Bratislava', 'zip' => '81101', 'country' => 'SK']], 'bank_transfer'), ''];
        } catch (Throwable $e) {
            return [0, get_class($e) . ': ' . $e->getMessage()];
        } finally {
            Orders::setOrderNumberGeneratorForTesting(null);
        }
    };
    $r65lTried = [];
    [$r65lFirst, $r65lError] = $r65lPlace([$r65lTaken], 'r65l-first@example.test');
    assert_true($r65lFirst > 0, "R65 lows order number: the first order takes {$r65lTaken} ({$r65lError})");
    [$r65lOrder, $r65lError] = $r65lPlace([$r65lTaken, $r65lFresh], 'r65l-second@example.test');
    assert_true($r65lOrder > 0 && $r65lTried === [$r65lTaken, $r65lFresh] && (Orders::byId($r65lOrder)['order_number'] ?? '') === $r65lFresh,
        'R65 lows order number (' . Db::driver() . '): a number taken by another order is retried with the next one and the order is placed (was: '
        . ($r65lError !== '' ? $r65lError : 'placed') . ', tried ' . json_encode($r65lTried) . ')');
} catch (Throwable $e) {
    $r65lFail('order number collision', $e);
}

// 3. Restore and GDPR: the doctor failed backup.set_aside on a salt set aside while gdpr_hash_salt is configured (no salt
//    file is read then), and for good on a job set aside once the live queue had run it (it left pending/).
$r65lTmp = sys_get_temp_dir() . '/r65l-aside-' . bin2hex(random_bytes(4));
try {
    $r65lData = $r65lTmp . '/data';
    $r65lRun = $r65lTmp . '/recovery/from-backup/20261129-120000-' . str_repeat('5', 12);
    $r65lJob = '20261129-email_send-r65l.json';
    mkdir($r65lRun . '/jobs/pending', 0700, true);
    mkdir($r65lData . '/jobs/pending', 0700, true);
    file_put_contents($r65lRun . '/gdpr_salt', str_repeat('c3', 32));
    file_put_contents($r65lRun . '/jobs/pending/' . $r65lJob, '{"type":"email_send"}');
    $r65lCfg = array_merge((array)(require AppConfig::path($r65lApp)), ['db_driver' => 'sqlite', 'backup_recovery_dir' => $r65lTmp . '/recovery',
        'gdpr_salt_file' => $r65lData . '/gdpr_salt', 'jobs_dir' => $r65lData . '/jobs', 'gdpr_hash_salt' => '']);
    $r65lAside = static function (array $config) use ($r65lApp): array {
        foreach ((array)(Setup::doctor($config, $r65lApp)['checks'] ?? []) as $check) {
            if (($check['name'] ?? '') === 'backup.set_aside') return $check;
        }
        return [];
    };
    $r65lMissing = static fn(): array => array_keys(RestoreRecovery::missingLive($r65lTmp . '/recovery', BackupService::defaultFileSources($r65lCfg, $r65lApp)));

    $r65lCheck = $r65lAside($r65lCfg);
    assert_true(($r65lCheck['status'] ?? '') === 'fail' && str_contains((string)($r65lCheck['message'] ?? ''), 'GDPR salt') && $r65lMissing() === ['gdpr_salt', 'jobs'],
        'R65 lows doctor: without gdpr_hash_salt the salt and the job set aside fail backup.set_aside: ' . json_encode($r65lCheck));
    $r65lCheck = $r65lAside(['gdpr_hash_salt' => str_repeat('d4', 32)] + $r65lCfg);
    assert_true(($r65lCheck['status'] ?? '') === 'fail' && !str_contains((string)($r65lCheck['message'] ?? ''), 'GDPR salt'),
        'R65 lows doctor: with gdpr_hash_salt configured the salt set aside is not reported (was: a FAIL for a file the shop does not read): ' . json_encode($r65lCheck));

    rename($r65lRun . '/gdpr_salt', $r65lData . '/gdpr_salt');
    mkdir($r65lData . '/jobs/completed', 0700, true);
    file_put_contents($r65lData . '/jobs/completed/' . $r65lJob, '{"type":"email_send"}');
    clearstatcache();
    assert_true($r65lMissing() === [] && ($r65lAside($r65lCfg)['status'] ?? 'none') !== 'fail',
        'R65 lows doctor: a job set aside that the live queue already ran (completed/) no longer fails backup.set_aside (was: failed for good): '
        . json_encode($r65lMissing()) . ' ' . json_encode($r65lAside($r65lCfg)));
    rename($r65lData . '/jobs/completed/' . $r65lJob, $r65lData . '/jobs/failed-' . $r65lJob);
    mkdir($r65lData . '/jobs/failed', 0700, true);
    rename($r65lData . '/jobs/failed-' . $r65lJob, $r65lData . '/jobs/failed/' . $r65lJob);
    clearstatcache();
    assert_equals([], $r65lMissing(), 'R65 lows doctor: a job set aside that failed in the live queue counts as there too');

    // R71 (review round 30, R63 b): the backup's own completed/ and failed/ jobs are history, nothing to put back, even
    // once the live queue no longer has them (cleaned up, a new server). Was: each failed backup.set_aside for good.
    FileSystem::removeTree($r65lData . '/jobs');
    mkdir($r65lData . '/jobs/pending', 0700, true);
    mkdir($r65lRun . '/jobs/completed', 0700, true);
    mkdir($r65lRun . '/jobs/failed', 0700, true);
    rename($r65lRun . '/jobs/pending/' . $r65lJob, $r65lRun . '/jobs/completed/' . $r65lJob);
    file_put_contents($r65lRun . '/jobs/failed/20261129-email_send-r71b.json', '{"type":"email_send"}');
    clearstatcache();
    $r71bDone = [$r65lMissing(), $r65lAside($r65lCfg)['status'] ?? 'none'];
    file_put_contents($r65lRun . '/jobs/pending/20261129-email_send-r71c.json', '{"type":"email_send"}');
    clearstatcache();
    assert_equals([[], true, ['jobs'], 1], [$r71bDone[0], $r71bDone[1] !== 'fail', $r65lMissing(),
        RestoreRecovery::missingLive($r65lTmp . '/recovery', BackupService::defaultFileSources($r65lCfg, $r65lApp))['jobs']['files'] ?? 0],
        'R71 R63 b: jobs the backup had already completed or failed are not reported missing even when the live queue no longer has them; a pending one still is (was: backup.set_aside failed for good)');
} catch (Throwable $e) {
    $r65lFail('restore set-aside doctor', $e);
} finally {
    FileSystem::removeTree($r65lTmp);
}

// 4. Pruning the older restores' runs removed the only copy of a GDPR salt the live shop still waited for, once five later
//    restores (of backups without it) followed and the run was 30 days old.
$r65lTmp = sys_get_temp_dir() . '/r65l-prune-' . bin2hex(random_bytes(4));
$r65lPrunePdo = null;
try {
    $r65lShop = $r65lTmp . '/shop';
    $r65lData = $r65lTmp . '/data';
    mkdir($r65lShop . '/themes/default', 0700, true);
    mkdir($r65lData . '/jobs/pending', 0700, true);
    file_put_contents($r65lShop . '/config.php', "<?php return ['db_name' => 'r65l'];");
    file_put_contents($r65lData . '/stores.json', '{"stores":{}}');
    $r65lSources = BackupService::defaultFileSources(['private_runtime_dir' => $r65lData, 'jobs_dir' => $r65lData . '/jobs',
        'invoice_storage_dir' => $r65lData . '/invoices', 'uploads_dir' => $r65lShop . '/uploads', 'gdpr_salt_file' => $r65lData . '/gdpr_salt',
        'digital_assets_base_dir' => $r65lData . '/downloads'], $r65lShop);
    $r65lPrunePdo = new PDO('sqlite:' . $r65lTmp . '/files.db', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r65lPrunePdo->exec('CREATE TABLE x (id INTEGER PRIMARY KEY)');
    BackupService::init($r65lPrunePdo, ['enabled' => true, 'storage' => 'local', 'compression' => false, 'auto_gc_on_backup' => false,
        'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'minimum_kept' => 5], 'storage_dir' => $r65lTmp . '/backups',
        'recovery_dir' => $r65lTmp . '/recovery', 'files' => $r65lSources], $r65lShop);
    // A backup without a salt; the live shop has none yet either. Its stores.json differs, so every restore sets a copy aside.
    $r65lPath = (string)BackupService::create(['label' => 'manual'])['remote_path'];
    file_put_contents($r65lData . '/stores.json', '{"stores":{"default":{}}}');
    BackupService::restoreFiles($r65lPath);
    $r65lFrom = BackupService::asideDirectory();
    $r65lSaltRun = $r65lFrom . '/' . gmdate('Ymd-His', time() - 40 * 86400) . '-' . str_repeat('e', 12);
    $r65lOtherRun = $r65lFrom . '/' . gmdate('Ymd-His', time() - 41 * 86400) . '-' . str_repeat('f', 12);
    mkdir($r65lSaltRun, 0700, true);
    mkdir($r65lOtherRun, 0700, true);
    file_put_contents($r65lSaltRun . '/gdpr_salt', str_repeat('e5', 32));
    file_put_contents($r65lOtherRun . '/config.php', "<?php return [];");
    for ($r65lI = 0; $r65lI < 6; $r65lI++) BackupService::restoreFiles($r65lPath);
    clearstatcache();
    assert_true(is_file($r65lSaltRun . '/gdpr_salt'),
        'R65 lows prune: the 40-day-old run with the only copy of the salt the live shop lacks survives six more restores (was: removed with the others)');
    assert_true(!is_dir($r65lOtherRun), 'R65 lows prune: a 41-day-old run beyond the newest five without such a copy is still removed');

    // Once the salt is in place the run is no longer needed and goes with the next restore.
    rename($r65lSaltRun . '/gdpr_salt', $r65lData . '/gdpr_salt');
    file_put_contents($r65lSaltRun . '/config.php', "<?php return [];");
    BackupService::restoreFiles($r65lPath);
    clearstatcache();
    assert_true(!is_dir($r65lSaltRun), 'R65 lows prune: once the salt was moved in, that old run is removed like the others');
} catch (Throwable $e) {
    $r65lFail('prune keeps the pending salt', $e);
} finally {
    BackupService::reset();
    $r65lPrunePdo = null;
    gc_collect_cycles();
    FileSystem::removeTree($r65lTmp);
}

// 5. Two shops whose MySQL databases shared their first 48 characters restored through the same scratch database (and
//    their first 51, updated through the same probe database): the default name cut the live one's.
try {
    $r65lLong = str_repeat('shop_production_eu_central_', 2);
    foreach (['_restore_scratch', '_update_probe'] as $r65lSuffix) {
        $r65lA = BackupService::derivedDatabaseName($r65lLong . 'alpha', $r65lSuffix);
        $r65lB = BackupService::derivedDatabaseName($r65lLong . 'beta', $r65lSuffix);
        assert_true($r65lA !== $r65lB && strlen($r65lA) <= 64 && strlen($r65lB) <= 64 && str_ends_with($r65lA, $r65lSuffix)
            && preg_match('/^[A-Za-z0-9_]{1,64}$/', $r65lA) === 1,
            "R65 lows scratch name: databases sharing their first 54 characters get different {$r65lSuffix} databases within 64 characters: " . json_encode([$r65lA, $r65lB]));
    }
    assert_equals(['shop_restore_scratch', 'shop_update_probe'],
        [BackupService::derivedDatabaseName('shop', '_restore_scratch'), BackupService::derivedDatabaseName('shop', '_update_probe')],
        'R65 lows scratch name: a short database name keeps its scratch and probe names as before');
} catch (Throwable $e) {
    $r65lFail('scratch database name', $e);
}

// 6. PathPattern::quote() returned a Windows path as it was: C:\x\shop[1]\db still matched (and the sweeps deleted) the
//    files of C:\x\shop1\db. Its [ now goes into a class of its own, which every glob() matches literally.
$r65lTmp = sys_get_temp_dir() . '/r65l-glob-' . bin2hex(random_bytes(4));
try {
    foreach (['shop[1]', 'shop1'] as $r65lDir) {
        mkdir($r65lTmp . '/' . $r65lDir, 0700, true);
        file_put_contents($r65lTmp . '/' . $r65lDir . '/db.sqlite', 'x');
    }
    assert_equals('C:\\x\\shop[[]1]\\a{b}', PathPattern::quote('C:\\x\\shop[1]\\a{b}', true),
        'R65 lows glob: on Windows quote() puts a [ into a class of its own and leaves the separators alone (was: returned unchanged)');
    $r65lMatched = array_map(static fn(string $f): string => basename(dirname($f)), glob(PathPattern::quote($r65lTmp . '/shop[1]', true) . '/*.sqlite') ?: []);
    assert_equals(['shop[1]'], $r65lMatched, 'R65 lows glob: the Windows-quoted pattern matches only the directory named shop[1], not shop1');
    assert_true(count(EmailTemplates::allowedVariables('order_confirmation')) > 3,
        'R65 lows glob: e-mail template variables are still found without GLOB_BRACE');
} catch (Throwable $e) {
    $r65lFail('PathPattern on Windows', $e);
} finally {
    FileSystem::removeTree($r65lTmp);
}

// 7. The released R60 version of 20261121120000_sales_daily was missing from the released checksum fixture, so a later
//    edit of it would not have been caught for the installs that ran it. Every migration's current content is listed.
$r65lReleased = json_decode((string)file_get_contents(TEST_CLI_DIR . '/tests/fixtures/released-migration-checksums.json'), true);
$r65lUnlisted = [];
foreach (glob(PathPattern::quote($r65lApp . '/migrations') . '/*.php') ?: [] as $r65lFile) {
    $r65lName = basename($r65lFile, '.php');
    $r65lLf = str_replace("\r\n", "\n", (string)file_get_contents($r65lFile));
    if (!in_array(hash('sha256', $r65lLf), (array)($r65lReleased[$r65lName]['lf'] ?? []), true)
        || !in_array(hash('sha256', str_replace("\n", "\r\n", $r65lLf)), (array)($r65lReleased[$r65lName]['crlf'] ?? []), true)) $r65lUnlisted[] = $r65lName;
}
assert_equals([], $r65lUnlisted, 'R65 lows migrations: the current LF and CRLF checksum of every migration is in released-migration-checksums.json');

// 8. A store sharing another store's seller printed its own street and register entry on that seller's documents
//    (stores.json edited by hand); like the tax identity, they belong to the seller. Its own e-mail still applies.
$r65lSellers = ['stores' => [
    'sk' => ['currency' => 'eur', 'legal' => ['name' => 'Predajca s.r.o.', 'country' => 'SK', 'street' => 'Hlavná 1', 'zip' => '81101', 'city' => 'Bratislava',
        'register_note' => 'Zapísaná v OR OS Bratislava I, oddiel Sro, vložka 1/B', 'email' => 'info@predajca.test', 'ico' => '12345678']],
    'at' => ['currency' => 'eur', 'legal' => ['seller' => 'sk', 'street' => 'Fake 9', 'zip' => '1010', 'city' => 'Wien',
        'register_note' => 'FN 999 Handelsgericht', 'email' => 'at@predajca.test']],
]];
$r65lAt = SellerLegal::effective($r65lSellers, 'at', 'sk');
assert_equals(['Hlavná 1', '81101', 'Bratislava', 'Zapísaná v OR OS Bratislava I, oddiel Sro, vložka 1/B', 'at@predajca.test'],
    [$r65lAt['street'] ?? null, $r65lAt['zip'] ?? null, $r65lAt['city'] ?? null, $r65lAt['register_note'] ?? null, $r65lAt['email'] ?? null],
    'R65 lows seller: a store sharing the seller keeps the seller\'s address and register entry (was: its own from stores.json), its own e-mail applies');
assert_equals(['street', 'zip', 'city', 'register_note'], array_keys(SellerLegal::identityOverrides($r65lSellers, 'at')),
    'R65 lows seller: the doctor names the address and register fields the shared store sets and that are ignored');

// 8b. The store's country was checked only for two letters: "UK" (the United Kingdom is GB) or "XX" was saved and then
//     matched no VAT rate, shipping zone or document country. Admin → Stores refuses it; the doctor reports stores.json.
$r65lTmp = test_fixture_path('r65l-country');
@mkdir($r65lTmp, 0700, true);
try {
    copy(dirname(TEST_CLI_DIR) . '/stores.example.json', $r65lTmp . '/stores.json');
    StoreSettings::setPathForTesting($r65lTmp . '/stores.json');
    $r65lLegal = StoreSettings::load()['stores']['default']['legal'];
    $r65lInput = ['store_name' => 'R65L Shop', 'iban' => 'SK31 1200 0000 1987 4263 7541', 'bic' => 'TATRSKBX', 'ic_dph' => 'SK2020202020']
        + array_map('strval', array_filter($r65lLegal, 'is_scalar')) + ['payment_terms_days' => '14', 'vat_registered' => '1'];
    $r65lErr = I18n::t('admin.stores.err.country');
    $r65lBefore = (string)file_get_contents($r65lTmp . '/stores.json');
    $r65lOutcomes = [];
    foreach (['country' => ['UK', 'XX'], 'market_country' => ['UK', 'XX']] as $r65lField => $r65lCodes) {
        foreach ($r65lCodes as $r65lCode) {
            $r65lSaved = StoreSettings::save('default', [$r65lField => $r65lCode] + $r65lInput);
            $r65lOutcomes[] = !$r65lSaved['ok'] && in_array($r65lErr, $r65lSaved['errors'], true);
        }
    }
    assert_true(!in_array(false, $r65lOutcomes, true) && $r65lBefore === (string)file_get_contents($r65lTmp . '/stores.json'),
        'R65 lows country: Admin → Stores refuses UK and XX as the seller country and the market country, nothing saved (' . json_encode($r65lOutcomes) . ')');
    $r65lSaved = StoreSettings::save('default', ['country' => 'sk', 'market_country' => 'gb'] + $r65lInput);
    assert_true($r65lSaved['ok'] && (StoreSettings::load()['stores']['default']['country'] ?? null) === 'GB',
        'R65 lows country: assigned ISO codes are still saved, upper-cased (' . implode(' ', $r65lSaved['errors']) . ')');

    $r65lStores = json_decode((string)file_get_contents($r65lTmp . '/stores.json'), true);
    $r65lStores['stores']['default']['legal']['country'] = 'UK';
    $r65lStores['stores']['default']['country'] = 'XX';
    file_put_contents($r65lTmp . '/stores.json', json_encode($r65lStores, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    $r65lChecks = [];
    $r65lCfg = array_replace(require AppConfig::path(dirname(TEST_CLI_DIR)), ['private_runtime_dir' => $r65lTmp]);
    foreach (Setup::doctor($r65lCfg, dirname(TEST_CLI_DIR), Db::get())['checks'] as $r65lCheck) $r65lChecks[$r65lCheck['name']] = $r65lCheck;
    $r65lCountry = $r65lChecks['stores.country.default'] ?? [];
    assert_true(($r65lCountry['status'] ?? '') === 'fail' && str_contains((string)$r65lCountry['message'], 'legal.country="UK"')
        && str_contains((string)$r65lCountry['message'], ' country="XX"'),
        'R65 lows country: the doctor fails a hand-edited stores.json country that is not an ISO code (' . json_encode($r65lCountry, JSON_UNESCAPED_UNICODE) . ')');
} catch (Throwable $e) {
    $r65lFail('store country ISO', $e);
} finally {
    StoreSettings::setPathForTesting(null);
    FileSystem::removeTree($r65lTmp);
}

// 8c. "Issue invoice" allows three tries an hour per order. The limit was keyed by the order id alone and counted before
//     the order was looked up in the admin's store, so a manager of another store used up the tries of an order he cannot
//     see. The handler exits, so its order is read from the source: the store's order first, then a per-store key.
$r65lHandler = (string)file_get_contents($r65lApp . '/src/Entrypoints/Admin/Orders.php');
assert_true((bool)preg_match('/function handleOrderInvoiceIssue\(\).*?\$order = \$orderId > 0 \? Orders::byId\(\$orderId\) : null;.*?if \(\$order === null \|\| \$unpaid\s*\|\| !Security::rateLimit\(\'admin_invoice_issue_\' \. StoreContext::current\(\)->id\(\) \. \'_\' \. \$orderId/s', $r65lHandler),
    'R65 lows invoice limit: "Issue invoice" counts tries only for an order of the admin\'s store, keyed by store (was: any store\'s manager used them up)');

// 8d. shipping-import took values that are no setting without a word: -5 became 0, "abc" "not served", 3.99 (euros)
//     3 cents, "yes" for active an active method. They are errors now and the command imports nothing.
$r65lShipped = (array)json_decode((string)file_get_contents($r65lApp . '/shipping.json'), true);
$r65lEdited = $r65lShipped;
assert_equals([], Shipping::importSettings($r65lEdited, $r65lShipped)['errors'], 'R65 lows shipping-import: the shipped file itself has no errors');
$r65lEdited['methods']['standard']['rates']['domestic'] = ['base' => 3.99, 'per_kg' => 0];
$r65lEdited['methods']['standard']['rates']['eu'] = ['base' => -5];
$r65lEdited['methods']['standard']['free_above'] = 'fifty';
$r65lEdited['methods']['express']['active'] = 'yes';
$r65lEdited['methods']['express']['rates']['eu'] = ['base' => '1499', 'per_kg' => 'abc'];
$r65lEdited['methods']['express']['rates']['domestic'] = null;
$r65lImportErrors = Shipping::importSettings($r65lEdited, $r65lShipped)['errors'];
assert_true(count($r65lImportErrors) === 5 && str_contains(implode(' | ', $r65lImportErrors), 'standard: the price for zone domestic')
    && str_contains(implode(' | ', $r65lImportErrors), 'express: active must be true or false') && !str_contains(implode(' | ', $r65lImportErrors), 'express: the price for zone domestic'),
    'R65 lows shipping-import: 3.99, -5, "fifty", "yes" and per_kg "abc" are errors; a zone set to null (not served) is not (' . implode(' | ', $r65lImportErrors) . ')');
assert_true((bool)preg_match('/importSettings\(.*?if \(\$import\[\'errors\'\] !== \[\]\) \{.*?exit\(1\);.*?DataOverrides::saveShippingMethods/s', (string)file_get_contents($r65lApp . '/cli/setup.php')),
    'R65 lows shipping-import: the command exits before saving when there are errors');

// 8e. The message of a failed checkout lost only what the shopper typed, as typed: the surname alone, the name in capitals
//     (str_ireplace() folds ASCII only) and the phone in national format went to the PHP log.
$r65lSafe = new ReflectionMethod(CheckoutService::class, 'logSafeMessage');
$r65lSafe->setAccessible(true);
$r65lMasked = $r65lSafe->invoke(null,
    'Gateway refused: holder NOVÁK, recipient "JÁN NOVÁK", Novák; street HLAVNÁ 5; call 0905 123 456 or 905123456; order 2026000123, total 1234.50',
    ['name' => 'Ján Novák', 'street' => 'Hlavná 5', 'phone' => '+421 905 123 456', 'email' => 'jan@example.test']);
assert_true(!preg_match('/nov[aá]k|j[aá]n\b|hlavn|905/iu', $r65lMasked) && str_contains($r65lMasked, '2026000123') && str_contains($r65lMasked, '1234.50'),
    'R65 lows checkout log: the surname alone, the name in capitals and the phone in national format are masked; order number and total stay (' . $r65lMasked . ')');

// 9. A job a migration queued (sales_daily_build) stayed in the file queue when the update was rolled back, for a
//    database without its tables. A job queued before the update stays.
$r65lTmp = test_fixture_path('r65l-update-jobs');
$r65lUpdater = null;
try {
    foreach (['base/src', 'schema/src', 'schema/migrations', 'installed/src'] as $r65lSub) mkdir($r65lTmp . '/' . $r65lSub, 0700, true);
    foreach (['base' => 'a1', 'installed' => 'a1', 'schema' => 'a2'] as $r65lTree => $r65lContent) file_put_contents("{$r65lTmp}/{$r65lTree}/src/A.php", $r65lContent . "\n");
    file_put_contents($r65lTmp . '/schema/migrations/20991231000065_r65l.php', "<?php return new class {};\n");
    UpdatePackageBuilder::build($r65lTmp . '/base', $r65lTmp . '/schema', $r65lTmp . '/package', '65.0.1', '65.0.0');
    $r65lShop = $r65lTmp . '/installed';
    $r65lDb = $r65lTmp . '/live.sqlite';
    (new PDO('sqlite:' . $r65lDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]))->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
    $r65lJobs = $r65lTmp . '/jobs';
    JobQueue::setDir($r65lJobs);
    JobQueue::push('r65l_before', []);
    $r65lFailMigration = false;
    $r65lNewUpdater = static function () use ($r65lShop, $r65lTmp, $r65lDb, &$r65lFailMigration): Updater {
        return new Updater($r65lShop, $r65lTmp . '/private', new PDO('sqlite:' . $r65lDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]),
            static function () use (&$r65lFailMigration): void {
                JobQueue::push('sales_daily_build', []);
                if ($r65lFailMigration) throw new RuntimeException('r65l migration boom');
            });
    };
    $r65lUpdater = $r65lNewUpdater();
    $r65lUpdater->baseline('65.0.0');
    $r65lTypes = static function () use ($r65lJobs): array {
        $types = [];
        foreach (glob(PathPattern::quote($r65lJobs . '/pending') . '/*.json') ?: [] as $r65lFile) $types[] = (string)(json_decode((string)file_get_contents($r65lFile), true)['type'] ?? '');
        sort($types);
        return $types;
    };

    // A manual rollback of the update's database.
    $r65lApplied = $r65lUpdater->apply(new UpdatePackage($r65lTmp . '/package', null, true));
    assert_equals(['r65l_before', 'sales_daily_build'], $r65lTypes(), 'R65 lows update jobs: the migration queued its job');
    $r65lBack = $r65lUpdater->rollback((string)$r65lApplied['snapshot'], false, true);
    assert_true($r65lTypes() === ['r65l_before'] && ($r65lBack['database_restored_to'] ?? null) !== null,
        'R65 lows update jobs: a rollback of the database discards the job the migration queued, the one queued before stays (was: '
        . json_encode($r65lTypes()) . ')');

    // An automatic rollback after a migration failed half-way.
    $r65lFailMigration = true;
    $r65lError = '';
    $r65lUpdater = null;
    gc_collect_cycles();
    $r65lUpdater = $r65lNewUpdater();
    try {
        $r65lUpdater->apply(new UpdatePackage($r65lTmp . '/package', null, true));
    } catch (Throwable $e) {
        $r65lError = $e->getMessage();
    }
    MaintenanceMode::leave($r65lShop);
    assert_true(str_contains($r65lError, 'r65l migration boom') && $r65lTypes() === ['r65l_before'],
        'R65 lows update jobs: the automatic rollback after a failed migration discards the job it queued first (' . json_encode($r65lTypes()) . ', ' . substr($r65lError, 0, 160) . ')');
} catch (Throwable $e) {
    $r65lFail('jobs queued by an update', $e);
} finally {
    $r65lUpdater = null;
    gc_collect_cycles();
    JobQueue::setDir(TEST_DATA_DIR . '/jobs');
}

// UX: postcodes printed "81106", countries by ISO code, no tracking link in the shipped e-mail, no Czech domestic
// account number, backup.php --help unknown.
$r65lLocale = I18n::locale();
try {
    assert_equals(['811 06', '110 00', '81106x', '10115', 'SW1A 1AA'], [OrderAddress::displayPostcode('81106', 'sk'), OrderAddress::displayPostcode(' 11000 ', 'CZ'),
        OrderAddress::displayPostcode('81106x', 'SK'), OrderAddress::displayPostcode('10115', 'DE'), OrderAddress::displayPostcode('SW1A 1AA', 'GB')],
        'R65 lows postcode: a Slovak or Czech postcode prints "811 06", others as stored');
    assert_true(in_array('811 06 Bratislava', OrderAddress::lines(['name' => 'R65', 'street' => 'Hlavná 1', 'zip' => '81106', 'city' => 'Bratislava', 'country' => 'SK']), true),
        'R65 lows postcode: address lines of e-mails and pages print "811 06 Bratislava"');

    $pdo->exec("INSERT INTO categories (store_id, name, slug, path) VALUES ('default', 'R65 Nábytok', 'r65l-furniture', 'r65l-furniture'),
        ('default', 'R65 Dosky stolov', 'r65l-table-tops', 'r65l-furniture/r65l-table-tops')");
    try {
        $r65lLabels = array_values(array_filter(CatalogScope::categoryLabels(), static fn(string $l): bool => str_starts_with($l, 'R65 ')));
        assert_equals(['R65 Nábytok', 'R65 Nábytok › R65 Dosky stolov'], $r65lLabels,
            'R65 lows categories: the promotion\'s category picker shows the names with their parents (was the slug path "r65l-furniture/r65l-table-tops")');
    } finally {
        $pdo->exec("DELETE FROM categories WHERE store_id = 'default' AND slug IN ('r65l-furniture', 'r65l-table-tops')");
    }
    assert_true(str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/PricingRules.php'), "'cond_category_ids', I18n::t('admin.promo.cond_category_ids'), CatalogScope::categoryLabels()"),
        'R65 lows categories: the promotion form takes its category options from CatalogScope::categoryLabels()');

    I18n::setLocale('sk');
    $r65lSorted = array_values(ShippingService::sortedByName(['AT' => 'Österreich', 'CZ' => 'Česko', 'DE' => 'Deutschland', 'HU' => 'Magyarország', 'PL' => 'Polska', 'SK' => 'Slovensko']));
    assert_equals(['Česko', 'Deutschland', 'Magyarország', 'Österreich', 'Polska', 'Slovensko'], $r65lSorted,
        'R65 lows countries: the picker lists countries by name, accents with their letter (was by ISO code: Österreich first)');
    $r65lState = CheckoutService::formState([], false);
    $r65lNames = array_values($r65lState['billing_countries']);
    assert_true($r65lNames === array_values(ShippingService::sortedByName($r65lState['billing_countries'])) && array_key_first($r65lState['billing_countries']) !== 'AT'
        && array_keys(ShippingService::sortedByName($r65lState['countries'])) === array_keys($r65lState['countries']),
        'R65 lows countries: the checkout offers its countries by name: ' . implode(', ', array_slice($r65lNames, 0, 4)));
} catch (Throwable $e) {
    $r65lFail('postcode and country names', $e);
} finally {
    I18n::setLocale($r65lLocale);
}

try {
    assert_equals(['https://tracking.packeta.com/cs/Z1234567890', 'https://gls-group.eu/EU/en/parcel-tracking?match=6100%2012', 'https://own.example/t/1', '', ''],
        [Fulfillment::trackingUrl('packeta', 'Z1234567890', null, 'cs'), Fulfillment::trackingUrl('GLS', '6100 12', '', 'sk'),
            Fulfillment::trackingUrl('packeta', 'Z1', 'https://own.example/t/1'), Fulfillment::trackingUrl('DPD', 'X1', null), Fulfillment::trackingUrl('packeta', '', null)],
        'R65 lows tracking: a Packeta or GLS number links to the carrier\'s tracking page, a stored https link wins, an unknown carrier gets none');
    $pdo->prepare("INSERT INTO orders (order_number, store_id, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, locale)
        VALUES ('R65L-TRACK-1', ?, 'shipped', 'paid', 'R65 Buyer', 'r65l-track@example.test', 'cod', 1000, 1000, 'eur', 'sk')")->execute([StoreContext::current()->id()]);
    $r65lTrackOrder = (int)$pdo->query("SELECT id FROM orders WHERE order_number = 'R65L-TRACK-1'")->fetchColumn();
    $pdo->prepare("INSERT INTO shipments (store_id, order_id, status, carrier, tracking_number, tracking_url, idempotency_key, shipped_at) VALUES (?, ?, 'shipped', 'packeta', 'Z4163183279', NULL, 'r65l-track-1', '2026-11-29 10:00:00')")
        ->execute([StoreContext::current()->id(), $r65lTrackOrder]);
    LogMail::clearCaptured();
    MailService::useAdapter(new LogMail(['log_file' => test_fixture_path('test-mail') . '/emails.log']));
    WorkerJobs::handleEmailSend(['template' => 'order_shipped', 'to' => 'r65l-track@example.test', 'order_id' => $r65lTrackOrder], []);
    assert_true(str_contains((string)(LogMail::lastCaptured()['html'] ?? ''), 'href="https://tracking.packeta.com/sk/Z4163183279"'),
        'R65 lows tracking: the shipped e-mail of a Packeta parcel saved with its number only links to its tracking page');
} catch (Throwable $e) {
    $r65lFail('tracking link', $e);
}

try {
    assert_equals(['19-2000145399/0800', '2000145399/0800', '', ''], [BankTransferInstructions::czechAccountNumber('CZ6508000000192000145399'),
        BankTransferInstructions::czechAccountNumber('CZ6908000000002000145399'), BankTransferInstructions::czechAccountNumber('SK3112000000198742637541'),
        BankTransferInstructions::czechAccountNumber('CZ65080000001920001453')], 'R65 lows bank account: a Czech IBAN gives its domestic number "prefix-number/bank"');
    foreach (['cs', 'sk', 'en', 'de', 'es', 'hu', 'pl'] as $r65lLang) {
        assert_true(str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . "/templates/emails/{$r65lLang}/order_confirmation.html"), '{{#if bank_account}}'),
            "R65 lows bank account: the {$r65lLang} order confirmation shows the domestic account number");
    }
    assert_true(str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/bank-transfer.html'), '{{bt.account_number}}'),
        'R65 lows bank account: the storefront payment instructions show it');
} catch (Throwable $e) {
    $r65lFail('Czech account number', $e);
}

[$r65lExit, $r65lOut] = $r65lInTemp([$r65lApp . '/cli/backup.php', '--help']);
assert_true($r65lExit === 0 && str_contains($r65lOut, 'Usage: php cli/backup.php') && str_contains($r65lOut, '--gc-only'),
    'R65 lows backup --help: prints the usage and exits 0 (was "Unknown arg: --help", exit 3): ' . $r65lExit . ' ' . substr($r65lOut, 0, 120));

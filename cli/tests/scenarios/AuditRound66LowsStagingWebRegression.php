<?php

// Review round 26 (R66), low findings on staging, web and UX: the staging Basic password was read as an admin login and
// checked with bcrypt on every request, without a limit; the clone copied config.local.php and backups and never looked
// at free space; "UK" passed as a country; "billing_name: jan novak" kept "novak" in the log; the order export with every
// customer's data needed only orders.view and left no trace; a return's approval or rejection mailed nothing; flashes
// showed raw status codes; a Czech DIČ equal to the VAT ID printed twice; most CLI steps ran on --help; the first update
// of a plain web install stopped at "run baseline". (The second same-language store's self-hreflang:
// AuditRound65RestoreHreflangRegression.)
echo "\n--- R66 lows: staging, web and UX ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
$r66wFail = static fn(string $case, Throwable $e) => assert_true(false, 'R66 lows ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r66wRoot = dirname(TEST_CLI_DIR);

// 1. Staging Basic auth: a signed pass spares bcrypt, a new password ends it, attempts are limited, the admin ignores it.
try {
    $r66wStaging = ['user' => 'staging', 'password_hash' => password_hash('r66w-staging-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'expires_at' => '', 'cloned_at' => ''];
    $r66wNow = 1_900_000_000;
    $r66wPass = StagingGuard::pass($r66wStaging, $r66wNow + 600);
    assert_equals([true, false, false, false], [
        StagingGuard::passValid($r66wStaging, $r66wPass, $r66wNow),
        StagingGuard::passValid($r66wStaging, $r66wPass, $r66wNow + 601),
        StagingGuard::passValid(['password_hash' => password_hash('another', PASSWORD_BCRYPT, ['cost' => 4])] + $r66wStaging, $r66wPass, $r66wNow),
        StagingGuard::passValid($r66wStaging, substr($r66wPass, 0, -1) . (str_ends_with($r66wPass, '0') ? '1' : '0'), $r66wNow),
    ], 'R66 lows: a staging pass holds until it expires, only under the password that signed it and only unaltered');
    $r66wGuard = (string)file_get_contents($r66wRoot . '/src/StagingGuard.php');
    $r66wSecurity = (string)file_get_contents($r66wRoot . '/src/Security.php');
    // R68 (review round 27, low L2): the slot is reserved before bcrypt and given back after a right password
    // (StagingGuard::attempt(), AuditRound68StagingRegression).
    assert_true(str_contains($r66wGuard, "Security::rateLimitReserve('staging_basic', self::ATTEMPTS, self::ATTEMPT_WINDOW)")
        && strpos($r66wGuard, 'self::passValid(') < strpos($r66wGuard, 'self::attempt($settings, $_SERVER)')
        && strpos($r66wGuard, "rateLimitReserve('staging_basic'") < strpos($r66wGuard, 'if (!self::allows($settings, $server))')
        && substr_count($r66wSecurity, 'StagingGuard::ownsBasicAuth()') >= 3,
        'R66 lows: password checks on staging are limited per address before bcrypt runs, and the admin never takes the staging Basic credentials for a login');
} catch (Throwable $e) { $r66wFail('staging Basic auth', $e); }

// 2. The clone takes no local config, .env variant, backup or dump, and refuses when the disk cannot hold the copy.
$r66wLive = test_fixture_path('r66w-live-' . getmypid());
try {
    foreach (['src', 'private'] as $r66wDir) @mkdir($r66wLive . '/' . $r66wDir, 0700, true);
    foreach (['index.php', 'config.example.php', '.env.example', 'robots.txt', 'config.local.php', 'config-old.php', '.env.production', 'shop-backup.json',
        'dump.sql.txt', 'index.php.bak', 'credentials.json', 'src/a.php'] as $r66wFile) file_put_contents($r66wLive . '/' . $r66wFile, str_repeat('x', 1000));
    $r66wEntries = StagingClone::liveCodeEntries($r66wLive, $r66wLive . '/test');
    sort($r66wEntries);
    // R68 (review round 27, low): a root *.txt is not the shop's own (robots.txt: the copy's robots.php disallows all).
    assert_equals(['config.example.php', 'index.php', 'src'], $r66wEntries,
        'R66 lows: the staging clone copies code, not config.local.php, config-old.php, an .env variant, a backup, dump or credentials file');
    $r66wPlan = ['root' => $r66wLive, 'target' => $r66wLive . '/test', 'private' => $r66wLive . '/staging-private', 'live_private' => $r66wLive . '/private',
        'driver' => 'mysql', 'live_uploads' => ''];
    $r66wShort = StagingClone::spaceRefusal($r66wPlan, static fn(string $dir): float => 50.0 * 1048576);
    assert_equals([true, null], [is_string($r66wShort) && str_contains($r66wShort, 'Not enough free disk space'),
        StagingClone::spaceRefusal($r66wPlan, static fn(string $dir): float => 10.0 * 1073741824)],
        'R66 lows: a disk without room for the copy is refused before anything is copied (' . json_encode($r66wShort) . ')');
    assert_true(str_contains((string)file_get_contents($r66wRoot . '/src/StagingClone.php'), 'self::spaceRefusal('),
        'R66 lows: the clone checks the free space before it copies');
} catch (Throwable $e) {
    $r66wFail('staging clone files', $e);
} finally {
    foreach (array_reverse(glob(PathPattern::quote($r66wLive) . '/{,src/,private/}{*,.[!.]*}', GLOB_BRACE) ?: []) as $r66wFile) is_dir($r66wFile) ? @rmdir($r66wFile) : @unlink($r66wFile);
    @rmdir($r66wLive);
}

// 3. Country codes: assigned ISO codes only, in the installer as in the shipping and payment country forms.
try {
    $r66wInstall = WebInstaller::validate(['country' => 'UK'] + WebInstaller::defaults($r66wRoot, ['HTTP_HOST' => 'shop.example.test', 'HTTPS' => 'on']), $r66wRoot);
    $r66wInstallGb = WebInstaller::validate(['country' => 'GB'] + WebInstaller::defaults($r66wRoot, ['HTTP_HOST' => 'shop.example.test', 'HTTPS' => 'on']), $r66wRoot);
    $r66wErrors = static fn(array $result): array => (array)($result['errors'] ?? $result[1] ?? []);
    $r66wOps = (string)file_get_contents($r66wRoot . '/src/Entrypoints/Admin/Operations.php');
    assert_equals([false, true, true, false, 3], [CountryCodes::isAssigned('UK'), CountryCodes::isAssigned('GB'),
        isset($r66wErrors($r66wInstall)['country']), isset($r66wErrors($r66wInstallGb)['country']), substr_count($r66wOps, 'CountryCodes::isAssigned($country)')],
        'R66 lows: "UK" is refused by the installer and the shipping zone, rate and payment country forms; "GB" passes');
} catch (Throwable $e) { $r66wFail('country codes', $e); }

// 4. Names in logs: an unquoted lowercase or particle name is masked whole.
try {
    $r66wMask = new ReflectionMethod(Logger::class, 'maskPersonal');
    $r66wMask->setAccessible(true);
    $r66wLogged = array_map(static fn(string $line): string => (string)$r66wMask->invoke(null, $line), [
        'billing_name: jan novak, status=paid', 'holder=de la Cruz amount=100', "customer_name => o'neil smith; ok",
    ]);
    assert_equals([0, 3], [count(array_filter($r66wLogged, static fn(string $s): bool => preg_match('/novak|jan|cruz|neil|smith/i', $s) === 1)),
        count(array_filter($r66wLogged, static fn(string $s): bool => str_contains($s, '[personal]') && (str_contains($s, 'status=paid') || str_contains($s, 'amount=100') || str_contains($s, '; ok'))))],
        'R66 lows: a name without capitals or diacritics is masked in the log up to the next key, the rest of the line kept (was: "novak" left) ' . json_encode($r66wLogged));
} catch (Throwable $e) { $r66wFail('log names', $e); }

// 5. The order export (every customer's name, e-mail, phone and address) needs orders.export and is audited.
try {
    $r66wRoles = (new ReflectionProperty(Security::class, 'rolePermissions'));
    $r66wRoles->setAccessible(true);
    $r66wMatrix = (array)$r66wRoles->getValue();
    $r66wGrants = static fn(string $role): bool => (bool)array_filter((array)$r66wMatrix[$role], static fn(string $p): bool => $p === '*' || $p === 'orders.*' || $p === 'orders.export');
    $r66wExport = (string)strstr((string)file_get_contents($r66wRoot . '/src/Entrypoints/Admin/OrderOperations.php'), 'function handleOrdersBulkStatus', true);
    assert_equals([true, true, false, false, true, true], [$r66wGrants('owner'), $r66wGrants('manager'), $r66wGrants('viewer'), $r66wGrants('fulfillment'),
        str_contains($r66wExport, "Security::adminRequire('orders.export')") && !str_contains($r66wExport, "adminRequire('orders.view')"),
        str_contains($r66wExport, "AuditLog::log('orders_export'") && AuditLogLabels::permission('orders_export') === 'orders.export'],
        'R66 lows: only the owner and manager export orders with customers\' data, and each export is in the audit log (was: orders.view, no trace)');
} catch (Throwable $e) { $r66wFail('order export', $e); }

// 6. Return decisions are mailed; the admin's flashes name statuses by their label.
$r66wJobs = test_fixture_path('r66w-jobs-' . getmypid());
JobQueue::setDir($r66wJobs);
try {
    $r66wCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
        VALUES (96691, 'default', ?, 'R66W-A', 'r66w-a', 'simple', 'R66W A', 1000, 'eur', 50, 'active', 'deny', 'standard')")->execute([$r66wCategory]);
    Warehouse::setStock((int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn(), 'R66W-A', 50, 'count', 'test', 'r66w-opening');
    $r66wDecided = [];
    foreach (['approved', 'rejected'] as $r66wStatus) {
        $r66wOrder = Orders::create([['product_id' => 96691, 'variant_id' => null, 'sku' => 'R66W-A', 'name' => 'R66W A', 'qty' => 1, 'price' => 1000, 'attrs' => []]],
            ['name' => 'R66W Buyer', 'email' => 'r66w-' . $r66wStatus . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
                'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'delivered', payment_status = 'paid', delivered_at = " . Db::now() . " WHERE id = ?")->execute([$r66wOrder]);
        [$r66wOk, $r66wRma] = Rma::create($r66wOrder, null, 'R66W reason', [(int)Orders::items($r66wOrder)[0]['id'] => 1]);
        $r66wSet = $r66wOk && Rma::setStatus((int)$r66wRma, $r66wStatus, $r66wStatus === 'rejected' ? 'Worn, not returnable' : '');
        $r66wMails = [];
        foreach (glob($r66wJobs . '/pending/*.json') ?: [] as $r66wFile) {
            $r66wJob = json_decode((string)file_get_contents($r66wFile), true);
            $r66wPayload = is_array($r66wJob) ? (array)($r66wJob['payload'] ?? []) : [];
            if (($r66wJob['type'] ?? '') === 'email_send' && (int)($r66wPayload['order_id'] ?? 0) === $r66wOrder && str_starts_with((string)($r66wPayload['template'] ?? ''), 'rma_')
                && $r66wPayload['template'] !== 'rma_received') $r66wMails[] = [$r66wPayload['template'], $r66wPayload['to'], (string)($r66wPayload['vars']['admin_note'] ?? '')];
        }
        $r66wDecided[$r66wStatus] = [$r66wSet, $r66wMails];
    }
    assert_equals(['approved' => [true, [['rma_approved', 'r66w-approved@example.test', '']]],
        'rejected' => [true, [['rma_rejected', 'r66w-rejected@example.test', 'Worn, not returnable']]]], $r66wDecided,
        'R66 lows: approving or rejecting a return mails the customer the decision, a rejection with the admin\'s note (was: nothing)');
    $r66wTemplates = [];
    foreach (glob($r66wRoot . '/lang/*.php') ?: [] as $r66wLang) {
        $r66wLocale = basename($r66wLang, '.php');
        foreach (['rma_approved', 'rma_rejected'] as $r66wTpl) foreach (['.html', '.subject.txt'] as $r66wExt) {
            if (!is_file($r66wRoot . "/templates/emails/{$r66wLocale}/{$r66wTpl}{$r66wExt}")) $r66wTemplates[] = "{$r66wLocale}/{$r66wTpl}{$r66wExt}";
        }
    }
    assert_equals([], $r66wTemplates, 'R66 lows: the decision e-mails exist in every shop language');
    $r66wOrders = (string)file_get_contents($r66wRoot . '/src/Entrypoints/Admin/Orders.php');
    $r66wBulk = (string)file_get_contents($r66wRoot . '/src/Entrypoints/Admin/OrderOperations.php');
    assert_true(str_contains($r66wOrders, "'status' => OrderStatusLabels::rma(\$status)") && str_contains($r66wOrders, "'status' => OrderStatusLabels::order(\$newStatus)")
        && str_contains($r66wBulk, "'{status}' => OrderStatusLabels::order(\$to)"),
        'R66 lows: the return, order and bulk status flashes name the status by its label (was: "approved", "shipped")');
} catch (Throwable $e) {
    $r66wFail('return decisions', $e);
} finally {
    foreach (glob($r66wJobs . '/*/*.json') ?: [] as $r66wFile) @unlink($r66wFile);
}

// 7. A Czech VAT payer's DIČ that is its VAT ID prints once.
try {
    $r66wParty = new ReflectionMethod(InvoiceService::class, 'partyLines');
    $r66wParty->setAccessible(true);
    $r66wLabels = ['ico' => 'IČO', 'dic' => 'DIČ', 'ic_dph' => 'DIČ (DPH)', 'ic_dph_unverified' => '?'];
    $r66wCz = (array)$r66wParty->invoke(null, ['name' => 'R66W s.r.o.', 'ico' => '12345678', 'dic' => 'CZ 12345678', 'ic_dph' => 'CZ12345678'], $r66wLabels, 'cs');
    $r66wSk = (array)$r66wParty->invoke(null, ['name' => 'R66W s.r.o.', 'ico' => '12345678', 'dic' => '2020123456', 'ic_dph' => 'SK2020123456'], $r66wLabels, 'sk');
    assert_equals([1, ['DIČ: 2020123456', 'DIČ (DPH): SK2020123456']], [
        count(array_filter($r66wCz, static fn(string $l): bool => str_contains(str_replace(' ', '', $l), 'CZ12345678'))),
        array_values(array_filter($r66wSk, static fn(string $l): bool => str_starts_with($l, 'DIČ'))),
    ], 'R66 lows: a DIČ equal to the VAT ID is printed once on documents; a different DIČ (SK) stays (' . json_encode($r66wCz, JSON_UNESCAPED_UNICODE) . ')');
    assert_true(str_contains((string)file_get_contents($r66wRoot . '/src/ConsumerNotice.php'), 'SellerLegal::distinctTaxNumber('),
        'R66 lows: the e-mails\' seller block takes the DIČ only when it differs from the VAT ID');
} catch (Throwable $e) { $r66wFail('CZ DIČ', $e); }

// 8. Every CLI step answers --help and -h with its usage, exit 0, doing nothing.
try {
    $r66wHelp = [];
    foreach (['worker.php --help', 'gdpr-gc.php -h', 'staging-clone.php --help', 'retention-cleanup.php --help'] as $r66wCall) {
        [$r66wScript, $r66wFlag] = explode(' ', $r66wCall);
        if (!is_file($r66wRoot . '/cli/' . $r66wScript)) continue;
        $r66wOut = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($r66wRoot . '/cli/' . $r66wScript) . ' ' . $r66wFlag . ' 2>&1', $r66wOut, $r66wCode);
        $r66wText = implode("\n", $r66wOut);
        $r66wHelp[$r66wCall] = [$r66wCode, str_contains($r66wText, 'php cli/' . $r66wScript)];
    }
    assert_equals(array_fill_keys(array_keys($r66wHelp), [0, true]), $r66wHelp,
        'R66 lows: --help and -h print the step\'s usage and exit 0 (was: worker.php --help ran the worker, gdpr-gc.php --help a retention pass) ' . json_encode($r66wHelp));
} catch (Throwable $e) { $r66wFail('CLI help', $e); }

// 9. A plain release installed over the web records its version, so its first update needs no baseline by hand.
$r66wTree = test_fixture_path('r66w-tree-' . getmypid());
try {
    @mkdir($r66wTree, 0700, true);
    file_put_contents($r66wTree . '/CHANGELOG.md', "# Changelog\n\n## 2.4.1 — 2026-11-01\n\n- fixes\n\n## 2.4.0 — 2026-10-01\n");
    $r66wRelease = Updater::treeReleaseVersion($r66wTree);
    file_put_contents($r66wTree . '/CHANGELOG.md', "# Changelog\n\n## Unreleased\n\n- work\n\n## 2.4.1 — 2026-11-01\n");
    $r66wDev = Updater::treeReleaseVersion($r66wTree);
    @unlink($r66wTree . '/CHANGELOG.md');
    assert_equals(['2.4.1', null, null], [$r66wRelease, $r66wDev, Updater::treeReleaseVersion($r66wTree)],
        'R66 lows: a release tree\'s version is its CHANGELOG\'s first release heading; a development tree or none has no version');
    $r66wInstaller = (string)file_get_contents($r66wRoot . '/src/WebInstaller.php');
    $r66wUpdater = (string)file_get_contents($r66wRoot . '/src/Updater.php');
    assert_true(str_contains($r66wInstaller, "self::baselineRelease(\$starter ?? ['version' => (string)Updater::treeReleaseVersion(\$root)]")
        && str_contains($r66wUpdater, 'self::treeReleaseVersion($this->root) === $baseVersion'),
        'R66 lows: the web installer baselines a plain release too, and an update of an unrecorded tree that is the package\'s base release proceeds (was: "run baseline")');
} catch (Throwable $e) {
    $r66wFail('first update', $e);
} finally {
    @unlink($r66wTree . '/CHANGELOG.md');
    @rmdir($r66wTree);
}

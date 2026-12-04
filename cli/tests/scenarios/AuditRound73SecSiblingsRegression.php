<?php

// R73 (review round 31, low 10–13), siblings of earlier security fixes:
// - 10: review moderation wrote the reviews of the catalog every store with the same catalog_scope sells, with the
//   permission of the store being worked in only (adminCatalogWriteAllowed() had no 'reviews').
// - 11: Security kept its own list of bearer query keys; the back-in-stock `confirm` link was missing (its token went out
//   in Referer headers). Now derived from MailService::SECRET_LINK_VARS.
// - 12: a withdrawal statement's IBAN link still took an IBAN after the customer's erasure and after the refund; the IBAN
//   an erasure kept for money still owed stayed for the 5-year retention.
// - 13: a staging refresh that stopped after the snapshot left the whole copy of live's database as .<db>.<rand>.staging-new.
echo "\n--- R73 low 10–13: reviews in the catalog scope, bearer keys from the mail links, erased statement IBAN link, staging snapshot ---\n";
$pdo ??= test_commerce_fixture();
$r73sRoot = dirname(TEST_CLI_DIR);
if (!function_exists('handlePost')) require_once $r73sRoot . '/src/Entrypoints/Admin/Request.php';
$r73sFail = static fn(string $case, Throwable $e) => assert_true(false, 'R73 sec siblings ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');

// 10. Every admin POST route whose handler (or a static method it calls) works in the catalog scope is in the map.
try {
    $r73sFunctions = [];
    foreach (glob($r73sRoot . '/src/Entrypoints/Admin/*.php') as $r73sFile) {
        preg_match_all('/^function (\w+)\([^)]*\)[^{]*\{(.*?)^\}/ms', (string)file_get_contents($r73sFile), $r73sM, PREG_SET_ORDER);
        foreach ($r73sM as $r73sF) $r73sFunctions[$r73sF[1]] = $r73sF[2];
    }
    $r73sMethods = [];
    foreach (glob($r73sRoot . '/src/*.php') as $r73sFile) {
        preg_match_all('/^    (?:public |private |protected )?static function (\w+)\([^)]*\)[^{]*\{(.*?)^    \}/ms', (string)file_get_contents($r73sFile), $r73sM, PREG_SET_ORDER);
        foreach ($r73sM as $r73sF) $r73sMethods[basename($r73sFile, '.php') . '::' . $r73sF[1]] = $r73sF[2];
    }
    $r73sScoped = static function (string $body) use ($r73sMethods): bool {
        if (preg_match('/catalogId\(\)|CatalogScope::/', $body)) return true;
        preg_match_all('/\b([A-Z]\w+)::(\w+)\(/', $body, $calls, PREG_SET_ORDER);
        foreach ($calls as $c) if (preg_match('/catalogId\(\)|CatalogScope::/', $r73sMethods[$c[1] . '::' . $c[2]] ?? '')) return true;
        return false;
    };
    $r73sRequest = (string)file_get_contents($r73sRoot . '/src/Entrypoints/Admin/Request.php');
    preg_match("/function adminCatalogWriteAllowed.*?\[(.*?)\]\[\\\$page\]/s", $r73sRequest, $r73sMap);
    preg_match_all("/'(\w+)' => '/", $r73sMap[1] ?? '', $r73sMapped);
    preg_match_all("/'(\w+):(\w+)'\s*=>\s*(\w+)\(/", $r73sRequest, $r73sRoutes, PREG_SET_ORDER);
    $r73sMissing = [];
    $r73sScopedCount = 0;
    foreach ($r73sRoutes as [, $r73sPage, $r73sAction, $r73sHandler]) {
        if (!$r73sScoped($r73sFunctions[$r73sHandler] ?? '')) continue;
        $r73sScopedCount++;
        if (!in_array($r73sPage, $r73sMapped[1], true)) $r73sMissing[] = "{$r73sPage}:{$r73sAction}";
    }
    assert_true(count($r73sRoutes) > 80 && $r73sScopedCount >= 15, "R73 low 10: the scan reads the admin routes ({$r73sScopedCount} of " . count($r73sRoutes) . ' work in the catalog scope)');
    assert_equals([], $r73sMissing, 'R73 low 10: every admin POST writing the shared catalog needs its permission in every store selling it (was: reviews:approve/reject did not)');
} catch (Throwable $e) {
    $r73sFail('permission map', $e);
}

// 11. Each secret mail link names its token's query key, and the Referrer-Policy treats every one as a bearer key.
try {
    $r73sLinks = (new ReflectionClassConstant(MailService::class, 'SECRET_LINK_VARS'))->getValue();
    assert_true(array_is_list($r73sLinks) === false && array_filter(array_keys($r73sLinks), 'is_string') === array_keys($r73sLinks),
        'R73 low 11: MailService::SECRET_LINK_VARS maps each secret mail variable to the query key of its token');
    $r73sKeys = method_exists(Security::class, 'bearerQueryKeys') ? Security::bearerQueryKeys() : [];
    $r73sUncovered = array_keys(array_filter($r73sLinks, static fn($key): bool => $key !== '' && !isset($r73sKeys[$key])));
    assert_equals([[], true, true, true, ['invoice_download_url']],
        [$r73sUncovered, isset($r73sKeys['confirm']), isset($r73sKeys['t']), isset($r73sKeys['confirmation_token']), array_keys(array_filter($r73sLinks, static fn($key): bool => $key === ''))],
        'R73 low 11: every secret link\'s token key sends no Referer, the back-in-stock confirm too (was: missing); only the invoice link carries its token in the fragment');
    $r73sConfirm = (string)file_get_contents($r73sRoot . '/src/BackInStock.php');
    assert_true(str_contains($r73sConfirm, "'confirm_url'") && str_contains($r73sConfirm, 'confirm='), 'R73 low 11: ... the back-in-stock link does carry its token as confirm=');
} catch (Throwable $e) {
    $r73sFail('bearer keys', $e);
}

// 12. The statement's IBAN link: not after the erasure, not once the shop holds no money; an erased statement's IBAN goes
//     once its order owes nothing.
try {
    if (!Db::hasColumn('withdrawal_requests', 'iban_token') || !Db::hasColumn('withdrawal_requests', 'erased_at')) throw new RuntimeException('withdrawal_requests lacks iban_token/erased_at');
    $r73sOrder = static function (string $email, string $paymentStatus = 'paid') use ($pdo): array {
        $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale)
            VALUES (?, 'processing', ?, 'R73S Buyer', ?, 'bank_transfer', NULL, 4000, 4000, 'eur', 'default', 'en')")->execute(['R73S-' . bin2hex(random_bytes(4)), $paymentStatus, $email]);
        return Orders::byId((int)$pdo->lastInsertId());
    };
    $r73sStatement = static function (array $order, ?string $iban = null) use ($pdo): array {
        $token = bin2hex(random_bytes(24)) . sprintf('%08x', time());
        $pdo->prepare("INSERT INTO withdrawal_requests (store_id, order_id, order_number, customer_name, customer_email, items, reason, received_at, refund_iban, iban_token)
            VALUES ('default', ?, ?, 'R73S Buyer', ?, '{}', '', ?, ?, ?)")->execute([$order['id'], $order['order_number'], $order['customer_email'], gmdate('Y-m-d H:i:s'), $iban, hash('sha256', $token)]);
        return [(int)$pdo->lastInsertId(), $token];
    };
    $r73sRow = static function (int $id) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT refund_iban, iban_token IS NOT NULL AS has_token, erased_at IS NOT NULL AS erased FROM withdrawal_requests WHERE id = ?');
        $stmt->execute([$id]);
        return array_map(static fn($v) => is_numeric($v) ? (int)$v : $v, $stmt->fetch(PDO::FETCH_ASSOC));
    };
    $r73sIban = 'SK3112000000198742637541';

    // a) Paid by transfer, money held: the link works.
    $r73sHeld = $r73sOrder('r73s-held@example.test');
    [$r73sHeldId, $r73sHeldToken] = $r73sStatement($r73sHeld);
    assert_equals($r73sHeldId, (int)(ManualRefundPayout::statementByIbanToken($r73sHeldToken)['id'] ?? 0), 'R73 low 12: the IBAN link of a statement whose order the shop holds money of works');

    // b) Refunded meanwhile: the link is dead.
    $r73sRefunded = $r73sOrder('r73s-refunded@example.test', 'refunded');
    [$r73sRefundedId, $r73sRefundedToken] = $r73sStatement($r73sRefunded);
    $r73sUsed = ManualRefundPayout::confirmIbanByToken($r73sRefundedToken, $r73sIban);
    assert_equals([null, false, null], [ManualRefundPayout::statementByIbanToken($r73sRefundedToken), (bool)($r73sUsed['ok'] ?? false), $r73sRow($r73sRefundedId)['refund_iban']],
        'R73 low 12: the IBAN link of a refunded order takes no IBAN (was: kept it)');

    // c) The customer's data erased (money still owed): the link is dead and its token gone; the kept IBAN stays while owed.
    $r73sErased = $r73sOrder('r73s-erased@example.test');
    [$r73sErasedId, $r73sErasedToken] = $r73sStatement($r73sErased, $r73sIban);
    GdprService::anonymizeGuest('r73s-erased@example.test', 'admin');
    $r73sUsed = ManualRefundPayout::confirmIbanByToken($r73sErasedToken, 'CZ6508000000192000145399');
    assert_equals([null, false, ['refund_iban' => $r73sIban, 'has_token' => 0, 'erased' => 1]],
        [ManualRefundPayout::statementByIbanToken($r73sErasedToken), (bool)($r73sUsed['ok'] ?? false), $r73sRow($r73sErasedId)],
        'R73 low 12: after the erasure the statement\'s IBAN link is gone (token erased, no new IBAN written); the IBAN for the money still owed stays');
    $pdo->prepare('UPDATE withdrawal_requests SET iban_token = ? WHERE id = ?')->execute([hash('sha256', $r73sErasedToken), $r73sErasedId]);
    assert_equals(null, ManualRefundPayout::statementByIbanToken($r73sErasedToken), 'R73 low 12: ... and an erased statement refuses the link even with a token');

    // d) The daily cleanup drops the erased statement's IBAN once the order is refunded; one still owed is kept.
    $r73sOwed = $r73sOrder('r73s-owed@example.test');
    [$r73sOwedId] = $r73sStatement($r73sOwed, $r73sIban);
    GdprService::anonymizeGuest('r73s-owed@example.test', 'admin');
    $pdo->prepare("UPDATE orders SET payment_status = 'refunded' WHERE id = ?")->execute([$r73sErased['id']]);
    $r73sCleaned = RetentionCleanup::run();
    assert_equals([null, $r73sIban, true], [$r73sRow($r73sErasedId)['refund_iban'], $r73sRow($r73sOwedId)['refund_iban'], ($r73sCleaned['erased_statement_ibans'] ?? 0) >= 1],
        'R73 low 12: the daily cleanup drops an erased statement\'s IBAN once its order is refunded (was: kept 5 years) and keeps the one still owed');
    $pdo->exec("DELETE FROM withdrawal_requests WHERE customer_email LIKE 'r73s-%' OR id IN ({$r73sHeldId}, {$r73sRefundedId}, {$r73sErasedId}, {$r73sOwedId})");
} catch (Throwable $e) {
    $r73sFail('statement IBAN', $e);
}

// 13. A staging refresh that stops after the snapshot of live's database (open refused, detach() fails, no rename) leaves
//     no .staging-new copy. POSIX only (the copy's directory checks).
if (PHP_OS_FAMILY === 'Windows' || !function_exists('posix_geteuid')) {
    print "  [SKIP] R73 staging snapshot (needs POSIX)\n";
} else {
    $r73sExample = (array)(require $r73sRoot . '/config.example.php');
    $r73sBase = test_fixture_path('r73-staging-left');
    $r73sLive = $r73sBase . '/www/shop';
    $r73sLivePrivate = $r73sBase . '/shop-private';
    $r73sTarget = $r73sLive . '/test';
    $r73sPrivate = $r73sBase . '/shop-private-staging';
    foreach ([$r73sLive . '/src', $r73sLivePrivate . '/db'] as $r73sDir) @mkdir($r73sDir, 0755, true);
    chmod($r73sLivePrivate, 0700);
    file_put_contents($r73sLive . '/index.php', '<?php // shop');
    copy($r73sRoot . '/config.example.php', $r73sLive . '/config.example.php');
    $r73sLiveFile = $r73sLivePrivate . '/db/shop.sqlite';
    $r73sLiveDb = new PDO('sqlite:' . $r73sLiveFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r73sLiveDb->exec('CREATE TABLE gdpr_events (id INTEGER PRIMARY KEY, action TEXT, customer_id INTEGER, email_hash TEXT, store_id TEXT)');
    $r73sLiveDb->exec('CREATE TABLE queue_jobs (id INTEGER PRIMARY KEY, type TEXT)');
    $r73sLiveDb = null;
    $r73sLiveCfg = ['db_driver' => 'sqlite', 'db_sqlite_path' => $r73sLiveFile, 'private_runtime_dir' => $r73sLivePrivate, 'app_url' => 'https://shop.example',
        'jobs_dir' => $r73sLivePrivate . '/jobs', 'admin_identity_key' => str_repeat('ab', 32)];
    $r73sOpts = ['target' => $r73sTarget, 'url' => 'https://shop.example/test', 'password' => 'staging-password-1'];
    $r73sLeft = static function () use ($r73sPrivate): array {
        clearstatcache();
        $left = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r73sPrivate, FilesystemIterator::SKIP_DOTS)) as $entry) {
            if (str_contains($entry->getFilename(), '.staging-new')) $left[] = $entry->getFilename();
        }
        return $left;
    };
    try {
        StagingClone::run(StagingClone::plan($r73sLive, $r73sLiveCfg, $r73sExample, $r73sOpts), static function (string $line): void {});
        foreach (['open', 'rename'] as $r73sPoint) {
            StagingClone::setRaceHook(static function (string $point, string $path) use ($r73sPoint): void {
                if ($point === $r73sPoint) throw new RuntimeException("r73 stopped at {$point}");
            });
            try {
                StagingClone::run(StagingClone::plan($r73sLive, $r73sLiveCfg, $r73sExample, ['refresh' => true, 'password' => ''] + $r73sOpts), static function (string $line): void {});
                $r73sOutcome = 'done';
            } catch (Throwable $e) {
                $r73sOutcome = $e->getMessage();
            } finally {
                StagingClone::setRaceHook(null);
            }
            assert_equals(["r73 stopped at {$r73sPoint}", []], [$r73sOutcome, $r73sLeft()],
                "R73 low 13: a staging refresh stopped at '{$r73sPoint}' deletes its snapshot of live's database (was: .staging-new left)");
        }
        StagingClone::run(StagingClone::plan($r73sLive, $r73sLiveCfg, $r73sExample, ['refresh' => true, 'password' => ''] + $r73sOpts), static function (string $line): void {});
        assert_equals([true, []], [is_file($r73sPrivate . '/db/shop.sqlite'), $r73sLeft()], 'R73 low 13: ... and the next refresh completes');
    } catch (Throwable $e) {
        StagingClone::setRaceHook(null);
        $r73sFail('staging snapshot', $e);
    }
}

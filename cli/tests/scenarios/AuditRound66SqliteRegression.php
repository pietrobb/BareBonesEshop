<?php

// R66 (code review 26, medium 5): SQLite regressions of R65.
//  - API v1 PATCH with "stock" read the product's SKU and left that cursor open through the whole write: on SQLite the
//    open read keeps its WAL snapshot, so once another request committed in between, BEGIN IMMEDIATE failed at once with
//    "database is locked" (busy_timeout does not wait for a stale snapshot). Shown with a connection whose
//    beginTransaction() lets a second connection commit first.

echo "\n--- R66 medium 5: SQLite API PATCH stock while another request commits ---\n";
if (Db::isMysql()) {
    print "  [SKIP] R66 SQLite snapshot (SQLite only)\n";
} else {
    if (!class_exists('R66qSnapshotPdo', false)) {
        class R66qSnapshotPdo extends ShopPDO {
            public ?Closure $beforeBegin = null;

            public function beginTransaction(): bool {
                $hook = $this->beforeBegin;
                $this->beforeBegin = null;
                if ($hook) $hook();
                return parent::beginTransaction();
            }
        }
    }
    $r66qDb = Db::get();
    $r66qPath = (string)($r66qDb->query('PRAGMA database_list')->fetchAll()[0]['file'] ?? '');
    $r66qSku = 'R66Q-' . strtoupper(bin2hex(random_bytes(3)));
    $r66qDb->prepare("INSERT INTO products (sku, slug, name, category_id, price, currency, stock, status, store_id)
        VALUES (?, ?, 'R66Q product', (SELECT MIN(id) FROM categories), 1000, 'eur', 5, 'active', ?)")
        ->execute([$r66qSku, strtolower($r66qSku), StoreContext::current()->catalogId()]);
    $r66qProduct = (int)$r66qDb->lastInsertId();
    $r66qDb->prepare("INSERT INTO api_clients (key_id, token_hash, store_id, name, scopes) VALUES (?, ?, 'default', 'R66Q', '[\"*\"]')")
        ->execute([strtolower($r66qSku), hash('sha256', $r66qSku)]);
    $r66qClient = ['id' => (int)$r66qDb->lastInsertId(), 'store_id' => 'default', 'key_id' => strtolower($r66qSku), 'scopes' => ['*']];
    $r66qDb->exec('CREATE TABLE IF NOT EXISTS r66q_touch (n INTEGER)');

    $r66qOptions = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $r66qConn = new R66qSnapshotPdo('sqlite:' . $r66qPath, null, null, $r66qOptions);
    $r66qOther = new PDO('sqlite:' . $r66qPath, null, null, $r66qOptions);
    foreach ([$r66qConn, $r66qOther] as $r66qPdo) {
        $r66qPdo->exec('PRAGMA busy_timeout = 5000');
        $r66qPdo->exec('PRAGMA foreign_keys = ON');
    }
    // Another request commits after the SKU was read and before the API's transaction begins.
    $r66qConn->beforeBegin = static function () use ($r66qOther): void {
        $r66qOther->exec('INSERT INTO r66q_touch (n) VALUES (1)');
    };
    Db::init($r66qConn, 'sqlite');
    try {
        $r66qResponse = (new ReflectionMethod(ApiV1::class, 'patchProduct'))
            ->invoke(null, $r66qProduct, ['stock' => 7], 'r66q-' . bin2hex(random_bytes(4)), $r66qClient, "/products/{$r66qProduct}");
        $r66qResult = (int)$r66qResponse['status'];
    } catch (Throwable $e) {
        $r66qResult = get_class($e) . ': ' . $e->getMessage();
    } finally {
        if ($r66qConn->inTransaction()) $r66qConn->rollBack();
        Db::init($r66qDb, 'sqlite');
    }
    assert_equals([200, 7], [$r66qResult, (int)$r66qDb->query("SELECT stock FROM products WHERE id = {$r66qProduct}")->fetchColumn()],
        'R66 SQLite: API PATCH stock succeeds although another request committed after the SKU read (no stale snapshot)');
    $r66qDb->exec('DROP TABLE r66q_touch');
    unset($r66qConn, $r66qOther);

    // The feed cases run on a migrated database file of their own: in the full suite the shared database may hold only a
    // stub feeds table (AuditRound7HotfixRegression / AuditRound15MutantsRegression create one when it is missing).
    $r66fStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
    $r66fSavedStores = $r66fStoresProp->getValue();
    $r66fSavedContext = StoreContext::current();
    $r66fDir = test_fixture_path('feed-r66db');
    mkdir($r66fDir, 0700, true);
    $r66fPath = $r66fDir . '/feed.sqlite';
    $r66fDb = new ShopPDO('sqlite:' . $r66fPath, null, null, $r66qOptions);
    $r66fDb->exec('PRAGMA journal_mode = WAL');
    $r66fDb->exec('PRAGMA busy_timeout = 5000');
    $r66fDb->exec('PRAGMA foreign_keys = ON');
    try {
    (new Migrator($r66fDb, TEST_CLI_DIR . '/../migrations', $r66fDir . '/migrate.lock'))->apply(static fn($m) => null);
    $r66fDb->exec('CREATE TABLE r66f_touch (n INTEGER)');
    Db::init($r66fDb, 'sqlite');
    $r66fSample = json_decode((string)file_get_contents(dirname(TEST_CLI_DIR) . '/stores.example.json'), true);
    $r66fStoresProp->setValue(null, $r66fSample);
    StoreContext::activate(StoreContext::resolve($r66fSample, null, null, 'default', 'storefront'));

    // R66 (low): a feed whose second batch fails keeps its first batch committed: the catalog cache must not keep the old pages.
    $r66cWarehouse = Warehouse::save(['code' => 'r66c-wh', 'name' => 'R66C', 'is_default' => 0]);
    $r66cFeed = Warehouse::feedById(Warehouse::saveFeed(['code' => 'r66c-feed', 'name' => 'r66c', 'warehouse_id' => $r66cWarehouse,
        'url' => 'https://example.com/r66c.xml', 'format' => 'xml', 'import_mode' => FeedImport::MODE_UPSERT,
        'field_map' => ['SKU' => 'sku', 'NAME' => 'name', 'PRICE' => ['field' => 'price', 'transform' => 'price_to_cents'], 'STOCK' => 'stock']]));
    $r66cItems = [];
    for ($r66cI = 0; $r66cI < 600; $r66cI++) $r66cItems[] = ['SKU' => sprintf('R66C-%03d', $r66cI), 'NAME' => "R66C {$r66cI}", 'PRICE' => '10.00', 'STOCK' => '1'];
    $r66cConn = new R66qSnapshotPdo('sqlite:' . $r66fPath, null, null, $r66qOptions);
    $r66cConn->exec('PRAGMA busy_timeout = 5000');
    $r66cConn->exec('PRAGMA foreign_keys = ON');
    // The first batch begins normally; the second one fails to begin.
    $r66cConn->beforeBegin = static function () use ($r66cConn): void {
        $r66cConn->beforeBegin = static function (): void { throw new RuntimeException('R66C: the second batch failed'); };
    };
    $r66cBefore = Cache::catalogVersion();
    Db::init($r66cConn, 'sqlite');
    try {
        FeedImport::applyItems($r66cFeed, $r66cItems);
        $r66cRun = 'finished';
    } catch (RuntimeException $e) {
        $r66cRun = $e->getMessage();
    } finally {
        if ($r66cConn->inTransaction()) $r66cConn->rollBack();
        Db::init($r66fDb, 'sqlite');
    }
    assert_equals(['R66C: the second batch failed', 500, true],
        [$r66cRun, (int)$r66fDb->query("SELECT COUNT(*) FROM products WHERE sku LIKE 'R66C-%'")->fetchColumn(), Cache::catalogVersion() !== $r66cBefore],
        'R66 feed: after a failed batch the committed batches invalidate the catalog cache (feeds and sitemaps too)');
    unset($r66cConn);

    // A large feed (30 000 items by default) syncs in another process while ten ordinary writes (busy_timeout 5 s, as
    // Db::get() sets it) come in: none may give up. Was: the feed took the write lock again right after each batch's
    // commit, while the waiting writers slept in SQLite's busy handler; 3 of 10 gave up after 5 s.
    $r66fCount = max(1, (int)(getenv('R66_FEED_ITEMS') ?: 30000));
    $r66fWarehouse = Warehouse::save(['code' => 'r66f-wh', 'name' => 'R66F', 'is_default' => 0]);
    $r66fFeed = Warehouse::saveFeed(['code' => 'r66f-feed', 'name' => 'r66f', 'warehouse_id' => $r66fWarehouse,
        'url' => 'https://example.com/r66f.xml', 'format' => 'xml', 'import_mode' => FeedImport::MODE_UPSERT,
        'field_map' => ['SKU' => 'sku', 'NAME' => 'name', 'PRICE' => ['field' => 'price', 'transform' => 'price_to_cents'], 'STOCK' => 'stock']]);
    $r66fRoot = test_fixture_path('feed-r66');
    mkdir($r66fRoot, 0700, true);
    file_put_contents($r66fRoot . '/child.php', <<<'PHP'
<?php
[, $path, $root, $feedId, $count] = $argv;
require $root . '/src/autoload.php';
$pdo = new ShopPDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->exec('PRAGMA foreign_keys = ON');
Db::init($pdo, 'sqlite');
Bootstrap::initStoreContext('/', '', 'default');
$items = [];
for ($i = 0; $i < (int)$count; $i++) $items[] = ['SKU' => sprintf('R66F-%05d', $i), 'NAME' => "R66F {$i}", 'PRICE' => '10.00', 'STOCK' => '3'];
$started = microtime(true);
$result = FeedImport::applyItems(Warehouse::feedById((int)$feedId), $items);
echo json_encode(['imported' => $result['imported'], 'stock' => $result['stock_updated'], 'seconds' => round(microtime(true) - $started, 1),
    'errors' => array_slice($result['errors'], 0, 3)], JSON_THROW_ON_ERROR);
PHP);
    $r66fProcess = proc_open([PHP_BINARY, $r66fRoot . '/child.php', $r66fPath, dirname(TEST_CLI_DIR), (string)$r66fFeed, (string)$r66fCount],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r66fPipes);
    fclose($r66fPipes[0]);
    // proc_get_status() reports the exit code once only; proc_close() answers -1 after that.
    $r66fExitCode = null;
    $r66fRunning = static function () use ($r66fProcess, &$r66fExitCode): bool {
        $status = proc_get_status($r66fProcess);
        if (!$status['running'] && $r66fExitCode === null) $r66fExitCode = $status['exitcode'];
        return $status['running'];
    };
    // Writes start once the feed is writing.
    $r66fDeadline = microtime(true) + 120;
    while (microtime(true) < $r66fDeadline && $r66fRunning()
        && (int)$r66fDb->query("SELECT COUNT(*) FROM products WHERE sku LIKE 'R66F-%'")->fetchColumn() === 0) usleep(50_000);
    $r66fWrites = ['ok' => 0, 'gave_up' => 0, 'max_wait_ms' => 0, 'during_feed' => 0];
    for ($r66fI = 0; $r66fI < 10; $r66fI++) {
        $r66fWriter = new PDO('sqlite:' . $r66fPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r66fWriter->exec('PRAGMA busy_timeout = 5000');
        if ($r66fRunning()) $r66fWrites['during_feed']++;
        $r66fStart = microtime(true);
        try {
            $r66fWriter->exec('BEGIN IMMEDIATE');
            $r66fWriter->exec('INSERT INTO r66f_touch (n) VALUES (1)');
            $r66fWriter->exec('COMMIT');
            $r66fWrites['ok']++;
        } catch (PDOException $e) {
            $r66fWrites['gave_up']++;
        }
        $r66fWrites['max_wait_ms'] = max($r66fWrites['max_wait_ms'], (int)round((microtime(true) - $r66fStart) * 1000));
        unset($r66fWriter);
        usleep(300_000);
    }
    $r66fStdout = (string)stream_get_contents($r66fPipes[1]);
    $r66fStderr = (string)stream_get_contents($r66fPipes[2]);
    fclose($r66fPipes[1]);
    fclose($r66fPipes[2]);
    $r66fClosed = proc_close($r66fProcess);
    $r66fExit = $r66fExitCode ?? $r66fClosed;
    $r66fOut = json_decode($r66fStdout, true);
    assert_true($r66fExit === 0 && is_array($r66fOut) && ($r66fOut['imported'] ?? 0) === $r66fCount && ($r66fOut['errors'] ?? null) === [],
        "R66 SQLite feed: the {$r66fCount}-item feed synced (exit {$r66fExit}: " . substr($r66fStdout . $r66fStderr, -1200) . ')');
    assert_true($r66fWrites['during_feed'] >= 5, 'R66 SQLite feed: the writes ran while the feed synced (' . json_encode($r66fWrites) . ', feed ' . json_encode($r66fOut) . ')');
    assert_equals(0, $r66fWrites['gave_up'], 'R66 SQLite feed: no ordinary write gives up while a large feed syncs (' . json_encode($r66fWrites) . ', feed ' . json_encode($r66fOut) . ')');
    foreach (glob(PathPattern::quote($r66fRoot) . '/*') ?: [] as $r66fFile) @unlink($r66fFile);
    @rmdir($r66fRoot);
    } finally {
        Db::init($r66qDb, 'sqlite');
        $r66fStoresProp->setValue(null, $r66fSavedStores);
        StoreContext::activate($r66fSavedContext);
        unset($r66fDb);
        foreach (glob(PathPattern::quote($r66fDir) . '/*') ?: [] as $r66fFile) @unlink($r66fFile);
        @rmdir($r66fDir);
    }
}

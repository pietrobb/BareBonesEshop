<?php

// Review round 25 (R65), medium 2 (goal #683): the stock paths outside checkout locked stock in another order than checkout
// and had no retry after a deadlock, on MySQL/MariaDB:
//  - shipping a parcel (Fulfillment::ship()) locked its SKUs one by one in line order (14 of 16 parcels failed under load);
//  - API v1 PATCH with "stock" locked the product before its stock rows (checkouts answered 503);
//  - a CSV import and a feed's price phase, after a deadlock, ran ROLLBACK TO SAVEPOINT on a transaction MariaDB had
//    already rolled back (1305) and the whole import or sync died (11 of 16 CSV runs);
//  - a feed sync of many SKUs ran in one transaction.
// Now every path locks through Inventory::lockStockSkus() (stock rows through one index, then products, then variants, each
// in order) and a transaction picked as a deadlock victim runs again in full (Db::retryDeadlocks()).
echo "\n--- R65 lock order: shipments, API stock, CSV import and feeds against checkouts (MySQL) ---\n";

// Any database: Db::retryDeadlocks() runs its work once; another error is thrown with its transaction rolled back.
$r65lPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$r65lPdo->exec('CREATE TABLE t (n INTEGER)');
$r65lRuns = 0;
$r65lVictim = static function () use (&$r65lRuns, $r65lPdo): string {
    $r65lPdo->exec('INSERT INTO t VALUES (' . ++$r65lRuns . ')');
    if ($r65lRuns === 1) throw new PDOException('deadlock');
    return 'done';
};
assert_equals('done', Db::retryDeadlocks(static fn(): string => 'done', $r65lPdo), 'R65 lock order: Db::retryDeadlocks() returns what its work returns');
try {
    Db::retryDeadlocks($r65lVictim, $r65lPdo);
    assert_true(false, 'R65 lock order: an error that is not a deadlock is thrown');
} catch (PDOException $e) {
    assert_equals([1, 0, false], [$r65lRuns, (int)$r65lPdo->query('SELECT COUNT(*) FROM t')->fetchColumn(), $r65lPdo->inTransaction()],
        'R65 lock order: an error that is not a deadlock is not run again and its transaction is rolled back');
}

if (!getenv('TEST_MYSQL_DSN')) {
    print "  [SKIP] R65 lock order native MySQL (set TEST_MYSQL_DSN)\n";
    return;
}
$r65lRoot = test_fixture_path('lock-order-r65');
mkdir($r65lRoot, 0700, true);
file_put_contents($r65lRoot . '/child.php', <<<'PHP'
<?php
[, $mode, $target, $root] = $argv;
require $root . '/src/autoload.php';
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$connect = static fn(): PDO => new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db = $connect();
$deadlock = static fn(Throwable $e): bool => $e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1213;
$args = array_slice($argv, 4);
if ($mode !== 'main') {
    $db->exec("USE `{$target}`");
    Db::init($db, 'mysql');
    Bootstrap::initStoreContext('/', '', 'default');
}
$result = ['ok' => 0, 'deadlock' => 0, 'failed' => 0, 'other' => ''];
$fail = static function (Throwable $e) use (&$result, $deadlock): void {
    if ($deadlock($e)) $result['deadlock']++;
    else { $result['failed']++; $result['other'] = get_class($e) . ': ' . $e->getMessage(); }
};
if ($mode === 'shopper') {
    // 30 checkouts of one cart without retries, the way Orders::createWithin() reserves and syncs.
    $find = $db->prepare('SELECT p.id AS product_id, v.id AS variant_id FROM products p
        LEFT JOIN variants v ON v.product_id = p.id AND v.sku = :vsku WHERE p.sku = :psku OR v.sku IS NOT NULL LIMIT 1');
    $items = [];
    foreach ($args as $sku) {
        $find->execute([':vsku' => $sku, ':psku' => $sku]);
        $row = $find->fetch();
        $items[] = ['product_id' => (int)$row['product_id'], 'variant_id' => $row['variant_id'] === null ? null : (int)$row['variant_id'],
            'sku' => $sku, 'qty' => 1, 'attrs' => []];
    }
    for ($i = 0; $i < 30; $i++) {
        $db->beginTransaction();
        try {
            Inventory::lockCartSkus($items);
            foreach ($items as $item) Inventory::reserveLine($item, 1);
            Warehouse::syncProductStock(array_column($items, 'sku'));
            $db->commit();
            $result['ok']++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $fail($e);
        }
    }
} elseif ($mode === 'ship') {
    foreach ($args as $shipmentId) {
        try {
            if (Fulfillment::ship((int)$shipmentId, 'R65L', 'R65L-' . $shipmentId)) $result['ok']++;
            else { $result['failed']++; $result['other'] = "parcel {$shipmentId} not shipped"; }
        } catch (Throwable $e) {
            $fail($e);
        }
    }
} elseif ($mode === 'api') {
    $client = json_decode((string)array_shift($args), true);
    $patch = new ReflectionMethod(ApiV1::class, 'patchProduct');
    for ($i = 0; $i < 20; $i++) {
        foreach ($args as $productId) {
            try {
                $response = $patch->invoke(null, (int)$productId, ['stock' => 90000 + $i], 'r65l-' . getmypid() . "-{$productId}-{$i}", $client, "/products/{$productId}");
                if ($response['status'] === 200) $result['ok']++;
                else { $result['failed']++; $result['other'] = json_encode($response['body']); }
            } catch (Throwable $e) {
                $fail($e);
            }
        }
    }
} elseif ($mode === 'csv') {
    for ($i = 0; $i < 10; $i++) {
        try {
            $import = Import::csv($args[0]);
            if ($import['success'] && $import['errors'] === []) $result['ok']++;
            else { $result['failed']++; $result['other'] = json_encode($import['errors']); }
        } catch (Throwable $e) {
            $fail($e);
        }
    }
} elseif ($mode === 'feed') {
    $feed = Warehouse::feedById((int)$args[0]);
    $items = json_decode((string)file_get_contents($args[1]), true);
    for ($i = 0; $i < 10; $i++) {
        try {
            $sync = FeedImport::applyItems($feed, $items);
            if ($sync['errors'] === [] && $sync['stock_updated'] > 0) $result['ok']++;
            else { $result['failed']++; $result['other'] = json_encode($sync['errors']); }
        } catch (Throwable $e) {
            $fail($e);
        }
    }
}
if ($mode !== 'main') {
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit(0);
}
$db->exec("DROP DATABASE IF EXISTS `{$target}`");
$db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
$db->exec("USE `{$target}`");
$out = [];
try {
    Db::init($db, 'mysql');
    (new Migrator($db, $root . '/migrations', __DIR__ . '/migrate.lock'))->apply();
    Bootstrap::initStoreContext('/', '', 'default');
    $warehouse = (int)(Warehouse::defaultWarehouse()['id'] ?? 0);
    $db->exec("INSERT INTO categories (slug, name, store_id) VALUES ('r65l', 'R65L', 'default')");
    $category = (int)$db->lastInsertId();
    $product = $db->prepare("INSERT INTO products (sku, slug, name, category_id, price, currency, stock, status, store_id) VALUES (?, ?, ?, {$category}, 1000, 'eur', 0, 'active', 'default')");
    $variant = $db->prepare("INSERT INTO variants (product_id, sku, name, stock) VALUES (?, ?, ?, 0)");
    $stock = $db->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES (?, ?, 1000000, 0, 'default')");
    $ids = [];
    foreach (['A', 'B'] as $n) {
        $product->execute(["R65L-{$n}", "r65l-{$n}", "R65L {$n}"]);
        $id = (int)$db->lastInsertId();
        foreach (['RED', 'BLUE'] as $colour) {
            $variant->execute([$id, "R65L-{$n}-{$colour}", $colour]);
            $stock->execute([$warehouse, "R65L-{$n}-{$colour}"]);
        }
    }
    foreach (['P', 'Q', 'R', 'S'] as $n) {
        $product->execute(["R65L-{$n}", "r65l-{$n}", "R65L {$n}"]);
        $ids[$n] = (int)$db->lastInsertId();
        $stock->execute([$warehouse, "R65L-{$n}"]);
    }
    Warehouse::syncProductStock();

    // 16 orders of three lines in different orders, each planned as one parcel.
    $line = static function (string $sku) use ($db): array {
        $find = $db->prepare('SELECT p.id AS product_id, v.id AS variant_id FROM products p LEFT JOIN variants v ON v.product_id = p.id AND v.sku = :vsku
            WHERE p.sku = :psku OR v.sku IS NOT NULL LIMIT 1');
        $find->execute([':vsku' => $sku, ':psku' => $sku]);
        $row = $find->fetch();
        return ['product_id' => (int)$row['product_id'], 'variant_id' => $row['variant_id'] === null ? null : (int)$row['variant_id'],
            'sku' => $sku, 'name' => $sku, 'qty' => 1, 'price' => 1000, 'attrs' => []];
    };
    $buyer = ['name' => 'R65L Buyer', 'email' => 'r65l@example.test', 'phone' => '', 'address' => [],
        'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'];
    $parcelSkus = [['R65L-S', 'R65L-P', 'R65L-A-RED'], ['R65L-P', 'R65L-S', 'R65L-B-BLUE'], ['R65L-B-RED', 'R65L-Q', 'R65L-S'], ['R65L-Q', 'R65L-B-RED', 'R65L-P']];
    $parcels = [[], []];
    for ($i = 0; $i < 16; $i++) {
        $order = Orders::create(array_map($line, $parcelSkus[$i % 4]), $buyer, 'bank_transfer');
        foreach (Fulfillment::planOrder($order) as $shipmentId) $parcels[$i % 2][] = (int)$shipmentId;
    }
    $out['parcels'] = count($parcels[0]) + count($parcels[1]);

    $db->exec("INSERT INTO api_clients (key_id, token_hash, store_id, name, scopes) VALUES ('r65l', '" . hash('sha256', 'r65l') . "', 'default', 'R65L', '[\"*\"]')");
    $client = json_encode(['id' => (int)$db->lastInsertId(), 'store_id' => 'default', 'key_id' => 'r65l', 'scopes' => ['*']]);
    $csv = __DIR__ . '/import.csv';
    file_put_contents($csv, "sku,name,stock\nR65L-S,R65L S,500000\nR65L-R,R65L R,500000\nR65L-Q,R65L Q,500000\nR65L-P,R65L P,500000\n");
    $db->exec("INSERT INTO feeds (code, name, warehouse_id, url, format, field_map, import_mode) VALUES ('r65l', 'R65L', {$warehouse}, 'https://10.0.0.1/feed.xml', 'xml', '"
        . json_encode(['SKU' => 'sku', 'PRICE' => 'price', 'STOCK' => 'stock']) . "', 'price_stock')");
    $feedId = (int)$db->lastInsertId();
    // The supplier lists the goods in reverse, then 1 200 SKUs this shop does not sell: three batches of 500.
    $feedItems = [];
    foreach (['R65L-S', 'R65L-R', 'R65L-Q', 'R65L-P', 'R65L-B-RED', 'R65L-B-BLUE', 'R65L-A-RED', 'R65L-A-BLUE'] as $sku) {
        $feedItems[] = ['SKU' => $sku, 'PRICE' => '12.50', 'STOCK' => '1000000'];
    }
    for ($i = 0; $i < 1200; $i++) $feedItems[] = ['SKU' => sprintf('R65L-OTHER-%04d', $i), 'PRICE' => '1.00', 'STOCK' => '5'];
    file_put_contents(__DIR__ . '/feed.json', json_encode($feedItems));

    $workers = [];
    foreach ([['R65L-P', 'R65L-A-RED', 'R65L-Q'], ['R65L-B-BLUE', 'R65L-Q', 'R65L-R'], ['R65L-S', 'R65L-P'], ['R65L-Q', 'R65L-A-BLUE', 'R65L-B-RED'],
        ['R65L-R', 'R65L-B-BLUE', 'R65L-P'], ['R65L-S', 'R65L-R']] as $skus) $workers[] = ['shopper', $skus];
    $workers[] = ['ship', $parcels[0]];
    $workers[] = ['ship', array_reverse($parcels[1])];
    $workers[] = ['api', [$client, $ids['S'], $ids['P'], $ids['R']]];
    $workers[] = ['csv', [$csv]];
    $workers[] = ['feed', [$feedId, __DIR__ . '/feed.json']];
    foreach ($workers as $i => [$kind, $workerArgs]) {
        $process = proc_open(array_merge([PHP_BINARY, __FILE__, $kind, $target, $root], array_map('strval', $workerArgs)),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $workers[$i][] = $process;
        $workers[$i][] = $pipes;
    }
    foreach ($workers as [$kind, , $process, $pipes]) {
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $out['workers'][$kind][] = json_decode($stdout, true) ?? ['other' => substr($stdout . $stderr, -800)];
    }
    $out['shipped'] = (int)$db->query("SELECT COUNT(*) FROM shipments WHERE status = 'shipped'")->fetchColumn();
    $out['negative'] = (int)$db->query("SELECT COUNT(*) FROM warehouse_stock WHERE reserved < 0 OR qty < reserved")->fetchColumn();
    $out['price'] = (int)$db->query("SELECT price FROM products WHERE sku = 'R65L-P'")->fetchColumn();

    // A deadlock victim's transaction runs again in full: its first run's write is gone, the second one's committed.
    $db->exec('CREATE TABLE r65l_retry (n INT)');
    $runs = 0;
    $value = Db::retryDeadlocks(static function () use (&$runs, $db): int {
        $db->exec('INSERT INTO r65l_retry VALUES (' . ++$runs . ')');
        if ($runs === 1) {
            $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001);
            $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
            throw $e;
        }
        return $runs;
    }, $db);
    $out['retry'] = [$value, (string)$db->query('SELECT GROUP_CONCAT(n) FROM r65l_retry')->fetchColumn()];
} finally {
    $db->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP);
$r65lTarget = 'bbe_r65l_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
$r65lProcess = proc_open([PHP_BINARY, $r65lRoot . '/child.php', 'main', $r65lTarget, dirname(TEST_CLI_DIR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r65lPipes);
fclose($r65lPipes[0]);
$r65lStdout = (string)stream_get_contents($r65lPipes[1]);
$r65lStderr = (string)stream_get_contents($r65lPipes[2]);
fclose($r65lPipes[1]);
fclose($r65lPipes[2]);
$r65lExit = proc_close($r65lProcess);
$r65lOut = json_decode($r65lStdout, true);
if ($r65lExit !== 0 || !is_array($r65lOut)) {
    assert_true(false, "R65 lock order: child shop ran (exit {$r65lExit}: " . substr($r65lStdout . $r65lStderr, -1500) . ')');
} else {
    $r65lSum = static fn(string $kind, string $field): int => array_sum(array_map(static fn(array $w): int => (int)($w[$field] ?? 0), $r65lOut['workers'][$kind] ?? []));
    foreach ($r65lOut['workers'] ?? [] as $r65lKind => $r65lList) {
        foreach ($r65lList as $r65lWorker) {
            assert_equals('', $r65lWorker['other'] ?? null, "R65 lock order: {$r65lKind} worker fails with no error (" . json_encode($r65lWorker) . ')');
        }
    }
    assert_equals(16, $r65lOut['parcels'] ?? null, 'R65 lock order: the fixture planned 16 parcels');
    assert_equals([0, 180], [$r65lSum('shopper', 'deadlock'), $r65lSum('shopper', 'ok')],
        'R65 lock order: 180 checkouts without retries run against parcels, API stock changes, CSV imports and a feed, and none deadlocks (was: 503)');
    assert_equals([16, 0, 16], [$r65lSum('ship', 'ok'), $r65lSum('ship', 'deadlock') + $r65lSum('ship', 'failed'), $r65lOut['shipped'] ?? null],
        'R65 lock order: all 16 parcels ship (was: 14 of 16 failed with a deadlock)');
    assert_equals([60, 0], [$r65lSum('api', 'ok'), $r65lSum('api', 'deadlock') + $r65lSum('api', 'failed')],
        'R65 lock order: all 60 API v1 stock changes answer 200');
    assert_equals([10, 0], [$r65lSum('csv', 'ok'), $r65lSum('csv', 'deadlock') + $r65lSum('csv', 'failed')],
        'R65 lock order: all 10 CSV imports go through without an error (was: 1305 SAVEPOINT does not exist, the import died)');
    assert_equals([10, 0], [$r65lSum('feed', 'ok'), $r65lSum('feed', 'deadlock') + $r65lSum('feed', 'failed')],
        'R65 lock order: all 10 feed syncs of 1 208 items (price phase and stock in batches) go through without an error');
    assert_equals([0, 1250], [$r65lOut['negative'] ?? null, $r65lOut['price'] ?? null], 'R65 lock order: no stock row went below its reservations; the feed set its price');
    assert_equals([2, '2'], $r65lOut['retry'] ?? null, 'R65 lock order: a deadlock victim runs again in full, nothing of its first run is kept');
}
foreach (glob(PathPattern::quote($r65lRoot) . '/*') ?: [] as $r65lFile) @unlink($r65lFile);
@rmdir($r65lRoot);

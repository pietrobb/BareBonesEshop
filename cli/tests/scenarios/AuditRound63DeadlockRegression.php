<?php

// Review round 28 (R63), finding 13 (goal #669): the deadlocks left after R59/R60, on MySQL.
//  - A feed sync (Warehouse::bulkSetStock()) locked its stock rows one by one in feed order through the (warehouse_id, sku)
//    key, while checkout locks them in SKU order through the sku index (Inventory::lockCartSkus()): a checkout waited at
//    Inventory.php:138 for the row the feed held, the feed's stock sum for the index entry the checkout held (1213).
//  - API v1 answered such a deadlock with a 409 "retry the request"; the transaction (the key claim with it) is rolled
//    back, so the request now runs again, as a checkout does.
echo "\n--- R63 deadlocks: feed sync against checkouts, API v1 retry (MySQL) ---\n";
if (!getenv('TEST_MYSQL_DSN')) {
    print "  [SKIP] R63 deadlocks native MySQL (set TEST_MYSQL_DSN)\n";
    return;
}
$r63dRoot = test_fixture_path('deadlock-r63');
mkdir($r63dRoot, 0700, true);
file_put_contents($r63dRoot . '/child.php', <<<'PHP'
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
if ($mode === 'shopper') {
    // 30 checkouts of one cart without retries, the way Orders::createWithin() reserves and syncs.
    $db->exec("USE `{$target}`");
    Db::init($db, 'mysql');
    Bootstrap::initStoreContext('/', '', 'default');
    $find = $db->prepare('SELECT p.id AS product_id, v.id AS variant_id, COALESCE(v.sku, p.sku) AS sku FROM products p
        LEFT JOIN variants v ON v.product_id = p.id AND v.sku = :vsku WHERE p.sku = :psku OR v.sku IS NOT NULL LIMIT 1');
    $items = [];
    foreach (array_slice($argv, 4) as $sku) {
        $find->execute([':vsku' => $sku, ':psku' => $sku]);
        $row = $find->fetch();
        $items[] = ['product_id' => (int)$row['product_id'], 'variant_id' => $row['variant_id'] === null ? null : (int)$row['variant_id'],
            'sku' => $sku, 'qty' => 1, 'attrs' => []];
    }
    $result = ['ok' => 0, 'deadlock' => 0, 'other' => ''];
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
            if ($deadlock($e)) $result['deadlock']++;
            else $result['other'] = $e->getMessage();
        }
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit(0);
}
if ($mode === 'feed') {
    // 40 syncs of one warehouse feed listing the SKUs in another order than checkout locks them.
    $db->exec("USE `{$target}`");
    Db::init($db, 'mysql');
    Bootstrap::initStoreContext('/', '', 'default');
    $warehouse = (int)(Warehouse::defaultWarehouse()['id'] ?? 0);
    $result = ['ok' => 0, 'deadlock' => 0, 'other' => ''];
    for ($i = 0; $i < 40; $i++) {
        try {
            Warehouse::bulkSetStock($warehouse, array_fill_keys(array_slice($argv, 4), 100000));
            $result['ok']++;
        } catch (Throwable $e) {
            if ($deadlock($e)) $result['deadlock']++;
            else $result['other'] = $e->getMessage();
        }
    }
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
    $db->exec("INSERT INTO categories (slug, name, store_id) VALUES ('r63d', 'R63D', 'default')");
    $category = (int)$db->lastInsertId();
    $product = $db->prepare("INSERT INTO products (sku, slug, name, category_id, price, currency, stock, status, store_id) VALUES (?, ?, ?, {$category}, 1000, 'eur', 0, 'active', 'default')");
    $variant = $db->prepare("INSERT INTO variants (product_id, sku, name, stock) VALUES (?, ?, ?, 0)");
    $stock = $db->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES (?, ?, 100000, 0, 'default')");
    foreach (['A', 'B'] as $n) {
        $product->execute(["R63D-{$n}", "r63d-{$n}", "R63D {$n}"]);
        $id = (int)$db->lastInsertId();
        foreach (['RED', 'BLUE'] as $colour) {
            $variant->execute([$id, "R63D-{$n}-{$colour}", $colour]);
            $stock->execute([$warehouse, "R63D-{$n}-{$colour}"]);
        }
    }
    foreach (['P', 'Q', 'R'] as $n) {
        $product->execute(["R63D-{$n}", "r63d-{$n}", "R63D {$n}"]);
        $stock->execute([$warehouse, "R63D-{$n}"]);
    }
    Warehouse::syncProductStock();
    $workers = [];
    $carts = [['R63D-P', 'R63D-A-RED', 'R63D-Q'], ['R63D-B-BLUE', 'R63D-Q', 'R63D-R'], ['R63D-A-RED', 'R63D-P'], ['R63D-Q', 'R63D-A-BLUE', 'R63D-B-RED'],
        ['R63D-R', 'R63D-B-BLUE', 'R63D-P'], ['R63D-Q', 'R63D-R']];
    foreach ($carts as $skus) $workers[] = ['shopper', $skus];
    $workers[] = ['feed', ['R63D-R', 'R63D-Q', 'R63D-P', 'R63D-B-RED', 'R63D-B-BLUE', 'R63D-A-RED', 'R63D-A-BLUE']];
    $workers[] = ['feed', ['R63D-Q', 'R63D-A-BLUE', 'R63D-R', 'R63D-B-RED', 'R63D-P']];
    foreach ($workers as $i => [$kind, $skus]) {
        $process = proc_open(array_merge([PHP_BINARY, __FILE__, $kind, $target, $root], $skus), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $workers[$i][] = $process;
        $workers[$i][] = $pipes;
    }
    $out['shoppers'] = $out['feeds'] = [];
    foreach ($workers as [$kind, , $process, $pipes]) {
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $out[$kind === 'feed' ? 'feeds' : 'shoppers'][] = json_decode($stdout, true) ?? ['error' => substr($stdout . $stderr, -800)];
    }
    $out['reserved'] = (int)$db->query("SELECT SUM(reserved) FROM warehouse_stock WHERE sku LIKE 'R63D-%'")->fetchColumn();

    // API v1: a request whose transaction MySQL rolls back as a deadlock victim runs again (the key claim was rolled back too).
    $db->exec("INSERT INTO api_clients (key_id, token_hash, store_id, name, scopes) VALUES ('r63d', '" . hash('sha256', 'r63d') . "', 'default', 'R63D', '[\"*\"]')");
    $client = ['id' => (int)$db->lastInsertId(), 'store_id' => 'default', 'key_id' => 'r63d', 'scopes' => ['*']];
    $write = new ReflectionMethod(ApiV1::class, 'idempotentWrite');
    $calls = 0;
    $victim = static function (int $times) use (&$calls): Closure {
        return static function () use (&$calls, $times): array {
            $calls++;
            if ($calls <= $times) {
                $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock', 40001);
                $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];
                throw $e;
            }
            return ['status' => 200, 'body' => ['data' => ['calls' => $calls]]];
        };
    };
    try {
        $once = $write->invoke(null, $client, 'r63d-key-once', 'POST', '/orders/1/status', ['status' => 'cancelled'], $victim(1));
        $out['api_once'] = [$once['status'], $calls, (int)$db->query("SELECT response_status FROM api_idempotency WHERE idempotency_key = 'r63d-key-once'")->fetchColumn()];
    } catch (PDOException $e) {
        $out['api_once'] = 'PDOException after ' . $calls . ' call(s)';
    }
    $calls = 0;
    try {
        $always = $write->invoke(null, $client, 'r63d-key-always', 'POST', '/orders/1/status', ['status' => 'cancelled'], $victim(99));
        $out['api_always'] = [$always['status'], (string)($always['body']['error']['code'] ?? ''), $calls,
            (int)$db->query("SELECT COUNT(*) FROM api_idempotency WHERE idempotency_key = 'r63d-key-always'")->fetchColumn()];
    } catch (PDOException $e) {
        $out['api_always'] = 'PDOException after ' . $calls . ' call(s)';
    }
} finally {
    $db->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP);
$r63dTarget = 'bbe_r63d_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
$r63dProcess = proc_open([PHP_BINARY, $r63dRoot . '/child.php', 'main', $r63dTarget, dirname(TEST_CLI_DIR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r63dPipes);
fclose($r63dPipes[0]);
$r63dStdout = (string)stream_get_contents($r63dPipes[1]);
$r63dStderr = (string)stream_get_contents($r63dPipes[2]);
fclose($r63dPipes[1]);
fclose($r63dPipes[2]);
$r63dExit = proc_close($r63dProcess);
$r63dOut = json_decode($r63dStdout, true);
if ($r63dExit !== 0 || !is_array($r63dOut)) {
    assert_true(false, "R63 deadlocks: child shop ran (exit {$r63dExit}: " . substr($r63dStdout . $r63dStderr, -1500) . ')');
} else {
    $r63dCount = static function (array $workers, string $field): int {
        return array_sum(array_map(static fn(array $worker): int => (int)($worker[$field] ?? 0), $workers));
    };
    foreach (array_merge($r63dOut['shoppers'] ?? [], $r63dOut['feeds'] ?? []) as $r63dWorker) {
        assert_equals('', $r63dWorker['other'] ?? null, 'R63 deadlocks: checkouts and feed syncs fail with no other error (' . json_encode($r63dWorker) . ')');
    }
    assert_equals(0, $r63dCount($r63dOut['shoppers'] ?? [], 'deadlock'),
        'R63 deadlocks: checkouts running against feed syncs that list the SKUs in another order never deadlock (was: 1213 at Inventory.php:138)');
    assert_equals(0, $r63dCount($r63dOut['feeds'] ?? [], 'deadlock'), 'R63 deadlocks: and neither do the feed syncs');
    assert_equals(180, $r63dCount($r63dOut['shoppers'] ?? [], 'ok'), 'R63 deadlocks: all 180 checkouts go through');
    assert_equals(80, $r63dCount($r63dOut['feeds'] ?? [], 'ok'), 'R63 deadlocks: all 80 feed syncs go through');
    assert_equals(16 * 30, $r63dOut['reserved'] ?? null, 'R63 deadlocks: every committed line reserved its unit');
    assert_equals([200, 2, 200], $r63dOut['api_once'] ?? null,
        'R63 deadlocks: an API v1 write rolled back as a deadlock victim runs again and stores its response (was: 409 "retry the request")');
    assert_equals([409, 'conflict', 3, 0], $r63dOut['api_always'] ?? null,
        'R63 deadlocks: after three deadlocks it is a 409 and the key stays unused, so the client can retry');
}
foreach (glob(PathPattern::quote($r63dRoot) . '/*') ?: [] as $r63dFile) @unlink($r63dFile);
@rmdir($r63dRoot);

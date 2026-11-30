<?php

// R66 (code review 26, medium 4): AuditRound65LockOrderRegression deadlocked on MariaDB 10.11 in 10 of 10 runs.
//  - MariaDB planned "UPDATE warehouse_stock … WHERE warehouse_id = ? AND sku = ?" on a small table through the redundant
//    idx_wstock_wh and locked every stock row of the warehouse (a new shop has one): checkouts, feeds and CSV imports of
//    other SKUs waited on each other and deadlocked. The index is dropped (UNIQUE(warehouse_id, sku) covers it).
//  - Fulfillment::createShipment() read the order's lines "WHERE order_id = ? FOR UPDATE": the order_id range up to the
//    next order, the supremum for the newest one, so a checkout inserting its lines waited on a parcel being planned.
// Both are shown with a second connection that may wait one second for a lock: it must not wait at all.

echo "\n--- R66 medium 4: one stock row and one order's lines locked, not a range ---\n";
$r66kDb = Db::get();
$r66kIndexes = Db::isMysql()
    ? $r66kDb->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warehouse_stock'")->fetchAll(PDO::FETCH_COLUMN)
    : $r66kDb->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'warehouse_stock'")->fetchAll(PDO::FETCH_COLUMN);
assert_true(!in_array('idx_wstock_wh', $r66kIndexes, true), 'R66 locks: the redundant idx_wstock_wh is gone (' . implode(', ', $r66kIndexes) . ')');
assert_true(Db::isMysql() ? in_array('warehouse_id', $r66kIndexes, true) : in_array('sqlite_autoindex_warehouse_stock_1', $r66kIndexes, true),
    'R66 locks: the UNIQUE(warehouse_id, sku) index (the foreign key needs one on warehouse_id) stays (' . implode(', ', $r66kIndexes) . ')');

// SyntheticCheckout::close() (low): through Db::retryDeadlocks() like checkout, so it also works in a caller's transaction.
$r66kDb->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, is_synthetic, stock_restored)
    VALUES (?, 'pending', 'pending', 'Checkout Smoke', 'checkout-smoke@example.test', 'card', 500, 500, 'eur', 'default', 1, 1)")->execute(['R66K-SYN-' . bin2hex(random_bytes(3))]);
$r66kSynthetic = (int)$r66kDb->lastInsertId();
$r66kDb->beginTransaction();
try {
    $r66kClosed = SyntheticCheckout::close($r66kSynthetic) ? 'closed' : 'not closed';
} catch (Throwable $e) {
    $r66kClosed = $e->getMessage();
}
if ($r66kDb->inTransaction()) $r66kDb->commit();
assert_equals(['closed', 'cancelled'], [$r66kClosed, (string)$r66kDb->query("SELECT status FROM orders WHERE id = {$r66kSynthetic}")->fetchColumn()],
    'R66 locks: SyntheticCheckout::close() runs in a caller\'s transaction too (Db::retryDeadlocks())');

if (!getenv('TEST_MYSQL_DSN')) {
    print "  [SKIP] R66 locks against native MySQL/MariaDB (set TEST_MYSQL_DSN)\n";
    return;
}
$r66kRoot = test_fixture_path('lock-r66');
mkdir($r66kRoot, 0700, true);
file_put_contents($r66kRoot . '/child.php', <<<'PHP'
<?php
[, $target, $root] = $argv;
require $root . '/src/autoload.php';
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$connect = static fn(): PDO => new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db = $connect();
$db->exec("DROP DATABASE IF EXISTS `{$target}`");
$db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
$db->exec("USE `{$target}`");
$out = ['server' => (string)($db->query('SELECT VERSION()')->fetchAll(PDO::FETCH_COLUMN)[0] ?? '')];
// The second connection waits at most one second: "ok" when it did not wait, otherwise the error.
$other = static function (callable $work) use ($connect, $target): string {
    $b = $connect();
    $b->exec("USE `{$target}`");
    $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $b->beginTransaction();
    try {
        $work($b);
        return 'ok';
    } catch (PDOException $e) {
        return 'waited: ' . $e->getMessage();
    } finally {
        if ($b->inTransaction()) $b->rollBack();
    }
};
try {
    Db::init($db, 'mysql');
    (new Migrator($db, $root . '/migrations', __DIR__ . '/migrate.lock'))->apply();
    Bootstrap::initStoreContext('/', '', 'default');
    $warehouse = (int)(Warehouse::defaultWarehouse()['id'] ?? 0);
    $db->exec("INSERT INTO categories (slug, name, store_id) VALUES ('r66k', 'R66K', 'default')");
    $category = (int)$db->lastInsertId();
    foreach (['X', 'Y'] as $n) {
        $db->exec("INSERT INTO products (sku, slug, name, category_id, price, currency, stock, status, store_id) VALUES ('R66K-{$n}', 'r66k-{$n}', 'R66K {$n}', {$category}, 1000, 'eur', 0, 'active', 'default')");
        $db->exec("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES ({$warehouse}, 'R66K-{$n}', 1000, 0, 'default')");
    }
    Warehouse::syncProductStock();
    $db->query('ANALYZE TABLE warehouse_stock')->fetchAll(); // returns rows: exec() would leave them unread

    // A checkout holds the stock row of R66K-X; another one reserves R66K-Y of the same warehouse.
    $db->beginTransaction();
    $db->prepare('UPDATE warehouse_stock SET reserved = reserved + 1 WHERE warehouse_id = ? AND sku = ?')->execute([$warehouse, 'R66K-X']);
    $out['stock'] = $other(static function (PDO $b) use ($warehouse): void {
        $b->prepare('UPDATE warehouse_stock SET reserved = reserved + 1 WHERE warehouse_id = ? AND sku = ?')->execute([$warehouse, 'R66K-Y']);
    });
    $db->rollBack();

    // A parcel of the newest order is being planned; a checkout inserts the lines of the next order meanwhile.
    $product = (int)($db->query("SELECT id FROM products WHERE sku = 'R66K-X'")->fetchAll(PDO::FETCH_COLUMN)[0] ?? 0);
    $order = Orders::create([['product_id' => $product, 'variant_id' => null, 'sku' => 'R66K-X', 'name' => 'R66K X', 'qty' => 1, 'price' => 1000, 'attrs' => []]],
        ['name' => 'R66K Buyer', 'email' => 'r66k@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0,
            'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $line = $db->query('SELECT * FROM order_items WHERE order_id = ' . (int)$order . ' ORDER BY id LIMIT 1')->fetchAll()[0];
    $db->beginTransaction();
    $out['parcels'] = count(Fulfillment::planOrder($order));
    $out['shipment'] = $other(static function (PDO $b) use ($line, $order): void {
        $b->exec('SET SESSION foreign_key_checks = 0');
        $row = array_diff_key($line, ['id' => 1]);
        $row['order_id'] = (int)$order + 1000;
        $b->prepare('INSERT INTO order_items (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
    });
    $db->rollBack();
} catch (Throwable $e) {
    $out['error'] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
} finally {
    $connect()->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP);
$r66kTarget = 'bbe_r66k_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
$r66kProcess = proc_open([PHP_BINARY, $r66kRoot . '/child.php', $r66kTarget, dirname(TEST_CLI_DIR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r66kPipes);
fclose($r66kPipes[0]);
$r66kStdout = (string)stream_get_contents($r66kPipes[1]);
$r66kStderr = (string)stream_get_contents($r66kPipes[2]);
fclose($r66kPipes[1]);
fclose($r66kPipes[2]);
$r66kExit = proc_close($r66kProcess);
$r66kOut = json_decode($r66kStdout, true);
if ($r66kExit !== 0 || !is_array($r66kOut) || isset($r66kOut['error'])) {
    assert_true(false, "R66 locks: child shop ran (exit {$r66kExit}: " . substr($r66kStdout . $r66kStderr, -1500) . ')');
} else {
    assert_equals('ok', $r66kOut['stock'] ?? null, "R66 locks ({$r66kOut['server']}): a reservation of another SKU in the same warehouse does not wait for a checkout's stock row");
    assert_equals(1, $r66kOut['parcels'] ?? null, 'R66 locks: the order was planned as one parcel');
    assert_equals('ok', $r66kOut['shipment'] ?? null, "R66 locks ({$r66kOut['server']}): the next order's lines are inserted while a parcel of the newest order is planned");
}
foreach (glob(PathPattern::quote($r66kRoot) . '/*') ?: [] as $r66kFile) @unlink($r66kFile);
@rmdir($r66kRoot);

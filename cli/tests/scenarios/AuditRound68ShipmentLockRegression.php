<?php

// R68 (review round 27, medium 6): Fulfillment::createShipment() summed the order line's planned quantity with
// "… FROM shipment_items JOIN shipments … FOR UPDATE": InnoDB locked idx_shipment_items_order_item from the line up to the
// next one, the supremum for the newest order, so two parcels of different orders planned at once each waited for the
// other's shipment_items insert ("insert intention" into heap no 1) and deadlocked: 4 of 24 parcels failed after their
// retries on MariaDB 10.11. A parcel now inserts its line first and reads the planned total after (a locking read, so it
// still sees parcels committed after its snapshot: R8): another order's parcel may wait for it, never the other way
// round, so no deadlock. Shown with a second connection that may wait one second: a lock wait is allowed, a deadlock
// (1213) is not, and once the first parcel is committed the other goes through.

echo "\n--- R68 medium 6: a parcel being planned locks its own shipment rows, not the index range after them ---\n";
$r68sDb = Db::get();

// Everywhere: the capacity check still counts the parcels already planned (planOrder twice plans nothing new).
$r68sCategory = (int)$r68sDb->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$r68sDb->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status) VALUES ('default', ?, 'R68S-CAP', 'r68s-cap', 'R68S Cap', 1000, 10, 'active')")
    ->execute([$r68sCategory ?: null]);
$r68sProduct = (int)$r68sDb->lastInsertId();
$r68sWarehouse = (int)$r68sDb->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
if ($r68sWarehouse > 0) $r68sDb->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) VALUES (?, 'R68S-CAP', 10, 0)")->execute([$r68sWarehouse]);
if ($r68sProduct > 0) {
    $r68sSku = 'R68S-CAP';
    try {
        $r68sOrder = Orders::create([['product_id' => $r68sProduct, 'variant_id' => null, 'sku' => $r68sSku, 'name' => 'R68S', 'qty' => 2, 'price' => 1000, 'attrs' => []]],
            ['name' => 'R68S Buyer', 'email' => 'r68s@example.test', 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0,
                'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $r68sLine = (int)$r68sDb->query("SELECT id FROM order_items WHERE order_id = {$r68sOrder} ORDER BY id LIMIT 1")->fetchColumn();
        $r68sGroup = Fulfillment::shippable($r68sOrder)[0] ?? null;
        $r68sFirst = $r68sGroup === null ? 0 : Fulfillment::createShipment($r68sOrder, $r68sGroup['warehouse_id'], [['order_item_id' => $r68sLine, 'sku' => $r68sSku, 'quantity' => 1]], 'r68s-a');
        $r68sTooMuch = '';
        try {
            Fulfillment::createShipment($r68sOrder, $r68sGroup['warehouse_id'] ?? null, [['order_item_id' => $r68sLine, 'sku' => $r68sSku, 'quantity' => 2]], 'r68s-b');
        } catch (RuntimeException $e) {
            $r68sTooMuch = $e->getMessage();
        }
        assert_true($r68sFirst > 0 && str_contains($r68sTooMuch, 'exceeds reserved allocation'),
            'R68 shipment lock: a second parcel beyond what is left of the line is still refused (' . $r68sTooMuch . ')');
    } catch (Throwable $e) {
        assert_true(false, 'R68 shipment lock: capacity check ran (' . get_class($e) . ': ' . $e->getMessage() . ')');
    }
}

if (!getenv('TEST_MYSQL_DSN')) {
    print "  [SKIP] R68 shipment lock against native MySQL/MariaDB (set TEST_MYSQL_DSN)\n";
    return;
}
$r68sRoot = test_fixture_path('lock-r68s');
mkdir($r68sRoot, 0700, true);
file_put_contents($r68sRoot . '/child.php', <<<'PHP'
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
try {
    Db::init($db, 'mysql');
    (new Migrator($db, $root . '/migrations', __DIR__ . '/migrate.lock'))->apply();
    Bootstrap::initStoreContext('/', '', 'default');
    $warehouse = (int)(Warehouse::defaultWarehouse()['id'] ?? 0);
    $db->exec("INSERT INTO categories (slug, name, store_id) VALUES ('r68s', 'R68S', 'default')");
    $category = (int)$db->lastInsertId();
    $db->exec("INSERT INTO products (sku, slug, name, category_id, price, currency, stock, status, store_id) VALUES ('R68S-X', 'r68s-x', 'R68S X', {$category}, 1000, 'eur', 0, 'active', 'default')");
    $db->exec("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved, store_id) VALUES ({$warehouse}, 'R68S-X', 1000, 0, 'default')");
    Warehouse::syncProductStock();
    $product = (int)($db->query("SELECT id FROM products WHERE sku = 'R68S-X'")->fetchAll(PDO::FETCH_COLUMN)[0] ?? 0);
    $order = static fn(string $email): int => Orders::create([['product_id' => $product, 'variant_id' => null, 'sku' => 'R68S-X', 'name' => 'R68S X', 'qty' => 1, 'price' => 1000, 'attrs' => []]],
        ['name' => 'R68S Buyer', 'email' => $email, 'phone' => '', 'address' => [], 'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
    $older = $order('r68s-a@example.test');
    $newest = $order('r68s-b@example.test');
    $db->exec("UPDATE orders SET status = 'paid', payment_status = 'paid' WHERE id IN ({$older}, {$newest})");
    $line = $db->query('SELECT * FROM order_items WHERE order_id = ' . (int)$newest . ' ORDER BY id LIMIT 1')->fetchAll()[0];
    // A parcel of the older order is already planned: the newest order's capacity check reads shipment rows.
    $out['older'] = count(Fulfillment::planOrder($older));

    // As the admin plans a parcel (adminShipmentAction(): the order row locked first, then createShipment) …
    $db->beginTransaction();
    Orders::lockWithin($newest);
    $out['parcels'] = count(Fulfillment::planOrder($newest));
    // … another order's parcel is planned meanwhile: its shipment_items row has a higher order line id.
    $b = $connect();
    $b->exec("USE `{$target}`");
    $b->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $b->exec('SET SESSION foreign_key_checks = 0');
    $otherParcel = static function () use ($b, $newest, $warehouse, $line): string {
        $b->beginTransaction();
        try {
            $b->prepare("INSERT INTO shipments (store_id, order_id, warehouse_id, status, idempotency_key) VALUES ('default', ?, ?, 'planned', 'r68s-other')")
                ->execute([(int)$newest + 1000, $warehouse]);
            $shipment = (int)$b->lastInsertId();
            $b->prepare('INSERT INTO shipment_items (shipment_id, order_item_id, sku, quantity) VALUES (?, ?, ?, 1)')
                ->execute([$shipment, (int)$line['id'] + 1000, 'R68S-X']);
            $b->query("SELECT COALESCE(SUM(quantity), 0) FROM shipment_items WHERE order_item_id = " . ((int)$line['id'] + 1000) . " FOR UPDATE")->fetchAll();
            return 'ok';
        } catch (PDOException $e) {
            return (int)($e->errorInfo[1] ?? 0) === 1205 ? 'waited' : 'failed: ' . $e->getMessage();
        } finally {
            if ($b->inTransaction()) $b->rollBack();
        }
    };
    $out['other_parcel'] = $otherParcel();
    $db->rollBack();
    $out['other_parcel_after'] = $otherParcel();
} catch (Throwable $e) {
    $out['error'] = get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
} finally {
    $connect()->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP);
$r68sTarget = 'bbe_r68s_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
$r68sProcess = proc_open([PHP_BINARY, $r68sRoot . '/child.php', $r68sTarget, dirname(TEST_CLI_DIR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r68sPipes);
fclose($r68sPipes[0]);
$r68sStdout = (string)stream_get_contents($r68sPipes[1]);
$r68sStderr = (string)stream_get_contents($r68sPipes[2]);
fclose($r68sPipes[1]);
fclose($r68sPipes[2]);
$r68sExit = proc_close($r68sProcess);
$r68sOut = json_decode($r68sStdout, true);
if ($r68sExit !== 0 || !is_array($r68sOut) || isset($r68sOut['error'])) {
    assert_true(false, "R68 shipment lock: child shop ran (exit {$r68sExit}: " . substr($r68sStdout . $r68sStderr, -1500) . ')');
} else {
    assert_equals([1, 1], [$r68sOut['older'] ?? null, $r68sOut['parcels'] ?? null], 'R68 shipment lock: each order was planned as one parcel');
    assert_true(in_array($r68sOut['other_parcel'] ?? null, ['ok', 'waited'], true), "R68 shipment lock ({$r68sOut['server']}): another order's parcel planned while a parcel of the newest order is open at most waits for it, no deadlock (" . ($r68sOut['other_parcel'] ?? '?') . ')');
    assert_equals('ok', $r68sOut['other_parcel_after'] ?? null, "R68 shipment lock ({$r68sOut['server']}): once that parcel is committed, the other order's parcel goes through");
}
foreach (glob(PathPattern::quote($r68sRoot) . '/*') ?: [] as $r68sFile) @unlink($r68sFile);
@rmdir($r68sRoot);

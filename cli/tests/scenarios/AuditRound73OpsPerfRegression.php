<?php
$pdo ??= test_commerce_fixture();

// R73 (review round 31, medium 6, low 25):
// - Every stock increase read every waiting (backordered/preordered) line of the store, whatever SKU it waited for: a
//   bundle line waits for its components, which only its attrs name. 20 000 open preorders of another SKU made a 199-row
//   CSV import take 11 s on SQLite and 35-49 s on MySQL/MariaDB under the stock locks checkout waits for. The lines of
//   cancelled or refunded orders kept their backordered_qty, so they were read again forever.
// - Packeta tracking asked about one page of 100 parcels per store and run (8 runs a day): 2000 open parcels of the last
//   30 days were each checked once in ~3 days.
echo "\n--- R73 medium 6, low 25: waiting lines read by SKU, released lines forgotten, every open Packeta parcel checked ---\n";
Bootstrap::initStoreContext('/', '', 'default');
$r73oRoot = dirname(TEST_CLI_DIR);
$r73oMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
$r73oFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 ops {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
// The full suite's shared database may predate this migration (the commerce fixture alone migrates everything).
(require $r73oRoot . '/migrations/20261204090000_order_item_waiting_skus.php')->up($pdo, !$r73oMysql);
Db::forgetSchema($pdo);

// 1. The waiting lines of a stock increase are read by store and SKU (order_item_waiting_skus), not all of the store's.
try {
    preg_match('/function waitingLines.*?foreach \(array_chunk.*?prepare\("(.*?)"\)/s', (string)file_get_contents($r73oRoot . '/src/BackorderAllocation.php'), $r73oMatch);
    $r73oSql = isset($r73oMatch[1]) ? str_replace(['{$join}', '{$in}', '{$open}'], [$r73oMysql ? 'STRAIGHT_JOIN' : 'CROSS JOIN', '?, ?',
        "oi.backordered_qty > 0 AND o.stock_restored = 0 AND o.status IN ('pending', 'paid', 'processing')"], $r73oMatch[1]) : '';
    $r73oPlan = '';
    if ($r73oSql !== '') {
        $r73oStmt = $pdo->prepare(($r73oMysql ? 'EXPLAIN ' : 'EXPLAIN QUERY PLAN ') . $r73oSql);
        $r73oStmt->execute(['default', 'R73O-X', 'R73O-Y']);
        $r73oRows = $r73oStmt->fetchAll(PDO::FETCH_ASSOC);
        $r73oPlan = implode(' | ', $r73oMysql ? array_map(static fn(array $r): string => "{$r['table']} " . ($r['key'] ?? ''), $r73oRows) : array_column($r73oRows, 'detail'));
    }
    assert_true($r73oMysql ? str_starts_with($r73oPlan, 'w ') : str_contains($r73oPlan, 'idx_oiws_store_sku') && !str_contains($r73oPlan, 'idx_oi_backordered'),
        "R73 medium 6: a stock increase reads the lines waiting for its SKUs by (store_id, sku), not every waiting line of the store ({$r73oPlan})");
} catch (Throwable $e) {
    $r73oFail('waiting-line plan', $e);
}

// 2. Only the lines waiting for the SKU are read; a bundle line by the components it still waits for; a cancelled order's
//    lines wait for nothing; a line written around checkout is indexed by the worker's sweep.
try {
    $r73oCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $pdo->exec("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('r73o-main', 'R73O Main', 310, 0, 'default')");
    $r73oMain = (int)$pdo->query("SELECT id FROM warehouses WHERE code = 'r73o-main'")->fetchColumn();
    $r73oProduct = $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, stock, status, inventory_policy, preorder_at)
        VALUES (?, 'default', ?, ?, ?, ?, ?, 1000, 0, 'active', ?, ?)");
    $r73oIds = [];
    foreach ([['R73O-WAIT', 'simple', 'backorder', null], ['R73O-OTHER', 'simple', 'preorder', '2031-01-01 00:00:00'],
        ['R73O-COMP-A', 'simple', 'backorder', null], ['R73O-COMP-B', 'simple', 'deny', null], ['R73O-KIT', 'bundle', 'deny', null]] as [$sku, $type, $policy, $preorder]) {
        $r73oIds[$sku] = 98751 + count($r73oIds);
        $r73oProduct->execute([$r73oIds[$sku], $r73oCategory, $sku, strtolower($sku), $type, $sku . ' goods', $policy, $preorder]);
    }
    $pdo->prepare('INSERT INTO bundle_components (bundle_product_id, component_product_id, quantity, sort_order) VALUES (?, ?, 1, 1), (?, ?, 1, 2)')
        ->execute([$r73oIds['R73O-KIT'], $r73oIds['R73O-COMP-A'], $r73oIds['R73O-KIT'], $r73oIds['R73O-COMP-B']]);
    Warehouse::setStock($r73oMain, 'R73O-COMP-B', 10, 'count', 'test', 'r73o-opening-b');
    $r73oCustomer = ['name' => 'R73O Customer', 'email' => 'r73o@example.test', 'phone' => '', 'address' => [],
        'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'];
    $r73oOrder = static fn(string $sku, int $qty): int => Orders::create([['product_id' => $r73oIds[$sku], 'variant_id' => null, 'sku' => $sku,
        'name' => $sku . ' goods', 'qty' => $qty, 'price' => 1000, 'attrs' => []]], $r73oCustomer, 'bank_transfer');
    $r73oLine = static fn(int $orderId): array => Orders::items($orderId)[0];
    // The lines a stock increase of these SKUs reads (before R73: every waiting line of an open order of the store).
    $r73oRead = static fn(array $skus): array => method_exists(BackorderAllocation::class, 'waitingLines')
        ? array_map(static fn(array $row): int => (int)$row['id'], (new ReflectionMethod(BackorderAllocation::class, 'waitingLines'))->invoke(null, $skus))
        : array_map('intval', $pdo->query("SELECT oi.id FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.store_id = 'default'
            AND oi.backordered_qty > 0 AND o.stock_restored = 0 AND o.status IN ('pending', 'paid', 'processing') ORDER BY o.created_at, o.id, oi.id")->fetchAll(PDO::FETCH_COLUMN));
    $r73oIndexed = static fn(string $where): int => Db::tableExists('order_item_waiting_skus') ? (int)$pdo->query("SELECT COUNT(*) FROM order_item_waiting_skus WHERE {$where}")->fetchColumn() : -1;

    $r73oOthers = [$r73oOrder('R73O-OTHER', 1), $r73oOrder('R73O-OTHER', 2), $r73oOrder('R73O-OTHER', 1)];
    $r73oWait = $r73oOrder('R73O-WAIT', 2);
    $r73oKit = $r73oOrder('R73O-KIT', 1);
    $r73oOtherLines = array_map(static fn(int $id): int => (int)$r73oLine($id)['id'], $r73oOthers);
    assert_equals([[(int)$r73oLine($r73oWait)['id']], [(int)$r73oLine($r73oKit)['id']], [], $r73oOtherLines, 1],
        [$r73oRead(['R73O-WAIT']), $r73oRead(['R73O-COMP-A']), $r73oRead(['R73O-COMP-B', 'R73O-NONE']), $r73oRead(['R73O-OTHER']), (int)$r73oLine($r73oKit)['backordered_qty']],
        'R73 medium 6: a stock increase reads only the lines waiting for its SKUs; the kit waits for component A only (B is on hand) (was: every waiting line of the store)');

    Warehouse::adjustStock($r73oMain, 'R73O-WAIT', 2, 'receipt', 'test', 'r73o-receipt-wait');
    Warehouse::adjustStock($r73oMain, 'R73O-COMP-A', 1, 'receipt', 'test', 'r73o-receipt-a');
    assert_equals([0, 0, [], [], 3],
        [(int)$r73oLine($r73oWait)['backordered_qty'], (int)$r73oLine($r73oKit)['backordered_qty'], $r73oRead(['R73O-WAIT']), $r73oRead(['R73O-COMP-A']),
         $r73oIndexed("sku = 'R73O-OTHER'")],
        'R73 medium 6: a receipt allocates the waiting line and the kit; allocated lines leave the SKU index');

    OrderWorkflow::transition($r73oOthers[0], 'cancelled', 'R73 ops: cancel a preorder');
    assert_equals([0, array_slice($r73oOtherLines, 1), 0],
        [(int)$r73oLine($r73oOthers[0])['backordered_qty'], $r73oRead(['R73O-OTHER']),
         $r73oIndexed("order_id = {$r73oOthers[0]}")],
        'R73 medium 6: a cancelled order\'s line waits for nothing (backordered_qty 0, out of the index) (was: read on every stock increase, forever)');

    // A waiting line written around Orders::insertItems() (an import): the worker's sweep indexes it.
    $pdo->prepare("UPDATE order_items SET backordered_qty = 1, attrs = ? WHERE id = ?")
        ->execute([json_encode(['_inventory_allocations' => [['warehouse_id' => null, 'qty' => 1, 'status' => 'backorder']]]), (int)$r73oLine($r73oWait)['id']]);
    $r73oBefore = $r73oRead(['R73O-WAIT']);
    BackorderAllocation::sweep();
    assert_equals([[], [(int)$r73oLine($r73oWait)['id']]], [$r73oBefore, $r73oRead(['R73O-WAIT'])],
        'R73 medium 6: a waiting line the index misses is indexed by the worker\'s sweep');

    // The migration indexes the waiting lines of open orders and clears the lines of orders whose stock was released.
    $pdo->prepare('UPDATE order_items SET backordered_qty = 2 WHERE order_id = ?')->execute([$r73oOthers[0]]);
    $pdo->prepare('DELETE FROM order_item_waiting_skus WHERE order_id = ?')->execute([$r73oOthers[1]]);
    $r73oMigration = require $r73oRoot . '/migrations/20261204090000_order_item_waiting_skus.php';
    $r73oMigration->up($pdo, !$r73oMysql);
    $r73oMigration->up($pdo, !$r73oMysql);
    assert_equals([0, array_slice($r73oOtherLines, 1)], [(int)$r73oLine($r73oOthers[0])['backordered_qty'], $r73oRead(['R73O-OTHER'])],
        'R73 medium 6: the migration (twice) indexes the open waiting lines once and clears the cancelled order\'s');
} catch (Throwable $e) {
    $r73oFail('waiting lines', $e);
}

// 3. R73 low 25: one run asks about every open parcel not checked since it began (an older one: once a day), page by page.
$r73oAsked = [];
$r73oAdapter = new class($r73oAsked) implements ShippingAdapter {
    public function __construct(private array &$asked) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array {
        $this->asked[] = $awb;
        return ['awb' => $awb, 'status' => 'in_transit', 'status_code' => 4, 'status_text' => 'Status 4', 'returning' => false, 'events' => []];
    }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$r73oOpen = $pdo->query("SELECT id, status FROM shipping_labels WHERE carrier IN ('packeta', 'packeta_home') AND status IN ('created', 'in_transit', 'out_for_delivery', 'ready_for_pickup', 'failed')")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($r73oOpen !== []) $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE id IN (" . implode(',', array_map('intval', array_keys($r73oOpen))) . ')');
try {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R73 Parcel', 'r73-parcel@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R73-PARCEL-' . bin2hex(random_bytes(3))]);
    $r73oParcelOrder = (int)$pdo->lastInsertId();
    $r73oLabel = $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, created_at, updated_at) VALUES (?, 'default', 'packeta', ?, 'in_transit', '', ?, ?)");
    $r73oHour = gmdate('Y-m-d H:i:s', time() - 3600);
    $pdo->beginTransaction();
    for ($i = 1; $i <= 2 * PacketaTracking::BATCH + 50; $i++) $r73oLabel->execute([$r73oParcelOrder, sprintf('Z73R%07d', $i), $r73oHour, $r73oHour]);
    $r73oLabel->execute([$r73oParcelOrder, 'Z73OLDDUE', '2000-01-01 00:00:00', gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
    $r73oLabel->execute([$r73oParcelOrder, 'Z73OLDFRESH', '2000-01-01 00:00:00', $r73oHour]);
    $pdo->commit();
    $r73oRun = ['deadline' => null, 'failures' => 0, 'stopped' => false];
    $r73oDueAt = time();
    // What one tracking run asks about in a store (before R73: one page, PacketaTracking::handleJob()).
    $r73oStoreRun = static fn(array &$run, int $dueAt): array => method_exists(PacketaTracking::class, 'pollDue')
        ? PacketaTracking::pollDue($r73oAdapter, $run, $dueAt) : PacketaTracking::pollStore($r73oAdapter, PacketaTracking::BATCH, $run);
    $r73oFirst = $r73oStoreRun($r73oRun, $r73oDueAt);
    $r73oFirstAsked = $r73oAsked;
    $r73oAsked = [];
    $r73oAgain = $r73oStoreRun($r73oRun, $r73oDueAt);
    $r73oRecent = count(array_filter($r73oFirstAsked, static fn(string $awb): bool => str_starts_with($awb, 'Z73R')));
    assert_equals([2 * PacketaTracking::BATCH + 50, true, false, 2 * PacketaTracking::BATCH + 51, 0],
        [$r73oRecent, in_array('Z73OLDDUE', $r73oFirstAsked, true), in_array('Z73OLDFRESH', $r73oFirstAsked, true), $r73oFirst['polled'], $r73oAgain['polled']],
        'R73 low 25: one run asks about all 250 recent open parcels and the old one unchecked for a day, each once (was: 100 per store and run)');
    $r73oSpent = ['deadline' => microtime(true) - 1, 'failures' => 0, 'stopped' => false];
    $pdo->exec("UPDATE shipping_labels SET updated_at = '2000-01-01 00:00:00' WHERE awb LIKE 'Z73R%'");
    $r73oStopped = $r73oStoreRun($r73oSpent, time());
    assert_equals([0, true], [$r73oStopped['polled'], $r73oStopped['stopped']], 'R73 low 25: a run whose time budget is spent stops');
    assert_true((bool)preg_match("/stopped'\] && \\\$run\['failures'\] < self::FAILURE_LIMIT\) JobQueue::push\(self::JOB, \['due_at' => \\\$dueAt\]/", (string)file_get_contents($r73oRoot . '/src/PacketaTracking.php')),
        'R73 low 25: a run stopped by its time budget (not by Packeta failing) goes on in a follow-up job with the same start');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $r73oFail('Packeta', $e);
} finally {
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb LIKE 'Z73%'");
    foreach ($r73oOpen as $r73oId => $r73oStatus) $pdo->prepare('UPDATE shipping_labels SET status = ? WHERE id = ?')->execute([$r73oStatus, (int)$r73oId]);
}

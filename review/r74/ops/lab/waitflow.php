<?php
// php waitflow.php <tree>: every path that creates/changes/releases waiting lines (manual order = checkout's Orders::create,
// bundle, partial receipt, admin edit, cancel, refund, expiry, receipt) and after each step compares
// order_item_waiting_skus with what the lines wait for (BackorderAllocation::waitingSkus of open lines).
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$tag = 'R74W' . substr(bin2hex(random_bytes(2)), 0, 3);
$cat = (int)$db->query('SELECT MIN(id) FROM categories')->fetchColumn();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
$ins = $db->prepare("INSERT INTO products (store_id, category_id, sku, slug, product_type, name, price, stock, status, inventory_policy, preorder_at, weight_g)
    VALUES ('default', ?, ?, ?, ?, ?, 1000, 0, 'active', ?, ?, 100)");
$ids = [];
foreach ([['BO', 'simple', 'backorder', null], ['PRE', 'simple', 'preorder', '2031-01-01 00:00:00'], ['A', 'simple', 'backorder', null],
    ['B', 'simple', 'backorder', null], ['KIT', 'bundle', 'backorder', null]] as [$s, $type, $policy, $pre]) {
    $sku = "$tag-$s";
    $ins->execute([$cat, $sku, strtolower($sku), $type, "$sku goods", $policy, $pre]);
    $ids[$s] = (int)$db->lastInsertId();
}
$db->prepare('INSERT INTO bundle_components (bundle_product_id, component_product_id, quantity, sort_order) VALUES (?, ?, 1, 1), (?, ?, 1, 2)')
    ->execute([$ids['KIT'], $ids['A'], $ids['KIT'], $ids['B']]);
Warehouse::setStock($wh, "$tag-BO", 1, 'count', 'test', "$tag-o1");
Warehouse::setStock($wh, "$tag-B", 1, 'count', 'test', "$tag-o2");

$check = static function (string $step) use ($db, $tag): void {
    $expected = [];
    $stmt = $db->query("SELECT oi.id, oi.order_id, oi.sku, oi.attrs, oi.backordered_qty, o.status, o.stock_restored FROM order_items oi JOIN orders o ON o.id = oi.order_id
        WHERE oi.sku LIKE '{$tag}%' AND oi.backordered_qty > 0 AND o.stock_restored = 0");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) foreach (BackorderAllocation::waitingSkus($r) as $sku) $expected[] = "{$r['id']}:{$sku}";
    $actual = array_map(static fn(array $r): string => "{$r['order_item_id']}:{$r['sku']}",
        $db->query("SELECT w.order_item_id, w.sku FROM order_item_waiting_skus w JOIN order_items oi ON oi.id = w.order_item_id WHERE oi.sku LIKE '{$tag}%'")->fetchAll(PDO::FETCH_ASSOC));
    $orphans = (int)$db->query('SELECT COUNT(*) FROM order_item_waiting_skus w LEFT JOIN order_items oi ON oi.id = w.order_item_id WHERE oi.id IS NULL')->fetchColumn();
    sort($expected); sort($actual);
    $lines = $db->query("SELECT oi.order_id, oi.sku, oi.quantity q, oi.backordered_qty b, o.status FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.sku LIKE '{$tag}%' ORDER BY oi.id")->fetchAll(PDO::FETCH_ASSOC);
    printf("%-34s %s index=%s orphans=%d | %s\n", $step, $expected === $actual ? 'OK   ' : 'DRIFT', json_encode($actual), $orphans,
        implode(' ', array_map(static fn(array $l): string => "#{$l['order_id']}:" . substr($l['sku'], strlen($tag) + 1) . "x{$l['q']}/b{$l['b']}/{$l['status']}", $lines)));
    if ($expected !== $actual) echo "   expected ", json_encode($expected), "\n";
};
$buyer = ['name' => 'R74 Buyer', 'email' => 'r74-wait@example.test', 'phone' => '+421900000000', 'country' => 'SK', 'street' => 'Main 1',
    'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'locale' => 'sk'];
$order = static function (string $text) use ($buyer): int {
    $parsed = ManualOrder::parseLines($text);
    if ($parsed['errors']) throw new RuntimeException('lines: ' . json_encode($parsed['errors']));
    $r = ManualOrder::create($parsed['lines'], $buyer, false);
    if (!$r['ok']) throw new RuntimeException('create: ' . $r['error'] . ' ' . ($r['detail'] ?? ''));
    return (int)$r['order_id'];
};
$m1 = $order("$tag-BO 3");
$check('1 manual order BO x3 (1 on hand)');
$m2 = $order("$tag-KIT 2");
$check('2 kit x2 (A 0, B 1 on hand)');
$m3 = $order("$tag-PRE 1");
$check('3 preorder x1');
Warehouse::adjustStock($wh, "$tag-A", 1, 'receipt', 'test', "$tag-ra1");
$check('4 receipt A +1 (kit partly)');
$e = ManualOrder::editItems($m1, ManualOrder::parseLines("$tag-BO 1\n$tag-PRE 2")['lines']);
$check('5 edit m1 -> BO x1, PRE x2 ' . ($e['ok'] ? '' : $e['error']));
OrderWorkflow::transition($m3, 'cancelled', 'r74');
$check('6 cancel m3');
$m4 = $order("$tag-BO 2");
PaymentService::updatePaymentStatus($m4, 'paid');
OrderWorkflow::transition($m4, 'paid', 'r74');
$check('7 m4 BO x2 paid');
OrderWorkflow::transition($m4, 'cancelled', 'r74');
$check('8 m4 paid -> cancelled');
$m5 = $order("$tag-KIT 1");
$check('9 kit x1 again');
OrderWorkflow::transition($m5, 'cancelled', 'r74');
$check('10 cancel kit m5');
Warehouse::adjustStock($wh, "$tag-BO", 5, 'receipt', 'test', "$tag-rbo");
$check('11 receipt BO +5');
Warehouse::adjustStock($wh, "$tag-A", 3, 'receipt', 'test', "$tag-ra2");
Warehouse::adjustStock($wh, "$tag-B", 3, 'receipt', 'test', "$tag-rb2");
$check('12 receipts A+3 B+3');
$m6 = $order("$tag-PRE 1");
$db->prepare("UPDATE orders SET created_at = '2020-01-01 00:00:00' WHERE id = ?")->execute([$m6]);
$n = Orders::expirePending(60, 100, null, ['cod' => 60]);
$check("13 expirePending ($n)");
$e = ManualOrder::editItems($m2, ManualOrder::parseLines("$tag-KIT 1\n$tag-PRE 1")['lines']);
$check('14 edit m2 ' . ($e['ok'] ? '' : $e['error']));
echo "orders m1..m6: $m1 $m2 $m3 $m4 $m5 $m6\n";

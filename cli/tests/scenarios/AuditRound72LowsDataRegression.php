<?php

// R72 (review round 31, low 13): a "gift" cart promotion did nothing (nothing put the gift on the order) and, exclusive by
// default, switched the shop's other cart discounts off. It is no longer offered and a stored one is skipped.
// R72 low 14: SQLite/MySQL differences. On SQLite LOWER() folds only ASCII (orders and customers starting with Č/Š/Ž were
// not found) and '=' is case-sensitive (an order number typed in lower case was not found by the order status, complaint and
// withdrawal forms). On MySQL GROUP_CONCAT(c.name, ', ') put the separator into every value, an e-mail over 191 characters
// failed the registration with an internal error, and a feed touching 8000+ SKUs pushed a stock-alert job over the 64 KB
// TEXT of the database queue (lost). Part 2 runs on a fresh SQLite database and, with TEST_MYSQL_DSN, on MySQL/MariaDB.
echo "\n--- R72 lows (data): gift promotion, SQLite/MySQL differences ---\n";

// 1. Gift promotion (low 13).
$r72dStore = StoreContext::current()->id();
$r72dTag = 'r72d' . bin2hex(random_bytes(3));
$r72dDb = Db::get();
$r72dDb->prepare("INSERT INTO products (store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
    VALUES (?, ?, ?, ?, ?, 'simple', 1000, 'eur', 'active', 5, 'deny')")->execute([$r72dStore, (int)$r72dDb->query('SELECT MIN(id) FROM categories')->fetchColumn(),
    "{$r72dTag} gift", "{$r72dTag}-gift", strtoupper("{$r72dTag}-GIFT")]);
$r72dProduct = (int)$r72dDb->lastInsertId();
$r72dPromo = $r72dDb->prepare("INSERT INTO promotions (store_id, code, name, scope, priority, stacking, conditions, actions) VALUES (?, ?, ?, 'cart', ?, ?, '{}', ?)");
$r72dPromo->execute([$r72dStore, "{$r72dTag}-gift", "{$r72dTag} gift", -1000, 'exclusive', json_encode(['type' => 'gift', 'product_id' => $r72dProduct, 'qty' => 1])]);
$r72dPromo->execute([$r72dStore, "{$r72dTag}-off", "{$r72dTag} off", -999, 'stack', json_encode(['type' => 'discount_fixed', 'amount' => 300])]);
try {
    $r72dActions = Promotions::cartActions([['product_id' => $r72dProduct, 'variant_id' => null, 'qty' => 2, 'price' => 1000]], 2000, null, gmdate('Y-m-d H:i:s'));
    $r72dOff = array_values(array_filter($r72dActions, static fn(array $a): bool => $a['code'] === "{$r72dTag}-off"))[0]['discount'] ?? null;
    assert_equals([false, 300], [in_array('gift', array_column($r72dActions, 'action'), true), $r72dOff],
        'R72 low 13: a stored gift rule is skipped and does not switch the other cart discounts off (was: the exclusive gift ended the list)');
    $r72dSaved = PricingAdmin::savePromotion(0, ['name' => "{$r72dTag} new gift", 'code' => "{$r72dTag}-NEWGIFT", 'scope' => 'cart', 'active' => '1',
        'action_type' => 'gift', 'action_sku' => strtoupper("{$r72dTag}-GIFT"), 'action_qty' => '1']);
    assert_true(empty($r72dSaved['ok']) && !in_array('gift', PricingAdmin::ACTION_TYPES, true),
        'R72 low 13: the admin no longer offers or saves a gift promotion (' . json_encode($r72dSaved) . ')');
} finally {
    $r72dDb->prepare('DELETE FROM promotions WHERE store_id = ? AND code LIKE ?')->execute([$r72dStore, "{$r72dTag}-%"]);
}

// 2. Low 14 on each database: search, order number, registration, attribute list, stock-alert jobs.
$r72dRoot = test_fixture_path('r72d-data');
@mkdir($r72dRoot, 0700, true);
file_put_contents($r72dRoot . '/child.php', <<<'PHP'
<?php
[, $root, $driver, $target, $dir] = $argv;
require $root . '/src/autoload.php';
// Db::init() on a plain new PDO('sqlite:…') registers unicode_lower without any notice (was: PHP 8.5's deprecation of
// PDO::sqliteCreateFunction() became an ErrorException under a strict handler and broke every such connection).
set_error_handler(static function (int $no, string $message): never { throw new ErrorException($message, 0, $no); });
$db = $driver === 'mysql'
    ? new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false])
    : new PDO('sqlite:' . $target);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
if ($driver === 'mysql') {
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'"); // as Db::get()
    $db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
    $db->exec("USE `{$target}`");
}
$out = [];
$try = static function (callable $fn): mixed {
    try { return $fn(); } catch (Throwable $e) { return get_class($e) . ': ' . substr($e->getMessage(), 0, 200); }
};
try {
    Db::init($db, $driver);
    (new Migrator($db, $root . '/migrations', $dir . '/migrate-' . $driver . '.lock'))->apply();
    Bootstrap::initStoreContext('/', '', 'default');
    $number = 'ORD-20261203-R72D01';
    $db->prepare("INSERT INTO orders (order_number, customer_name, customer_email, shipping_addr, subtotal, total, currency, status, payment_status,
            payment_method, payment_id, store_id, locale, created_at)
        VALUES (?, 'Šimon Čierny', 'r72d@example.test', '{}', 3000, 3000, 'eur', 'delivered', 'paid', 'bank_transfer', '', 'default', 'sk', " . Db::now() . ')')
        ->execute([$number]);
    $out['search'] = $try(static function () use ($db, $number): array {
        $found = [];
        foreach (['šimon', 'ČIERNY', 'Šim'] as $q) {
            $filters = OrderExport::filters(['q' => $q, 'period' => 'all']);
            $stmt = $db->prepare("SELECT order_number FROM orders o WHERE {$filters['where']}");
            $stmt->execute($filters['params']);
            $found[] = in_array($number, $stmt->fetchAll(PDO::FETCH_COLUMN), true);
        }
        return $found;
    });
    $out['order_number'] = $try(static fn(): array => [Withdrawal::findOrder(strtolower($number), 'r72d@example.test')['order_number'] ?? null,
        Withdrawal::findOrder($number, 'R72D@example.test')['order_number'] ?? null]);
    $out['customer_list'] = $try(static function (): array {
        $registered = Customers::register('r72d.c@example.test', 'r72d-Password-1', 'Šimon Čierny');
        return [$registered[0], array_column(Customers::adminList('šimon'), 'email')];
    });
    $long = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.example.test';
    $out['long_email'] = $try(static fn(): array => [strlen($long), Customers::register($long, 'r72d-Password-1', 'R72D long')]);
    $out['attributes'] = $try(static function () use ($db): string {
        $category = $db->prepare("INSERT INTO categories (store_id, slug, name, parent_id, path, depth) VALUES ('default', ?, ?, NULL, ?, 0)");
        $ids = [];
        foreach (['T-shirts', 'Clothing'] as $name) {
            $category->execute(['r72d-' . strtolower($name), $name, 'r72d-' . strtolower($name)]);
            $ids[] = (int)$db->lastInsertId();
        }
        $db->exec("INSERT INTO attribute_definitions (name, slug, type) VALUES ('R72D Size', 'r72d-size', 'enum')");
        $attribute = (int)$db->lastInsertId();
        foreach ($ids as $id) $db->prepare('INSERT INTO category_attributes (category_id, attribute_id) VALUES (?, ?)')->execute([$id, $attribute]);
        foreach (CatalogScope::attributesWithCategories() as $row) if ((int)$row['id'] === $attribute) return (string)$row['category_names'];
        return 'attribute not listed';
    });
    $out['stock_alerts'] = $try(static function () use ($db): array {
        JobQueue::useBackend(new DatabaseQueue($db));
        StockAlerts::setConfigForTesting(['stock_alerts' => ['low' => 5, 'critical' => 2]]);
        $skus = array_map(static fn(int $i): string => sprintf('R72D-FEED-%06d', $i), range(1, 9000));
        foreach ($skus as $sku) StockAlerts::touch($sku);
        StockAlerts::flush();
        [$got, $largest, $jobs] = [[], 0, 0];
        foreach ($db->query("SELECT payload FROM queue_jobs WHERE type = 'stock_alert'")->fetchAll(PDO::FETCH_COLUMN) as $payload) {
            $jobs++;
            $largest = max($largest, strlen((string)$payload));
            array_push($got, ...json_decode((string)$payload, true)['skus']);
        }
        sort($got);
        return ['jobs_over_one' => $jobs > 1, 'under_40kb' => $largest < 40000, 'none_lost' => $got === $skus];
    });
} finally {
    if ($driver === 'mysql') $db->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo 'R72DRESULT' . json_encode($out) . "\n";
PHP);
$r72dDrivers = ['sqlite' => $r72dRoot . '/data.sqlite'];
if (getenv('TEST_MYSQL_DSN')) $r72dDrivers['mysql'] = 'bbe_r72d_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
else print "  [SKIP] R72 low 14 on native MySQL/MariaDB (set TEST_MYSQL_DSN)\n";
foreach ($r72dDrivers as $r72dDriver => $r72dTarget) {
    $r72dOut = [];
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $r72dRoot . '/child.php', dirname(TEST_CLI_DIR), $r72dDriver, $r72dTarget, $r72dRoot])) . ' 2>&1', $r72dOut);
    $r72dRaw = implode("\n", $r72dOut);
    $r72dAt = strrpos($r72dRaw, 'R72DRESULT');
    $r72dResult = $r72dAt === false ? ['child' => substr($r72dRaw, 0, 600)] : json_decode(substr($r72dRaw, $r72dAt + 10), true);
    $r72dNumber = 'ORD-20261203-R72D01';
    assert_equals([true, true, true], $r72dResult['search'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: the order list finds \"Šimon Čierny\" by \"šimon\", \"ČIERNY\" and \"Šim\" (was on SQLite: none, LOWER() folds only ASCII)");
    assert_equals([$r72dNumber, $r72dNumber], $r72dResult['order_number'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: the order status, complaint and withdrawal forms find the order by its number in lower case (was on SQLite: not found)");
    assert_equals([true, ['r72d.c@example.test']], $r72dResult['customer_list'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: the customer list finds \"Šimon Čierny\" by \"šimon\" (was on SQLite: not found)");
    assert_equals([205, [false, null, 'invalid_email']], $r72dResult['long_email'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: an e-mail longer than 191 characters is refused as invalid (was: accepted on SQLite, internal_error on MySQL)");
    assert_equals('Clothing, T-shirts', $r72dResult['attributes'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: the attribute list shows its categories as \"Clothing, T-shirts\" (was on MySQL: \"Clothing, ,T-shirts, ,\")");
    assert_equals(['jobs_over_one' => true, 'under_40kb' => true, 'none_lost' => true], $r72dResult['stock_alerts'] ?? $r72dResult,
        "R72 low 14 {$r72dDriver}: 9000 touched SKUs go to several database-queue stock-alert jobs under 40 KB each, none lost (was on MySQL: the 171 KB job was refused, all lost)");
}

<?php

// R71 (review round 30, medium 12): an API v1 status change racing an admin edit of the order's lines left the stock
// reservations wrong. The API read the order before it waited for the order row lock; MySQL's REPEATABLE READ kept that
// snapshot, so the cancellation released the lines the edit had already replaced and the new lines stayed reserved.
// Deterministic: a third connection holds the new line's stock row, so the edit waits inside its transaction (order
// locked) while the API request starts; it is let go 1 s later, while the request waits for the order.
echo "\n--- R71 API status vs order edit: the cancellation releases the edited lines (MySQL) ---\n";
if (!getenv('TEST_MYSQL_DSN')) {
    print "  [SKIP] R71 medium 12 API status vs edit on native MySQL/MariaDB (set TEST_MYSQL_DSN)\n";
    return;
}
$r71rRoot = test_fixture_path('api-edit-race-r71');
mkdir($r71rRoot, 0700, true);
file_put_contents($r71rRoot . '/child.php', <<<'PHP'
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
$boot = static function (PDO $db, string $target, string $root): void {
    $db->exec("USE `{$target}`");
    $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'");
    $db->exec('SET SESSION innodb_lock_wait_timeout = 20');
    Db::init($db, 'mysql');
    JobQueue::setDir(__DIR__ . '/jobs');
    Bootstrap::initStoreContext('/', '', 'default');
    I18n::setLocale('en');
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
};
if ($mode === 'hold') {
    // Holds the new line's stock row until 1 s after the API request started (it reads at once, then waits), at most 15 s.
    // (information_schema.innodb_trx would show the waits, but lists other sessions only with the PROCESS privilege.)
    $db->exec("USE `{$target}`");
    $db->beginTransaction();
    $db->query("SELECT id FROM warehouse_stock WHERE sku = 'R71R-A' FOR UPDATE")->fetchAll();
    touch($argv[4]);
    for ($i = 0; $i < 600 && !is_file($argv[5]); $i++) usleep(25000);
    $started = is_file($argv[5]);
    usleep(1000000);
    $db->commit();
    echo json_encode($started);
    exit(0);
}
if ($mode === 'edit') {
    $boot($db, $target, $root);
    try {
        $edit = ManualOrder::editItems((int)$argv[4], ManualOrder::parseLines('R71R-A 1')['lines']);
        echo json_encode(!empty($edit['ok']) ? 'ok' : (string)($edit['error'] ?? 'refused'));
    } catch (Throwable $e) {
        echo json_encode(get_class($e) . ': ' . substr($e->getMessage(), 0, 200));
    }
    exit(0);
}
$db->exec("DROP DATABASE IF EXISTS `{$target}`");
$db->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
$db->exec("USE `{$target}`");
$out = [];
$processes = [];
$run = static function (array $args) use (&$processes, $target, $root): int {
    $processes[] = [proc_open(array_merge([PHP_BINARY, __FILE__], [$args[0], $target, $root], array_slice($args, 1)),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
    fclose($pipes[0]);
    return count($processes) - 1;
};
$result = static function (int $i) use (&$processes): mixed {
    [$process, $pipes] = $processes[$i];
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return json_decode($stdout, true) ?? substr($stdout . $stderr, -400);
};
try {
    (new Migrator($db, $root . '/migrations', __DIR__ . '/migrate.lock'))->apply();
    $boot($db, $target, $root);
    $warehouse = (int)(Warehouse::defaultWarehouse()['id'] ?? 0);
    $db->exec("INSERT INTO categories (slug, name, store_id) VALUES ('r71r', 'R71R', 'default')");
    $category = (int)$db->lastInsertId();
    foreach (['R71R-A', 'R71R-X'] as $sku) {
        $db->prepare("INSERT INTO products (sku, slug, name, category_id, product_type, price, currency, stock, status, inventory_policy, store_id) VALUES (?, ?, ?, {$category}, 'simple', 1000, 'eur', 100, 'active', 'deny', 'default')")
            ->execute([$sku, strtolower($sku), $sku]);
        Warehouse::setStock($warehouse, $sku, 100, 'count', 'test', 'r71r-' . $sku);
    }
    $db->exec("INSERT INTO shipping_methods (code, carrier, name, service_type, supports_cod, supports_pickup, free_above, sort_order) VALUES ('r71rship', 'gls', 'R71R parcel', 'parcel', 0, 0, NULL, 1)");
    $db->exec("INSERT INTO shipping_rates (carrier, country, zone_code, method_code, weight_from_g, weight_to_g, price, cod_surcharge, sort_order) VALUES ('gls', '', 'domestic', 'r71rship', 0, 999999, 400, 0, 1)");
    $db->exec("INSERT INTO payment_methods (code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, free_above, requires_online, active, sort_order)
        VALUES ('r71rpay', 'manual', 'R71R transfer', '', 'offline', 0, 0, 0, 0, NULL, 0, 1, 1)");
    $db->exec("INSERT INTO payment_method_countries (method_code, country) VALUES ('r71rpay', 'SK')");
    $placed = ManualOrder::create(ManualOrder::parseLines('R71R-X 1')['lines'], ['name' => 'R71R Buyer', 'email' => 'r71r@example.test',
        'phone' => '+421900000071', 'country' => 'SK', 'street' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'r71rship',
        'payment_method' => 'r71rpay', 'locale' => 'sk'], false);
    $orderId = (int)($placed['order_id'] ?? 0);
    if ($orderId <= 0) throw new RuntimeException('order not placed: ' . json_encode($placed));
    $client = ApiAuth::authenticate('Bearer ' . ApiAuth::issueClient('r71r', 'default', ['orders:write', 'orders:read'])['token']);

    [$ready, $apiStarted] = [__DIR__ . '/hold-ready', __DIR__ . '/api-started'];
    @unlink($ready);
    @unlink($apiStarted);
    $hold = $run(['hold', $ready, $apiStarted]);
    for ($i = 0; $i < 200 && !is_file($ready); $i++) usleep(25000);
    // The admin edits the order from X to A: it locks the order, then waits for A's stock row.
    $edit = $run(['edit', (string)$orderId]);
    $probe = $connect();
    $probe->exec("USE `{$target}`");
    $probe->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $out['edit_holds_order'] = false;
    for ($i = 0; $i < 40 && !$out['edit_holds_order']; $i++) {
        $probe->beginTransaction();
        try {
            $probe->query("SELECT id FROM orders WHERE id = {$orderId} FOR UPDATE")->fetchAll();
            usleep(50000);
        } catch (PDOException $e) {
            $out['edit_holds_order'] = (int)($e->errorInfo[1] ?? 0) === 1205;
        }
        $probe->rollBack();
    }
    // Meanwhile an API client cancels the order; the hold lets the edit go 1 s later.
    touch($apiStarted);
    $api = ApiV1::dispatch('POST', "/orders/{$orderId}/status", [], ['status' => 'cancelled'], ['Idempotency-Key' => 'r71r-cancel-' . $orderId], $client);
    $out['held_until_api'] = $result($hold);
    $out['edit'] = $result($edit);
    $out['api'] = $api['status'] . ' ' . ($api['body']['error']['code'] ?? ($api['body']['data']['status'] ?? ''));
    $out['status'] = (string)$db->query("SELECT status FROM orders WHERE id = {$orderId}")->fetchColumn();
    $out['items'] = $db->query("SELECT sku FROM order_items WHERE order_id = {$orderId} ORDER BY sku")->fetchAll(PDO::FETCH_COLUMN);
    $out['reserved'] = array_map('intval', $db->query("SELECT sku, reserved FROM warehouse_stock WHERE sku LIKE 'R71R-%' ORDER BY sku")->fetchAll(PDO::FETCH_KEY_PAIR));
} finally {
    $db->exec("DROP DATABASE IF EXISTS `{$target}`");
}
echo json_encode($out, JSON_THROW_ON_ERROR);
PHP);
$r71rTarget = 'bbe_r71r_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
$r71rProcess = proc_open([PHP_BINARY, $r71rRoot . '/child.php', 'main', $r71rTarget, dirname(TEST_CLI_DIR)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $r71rPipes);
fclose($r71rPipes[0]);
$r71rStdout = (string)stream_get_contents($r71rPipes[1]);
$r71rStderr = (string)stream_get_contents($r71rPipes[2]);
fclose($r71rPipes[1]);
fclose($r71rPipes[2]);
$r71rExit = proc_close($r71rProcess);
$r71rOut = json_decode($r71rStdout, true);
if ($r71rExit !== 0 || !is_array($r71rOut)) {
    assert_true(false, "R71 medium 12: child shop ran (exit {$r71rExit}: " . substr($r71rStdout . $r71rStderr, -1500) . ')');
} else {
    assert_equals(['edit_holds_order' => true, 'held_until_api' => true, 'edit' => 'ok', 'api' => '200 cancelled', 'status' => 'cancelled', 'items' => ['R71R-A'],
        'reserved' => ['R71R-A' => 0, 'R71R-X' => 0]], $r71rOut,
        'R71 medium 12: an API cancel waiting for an admin edit (X → A) releases A, the edited line; nothing stays reserved (was: it released the pre-edit line X: 409, or under load X released twice and A held)');
}
foreach (glob($r71rRoot . '/jobs/*/*') ?: [] as $r71rFile) @unlink($r71rFile);
foreach (glob($r71rRoot . '/jobs/*', GLOB_ONLYDIR) ?: [] as $r71rDir) @rmdir($r71rDir);
@rmdir($r71rRoot . '/jobs');
foreach (glob($r71rRoot . '/*') ?: [] as $r71rFile) @unlink($r71rFile);
@rmdir($r71rRoot);

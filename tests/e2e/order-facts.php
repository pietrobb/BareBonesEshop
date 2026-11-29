<?php
// Read-only order facts for browser tests (no state change, unlike assert-checkout.php).
// Usage: php tests/e2e/order-facts.php ORD-… [store]   |   php tests/e2e/order-facts.php --email=x@example.test
require_once __DIR__ . '/../../cli/cli-only.php';
require_once __DIR__ . '/../../src/autoload.php';

$config = require dirname(__DIR__, 2) . '/config.php';
$driver = (string)($config['db_driver'] ?? '');
$safe = $driver === 'sqlite'
    ? str_contains(strtolower(str_replace('\\', '/', (string)($config['db_sqlite_path'] ?? ''))), 'barebones-e2e')
    : preg_match('/^[A-Za-z0-9_]+_e2e_test$/', (string)($config['db_name'] ?? '')) === 1;
if (!$safe) {
    throw new RuntimeException('Refusing to inspect a database that is not explicitly disposable E2E storage');
}

// Orders are store-scoped: an order of another store (multistore-checkout.spec.js) names its store.
Bootstrap::initStoreContext('/', '127.0.0.1', isset($argv[2]) ? (string)$argv[2] : null);
$arg = trim((string)($argv[1] ?? ''));
if (str_starts_with($arg, '--email=')) {
    $stmt = Db::get()->prepare('SELECT COUNT(*) FROM orders WHERE customer_email = :email');
    $stmt->execute([':email' => substr($arg, 8)]);
    echo json_encode(['count' => (int)$stmt->fetchColumn()], JSON_THROW_ON_ERROR);
    exit;
}
// R64: the recorded incidents of one code (client-errors.spec.js), newest first.
if (str_starts_with($arg, '--incidents=')) {
    $stmt = Db::get()->prepare('SELECT context_json FROM operational_incidents WHERE code = :code ORDER BY occurred_at DESC LIMIT 500');
    $stmt->execute([':code' => substr($arg, 12)]);
    echo json_encode(array_map(static fn(string $row): array => json_decode($row, true) ?: [], $stmt->fetchAll(PDO::FETCH_COLUMN)), JSON_THROW_ON_ERROR);
    exit;
}
if (!preg_match('/^ORD-[A-Z0-9-]+$/', $arg)) {
    throw new InvalidArgumentException('A valid order number or --email= is required');
}
$order = Orders::byNumber($arg);
if (!$order) throw new RuntimeException('Order not found');
echo json_encode([
    'order_id' => (int)$order['id'],
    'total' => (int)$order['total'],
    'net_total' => (int)($order['net_total'] ?? 0),
    'vat_scenario' => (string)($order['vat_scenario'] ?? ''),
    'status' => (string)$order['status'],
    'payment_status' => (string)($order['payment_status'] ?? ''),
    'store_id' => (string)$order['store_id'],
    'currency' => (string)$order['currency'],
    'shipping_addr' => json_decode((string)($order['shipping_addr'] ?? ''), true),
    'billing_addr' => json_decode((string)($order['billing_addr'] ?? ''), true),
], JSON_THROW_ON_ERROR);

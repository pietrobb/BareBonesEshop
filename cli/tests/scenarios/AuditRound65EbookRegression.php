<?php

// Round 65 (review round 25, high 1): an e-book paid after the goods left (cash on delivery collected by the carrier,
// an invoice paid after shipping) was never delivered: digital_fulfill was queued only by the order's move to 'paid',
// which a shipped order cannot make. Payment settled on a fulfilled order now queues the delivery, once.
echo "\n--- Audit round 65: e-book delivered when the money comes after shipping (COD, invoice), no duplicates ---\n";

Bootstrap::initStoreContext('/', '', 'default');
JobQueue::setDir(test_fixture_path('r65e-jobs'));
$pdo = Db::get();
$r65eProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$r65eSku = 'R65E-EBOOK-' . getmypid();
$r65eOrder = static function (string $tag, string $status, string $serviceType) use ($pdo, $r65eProduct, $r65eSku): int {
    $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount,
            total, currency, status, payment_status, payment_method, payment_method_snapshot, shipping_method, store_id, created_at)
        VALUES (?, 'R65E', 'r65e@example.test', '', '{\"country\":\"SK\"}', 1500, 0, 0, 0, 1500, 'eur', ?, 'pending', ?, ?, 'standard', 'default', " . Db::now() . ")")
        ->execute(['R65E-' . $tag . '-' . getmypid(), $status, $serviceType, json_encode(['code' => $serviceType, 'provider' => 'manual', 'service_type' => $serviceType])]);
    $orderId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'R65E e-book', 1, 1500, 1500)")
        ->execute([$orderId, $r65eProduct, $r65eSku]);
    return $orderId;
};
// JobQueue::pull() does not take jobs off the queue: each case counts in its own empty queue directory.
$r65eFresh = static fn(string $tag) => JobQueue::setDir(test_fixture_path('r65e-jobs-' . $tag . '-' . getmypid()));
$r65eJobs = static fn(int $orderId): int => count(array_filter(JobQueue::pull(1000), static fn(array $job): bool => ($job['type'] ?? '') === 'digital_fulfill'
    && (int)($job['payload']['order_id'] ?? 0) === $orderId));
$r65eEntitlements = static fn(int $orderId): int => (int)$pdo->query("SELECT COUNT(*) FROM digital_entitlements WHERE order_id = {$orderId} AND status = 'active'")->fetchColumn();

try {
    $pdo->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path) VALUES (?, 'default', 'r65e/book.pdf')")->execute([$r65eSku]);

    // 1. Cash on delivery: shipped unpaid, then delivered — the carrier collected the money, so the e-book is delivered.
    $r65eCod = $r65eOrder('cod', 'shipped', 'cod');
    $r65eFresh('cod');
    OrderWorkflow::transition($r65eCod, 'delivered', 'carrier delivered');
    $r65eCodState = $pdo->query("SELECT status, payment_status FROM orders WHERE id = {$r65eCod}")->fetch(PDO::FETCH_NUM);
    assert_equals(['delivered', 'paid'], $r65eCodState, 'R65 e-book: a delivered cash-on-delivery order is paid');
    assert_equals(1, $r65eJobs($r65eCod), 'R65 e-book: collected cash on delivery queues the e-book delivery (was: none, no download ever)');
    assert_equals(1, count(DigitalDelivery::grant($r65eCod)), 'R65 e-book: the delivery grants the COD order\'s download');
    assert_equals(1, $r65eEntitlements($r65eCod), 'R65 e-book: the COD order has an active entitlement');

    // 2. Purchase on invoice: shipped, then the invoice is paid ("Paid" in the admin) — the e-book is delivered.
    $r65eInvoice = $r65eOrder('invoice', 'shipped', 'invoice');
    $r65eFresh('invoice');
    PaymentService::recordAdminPayment(Orders::byId($r65eInvoice), 'paid', 0, 'invoice paid', 'r65e-admin');
    assert_equals('paid', (string)$pdo->query("SELECT payment_status FROM orders WHERE id = {$r65eInvoice}")->fetchColumn(), 'R65 e-book: the invoice payment is recorded');
    assert_equals(1, $r65eJobs($r65eInvoice), 'R65 e-book: an invoice paid after shipping queues the e-book delivery');
    assert_equals(1, count(DigitalDelivery::grant($r65eInvoice)), 'R65 e-book: the delivery grants the invoice order\'s download');

    // 3. Bank transfer paid before shipping: one delivery job from 'paid', none more when it ships and is delivered.
    $r65eTransfer = $r65eOrder('transfer', 'pending', 'bank_transfer');
    $r65eFresh('transfer');
    PaymentService::recordAdminPayment(Orders::byId($r65eTransfer), 'paid', 0, 'VS 6501', 'r65e-admin');
    assert_equals(1, $r65eJobs($r65eTransfer), 'R65 e-book: a transfer paid before shipping queues one delivery');
    $pdo->exec("UPDATE orders SET status = 'shipped' WHERE id = {$r65eTransfer}");
    $r65eFresh('transfer-delivered');
    OrderWorkflow::transition($r65eTransfer, 'delivered', 'carrier delivered');
    assert_equals(0, $r65eJobs($r65eTransfer), 'R65 e-book: delivering a prepaid order queues no second e-book delivery');

    // 4. An unpaid shipped COD order is not delivered the e-book by a status change that collects nothing.
    $r65eRefused = $r65eOrder('refused', 'shipped', 'cod');
    $r65eFresh('refused');
    OrderWorkflow::transition($r65eRefused, 'returned', 'refused');
    assert_equals(0, $r65eJobs($r65eRefused), 'R65 e-book: a refused (returned) COD parcel queues no e-book delivery');

    // 5. "Deliver e-book" by hand: only on a paid order with a download, queued as the delivery job, audited.
    $r65eFresh('manual');
    assert_equals([false, 'refused'], [DigitalDelivery::manualDeliveryAllowed(Orders::byId($r65eRefused)), DigitalDelivery::queueManualDelivery(Orders::byId($r65eRefused), 'r65e-admin')],
        'R65 e-book: an unpaid order offers no manual e-book delivery');
    // Ordered before the withdrawal period (R66: within it, without consent, the delivery is held, not queued).
    $pdo->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60 * 86400), $r65eInvoice]);
    assert_equals('queued', DigitalDelivery::queueManualDelivery(Orders::byId($r65eInvoice), 'r65e-admin'), 'R65 e-book: a paid order\'s e-book can be delivered by hand');
    assert_equals(1, $r65eJobs($r65eInvoice), 'R65 e-book: the manual delivery queues the e-book delivery job');
    $r65eAudit = $pdo->query("SELECT note FROM audit_log WHERE entity = 'digital_delivery' AND entity_id = {$r65eInvoice} ORDER BY id DESC LIMIT 1")->fetchColumn();
    I18n::setLocale('sk');
    assert_equals('Doručenie e-knihy ručne spustil r65e-admin', AuditLogLabels::note('digital_delivery', $r65eInvoice, (string)$r65eAudit),
        'R65 e-book: the manual delivery is in the audit log, in the admin\'s language');
    $r65eAdmin = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Request.php')
        . (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/OrderDigital.php')
        . (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php');
    assert_true(str_contains($r65eAdmin, "'order:digital_deliver' => handleOrderDigitalDeliver()") && str_contains($r65eAdmin, "require_once __DIR__ . '/OrderDigital.php';")
        && (bool)preg_match('/function handleOrderDigitalDeliver\(\).*?Security::adminRequire\(\'orders\.edit\'\).*?DigitalDelivery::queueManualDelivery/s', $r65eAdmin),
        'R65 e-book: the admin "Deliver e-book" action requires orders.edit and goes through queueManualDelivery');
} catch (Throwable $e) {
    assert_true(false, 'R65 e-book (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

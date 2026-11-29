<?php

// R64: post-deploy test orders on the live database. A synthetic order (SyntheticCheckout) must never leave the shop —
// no domain event or webhook, no mail, merchant notice, invoice, download or ERP job, not in the ERP API or the CSV
// export — and must be deleted safely afterwards: only synthetic, closed orders that took no money and became no
// business, never a real order or one of its rows.
echo "\n--- Audit round 64: synthetic orders on the live database ---\n";

$r64sDb = Db::get();
$r64sAgo = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', time() - $seconds);
$r64sDb->exec("INSERT INTO categories (store_id, name, slug, path) VALUES ('default', 'R64S', 'r64s', 'r64s')");
$r64sDb->prepare("INSERT INTO products (store_id, category_id, sku, name, slug, price, stock, status) VALUES ('default', ?, 'R64S-SKU', 'R64S Lamp', 'r64s-lamp', 500, 5, 'active')")->execute([(int)$r64sDb->lastInsertId()]);
$r64sProduct = (int)$r64sDb->lastInsertId();
$r64sOrder = static function (string $number, int $synthetic, string $status, string $payment, int $age) use ($r64sDb, $r64sAgo, $r64sProduct): int {
    $r64sDb->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, created_at, is_synthetic)
        VALUES (?, ?, ?, 'Checkout Smoke', 'checkout-smoke@example.test', 'card', 500, 500, 'eur', 'default', ?, ?)")->execute([$number, $status, $payment, $r64sAgo($age), $synthetic]);
    $id = (int)$r64sDb->lastInsertId();
    $r64sDb->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, 'R64S-SKU', 'R64S Lamp', 1, 500, 500)")->execute([$id, $r64sProduct]);
    $r64sDb->prepare("INSERT INTO checkout_sessions (order_id, provider, session_id, status) VALUES (?, 'stripe', ?, 'expired')")->execute([$id, 'cs_r64s_' . $id]);
    $r64sDb->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, idempotency_key, store_id) VALUES (?, 'stripe', 'initiated', 500, ?, 'default')")->execute([$id, 'r64s-init-' . $id]);
    return $id;
};
$r64sReal = $r64sOrder('R64S-REAL', 0, 'cancelled', 'cancelled', 3 * 86400);
$r64sClosed = $r64sOrder('R64S-CLOSED', 1, 'cancelled', 'cancelled', 7200);
$r64sPending = $r64sOrder('R64S-PENDING', 1, 'pending', 'pending', 7200);
// Its reservation was never booked in a warehouse here (CheckoutPaymentRedirectRegression covers the stock of a real close).
$r64sDb->exec("UPDATE orders SET stock_restored = 1 WHERE id = {$r64sPending}");
$r64sTookMoney = $r64sOrder('R64S-MONEY', 1, 'cancelled', 'cancelled', 7200);
$r64sDb->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, idempotency_key, store_id) VALUES (?, 'stripe', 'paid', 500, 'r64s-paid', 'default')")->execute([$r64sTookMoney]);
$r64sPaid = $r64sOrder('R64S-PAID', 1, 'cancelled', 'paid', 7200);
$r64sShipped = $r64sOrder('R64S-SHIPPED', 1, 'cancelled', 'cancelled', 7200);
$r64sDb->prepare("INSERT INTO shipments (order_id, idempotency_key, store_id) VALUES (?, 'r64s-shipment', 'default')")->execute([$r64sShipped]);
$r64sFresh = $r64sOrder('R64S-FRESH', 1, 'cancelled', 'cancelled', 60);
$r64sRealRows = static fn(): string => json_encode([
    $r64sDb->query("SELECT * FROM orders WHERE id = {$r64sReal}")->fetch(PDO::FETCH_ASSOC),
    $r64sDb->query("SELECT COUNT(*) FROM order_items WHERE order_id = {$r64sReal}")->fetchColumn(),
    $r64sDb->query("SELECT COUNT(*) FROM checkout_sessions WHERE order_id = {$r64sReal}")->fetchColumn(),
    $r64sDb->query("SELECT COUNT(*) FROM payment_transactions WHERE order_id = {$r64sReal}")->fetchColumn(),
    (int)$r64sDb->query('SELECT COUNT(*) FROM orders WHERE is_synthetic = 0')->fetchColumn(),
]);
$r64sRealBefore = $r64sRealRows();
$r64sExists = static fn(int $id): bool => $r64sDb->query("SELECT COUNT(*) FROM orders WHERE id = {$id}")->fetchColumn() > 0;

// No event leaves the shop for a synthetic order, whichever code path records one.
$r64sEvents = static fn(int $id): int => (int)$r64sDb->query("SELECT COUNT(*) FROM event_outbox WHERE aggregate_type = 'order' AND aggregate_id = " . $r64sDb->quote((string)$id))->fetchColumn();
$r64sDb->beginTransaction();
Outbox::record(DomainEvents::PAYMENT_STATUS_CHANGED, 'order', $r64sClosed, ['order_id' => $r64sClosed, 'payment_status' => 'paid']);
Outbox::record(DomainEvents::PAYMENT_STATUS_CHANGED, 'order', $r64sReal, ['order_id' => $r64sReal, 'payment_status' => 'paid']);
assert_equals(0, $r64sEvents($r64sClosed), 'R64 synthetic: a synthetic order records no outbox event (no webhook, ERP or stock event)');
assert_equals(1, $r64sEvents($r64sReal), 'R64 synthetic: a real order still records its event');
$r64sDb->rollBack();

// The worker drops every job that would reach a customer, the merchant or an integration.
foreach (['email_send', 'merchant_notify', 'invoice_issue', 'digital_fulfill', 'erp_order_push', 'erp_order_update', 'payment_link_send', 'closure_credit_note'] as $r64sType) {
    assert_true(SyntheticCheckout::holdsJob($r64sType, ['order_id' => $r64sClosed, 'template' => 'order_paid']), "R64 synthetic: the worker drops {$r64sType} of a synthetic order");
    assert_true(!SyntheticCheckout::holdsJob($r64sType, ['order_id' => $r64sReal, 'template' => 'order_paid']), "R64 synthetic: {$r64sType} of a real order runs");
}
assert_true(!SyntheticCheckout::holdsJob('payment_cancel', ['order_id' => $r64sClosed]), 'R64 synthetic: a job that only cleans up the order (payment_cancel) still runs');
assert_true(str_contains((string)file_get_contents(TEST_CLI_DIR . '/worker.php'), 'SyntheticCheckout::holdsJob($type, $payload)'), 'R64 synthetic: cli/worker.php asks before running a job');

// Not in the ERP API (list, detail, status change) and not in the CSV export.
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
$r64sIssued = ApiAuth::issueClient('R64 ERP', 'default', ['orders:read', 'orders:write']);
$r64sClient = ApiAuth::authenticate('Bearer ' . $r64sIssued['token']);
$r64sCall = static function (string $method, string $path, array $query = [], array $body = [], string $key = '') use ($r64sClient): array {
    try {
        return ApiV1::dispatch($method, '/api/v1' . $path, $query, $body, $key === '' ? [] : ['Idempotency-Key' => $key], $r64sClient);
    } catch (Throwable $e) {
        return ApiV1::errorResponse($e);
    }
};
$r64sListed = [];
$r64sCursor = '';
do {
    $r64sPage = $r64sCall('GET', '/orders', ['limit' => 100] + ($r64sCursor === '' ? [] : ['cursor' => $r64sCursor]))['body'] ?? [];
    foreach ($r64sPage['data'] ?? [] as $r64sListedOrder) $r64sListed[] = (int)$r64sListedOrder['id'];
    $r64sCursor = (string)($r64sPage['meta']['next_cursor'] ?? '');
} while ($r64sCursor !== '');
assert_true(in_array($r64sReal, $r64sListed, true), 'R64 synthetic: the ERP API lists the real order');
assert_true(!array_intersect([$r64sClosed, $r64sPending, $r64sPaid, $r64sFresh], $r64sListed), 'R64 synthetic: the ERP API lists no synthetic order');
assert_equals(200, $r64sCall('GET', "/orders/{$r64sReal}")['status'], 'R64 synthetic: the ERP API finds the real order');
assert_equals(404, $r64sCall('GET', "/orders/{$r64sClosed}")['status'], 'R64 synthetic: the ERP API does not find a synthetic order');
assert_equals(404, $r64sCall('GET', "/orders/{$r64sClosed}/shipments")['status'], 'R64 synthetic: nor its shipments');
assert_equals(404, $r64sCall('POST', "/orders/{$r64sPending}/status", [], ['status' => 'processing'], 'r64s-status-0001')['status'], 'R64 synthetic: nor can it change its status');
$r64sCsv = fopen('php://memory', 'w+');
OrderExport::writeCsv($r64sCsv, []);
rewind($r64sCsv);
$r64sCsvText = (string)stream_get_contents($r64sCsv);
assert_true(str_contains($r64sCsvText, 'R64S-REAL') && !str_contains($r64sCsvText, 'R64S-CLOSED') && !str_contains($r64sCsvText, 'R64S-PENDING'), 'R64 synthetic: the CSV export has the real order and no synthetic one');

// A dry run reports and changes nothing.
$r64sOurs = static fn(array $numbers): array => array_values(array_filter($numbers, static fn(string $n): bool => str_starts_with($n, 'R64S-')));
$r64sDry = SyntheticCheckout::purge(3600, true);
assert_equals(['R64S-CLOSED', 'R64S-PENDING'], $r64sOurs($r64sDry['deleted']), 'R64 synthetic: a dry run names the closed and the stale pending order');
assert_equals(['R64S-PENDING'], $r64sOurs($r64sDry['closed']), 'R64 synthetic: a dry run says the pending one would be closed first');
assert_equals(['R64S-MONEY' => 'a payment transaction took money', 'R64S-PAID' => 'payment paid', 'R64S-SHIPPED' => 'has shipments'],
    array_intersect_key($r64sDry['kept'], array_flip(['R64S-MONEY', 'R64S-PAID', 'R64S-SHIPPED'])), 'R64 synthetic: a dry run names why the others are kept');
assert_true($r64sExists($r64sClosed) && $r64sExists($r64sPending) && $r64sDb->query("SELECT status FROM orders WHERE id = {$r64sPending}")->fetchColumn() === 'pending',
    'R64 synthetic: a dry run deletes and closes nothing');

// The purge deletes only the safe synthetic orders, with their own rows, and keeps an audit entry.
$r64sPurge = SyntheticCheckout::purge(3600, false);
assert_equals(['R64S-CLOSED', 'R64S-PENDING'], $r64sOurs($r64sPurge['deleted']), 'R64 synthetic: the closed and the stale pending synthetic order are deleted');
assert_true(!$r64sExists($r64sClosed) && !$r64sExists($r64sPending), 'R64 synthetic: they are gone');
foreach (['order_items', 'checkout_sessions', 'payment_transactions'] as $r64sTable) {
    assert_equals(0, (int)$r64sDb->query("SELECT COUNT(*) FROM {$r64sTable} WHERE order_id IN ({$r64sClosed}, {$r64sPending})")->fetchColumn(), "R64 synthetic: their {$r64sTable} rows are gone");
}
assert_equals(2, (int)$r64sDb->query("SELECT COUNT(*) FROM audit_log WHERE entity = 'order_status' AND entity_id IN ({$r64sClosed}, {$r64sPending}) AND note = 'Synthetic smoke order deleted'")->fetchColumn(),
    'R64 synthetic: each deletion is in the audit log');
assert_equals(1, (int)$r64sDb->query("SELECT COUNT(*) FROM audit_log WHERE entity = 'order_status' AND entity_id = {$r64sPending} AND note = 'Synthetic smoke checkout closed'")->fetchColumn(),
    'R64 synthetic: the stale pending order was closed before it was deleted');
foreach (['R64S-MONEY' => $r64sTookMoney, 'R64S-PAID' => $r64sPaid, 'R64S-SHIPPED' => $r64sShipped, 'R64S-FRESH' => $r64sFresh] as $r64sNumber => $r64sId) {
    assert_true($r64sExists($r64sId), "R64 synthetic: {$r64sNumber} is kept");
}
assert_true(!isset($r64sPurge['kept']['R64S-FRESH']), 'R64 synthetic: a synthetic order younger than the limit is not even considered');
assert_equals($r64sRealBefore, $r64sRealRows(), 'R64 synthetic: the real orders and their rows are untouched');
assert_equals(I18n::t('admin.audit.note.smoke_deleted'), AuditLogLabels::note('order_status', $r64sPending, 'Synthetic smoke order deleted'), 'R64 synthetic: the admin audit log names the deletion in words');
assert_true(I18n::t('admin.audit.note.smoke_deleted') !== 'admin.audit.note.smoke_deleted', 'R64 synthetic: the deletion note is translated');

// The daily cleanup deletes synthetic orders after a day by itself.
$r64sOld = $r64sOrder('R64S-OLD', 1, 'cancelled', 'cancelled', 2 * 86400);
$r64sDb->prepare('UPDATE orders SET created_at = ? WHERE id = ?')->execute([$r64sAgo(2 * 86400), $r64sFresh]);
$r64sDayOld = $r64sOrder('R64S-HOURS', 1, 'cancelled', 'cancelled', 7200);
$r64sCleanup = RetentionCleanup::run();
assert_true($r64sCleanup['synthetic_orders'] >= 2 && !$r64sExists($r64sOld) && !$r64sExists($r64sFresh), 'R64 synthetic: the daily cleanup deletes a day-old synthetic order');
assert_true($r64sExists($r64sDayOld), 'R64 synthetic: the daily cleanup leaves one of today');
assert_equals($r64sRealBefore, $r64sRealRows(), 'R64 synthetic: the cleanup leaves the real orders untouched');

// The command: dry run by default, --delete deletes, exit 1 while an order is kept.
$r64sCli = static function (array $args): array {
    $proc = proc_open([PHP_BINARY, TEST_CLI_DIR . '/synthetic-orders.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $output];
};
[$r64sCode, $r64sOut] = $r64sCli(['--older-than=abc']);
assert_equals(2, $r64sCode, "R64 synthetic: the command refuses a bad --older-than\n{$r64sOut}");
// The rest runs only when the child process sees this suite's database (it reads the deployment config).
[$r64sCode, $r64sOut] = $r64sCli(['--older-than=60']);
if (str_contains($r64sOut, 'R64S-')) {
    assert_true(str_contains($r64sOut, 'would delete R64S-HOURS') && str_contains($r64sOut, 'kept R64S-MONEY: a payment transaction took money') && $r64sCode === 1,
        "R64 synthetic: the command lists without deleting and names the kept orders\n{$r64sOut}");
    assert_true($r64sExists($r64sDayOld), 'R64 synthetic: the default run deletes nothing');
}

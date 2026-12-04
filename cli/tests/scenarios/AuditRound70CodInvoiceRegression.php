<?php

// R70 (review round 29, low): a cash-on-delivery parcel refused and returned unpaid gets its cancellation credit note
// (R15 high 4), but the admin order page still showed its invoice as "Issued" ("Vystavená"), as if it were due. The
// invoice itself stays issued (a document is cancelled by its credit note, and the VAT/OSS reports count both), so the
// page names an invoice that its credit notes cover in full "Credited" and one covered in part "Partly credited".
echo "\n--- R70: a refused unpaid COD order's invoice shows as credited ---\n";

Bootstrap::initStoreContext('/', '', 'default');
VatService::reset();
JobQueue::setDir(test_fixture_path('r70ci-jobs'));
$r70ciOrders = [];
$r70ciProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
$r70ciOrder = static function (string $tag, string $status, string $method) use ($pdo, $r70ciProduct, &$r70ciOrders): int {
    $ctx = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
    $line = static fn(string $sku, int $price): array => ['product_id' => 1, 'variant_id' => null, 'sku' => $sku, 'price' => $price, 'qty' => 1,
        'total' => $price, 'available' => true, 'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur',
        'price_formatted' => '', 'total_formatted' => ''];
    $items = Cart::applyVat(['items' => [$line('R70CI-A', 2400), $line('R70CI-B', 1200)], 'subtotal' => 3600, 'currency' => 'eur'], $ctx)['items'];
    $snapshot = VatService::buildSnapshot($items, $ctx, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
    $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount,
            total, currency, status, payment_status, payment_method, payment_id, payment_method_snapshot, shipping_method, vat_scenario, financial_snapshot, store_id, created_at)
        VALUES (?, 'R70CI', 'r70ci@example.test', '', '{\"country\":\"SK\"}', 3600, 0, 0, 0, ?, 'eur', ?, 'pending', ?, '', ?, 'pickup', 'domestic', ?, 'default', " . Db::now() . ")")
        ->execute(['R70CI-' . $tag . '-' . bin2hex(random_bytes(3)), (int)$snapshot['totals']['gross'], $status, $method,
            json_encode(['code' => $method, 'provider' => 'manual', 'service_type' => $method, 'label' => $method]), json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $orderId = $r70ciOrders[] = (int)$pdo->lastInsertId();
    foreach ([['R70CI-A', 'R70CI one', 2400], ['R70CI-B', 'R70CI two', 1200]] as [$sku, $name, $price]) {
        $pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, ?, 1, ?, ?)')
            ->execute([$orderId, $r70ciProduct, $sku, $name, $price, $price]);
    }
    return $orderId;
};
if (!function_exists('pageOrder')) {
    if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Orders.php';
}
$r70ciPage = static function (int $orderId): string {
    $_GET = ['id' => (string)$orderId];
    ob_start();
    try { pageOrder(); } finally { $html = (string)ob_get_clean(); $_GET = []; }
    return $html;
};
// The status badge of the order's invoice (type invoice), as rendered.
$r70ciBadge = static function (string $html, string $number): string {
    $row = preg_match('~<tr>\s*<td>' . preg_quote($number, '~') . '</td>.*?</tr>~s', $html, $m) ? $m[0] : '';
    return preg_match('~<span class="badge badge-([a-z_]+)">([^<]*)</span>\s*</td>\s*<td>\s*<a class="btn btn-sm" href="admin\.php\?p=invoice_pdf~', $row, $b) ? $b[1] . '|' . $b[2] : '';
};

try {
    $r70ciCod = $r70ciOrder('cod', 'shipped', 'cod');
    $r70ciInvoice = InvoiceService::issue($r70ciCod);
    $r70ciIssued = $r70ciBadge($r70ciPage($r70ciCod), (string)$r70ciInvoice['number']);
    assert_equals('issued|' . I18n::t('admin.invoice.status.issued'), $r70ciIssued, 'R70 COD invoice: an invoice nothing credits shows as issued');

    OrderWorkflow::transition($r70ciCod, 'returned', 'R70CI refused at the door');
    InvoiceService::creditClosure($r70ciCod);
    assert_equals(1, (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE order_id = {$r70ciCod} AND type = 'credit_note'")->fetchColumn(),
        'R70 COD invoice: the refused unpaid COD order got its cancellation credit note');
    assert_equals(InvoiceService::STATUS_ISSUED, (string)InvoiceService::byId((int)$r70ciInvoice['id'])['status'],
        'R70 COD invoice: the invoice document itself stays issued (its credit note cancels it in the VAT and OSS reports)');
    assert_equals('credited|' . I18n::t('admin.invoice.status.credited'), $r70ciBadge($r70ciPage($r70ciCod), (string)$r70ciInvoice['number']),
        'R70 COD invoice: the admin order page shows the refused COD invoice as credited (was: "Issued", as if still due)');
    assert_true(I18n::t('admin.invoice.status.credited') !== 'admin.invoice.status.credited' && I18n::t('admin.invoice.status.credited') !== I18n::t('admin.invoice.status.issued'),
        'R70 COD invoice: the credited status has its own label');

    // A partial credit (one returned line refunded) is named as such, not as fully credited.
    $r70ciPart = $r70ciOrder('part', 'delivered', 'cod');
    $pdo->exec("UPDATE orders SET payment_status = 'paid' WHERE id = {$r70ciPart}");
    $r70ciPartInvoice = InvoiceService::issue($r70ciPart);
    InvoiceService::creditRefund($r70ciPart, 1000, 'r70ci-part');
    assert_equals('partly_credited|' . I18n::t('admin.invoice.status.partly_credited'), $r70ciBadge($r70ciPage($r70ciPart), (string)$r70ciPartInvoice['number']),
        'R70 COD invoice: an invoice credited in part shows as partly credited');
    // R73 (R71 #18 remainder): the customer's account says so too (was: only the admin's order page).
    $r73aDocuments = (new ReflectionMethod(AccountViewModel::class, 'documents'))->invoke(null, [$r70ciCod, $r70ciPart]);
    $r73aLabel = static fn(int $orderId, string $number): ?string => array_column($r73aDocuments[$orderId] ?? [], 'status_label', 'number')[$number] ?? null;
    assert_equals([I18n::t('account.invoice_credited'), I18n::t('account.invoice_partly_credited')],
        [$r73aLabel($r70ciCod, (string)$r70ciInvoice['number']), $r73aLabel($r70ciPart, (string)$r70ciPartInvoice['number'])],
        'R73 (R71 #18): the account lists the credited invoice as credited and the one credited in part as partly credited');
    assert_true(I18n::t('account.invoice_credited') !== 'account.invoice_credited' && I18n::t('account.invoice_partly_credited') !== 'account.invoice_partly_credited',
        'R73 (R71 #18): both account labels exist');
} catch (Throwable $e) {
    assert_true(false, 'R70 COD invoice (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    foreach ($r70ciOrders as $r70ciCleanup) {
        foreach (['invoice_sellers' => 'invoice_id IN (SELECT id FROM invoices WHERE order_id = ?)', 'invoices' => 'order_id = ?',
            'order_items' => 'order_id = ?', 'orders' => 'id = ?'] as $r70ciTable => $r70ciWhere) {
            try { $pdo->prepare("DELETE FROM {$r70ciTable} WHERE {$r70ciWhere}")->execute([$r70ciCleanup]); } catch (Throwable $e) {}
        }
    }
}

<?php

// R72 (review round 31), low 15 (goal #740): admin UX and translations. The "Issue invoice" button stayed after the
// invoice was issued; an admin-issued invoice was mailed at once, ahead of the queued order confirmation; the dashboard
// check of another store's shipping prices was English; address types and roles were raw codes and the store
// permissions free text without a word; a new admin's TOTP came without a QR code; a compare-at price the storefront
// hides (Omnibus) gave the admin no hint; the sample import made products with broken images and slug-named categories.
echo "\n--- R72 low 15: admin UX and translations ---\n";

Bootstrap::initStoreContext('/', '', 'default');
VatService::reset();
JobQueue::setDir(test_fixture_path('r72a-jobs'));
$r72aRoot = dirname(TEST_CLI_DIR);
if (!function_exists('adminFieldErrors')) require_once $r72aRoot . '/src/Entrypoints/Admin/Shared.php';
foreach (['Orders' => 'pageOrder', 'Catalog' => 'pageProduct', 'AdminUsers' => 'pageAdminUsers', 'Customers' => 'pageCustomerDetail', 'B2b' => 'b2bCustomerCard'] as $r72aFile => $r72aFn) {
    if (!function_exists($r72aFn)) require_once $r72aRoot . "/src/Entrypoints/Admin/{$r72aFile}.php";
}
$r72aLocale = I18n::locale();
$r72aSession = $_SESSION ?? [];
$r72aOrders = [];
$r72aCustomer = 0;
$r72aCsv = '';
$r72aRender = static function (callable $page, array $get): string {
    $_GET = $get;
    ob_start();
    try { $page(); } finally { $html = (string)ob_get_clean(); $_GET = []; }
    return $html;
};

try {
    I18n::setLocale('sk');
    $_SESSION = ['admin_role' => 'owner', 'admin_identity_id' => 1, 'csrf_token' => 'r72a-token'];

    // 1. The invoice button: shown while the paid order has no invoice, gone once it has one.
    $r72aProduct = (int)$pdo->query('SELECT id FROM products ORDER BY id LIMIT 1')->fetchColumn();
    $ctx = ['seller_country' => 'SK', 'customer_country' => 'SK', 'tax_provider' => 'vat'];
    $line = ['product_id' => 1, 'variant_id' => null, 'sku' => 'R72A-A', 'price' => 2400, 'qty' => 1, 'total' => 2400, 'available' => true,
        'currency_mismatch' => false, 'product_type' => 'simple', 'vat_class' => 'standard', 'currency' => 'eur', 'price_formatted' => '', 'total_formatted' => ''];
    $items = Cart::applyVat(['items' => [$line], 'subtotal' => 2400, 'currency' => 'eur'], $ctx)['items'];
    $snapshot = VatService::buildSnapshot($items, $ctx, ['currency' => 'eur', 'effective_date' => ShopTime::date('Y-m-d')]);
    $pdo->prepare("INSERT INTO orders (order_number, customer_name, customer_email, customer_phone, shipping_addr, subtotal, shipping_cost, tax_amount, discount_amount,
            total, currency, status, payment_status, payment_method, payment_id, payment_method_snapshot, shipping_method, vat_scenario, financial_snapshot, store_id, created_at)
        VALUES (?, 'R72A', 'r72a@example.test', '', '{\"country\":\"SK\"}', 2400, 0, 0, 0, ?, 'eur', 'delivered', 'paid', 'card', '', ?, 'pickup', 'domestic', ?, 'default', " . Db::now() . ")")
        ->execute(['R72A-' . bin2hex(random_bytes(3)), (int)$snapshot['totals']['gross'],
            json_encode(['code' => 'card', 'provider' => 'manual', 'service_type' => 'card', 'label' => 'card']), json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $r72aOrder = $r72aOrders[] = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, ?, 1, 2400, 2400)')
        ->execute([$r72aOrder, $r72aProduct, 'R72A-A', 'R72A one']);
    $r72aButton = static fn(): bool => str_contains($r72aRender('pageOrder', ['id' => (string)$r72aOrder]), 'action=invoice_issue');
    $r72aBefore = $r72aButton();
    InvoiceService::issue($r72aOrder);
    assert_equals([true, false], [$r72aBefore, $r72aButton()],
        'R72 low 15: the order page offers "Issue invoice" until the invoice is issued, then no more (was: the button stayed)');

    // 2. The invoice job runs after the confirmation queued with it; the admin's issue queues the mail instead of sending it.
    $r72aHandler = (string)file_get_contents($r72aRoot . '/src/Entrypoints/Admin/Orders.php');
    $r72aHandler = substr($r72aHandler, (int)strpos($r72aHandler, 'function handleOrderInvoiceIssue('), 1600);
    $r72aPriority = defined('OrderWorkflow::INVOICE_PRIORITY') ? (int)constant('OrderWorkflow::INVOICE_PRIORITY') : 3;
    assert_true($r72aPriority > 5 && !str_contains($r72aHandler, "MailService::send('invoice_issued'")
        && str_contains($r72aHandler, "JobQueue::push('invoice_issue', ['order_id' => \$orderId], OrderWorkflow::INVOICE_PRIORITY)"),
        'R72 low 15: the invoice mail is queued after the order\'s e-mails (priority ' . $r72aPriority . ' > 5) and the admin\'s issue queues it too (was: priority 3 and a direct send, ahead of the confirmation)');

    // 3. The dashboard check of another store's shipping and payment prices is translated and links to Shipping.
    $r72aStoreName = trim((string)(Bootstrap::stores()['stores']['default']['name'] ?? '')) ?: 'default';
    assert_equals([I18n::format('admin.doctor.stores_provider_prices', ['item' => $r72aStoreName]), 'shipping'],
        [SetupChecklist::title('stores.provider_prices.default'), SetupChecklist::fixPage('stores.provider_prices.default')],
        'R72 low 15: the provider prices check has a translated title naming the store and links to Shipping (was: the English doctor text)');

    // 4. Address types by name.
    $pdo->prepare("INSERT INTO customers (store_id, email, password_hash, name, phone, status) VALUES ('default', ?, 'r72a-hash', 'R72A Customer', '', 'active')")
        ->execute(['r72a-' . bin2hex(random_bytes(3)) . '@example.test']);
    $r72aCustomer = (int)$pdo->lastInsertId();
    $r72aAddress = $pdo->prepare("INSERT INTO customer_addresses (customer_id, type, is_default, name, street, city, zip, country, phone) VALUES (?, ?, 0, 'R72A', 'R72A 1', 'Nitra', '94901', 'SK', '')");
    $r72aAddress->execute([$r72aCustomer, 'shipping']);
    $r72aAddress->execute([$r72aCustomer, 'billing']);
    $r72aPage = $r72aRender('pageCustomerDetail', ['id' => (string)$r72aCustomer]);
    assert_true(str_contains($r72aPage, '<td>' . esc(I18n::t('account.addr_type_shipping'))) && str_contains($r72aPage, '<td>' . esc(I18n::t('account.addr_type_billing')))
        && !preg_match('~<td>(?:shipping|billing)<~', $r72aPage),
        'R72 low 15: the customer\'s addresses name their type (was: "shipping" / "billing")');

    // 5. Roles by name, the permissions field explained, and the TOTP of a new admin as a QR code.
    if (AdminIdentity::available()) {
        $_SESSION['admin_users_enrollment'] = ['username' => 'r72a', 'secret' => 'JBSWY3DPEHPK3PXP',
            'uri' => 'otpauth://totp/BBE:r72a?secret=JBSWY3DPEHPK3PXP&issuer=BBE', 'recovery_codes' => ['r72a-1']];
        $r72aUsers = $r72aRender('pageAdminUsers', []);
        assert_true(str_contains($r72aUsers, '<svg') && str_contains($r72aUsers, '>' . esc(I18n::t('admin.user.role.owner')) . '</option>')
            && !preg_match('~>(?:owner|manager|editor|fulfillment|viewer)</(?:option|td)>~', $r72aUsers)
            && str_contains($r72aUsers, 'aria-describedby="au-permissions-help"') && str_contains($r72aUsers, esc(I18n::t('admin.users.store_permissions_help'))),
            'R72 low 15: admin users show roles by name, explain the store permissions and show the new TOTP as a QR code (was: codes, free text, the secret only)');
    } else {
        assert_true(false, 'R72 low 15: the admin identity tables exist in the test shop');
    }
    foreach (['admin.user.role.owner', 'admin.user.role.viewer', 'admin.users.store_permissions_help', 'admin.doctor.stores_provider_prices',
        'admin.import.missing_images', 'admin.product.compare_hidden', 'admin.product.compare_capped', 'admin.form.admin_product.compare_price.description'] as $r72aKey) {
        foreach (['en', 'sk', 'cs', 'de', 'es', 'hu', 'pl'] as $r72aLang) {
            $r72aText = (string)((require $r72aRoot . "/lang/{$r72aLang}.php")[$r72aKey] ?? '');
            if ($r72aText === '') assert_true(false, "R72 low 15: {$r72aKey} is translated in {$r72aLang}");
        }
    }

    // 6. Import: a missing image file is reported; the sample names its categories and needs no image files.
    $r72aCsv = (string)tempnam(sys_get_temp_dir(), 'r72a-csv-');
    file_put_contents($r72aCsv, "sku,name,category,price,stock,image\nR72A-IMG,R72A image,R72A Kategória,10.00,3,r72a-missing.jpg|https://cdn.example.test/r72a.jpg\nR72A-URL,R72A url,R72A Kategória,10.00,3,https://cdn.example.test/r72a.jpg\n");
    $r72aImport = Import::csv($r72aCsv);
    assert_equals([2, [], ['R72A-IMG']], [$r72aImport['imported'], $r72aImport['errors'], $r72aImport['missing_images'] ?? null],
        'R72 low 15: the import reports the product whose image file the shop does not have; a URL is not checked (was: imported broken without a word)');
    assert_true(str_contains((string)file_get_contents($r72aRoot . '/src/Entrypoints/Admin/Operations.php'), "I18n::t('admin.import.missing_images')"),
        'R72 low 15: the admin import flash names those products');
    $r72aSample = array_map(static fn(string $line): array => str_getcsv($line, ',', '"', '\\'), file($r72aRoot . '/import/test-products.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    $r72aHead = array_shift($r72aSample);
    $r72aImages = $r72aCats = [];
    foreach ($r72aSample as $r72aRow) {
        $r72aRow = array_combine($r72aHead, $r72aRow);
        array_push($r72aImages, ...Import::missingImages((string)$r72aRow['image']));
        foreach (explode('/', (string)$r72aRow['category']) as $r72aPart) if ($r72aPart === Import::slugify($r72aPart)) $r72aCats[] = $r72aPart;
    }
    assert_equals([[], []], [$r72aImages, array_values(array_unique($r72aCats))],
        'R72 low 15: the sample CSV names no image file the shop lacks and gives its categories names, not slugs (was: tshirt-blk-1.jpg..., "oblecenie/tricka")');

    // 7. A compare-at price the storefront hides or lowers is explained on the product page and in the field help.
    $r72aId = (int)$pdo->query("SELECT id FROM products WHERE sku = 'R72A-URL' AND store_id = 'default'")->fetchColumn();
    $pdo->prepare('UPDATE products SET compare_price = 1500 WHERE id = ?')->execute([$r72aId]);
    $pdo->prepare('DELETE FROM product_price_history WHERE product_id = ?')->execute([$r72aId]);
    $r72aHidden = $r72aRender('pageProduct', ['id' => (string)$r72aId]);
    $pdo->prepare('INSERT INTO product_price_history (product_id, price, lowest_prior, changed_at) VALUES (?, 1000, 1200, ?)')->execute([$r72aId, gmdate('Y-m-d H:i:s', time() - 86400)]);
    $r72aCapped = $r72aRender('pageProduct', ['id' => (string)$r72aId]);
    assert_true(str_contains($r72aHidden, 'data-compare-capped>' . esc(I18n::t('admin.product.compare_hidden')))
        && str_contains($r72aCapped, 'data-compare-capped>' . esc(I18n::format('admin.product.compare_capped', ['price' => Money::adminValue(1200, adminProductCurrency(Products::byId($r72aId))) . ' ' . adminProductCurrency(Products::byId($r72aId))]))),
        'R72 low 15: the product page says the storefront hides the compare-at price, or shows it only up to the 30-day low (was: silently not shown)');
    assert_true(str_contains($r72aCapped, '<p class="flash flash-warn" role="status" data-compare-capped>') && !str_contains($r72aCapped, 'flash-err" role="status" data-compare-capped'),
        'R72 low 15: the compare-at notice is a warning, not an error, so a save error stays the only error message on the product page (was: a second .flash-err broke the admin product e2e test)');
    $r72aField = array_values(array_filter(AdminForm::definition('admin-product')['fields'], static fn(array $f): bool => ($f['name'] ?? '') === 'compare_price'))[0] ?? [];
    assert_equals(I18n::t('admin.form.admin_product.compare_price.description'), (string)($r72aField['description'] ?? ''),
        'R72 low 15: the compare-at price field explains the 30-day rule in the admin language');
} catch (Throwable $e) {
    assert_true(false, 'R72 low 15 (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    I18n::setLocale($r72aLocale);
    $_SESSION = $r72aSession;
    if ($r72aCsv !== '') @unlink($r72aCsv);
    foreach ($r72aOrders as $r72aCleanup) {
        foreach (['invoice_sellers' => 'invoice_id IN (SELECT id FROM invoices WHERE order_id = ?)', 'invoices' => 'order_id = ?',
            'order_items' => 'order_id = ?', 'orders' => 'id = ?'] as $r72aTable => $r72aWhere) {
            try { $pdo->prepare("DELETE FROM {$r72aTable} WHERE {$r72aWhere}")->execute([$r72aCleanup]); } catch (Throwable $e) {}
        }
    }
    if ($r72aCustomer > 0) {
        try { $pdo->prepare('DELETE FROM customer_addresses WHERE customer_id = ?')->execute([$r72aCustomer]); } catch (Throwable $e) {}
        try { $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$r72aCustomer]); } catch (Throwable $e) {}
    }
    try {
        foreach ($pdo->query("SELECT id FROM products WHERE sku IN ('R72A-IMG', 'R72A-URL')")->fetchAll(PDO::FETCH_COLUMN) as $r72aPid) {
            $pdo->prepare('DELETE FROM product_price_history WHERE product_id = ?')->execute([$r72aPid]);
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$r72aPid]);
        }
    } catch (Throwable $e) {}
}

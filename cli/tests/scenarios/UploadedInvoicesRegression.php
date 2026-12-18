<?php

// Operator request 2026-12-18: a store that invoices in its own accounting system ("invoicing": "external") issues no
// invoice of its own; the admin uploads the invoice PDF to the order and mails it to the customer.
echo "\n--- Invoices from the merchant's own accounting system: no shop invoice, PDF uploaded and mailed ---\n";
require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
ConsentService::setDefinitionsForTesting([]);
foreach ($GLOBALS as $upiValue) if ($upiValue instanceof PDOStatement) $upiValue->closeCursor();
(require dirname(TEST_CLI_DIR) . '/migrations/20261218090000_order_uploaded_invoices.php')->up($pdo, Db::isSqlite());
Db::forgetSchema();
$upiCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$upiWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
    VALUES (97271, 'default', {$upiCategory}, 'UPI book', 'upi-book', 'UPI-BOOK', 'simple', 1500, 'eur', 'active', 20, 'deny')");
Warehouse::setStock($upiWarehouse, 'UPI-BOOK', 20, 'count', 'test', 'upi-opening');
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
Cart::clear();
Cart::add(97271, null, 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.7.71';
$_SESSION['csrf_token'] = 'upi-checkout';
$_POST = ['csrf_token' => 'upi-checkout', 'name' => 'UPI Buyer', 'email' => 'upi-buyer@example.com', 'country' => 'SK', 'street' => 'Invoice 1',
    'city' => 'Bratislava', 'zip' => '81101', 'pickup_point' => '9101', 'shipping_method' => 'packeta', 'payment_method' => 'bank_transfer'];
$upiOrderId = (int)(apiCheckout()['order_id'] ?? 0);
$_POST = [];
Cart::clear();
assert_true($upiOrderId > 0, 'UPI fixture: a bank-transfer order exists');

$upiAccounts = [];
foreach ([['upi-owner', 'owner'], ['upi-majka', 'fulfillment']] as [$upiName, $upiRole]) {
    $upiAccounts[$upiName] = AdminIdentity::create($upiName, 'UPI-password-' . $upiName, $upiRole, false);
    foreach (array_keys(Bootstrap::stores()['stores'] ?? ['default' => []]) as $upiStore) AdminIdentity::grantStore($upiAccounts[$upiName], (string)$upiStore, ['*']);
}
$upiTokens = [];
foreach (array_keys($upiAccounts) as $upiName) {
    $upiTokens[$upiName] = (string)(AdminIdentity::authenticate($upiName, 'UPI-password-' . $upiName, '', '127.0.7.72', 'UPI ' . $upiName)['token'] ?? '');
}
$upiRoot = test_fixture_path('uploaded-invoices');
mkdir($upiRoot);
mkdir($upiRoot . '/sessions');
file_put_contents($upiRoot . '/admin.php', <<<'PHP'
<?php
[, $root, $dbPath, $dir, $who, $token, $page, $action, $postJson] = $argv;
require $root . '/src/autoload.php';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
Db::init($db, 'sqlite');
JobQueue::setDir($dir . '/jobs');
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
$post = json_decode($postJson, true);
if (!empty($post['__external'])) {
    $stores = Bootstrap::stores();
    foreach (array_keys($stores['stores'] ?? []) as $id) $stores['stores'][$id]['invoicing'] = 'external';
    (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
}
if (!empty($post['__mail'])) MailService::useAdapter(new class implements MailAdapter {
    public function send(array $msg): array { return ['status' => 'sent', 'message' => '', 'raw' => null]; }
    public function adapterId(): string { return 'upi-test'; }
});
unset($post['__external'], $post['__mail']);
if ($page === '__worker') {
    Bootstrap::initStoreContext(null, null, 'default');
    WorkerJobs::handleInvoiceIssue(['order_id' => (int)$post['order_id']], []);
    echo "\nARPRESULT" . json_encode(['code' => 200, 'flash' => null, 'out' => 'worker done']);
    exit;
}
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');
session_save_path($dir . '/sessions');
session_id('upisess' . preg_replace('/[^a-z0-9]/', '', $who));
session_start();
$_SESSION['csrf_token'] = 'upi';
$_SESSION['admin_identity_token'] = $token;
$_SERVER['REQUEST_METHOD'] = $action === '' ? 'GET' : 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.7.73';
$_SERVER['HTTP_USER_AGENT'] = 'UPI ' . $who;
$_GET = ['p' => $page, 'action' => $action] + ($post['__get'] ?? []);
unset($post['__get']);
$_POST = $post + ['csrf_token' => 'upi'];
ob_start();
register_shutdown_function(static function(): void {
    $out = '';
    while (ob_get_level() > 0) $out = ob_get_clean() . $out;
    echo "\nARPRESULT" . json_encode(['code' => http_response_code(), 'flash' => $_SESSION['flash'] ?? null, 'out' => base64_encode($out)]);
});
require $root . '/src/Entrypoints/Admin.php';
PHP);
$upiRun = static function (string $who, string $page, string $action = '', array $post = []) use ($upiRoot, $testDbPath, &$upiTokens): array {
    $process = proc_open([PHP_BINARY, $upiRoot . '/admin.php', dirname(TEST_CLI_DIR), $testDbPath, $upiRoot, $who, $upiTokens[$who], $page, $action, json_encode($post)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $raw = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $at = strrpos($raw, 'ARPRESULT');
    $result = $at === false ? null : json_decode(substr($raw, $at + 9), true);
    if (!is_array($result)) return ['code' => null, 'flash' => null, 'out' => '', 'raw' => substr($raw, 0, 400)];
    if ($page !== '__worker') $result['out'] = (string)base64_decode((string)$result['out']);
    return $result + ['raw' => ''];
};
$upiRead = static function (string $sql, array $args = []) use ($testDbPath) {
    $read = new PDO('sqlite:' . $testDbPath);
    $stmt = $read->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchColumn();
};
$upiLabel = static fn(string $label, array $r): string => $label . ' (code=' . var_export($r['code'], true) . ' flash=' . json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . ($r['raw'] !== '' ? ' raw=' . $r['raw'] : '') . ')';
$upiOrder = static fn(bool $external, string $who = 'upi-owner'): string => (string)$upiRun($who, 'order', '', ['__get' => ['id' => (string)$upiOrderId], '__external' => $external])['out'];
$upiPdf = $upiRoot . '/invoice.pdf';
file_put_contents($upiPdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$upiRows = [];

try {
    $r = $upiRun('upi-owner', 'awaiting_payment', 'confirm', ['id' => (string)$upiOrderId, 'return' => 'order']);
    assert_true($upiRead('SELECT payment_status FROM orders WHERE id = ?', [$upiOrderId]) === 'paid', $upiLabel('UPI fixture: the transfer is booked as paid', $r));

    // 1. The store setting decides: shop invoices by default, the uploaded ones with "external".
    assert_true(!UploadedInvoices::external([]) && !UploadedInvoices::external(['invoicing' => 'auto']) && UploadedInvoices::external(['invoicing' => 'external']),
        'UPI setting: invoices are issued by the shop unless the store says "external"');
    $page = $upiOrder(false);
    assert_true(str_contains($page, 'action=invoice_issue') && !str_contains($page, 'data-uploaded-form'),
        'UPI page: a store invoicing in the shop offers "Issue invoice" and no upload');
    $page = $upiOrder(true);
    assert_true(!str_contains($page, 'action=invoice_issue') && str_contains($page, 'data-uploaded-form') && str_contains($page, 'enctype="multipart/form-data"')
        && str_contains($page, 'data-uploaded-none') && str_contains($page, 'name="send_now" value="1" checked'),
        'UPI page: a store invoicing in its own system offers the PDF upload (sent at once by default), no "Issue invoice"');

    // 2. No shop invoice in "external": neither the admin button nor the worker job.
    $r = $upiRun('upi-owner', 'order', 'invoice_issue', ['__get' => ['id' => (string)$upiOrderId], '__external' => true]);
    assert_true(($r['flash']['type'] ?? '') === 'err' && (int)$upiRead('SELECT COUNT(*) FROM invoices WHERE order_id = ?', [$upiOrderId]) === 0,
        $upiLabel('UPI issue: "Issue invoice" posted anyway is refused, no invoice', $r));
    $r = $upiRun('upi-owner', '__worker', '', ['order_id' => $upiOrderId, '__external' => true]);
    assert_true(($r['out'] ?? '') === 'worker done' && (int)$upiRead('SELECT COUNT(*) FROM invoices WHERE order_id = ?', [$upiOrderId]) === 0,
        $upiLabel('UPI issue: the invoice_issue job issues nothing for such a store', $r));

    // 3. Upload: the number and a PDF are required.
    assert_equals('number', UploadedInvoices::add($upiOrderId, '   ', $upiPdf, 'f.pdf', 'upi-owner')['error'] ?? null, 'UPI upload: an empty number is refused');
    assert_equals('number', UploadedInvoices::add($upiOrderId, str_repeat('9', 65), $upiPdf, 'f.pdf', 'upi-owner')['error'] ?? null, 'UPI upload: a number over 64 characters is refused');
    file_put_contents($upiRoot . '/fake.pdf', '<html>not a pdf</html>');
    assert_equals('type', UploadedInvoices::add($upiOrderId, 'FV-2026-001', $upiRoot . '/fake.pdf', 'fake.pdf', 'upi-owner')['error'] ?? null, 'UPI upload: a file that is not a PDF is refused');
    $added = UploadedInvoices::add($upiOrderId, ' FV 2026/001 ', $upiPdf, 'C:\\fakepath\\Faktura 001.pdf', 'upi-owner');
    $upiRows[] = $upiId = (int)($added['row']['id'] ?? 0);
    $upiFile = $added['ok'] ? UploadedInvoices::file($added['row']) : null;
    assert_true($added['ok'] && $added['row']['number'] === 'FV 2026/001' && $added['row']['original_name'] === 'Faktura 001.pdf' && $upiFile !== null
        && file_get_contents($upiFile) === file_get_contents($upiPdf) && $added['row']['sent_at'] === null,
        'UPI upload: the PDF is stored outside the webroot with its number, not sent yet');
    assert_true(UploadedInvoices::attachmentName('FV 2026/001') === 'FV-2026-001.pdf' && UploadedInvoices::attachmentName('"\\') === 'invoice.pdf', 'UPI upload: the file name is header-safe');

    $page = $upiOrder(true);
    assert_true(str_contains($page, 'data-uploaded-invoice="' . $upiId . '"') && str_contains($page, 'FV 2026/001') && str_contains($page, 'data-uploaded-unsent')
        && str_contains($page, 'p=invoice_upload_pdf&amp;id=' . $upiId),
        'UPI page: the uploaded invoice is listed as not sent, with its PDF');
    $r = $upiRun('upi-majka', 'invoice_upload_pdf', '', ['__get' => ['id' => (string)$upiId]]);
    assert_true(str_starts_with($r['out'], '%PDF-'), $upiLabel('UPI download: the PDF is served to the admin (orders.view)', $r));
    $page = $upiOrder(true, 'upi-majka');
    assert_true(str_contains($page, 'data-uploaded-invoice="' . $upiId . '"') && !str_contains($page, 'data-uploaded-form') && !str_contains($page, 'data-uploaded-send'),
        'UPI page: without orders.edit the invoice is listed but cannot be uploaded or sent');
    $r = $upiRun('upi-majka', 'order', 'invoice_upload_send', ['__get' => ['id' => (string)$upiOrderId], 'uploaded_id' => (string)$upiId, '__external' => true]);
    assert_true($r['code'] === 403 && (int)$upiRead("SELECT COUNT(*) FROM email_log WHERE order_id = ? AND template = 'invoice_uploaded'", [$upiOrderId]) === 0,
        $upiLabel('UPI send: fulfillment cannot mail invoices', $r));

    // 4. Send: the customer gets the PDF attached; marked sent once the mail server took it (not when only logged).
    $r = $upiRun('upi-owner', 'order', 'invoice_upload_send', ['__get' => ['id' => (string)$upiOrderId], 'uploaded_id' => (string)$upiId, '__external' => true]);
    assert_true((int)$upiRead("SELECT COUNT(*) FROM email_log WHERE order_id = ? AND template = 'invoice_uploaded'", [$upiOrderId]) === 1
        && $upiRead('SELECT sent_at FROM order_uploaded_invoices WHERE id = ?', [$upiId]) === null,
        $upiLabel('UPI send: a mail only written to the log does not mark the invoice sent', $r));
    $r = $upiRun('upi-owner', 'order', 'invoice_upload_send', ['__get' => ['id' => (string)$upiOrderId], 'uploaded_id' => (string)$upiId, '__external' => true, '__mail' => true]);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && (string)$upiRead('SELECT sent_at FROM order_uploaded_invoices WHERE id = ?', [$upiId]) !== ''
        && $upiRead('SELECT sent_to FROM order_uploaded_invoices WHERE id = ?', [$upiId]) === 'upi-buyer@example.com',
        $upiLabel('UPI send: sent to the order\'s customer and marked sent', $r));
    $page = $upiOrder(true);
    assert_true(str_contains($page, 'data-uploaded-sent') && str_contains($page, 'upi-buyer@example.com'), 'UPI page: the invoice shows sent, when and to whom');
    $mail = MailService::render(UploadedInvoices::TEMPLATE, 'sk', ['customer_name' => 'Ján', 'order_number' => 'ORD-1', 'invoice_number' => 'FV 2026/001', 'seller_name' => 'Aeon']);
    assert_true(str_contains($mail['subject'], 'FV 2026/001') && str_contains($mail['subject'], 'ORD-1') && str_contains($mail['html'], 'v prílohe')
        && in_array(UploadedInvoices::TEMPLATE, EmailTemplates::templates(), true),
        'UPI mail: the invoice_uploaded template names the invoice and the order');
    $r = $upiRun('upi-owner', 'order', 'invoice_upload_send', ['__get' => ['id' => (string)($upiOrderId + 100000)], 'uploaded_id' => (string)$upiId, '__external' => true]);
    assert_true(($r['flash']['type'] ?? '') === 'err', $upiLabel('UPI send: an invoice of another order is not sent from this one', $r));

    // 5. Remove a wrong upload.
    $r = $upiRun('upi-owner', 'order', 'invoice_upload_delete', ['__get' => ['id' => (string)$upiOrderId], 'uploaded_id' => (string)$upiId, '__external' => true]);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && (int)$upiRead('SELECT COUNT(*) FROM order_uploaded_invoices WHERE id = ?', [$upiId]) === 0 && !is_file((string)$upiFile),
        $upiLabel('UPI delete: the upload and its PDF are removed', $r));

    // 6. Admin → Stores offers and saves the choice.
    $upiSettings = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/StoreSettings.php');
    assert_true(str_contains($upiSettings, "\$store['invoicing'] = 'external'") && str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/UploadedInvoices.php'), 'name="invoicing"'),
        'UPI settings: the store form offers and saves the invoicing choice');
} finally {
    foreach ($upiRows as $upiRow) $pdo->prepare('DELETE FROM order_uploaded_invoices WHERE id = ?')->execute([$upiRow]);
    $upiTree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($upiRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($upiTree as $upiPath) $upiPath->isDir() ? rmdir($upiPath->getPathname()) : unlink($upiPath->getPathname());
    rmdir($upiRoot);
}

<?php

// Operator request 2026-12: the role of an existing admin can be changed in the web admin; the fulfillment role books a
// received bank transfer ("Payment received" on the order, nothing else about payments); a Packeta order gets its parcel
// and label in one click.
echo "\n--- Admin role change, transfer confirmation by fulfillment, one-click parcel label ---\n";
require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
ConsentService::setDefinitionsForTesting([]);
foreach ($GLOBALS as $arpValue) if ($arpValue instanceof PDOStatement) $arpValue->closeCursor();
// The suite schema lacks the per-parcel label migrations unless an earlier scenario applied them (the critical tier skips those).
foreach (['20261019150000_shipment_tracking_event_sequence.php', '20261101130000_shipping_label_shipment.php', '20261101140000_shipment_cod_amount.php'] as $arpMigration) {
    (require dirname(TEST_CLI_DIR) . '/migrations/' . $arpMigration)->up($pdo, Db::isSqlite());
}
Db::forgetSchema();
$arpCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$arpWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
    VALUES (97261, 'default', {$arpCategory}, 'ARP parcel item', 'arp-parcel-item', 'ARP-PARCEL', 'simple', 2500, 'eur', 'active', 20, 'deny')");
Warehouse::setStock($arpWarehouse, 'ARP-PARCEL', 20, 'count', 'test', 'arp-opening');
$arpCheckout = static function (string $email): int {
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    Cart::clear();
    Cart::add(97261, null, 1);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR'] = '127.0.7.61';
    $_SESSION['csrf_token'] = 'arp-checkout';
    $_POST = ['csrf_token' => 'arp-checkout', 'name' => 'ARP Buyer', 'email' => $email, 'country' => 'SK', 'street' => 'Parcel 1',
        'city' => 'Bratislava', 'zip' => '81101', 'pickup_point' => '9101', 'shipping_method' => 'packeta', 'payment_method' => 'bank_transfer'];
    $result = apiCheckout();
    $_POST = [];
    Cart::clear();
    return (int)($result['order_id'] ?? 0);
};
$arpOrderId = $arpCheckout('arp-transfer@example.com');
assert_true($arpOrderId > 0, 'ARP fixture: a pending bank-transfer Packeta order exists');

$arpAccounts = [];
foreach ([['arp-owner', 'owner'], ['arp-owner2', 'owner'], ['arp-majka', 'fulfillment'], ['arp-delegate', 'manager'], ['arp-viewer', 'viewer'], ['arp-editor', 'editor']] as [$arpName, $arpRole]) {
    $arpAccounts[$arpName] = AdminIdentity::create($arpName, 'ARP-password-' . $arpName, $arpRole, false);
    foreach (array_keys(Bootstrap::stores()['stores'] ?? ['default' => []]) as $arpStore) AdminIdentity::grantStore($arpAccounts[$arpName], (string)$arpStore, ['*']);
}
$arpTokens = [];
foreach (['arp-owner', 'arp-majka', 'arp-delegate', 'arp-editor'] as $arpName) {
    $arpTokens[$arpName] = (string)(AdminIdentity::authenticate($arpName, 'ARP-password-' . $arpName, '', '127.0.7.62', 'ARP ' . $arpName)['token'] ?? '');
}
$arpRoot = test_fixture_path('admin-role-payments');
mkdir($arpRoot);
mkdir($arpRoot . '/sessions');
file_put_contents($arpRoot . '/admin.php', <<<'PHP'
<?php
[, $root, $dbPath, $dir, $who, $token, $page, $action, $postJson] = $argv;
require $root . '/src/autoload.php';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
Db::init($db, 'sqlite');
JobQueue::setDir($dir . '/jobs');
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
putenv('SHIP_MOCK_LABELS=1');
ShippingService::setAdapters(['packeta' => new PacketaShipping()]);
$post = json_decode($postJson, true);
if (isset($post['__roles'])) Security::setRolesForTesting($post['__roles']);
unset($post['__roles']);
ini_set('session.use_cookies', '0');
ini_set('session.use_strict_mode', '0');
session_save_path($dir . '/sessions');
session_id('arpsess' . preg_replace('/[^a-z0-9]/', '', $who));
session_start();
$_SESSION['csrf_token'] = 'arp';
$_SESSION['admin_identity_token'] = $token;
$_SERVER['REQUEST_METHOD'] = $action === '' ? 'GET' : 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.7.63';
$_SERVER['HTTP_USER_AGENT'] = 'ARP ' . $who;
$_GET = ['p' => $page, 'action' => $action] + ($post['__get'] ?? []);
unset($post['__get']);
$_POST = $post + ['csrf_token' => 'arp'];
ob_start();
register_shutdown_function(static function(): void {
    $out = '';
    while (ob_get_level() > 0) $out = ob_get_clean() . $out;
    echo "\nARPRESULT" . json_encode(['code' => http_response_code(), 'flash' => $_SESSION['flash'] ?? null, 'out' => $out]);
});
require $root . '/src/Entrypoints/Admin.php';
PHP);
$arpRun = static function (string $who, string $page, string $action = '', array $post = []) use ($arpRoot, $testDbPath, &$arpTokens): array {
    $process = proc_open([PHP_BINARY, $arpRoot . '/admin.php', dirname(TEST_CLI_DIR), $testDbPath, $arpRoot, $who, $arpTokens[$who], $page, $action, json_encode($post)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $raw = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    $at = strrpos($raw, 'ARPRESULT');
    $result = $at === false ? null : json_decode(substr($raw, $at + 9), true);
    return is_array($result) ? $result + ['raw' => ''] : ['code' => null, 'flash' => null, 'out' => '', 'raw' => substr($raw, 0, 400)];
};
$arpRead = static function (string $sql, array $args = []) use ($testDbPath) {
    $read = new PDO('sqlite:' . $testDbPath);
    $stmt = $read->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchColumn();
};
$arpRole = static fn(string $name) => $arpRead('SELECT role FROM admin_accounts WHERE username = ?', [$name]);
$arpLabel = static fn(string $label, array $r): string => $label . ' (code=' . var_export($r['code'], true) . ' flash=' . json_encode($r['flash'], JSON_UNESCAPED_UNICODE) . ($r['raw'] !== '' ? ' raw=' . $r['raw'] : '') . ')';
$arpDenied = static fn(array $r): bool => $r['code'] === 403 && str_contains($r['out'], 'insufficient permissions');
$arpDelegateRoles = ['__roles' => ['roles' => ['manager' => ['permissions' => ['admins.manage', 'products.view', 'orders.view', 'reports.view']]]]];

try {
    // 1. Role change.
    $r = $arpRun('arp-owner', 'admin_users');
    $arpEditRow = static fn(string $html, string $name): string => preg_match('#data-admin-account="' . $name . '">.*?<tr class="au-edit">(.*?)</tr>#s', $html, $m) ? $m[1] : '';
    assert_true(str_contains($arpEditRow($r['out'], 'arp-majka'), 'data-role-form') && str_contains($arpEditRow($r['out'], 'arp-owner2'), 'data-role-form')
        && ($arpOwnRow = $arpEditRow($r['out'], 'arp-owner')) !== '' && !str_contains($arpOwnRow, 'data-role-form'),
        $arpLabel('ARP roles: the admin list offers a role change for other accounts, not for the owner\'s own', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-majka'], 'role' => 'manager']);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && $arpRole('arp-majka') === 'manager', $arpLabel('ARP roles: the owner changes a fulfillment account to manager', $r));
    assert_true((int)$arpRead("SELECT COUNT(*) FROM audit_log WHERE entity = 'admin_account' AND entity_id = ? AND note = 'Admin role changed'", [$arpAccounts['arp-majka']]) === 1,
        'ARP roles: the role change is audited');
    $r = $arpRun('arp-majka', 'payments');
    assert_true(!$arpDenied($r), $arpLabel('ARP roles: the new role applies to the account\'s existing session at once', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-majka'], 'role' => 'fulfillment']);
    assert_true($arpRole('arp-majka') === 'fulfillment', $arpLabel('ARP roles: and back to fulfillment', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-owner'], 'role' => 'viewer']);
    assert_true(($r['flash']['type'] ?? '') === 'err' && $arpRole('arp-owner') === 'owner', $arpLabel('ARP roles: an admin cannot change its own role', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'superuser']);
    assert_true(($r['flash']['type'] ?? '') === 'err' && $arpRole('arp-viewer') === 'viewer', $arpLabel('ARP roles: an unknown role is refused', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'owner']);
    assert_true(($r['flash']['type'] ?? '') === 'err' && $arpRole('arp-viewer') === 'viewer', $arpLabel('ARP roles: making an owner without the current password is refused', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'owner', 'current_password' => 'ARP-password-arp-owner']);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && $arpRole('arp-viewer') === 'owner', $arpLabel('ARP roles: with the current password the owner makes another owner', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-owner2'], 'role' => 'viewer']);
    assert_true($arpRole('arp-owner2') === 'owner', $arpLabel('ARP roles: unmaking an owner without the current password is refused', $r));
    $r = $arpRun('arp-owner', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'viewer', 'current_password' => 'ARP-password-arp-owner']);
    assert_true($arpRole('arp-viewer') === 'viewer', $arpLabel('ARP roles: with it an owner becomes a viewer again', $r));
    // A delegated admins.manage never hands out more than it holds, and never touches an owner.
    $r = $arpRun('arp-delegate', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'fulfillment'] + $arpDelegateRoles);
    assert_true(($r['flash']['type'] ?? '') === 'err' && $arpRole('arp-viewer') === 'viewer', $arpLabel('ARP roles: a delegate cannot grant a role with permissions it lacks', $r));
    $r = $arpRun('arp-delegate', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-owner2'], 'role' => 'viewer'] + $arpDelegateRoles);
    assert_true(($r['flash']['type'] ?? '') === 'err' && $arpRole('arp-owner2') === 'owner', $arpLabel('ARP roles: a delegate cannot change an owner', $r));
    $r = $arpRun('arp-majka', 'admin_users', 'role', ['account_id' => (string)$arpAccounts['arp-viewer'], 'role' => 'manager']);
    assert_true($arpDenied($r) && $arpRole('arp-viewer') === 'viewer', $arpLabel('ARP roles: without admins.manage the role change is refused', $r));

    // 2. Fulfillment books the received transfer, nothing else about the payment.
    $arpOrder = static fn(): string => (string)$arpRun('arp-majka', 'order', '', ['__get' => ['id' => (string)$arpOrderId]])['out'];
    $page = $arpOrder();
    assert_true(str_contains($page, 'data-payment-received') && !str_contains($page, 'action=payment_transition') && str_contains($page, 'data-shipment-blocked')
        && !str_contains($page, 'data-shipment-create'),
        'ARP payment: the unpaid transfer shows fulfillment "Payment received" (no other payment states) and no parcel yet');
    $r = $arpRun('arp-majka', 'order', 'payment_transition', ['__get' => ['id' => (string)$arpOrderId], 'new_payment_status' => 'failed']);
    assert_true($arpDenied($r) && $arpRead('SELECT payment_status FROM orders WHERE id = ?', [$arpOrderId]) === 'pending',
        $arpLabel('ARP payment: fulfillment still cannot set other payment states', $r));
    $r = $arpRun('arp-editor', 'awaiting_payment', 'confirm', ['id' => (string)$arpOrderId]);
    assert_true($arpDenied($r) && $arpRead('SELECT payment_status FROM orders WHERE id = ?', [$arpOrderId]) === 'pending',
        $arpLabel('ARP payment: a role without orders access cannot book a transfer', $r));
    $r = $arpRun('arp-majka', 'awaiting_payment', 'confirm', ['id' => (string)$arpOrderId, 'return' => 'order', 'note' => 'statement 12/18']);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && $arpRead('SELECT payment_status FROM orders WHERE id = ?', [$arpOrderId]) === 'paid',
        $arpLabel('ARP payment: fulfillment books the received transfer', $r));

    // 3. One click: parcel and Packeta label.
    $page = $arpOrder();
    assert_true(!str_contains($page, 'data-payment-received') && str_contains($page, 'data-shipment-quick-label') && str_contains($page, 'name="with_label" value="packeta"'),
        'ARP label: once paid, the Packeta order offers "Create parcel and label"');
    preg_match('#<form[^>]*data-shipment-create>.*?</form>#s', $page, $arpForm);
    preg_match_all('#<input type="hidden" name="(shipment_key|warehouse)" value="([^"]*)"#', $arpForm[0] ?? '', $arpHidden, PREG_SET_ORDER);
    preg_match_all('#name="(qty\[[^"]+\])"[^>]*value="(\d+)"#', $arpForm[0] ?? '', $arpQty, PREG_SET_ORDER);
    $arpPost = ['__get' => ['id' => (string)$arpOrderId], 'with_label' => 'packeta', 'carrier' => 'packeta', 'tracking_number' => '', 'tracking_url' => '', 'qty' => []];
    foreach ($arpHidden as [, $arpField, $arpValue]) $arpPost[$arpField] = html_entity_decode($arpValue);
    foreach ($arpQty as [, $arpField, $arpValue]) $arpPost['qty'][substr(html_entity_decode($arpField), 4, -1)] = $arpValue;
    $r = $arpRun('arp-majka', 'order', 'shipment_create', $arpPost);
    $arpShipment = (int)$arpRead("SELECT id FROM shipments WHERE order_id = ? AND status = 'planned'", [$arpOrderId]);
    assert_true(($r['flash']['type'] ?? '') === 'ok' && $arpShipment > 0
        && (int)$arpRead("SELECT COUNT(*) FROM shipping_labels WHERE order_id = ? AND shipment_id = ? AND carrier = 'packeta' AND status != 'cancelled'", [$arpOrderId, $arpShipment]) === 1,
        $arpLabel('ARP label: one click plans the parcel and creates its Packeta label', $r));
    $page = $arpOrder();
    assert_true(str_contains($page, 'data-label-download'), 'ARP label: the label is offered for printing at the parcel');

    // 4. Operator 2026-12-18: "Create and ship" clicked before any label; the shipped parcel still gets its Packeta label.
    $arpOrder2 = $arpCheckout('arp-shipped@example.com');
    $r = $arpRun('arp-majka', 'awaiting_payment', 'confirm', ['id' => (string)$arpOrder2, 'return' => 'order']);
    $page = (string)$arpRun('arp-majka', 'order', '', ['__get' => ['id' => (string)$arpOrder2]])['out'];
    preg_match('#<form[^>]*data-shipment-create>.*?</form>#s', $page, $arpForm);
    preg_match_all('#<input type="hidden" name="(shipment_key|warehouse)" value="([^"]*)"#', $arpForm[0] ?? '', $arpHidden, PREG_SET_ORDER);
    preg_match_all('#name="(qty\[[^"]+\])"[^>]*value="(\d+)"#', $arpForm[0] ?? '', $arpQty, PREG_SET_ORDER);
    $arpPost = ['__get' => ['id' => (string)$arpOrder2], 'ship_now' => '1', 'carrier' => 'packeta', 'tracking_number' => '', 'tracking_url' => '', 'qty' => []];
    foreach ($arpHidden as [, $arpField, $arpValue]) $arpPost[$arpField] = html_entity_decode($arpValue);
    foreach ($arpQty as [, $arpField, $arpValue]) $arpPost['qty'][substr(html_entity_decode($arpField), 4, -1)] = $arpValue;
    $r = $arpRun('arp-majka', 'order', 'shipment_create', $arpPost);
    $arpShipped = (int)$arpRead("SELECT id FROM shipments WHERE order_id = ? AND status = 'shipped'", [$arpOrder2]);
    $arpStock = (string)$arpRead('SELECT stock FROM products WHERE id = 97261');
    assert_true($arpShipped > 0 && (int)$arpRead('SELECT COUNT(*) FROM shipping_labels WHERE order_id = ?', [$arpOrder2]) === 0,
        $arpLabel('ARP shipped: fixture parcel shipped without a label', $r));
    $page = (string)$arpRun('arp-majka', 'order', '', ['__get' => ['id' => (string)$arpOrder2]])['out'];
    assert_true(str_contains($page, 'data-shipped-without-label') && str_contains($page, 'data-shipment-label-form'),
        'ARP shipped: the shipped parcel without a label offers "Create label"');
    $r = $arpRun('arp-editor', 'order', 'shipment_label', ['__get' => ['id' => (string)$arpOrder2], 'shipment_id' => (string)$arpShipped, 'label_carrier' => 'packeta']);
    assert_true((int)$arpRead('SELECT COUNT(*) FROM shipping_labels WHERE order_id = ?', [$arpOrder2]) === 0, 'ARP shipped: a role without orders.ship cannot create the label');
    $arpLabelPost = ['__get' => ['id' => (string)$arpOrder2], 'shipment_id' => (string)$arpShipped, 'label_carrier' => 'packeta'];
    $r = $arpRun('arp-majka', 'order', 'shipment_label', $arpLabelPost);
    assert_true(($r['flash']['type'] ?? '') === 'ok'
        && (int)$arpRead("SELECT COUNT(*) FROM shipping_labels WHERE order_id = ? AND shipment_id = ? AND carrier = 'packeta' AND status != 'cancelled'", [$arpOrder2, $arpShipped]) === 1
        && $arpRead('SELECT status FROM shipments WHERE id = ?', [$arpShipped]) === 'shipped'
        && (string)$arpRead('SELECT tracking_number FROM shipments WHERE id = ?', [$arpShipped]) !== ''
        && (string)$arpRead('SELECT stock FROM products WHERE id = 97261') === $arpStock,
        $arpLabel('ARP shipped: the label is created, the parcel stays shipped with its tracking number, stock unchanged', $r));
    $r = $arpRun('arp-majka', 'order', 'shipment_label', $arpLabelPost);
    assert_true(($r['flash']['type'] ?? '') === 'err' && (int)$arpRead('SELECT COUNT(*) FROM shipping_labels WHERE order_id = ?', [$arpOrder2]) === 1,
        $arpLabel('ARP shipped: a second request creates no second label', $r));
    $page = (string)$arpRun('arp-majka', 'order', '', ['__get' => ['id' => (string)$arpOrder2]])['out'];
    assert_true(str_contains($page, 'data-label-download') && !str_contains($page, 'data-shipped-without-label'),
        'ARP shipped: the label is offered for printing and the form is gone');
} finally {
    // The suite shares one database: the fixture labels (one on a shipped parcel) must not be polled by later Packeta tracking scenarios.
    $pdo->exec("UPDATE shipping_labels SET status = 'cancelled' WHERE order_id IN (" . (int)$arpOrderId . ', ' . (int)($arpOrder2 ?? 0) . ')');
    $arpTree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($arpRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($arpTree as $arpPath) $arpPath->isDir() ? rmdir($arpPath->getPathname()) : unlink($arpPath->getPathname());
    rmdir($arpRoot);
}

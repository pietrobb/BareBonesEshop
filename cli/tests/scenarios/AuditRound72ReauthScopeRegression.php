<?php

// R72 (review round 31, medium 2 and 3) and R71 (review round 30, medium 8):
// - Admin → E-mail delivery changed the SMTP host without the password: the login from config.php stayed and the test
//   e-mail (and every password-reset link) went to the new host. The store's bank account (legal.iban) likewise.
// - The Packeta API key, password and sender needed shipping.manage only (Integrations: mail.manage in every store + password).
// - Every store of the sample shares catalog_scope "default": a manager granted only "cz" repriced and archived the default
//   store's products (admin bulk action), and a "cz" API key patched them (ApiV1 patchProduct, adjustInventory).
echo "\n--- R72 medium 2/3, R71 medium 8: mail server, bank account and Packeta account need the password; the shared catalog every store ---\n";
$r72aRoot = dirname(TEST_CLI_DIR);
if (!function_exists('adminFieldErrors')) require_once $r72aRoot . '/src/Entrypoints/Admin/Shared.php';
foreach (['pageMailDelivery' => 'MailDelivery', 'packetaSettingsEditable' => 'PacketaAdmin',
    'adminStoreSettingsAllowed' => 'StoreSettings', 'handlePost' => 'Request'] as $r72aFn => $r72aFile) {
    if (!function_exists($r72aFn)) require_once $r72aRoot . '/src/Entrypoints/Admin/' . $r72aFile . '.php';
}
$pdo ??= test_commerce_fixture();
$r72aSession = $_SESSION ?? [];
$r72aPost = $_POST;
$r72aGet = $_GET;
$r72aLocale = I18n::locale();
$r72aStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
$r72aStoresProp->setAccessible(true);
$r72aStoresBefore = $r72aStoresProp->getValue();
$r72aFail = static fn(string $case, Throwable $e) => assert_true(false, 'R72 reauth/scope ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r72aStore = static fn(string $country, array $extra = []): array => $extra + ['name' => 'R72 ' . $country, 'default_locale' => 'en', 'languages' => ['en'],
    'currency' => 'eur', 'url_prefix' => '/r72' . strtolower($country), 'domains' => [], 'permissions' => ['*'], 'legal' => ['country' => $country]];
// cz sells default's catalog (as every store of stores.example.json); hu has its own.
$r72aCfg = ['default_store' => 'default', 'stores' => ['default' => $r72aStore('SK'), 'r72cz' => $r72aStore('CZ', ['catalog_scope' => 'default', 'provider_scope' => 'default']),
    'r72hu' => $r72aStore('HU')]];
$r72aManager = static fn(array $grants, int $id = 7201): array => ['admin_identity_id' => $id, 'admin_role' => 'owner', 'admin_user' => 'r72a-manager',
    'admin_store_permissions' => $grants, 'admin_session_id' => 'r72a-session-' . $id . '-' . bin2hex(random_bytes(3))];
$r72aCzOnly = $r72aManager(['r72cz' => ['*'], 'default' => ['orders.view'], 'r72hu' => ['*']]);
$r72aEvery = $r72aManager(['r72cz' => ['*'], 'default' => ['*'], 'r72hu' => ['*']]);

// 1. Admin: a POST to a catalog page needs its permission in every store selling that catalog.
try {
    $r72aStoresProp->setValue(null, $r72aCfg);
    StoreContext::activate(StoreContext::resolve($r72aCfg, '/', '', 'r72cz'));
    $r72aCan = [];
    foreach ([$r72aCzOnly, $r72aEvery, ['admin_role' => 'owner']] as $r72aS) {
        $_SESSION = $r72aS;
        foreach (['products.edit', 'categories.edit', 'import'] as $r72aPerm) $r72aCan[] = AdminStoreScope::canEveryCatalogStore($r72aPerm, 'default', $r72aCfg, $_SESSION);
    }
    assert_equals([false, false, false, true, true, true, true, true, true], $r72aCan,
        'R72 medium 3: a manager of cz alone may not write the catalog cz shares with default; one of every sharing store and the config admin may');
    $r72aPages = ['products', 'product', 'attributes', 'categories', 'brands', 'import', 'warehouse', 'suppliers', 'purchase_orders', 'feeds', 'digital_assets', 'orders', 'rma'];
    $r72aAllowed = static function (array $session) use ($r72aPages): array {
        $_SESSION = $session;
        return array_map(static fn(string $page): bool => adminCatalogWriteAllowed($page), $r72aPages);
    };
    assert_equals([array_merge(array_fill(0, 11, false), [true, true]), array_fill(0, 13, true)], [$r72aAllowed($r72aCzOnly), $r72aAllowed($r72aEvery)],
        'R72 medium 3: the cz manager\'s POSTs to the catalog pages are refused (orders and returns stay its own); the manager of every sharing store passes');
    $_SESSION = $r72aCzOnly;
    adminCatalogWriteAllowed('products');
    assert_true(($_SESSION['flash']['msg'] ?? '') === I18n::t('admin.catalog.every_store') && I18n::t('admin.catalog.every_store') !== 'admin.catalog.every_store',
        'R72 medium 3: ... and is told why');
} catch (Throwable $e) {
    $r72aFail('admin catalog', $e);
}
$r72aRequest = (string)file_get_contents($r72aRoot . '/src/Entrypoints/Admin/Request.php');
assert_true((bool)preg_match('/csrf_invalid.*?return;\s*\}\s*if \(!adminCatalogWriteAllowed\(\$page\)\) return;.*?match\(/s', $r72aRequest),
    'R72 medium 3: handlePost() checks the catalog scope before any handler runs');

// 2. API v1: products and stock only with a key of the store the catalog belongs to.
try {
    $r72aProduct = $pdo->query("SELECT id, sku, price, stock FROM products WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r72aProduct)) {
        $pdo->exec("INSERT INTO products (sku, name, slug, price, stock, status, store_id, currency) VALUES ('R72A-HOME', 'R72A home', 'r72a-home', 1000, 5, 'active', 'default', 'eur')");
        $r72aProduct = $pdo->query("SELECT id, sku, price, stock FROM products WHERE sku = 'R72A-HOME'")->fetch(PDO::FETCH_ASSOC);
    }
    $r72aApi = static function (string $method, string $path, array $body, string $key, array $client): int {
        try {
            return ApiV1::dispatch($method, $path, [], $body, ['Idempotency-Key' => $key], $client)['status'];
        } catch (Throwable $e) {
            return ApiV1::errorResponse($e)['status'];
        }
    };
    $r72aState = static fn(): array => array_map('intval', $pdo->query('SELECT price, stock FROM products WHERE id = ' . (int)$r72aProduct['id'])->fetch(PDO::FETCH_NUM));
    $r72aBefore = $r72aState();
    $r72aCz = ApiAuth::authenticate('Bearer ' . ApiAuth::issueClient('R72A cz', 'r72cz', ['products:write', 'inventory:write'])['token']);
    $r72aSuffix = bin2hex(random_bytes(4));
    $r72aStatuses = [
        $r72aApi('PATCH', '/api/v1/products/' . (int)$r72aProduct['id'], ['price' => (int)$r72aProduct['price'] + 100], 'r72a-patch-' . $r72aSuffix, $r72aCz),
        $r72aApi('POST', '/api/v1/inventory/adjustments', ['sku' => (string)$r72aProduct['sku'], 'delta' => 5], 'r72a-adjust-' . $r72aSuffix, $r72aCz),
        $r72aApi('POST', '/api/v1/products', ['sku' => 'R72A-' . $r72aSuffix, 'name' => 'R72A', 'price' => 900], 'r72a-create-' . $r72aSuffix, $r72aCz),
    ];
    assert_equals([[403, 403, 403], $r72aBefore, 0], [$r72aStatuses, $r72aState(), (int)$pdo->query("SELECT COUNT(*) FROM products WHERE sku = 'R72A-{$r72aSuffix}'")->fetchColumn()],
        'R72 medium 3: a cz API key may not patch, restock or create products of the catalog cz shares with default (403, nothing written)');
    // The key of default (the catalog's own store) still may.
    StoreContext::activate(StoreContext::resolve($r72aCfg, '/', '', 'default'));
    $r72aHome = ApiAuth::authenticate('Bearer ' . ApiAuth::issueClient('R72A default', 'default', ['products:write'])['token']);
    $r72aHomeStatus = $r72aApi('PATCH', '/api/v1/products/' . (int)$r72aProduct['id'], ['price' => (int)$r72aProduct['price'] + 100], 'r72a-home-' . $r72aSuffix, $r72aHome);
    assert_equals([200, (int)$r72aProduct['price'] + 100], [$r72aHomeStatus, $r72aState()[0]], 'R72 medium 3: ... the default store\'s own key still patches its products');
    $pdo->prepare('UPDATE products SET price = ? WHERE id = ?')->execute([(int)$r72aProduct['price'], (int)$r72aProduct['id']]);
} catch (Throwable $e) {
    $r72aFail('api', $e);
}

// 3. Mail delivery, the store's bank account and the Packeta account: the current password.
$r72aOwnerId = AdminIdentity::create('r72a-owner-' . bin2hex(random_bytes(3)), 'R72a-password-owner', 'owner', false);
$r72aOwner = $r72aManager(['r72cz' => ['*'], 'default' => ['*'], 'r72hu' => ['*']], $r72aOwnerId);
try {
    StoreContext::activate(StoreContext::resolve($r72aCfg, '/', '', 'default'));
    I18n::setLocale('en');
    // 3a. SMTP host with a wrong password: nothing saved, the form keeps what was typed.
    $r72aMailBefore = MailSettings::raw();
    if (function_exists('mailDeliveryRefused')) {
        $_SESSION = $r72aOwner;
        $GLOBALS['adminMailDraft'] = null;
        $_POST = ['mode' => 'smtp', 'host' => 'smtp.r72-attacker.example', 'port' => '587', 'encryption' => 'tls', 'username' => 'r72', 'from' => 'obchod@r72-obchod.sk', 'current_password' => 'wrong-password'];
        handleMailDeliverySave();
        assert_equals([$r72aMailBefore, 'smtp.r72-attacker.example', I18n::t('admin.users.current_password_invalid')],
            [MailSettings::raw(), (string)($GLOBALS['adminMailDraft']['host'] ?? ''), (string)($_SESSION['flash']['msg'] ?? '')],
            'R72 medium 2: the SMTP server is not changed without the current password (the typed form stays)');
        $_SESSION = $r72aCzOnly;
        ob_start();
        try { pageMailDelivery(); } finally { $r72aMailPage = (string)ob_get_clean(); }
        assert_true(str_contains($r72aMailPage, 'data-mail-every-store') && !str_contains($r72aMailPage, 'action=save'),
            'R72 medium 2: a manager without mail.manage in every store gets no mail-server form');
    } else {
        assert_true(false, 'R72 medium 2: E-mail delivery checks every store and the current password (mailDeliveryRefused())');
    }
    $r72aMailSource = (string)file_get_contents($r72aRoot . '/src/Entrypoints/Admin/MailDelivery.php');
    assert_true((bool)preg_match('/function handleMailDeliveryTest\(\): void \{\s*if \(!integrationsEveryStore\(\)\) mailDeliveryRefused\(\);/', $r72aMailSource)
        && (bool)preg_match('/function handleMailDeliverySave\(\): void \{\s*if \(!integrationsEveryStore\(\)\) mailDeliveryRefused\(\);/', $r72aMailSource),
        'R72 medium 2: the save and the test e-mail are refused to an admin without mail.manage in every store');

    // 3b. The store's IBAN with a wrong password: not saved; the same account typed differently needs none.
    $r72aSettings = StoreSettings::load();
    $r72aBankStore = null;
    foreach ((array)($r72aSettings['stores'] ?? []) as $r72aId => $r72aS) {
        if (is_array($r72aS) && !isset($r72aS['legal']['seller'])) { $r72aBankStore = (string)$r72aId; break; }
    }
    if ($r72aBankStore !== null && function_exists('adminStoreBankChanged')) {
        $r72aLegal = (array)$r72aSettings['stores'][$r72aBankStore]['legal'];
        $r72aForm = ['store_name' => (string)($r72aSettings['stores'][$r72aBankStore]['name'] ?? $r72aBankStore)];
        foreach (StoreSettings::LEGAL_TEXT as $r72aField) $r72aForm[$r72aField] = (string)($r72aLegal[$r72aField] ?? '');
        $r72aSpaced = trim(chunk_split(strtolower((string)($r72aLegal['iban'] ?? '')), 4, ' '));
        assert_equals([false, false, true], [adminStoreBankChanged($r72aBankStore, $r72aForm), adminStoreBankChanged($r72aBankStore, ['iban' => $r72aSpaced] + $r72aForm),
            adminStoreBankChanged($r72aBankStore, ['iban' => 'SK3112000000198742637541'] + $r72aForm)],
            'R72 medium 2: only a different IBAN/BIC/bank counts as a change of the bank account (spacing and case do not)');
        $_SESSION = $r72aOwner;
        $_GET = ['store' => $r72aBankStore];
        $_POST = ['iban' => 'SK3112000000198742637541', 'current_password' => 'wrong-password'] + $r72aForm;
        $GLOBALS['adminStoreDraft'] = [];
        handleStoreSettingsSave();
        assert_equals([(string)($r72aLegal['iban'] ?? ''), 'SK3112000000198742637541'],
            [(string)(StoreSettings::load()['stores'][$r72aBankStore]['legal']['iban'] ?? ''), (string)($GLOBALS['adminStoreDraft'][$r72aBankStore]['iban'] ?? '')],
            'R72 medium 2: the store\'s IBAN is not changed without the current password (the typed form stays)');
    } else {
        assert_true(false, 'R72 medium 2: the bank account of a store is changed only with the current password (adminStoreBankChanged())');
    }

    // 3c. Packeta: key/password/sender need every store + the password; the label format does not.
    $r72aPacketa = PacketaSettings::raw();
    $r72aPacketaPost = ['api_key' => (string)($r72aPacketa['api_key'] ?? ''), 'sender' => (string)($r72aPacketa['sender'] ?? ''),
        'label_format' => (string)($r72aPacketa['label_format'] ?? PacketaSettings::DEFAULT_LABEL_FORMAT),
        'default_weight_kg' => (string)(((int)($r72aPacketa['default_weight_g'] ?? PacketaSettings::DEFAULT_WEIGHT_G)) / 1000),
        'home_carriers' => is_array($r72aPacketa['home_carriers'] ?? null) ? $r72aPacketa['home_carriers'] : []]
        + array_filter(['widget' => !empty($r72aPacketa['widget']) ? '1' : null, 'tracking' => !empty($r72aPacketa['tracking']) ? '1' : null, 'cod_zbox' => !empty($r72aPacketa['cod_zbox']) ? '1' : null]);
    $r72aShipping = $r72aManager(['r72cz' => ['shipping.*', 'orders.view'], 'default' => ['shipping.*', 'orders.view'], 'r72hu' => ['shipping.*']]);
    $r72aKey = 'R72akey' . bin2hex(random_bytes(4));
    $r72aSave = static function (array $session, array $post): array {
        $_SESSION = $session;
        $GLOBALS['adminPacketaDraft'] = null;
        $_POST = $post;
        return packetaSettingsSave($post);
    };
    $r72aResults = [
        $r72aSave($r72aShipping, ['api_key' => $r72aKey] + $r72aPacketaPost)['ok'],
        (string)(PacketaSettings::raw()['api_key'] ?? ''),
        $r72aSave($r72aOwner, ['api_key' => $r72aKey, 'current_password' => 'wrong-password'] + $r72aPacketaPost)['ok'],
        (string)(PacketaSettings::raw()['api_key'] ?? ''),
        $r72aSave($r72aShipping, ['sender' => 'r72-attacker'] + $r72aPacketaPost)['ok'],
        $r72aSave($r72aShipping, $r72aPacketaPost)['ok'],
    ];
    assert_equals([false, (string)($r72aPacketa['api_key'] ?? ''), false, (string)($r72aPacketa['api_key'] ?? ''), false, true], $r72aResults,
        'R71 medium 8: the Packeta API key and sender are refused to a shipping manager and to a wrong password; an unchanged account saves with shipping.manage');
    $r72aOk = $r72aSave($r72aOwner, ['api_key' => $r72aKey, 'current_password' => 'R72a-password-owner'] + $r72aPacketaPost);
    assert_equals([true, $r72aKey], [$r72aOk['ok'], (string)(PacketaSettings::raw()['api_key'] ?? '')], 'R71 medium 8: ... the owner with the current password changes the key');
    $r72aSave($r72aOwner, ['current_password' => 'R72a-password-owner'] + $r72aPacketaPost);
} catch (Throwable $e) {
    $r72aFail('reauth', $e);
} finally {
    $GLOBALS['adminMailDraft'] = $GLOBALS['adminPacketaDraft'] = null;
    $GLOBALS['adminStoreDraft'] = [];
    $_SESSION = $r72aSession;
    $_POST = $r72aPost;
    $_GET = $r72aGet;
    $r72aStoresProp->setValue(null, $r72aStoresBefore);
    I18n::setLocale($r72aLocale);
    Bootstrap::initStoreContext('/', '', 'default');
}

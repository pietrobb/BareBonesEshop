<?php

// Round 65 (review round 25, medium 5): the shipping.json methods' prices (Standard, Express) are one file for every
// store, but saving them checked shipping.manage in the active store only. A manager granted the Czech store set
// Standard to 0.01 € in the EUR stores. Saving now needs shipping.manage in every store; others see the form read-only.
echo "\n--- Audit round 65: Standard/Express prices (all stores) need shipping.manage in every store ---\n";
if (!function_exists('pageShipping')) {
    if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Operations.php';
}

$r65sSession = $_SESSION ?? [];
$r65sLocale = I18n::locale();
$r65sStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
$r65sStoresProp->setAccessible(true);
$r65sStoresBefore = $r65sStoresProp->getValue();
$r65sStore = static fn(string $country): array => ['name' => 'R65 ' . $country, 'default_locale' => 'en', 'languages' => ['en'], 'currency' => 'eur',
    'url_prefix' => strtolower($country), 'domains' => [], 'permissions' => ['*'], 'legal' => ['country' => $country]];
$r65sCfg = ['default_store' => 'r65sk', 'stores' => ['r65sk' => $r65sStore('SK'), 'r65cz' => $r65sStore('CZ')]];
$r65sManager = static fn(array $grants): array => ['admin_identity_id' => 6501, 'admin_role' => 'owner', 'admin_user' => 'r65s-manager', 'admin_store_permissions' => $grants];
$r65sDir = test_fixture_path('r65-shipping-perm');
@mkdir($r65sDir, 0700, true);
try {
    StoreContext::activate(StoreContext::resolve($r65sCfg, '/', '', 'r65sk'));

    // 1. The rule: shipping.manage in every configured store (the legacy config admin: its role).
    $r65sOneStore = $r65sManager(['r65sk' => ['shipping.manage'], 'r65cz' => ['orders.view']]);
    $r65sEveryStore = $r65sManager(['r65sk' => ['shipping.*'], 'r65cz' => ['*']]);
    $r65sNoCz = $r65sManager(['r65sk' => ['*']]);
    $_SESSION = $r65sOneStore;
    $r65sCan = [AdminStoreScope::canEveryStore('shipping.manage', $r65sCfg, $_SESSION)];
    $_SESSION = $r65sNoCz;
    $r65sCan[] = AdminStoreScope::canEveryStore('shipping.manage', $r65sCfg, $_SESSION);
    $_SESSION = $r65sEveryStore;
    $r65sCan[] = AdminStoreScope::canEveryStore('shipping.manage', $r65sCfg, $_SESSION);
    $_SESSION = ['admin_role' => 'owner'];
    $r65sCan[] = AdminStoreScope::canEveryStore('shipping.manage', $r65sCfg, $_SESSION);
    assert_equals([false, false, true, true], $r65sCan,
        'R65 shipping: a manager of one store (or without a grant for the other) may not price Standard/Express for all stores; shipping.manage everywhere and the config admin may');
} catch (Throwable $e) {
    assert_true(false, 'R65 shipping rule (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}
try {
    StoreContext::activate(StoreContext::resolve($r65sCfg, '/', '', 'r65sk'));
    $r65sOneStore = $r65sManager(['r65sk' => ['shipping.manage'], 'r65cz' => ['orders.view']]);
    $r65sEveryStore = $r65sManager(['r65sk' => ['shipping.*'], 'r65cz' => ['*']]);

    // 2. The page: the restricted manager sees the prices read-only and why; the manager of every store can save.
    DataOverrides::setDirForTesting($r65sDir);
    $r65sStoresProp->setValue(null, $r65sCfg);
    I18n::setLocale('en');
    $r65sRender = static function (array $session): string {
        $_SESSION = $session;
        ob_start();
        try { pageShipping(); } finally { $page = (string)ob_get_clean(); }
        return $page;
    };
    $r65sReadOnly = $r65sRender($r65sOneStore);
    $r65sEditable = $r65sRender($r65sEveryStore);
    assert_true(str_contains($r65sReadOnly, 'data-shipping-file-every-store') && preg_match('~data-shipping-file-method="standard"><fieldset [^>]* disabled>~', $r65sReadOnly) === 1,
        'R65 shipping: the one-store manager sees Standard/Express read-only with the reason (was: editable, saved for every store)');
    assert_true(!str_contains($r65sEditable, 'data-shipping-file-every-store') && preg_match('~data-shipping-file-method="standard"><fieldset [^>]*"\s*>~', $r65sEditable) === 1,
        'R65 shipping: the manager of every store can still edit them');

    // 3. The save handler refuses before writing (its exit cannot run here: the check is read from the source).
    $r65sHandler = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/ShippingFile.php');
    assert_true((bool)preg_match('/function handleShippingFileMethodSave\(\).*?AdminStoreScope::canEveryStore\(\'shipping\.manage\', Bootstrap::stores\(\), \$_SESSION\).*?exit; \}.*?DataOverrides::saveShippingMethods/s', $r65sHandler),
        'R65 shipping: the save handler checks shipping.manage in every store before it saves');
} catch (Throwable $e) {
    assert_true(false, 'R65 shipping (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    $_SESSION = $r65sSession;
    $r65sStoresProp->setValue(null, $r65sStoresBefore);
    DataOverrides::setDirForTesting(null);
    I18n::setLocale($r65sLocale);
    Bootstrap::initStoreContext('/', '', 'default');
    @rmdir($r65sDir);
}

<?php

// R66 (code review 26, medium 6): shipping and payment methods, zones, countries, rates and fees are stored per provider
// scope, which stores added in the admin share. Their admin handlers checked shipping.manage / payments.manage in the
// active store only: a manager granted "sk" set the CZ store's pickup to 999 Kč and turned cash on delivery off there.
// Writing them now needs the permission in every store sharing the provider scope (R65 did it for shipping.json only).
echo "\n--- R66 medium 6: provider-scope shipping/payment settings need the permission in every store sharing them ---\n";
if (!function_exists('pageShipping')) {
    if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Operations.php';
}

$r66pSession = $_SESSION ?? [];
$r66pLocale = I18n::locale();
$r66pStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
$r66pStoresProp->setAccessible(true);
$r66pStoresBefore = $r66pStoresProp->getValue();
$r66pStore = static fn(string $country, array $extra = []): array => $extra + ['name' => 'R66 ' . $country, 'default_locale' => 'en', 'languages' => ['en'],
    'currency' => 'eur', 'url_prefix' => strtolower($country), 'domains' => [], 'permissions' => ['*'], 'legal' => ['country' => $country]];
// sk and cz share sk's providers (as stores added in the admin share 'default'); hu has its own.
$r66pCfg = ['default_store' => 'r66sk', 'stores' => ['r66sk' => $r66pStore('SK'), 'r66cz' => $r66pStore('CZ', ['provider_scope' => 'r66sk']),
    'r66hu' => $r66pStore('HU')]];
$r66pManager = static fn(array $grants): array => ['admin_identity_id' => 6601, 'admin_role' => 'owner', 'admin_user' => 'r66p-manager', 'admin_store_permissions' => $grants];
try {
    StoreContext::activate(StoreContext::resolve($r66pCfg, '/', '', 'r66sk'));
    $r66pSkOnly = $r66pManager(['r66sk' => ['shipping.manage', 'payments.manage'], 'r66cz' => ['orders.view'], 'r66hu' => ['*']]);
    $r66pSharing = $r66pManager(['r66sk' => ['shipping.*', 'payments.*'], 'r66cz' => ['*']]);
    $r66pCan = [];
    foreach ([$r66pSkOnly, $r66pSharing, ['admin_role' => 'owner']] as $r66pS) {
        $_SESSION = $r66pS;
        foreach (['shipping.manage', 'payments.manage'] as $r66pPerm) $r66pCan[] = AdminStoreScope::canEveryProviderStore($r66pPerm, 'r66sk', $r66pCfg, $_SESSION);
    }
    $_SESSION = $r66pSkOnly;
    $r66pCan[] = AdminStoreScope::canEveryProviderStore('shipping.manage', 'r66hu', $r66pCfg, $_SESSION);
    assert_equals([false, false, true, true, true, true, true], $r66pCan,
        'R66 providers: a manager of sk alone may not change the providers sk shares with cz; one of every sharing store (hu not needed) and the config admin may; hu\'s own providers stay its own');

    // The pages say why a save will be refused.
    $r66pStoresProp->setValue(null, $r66pCfg);
    I18n::setLocale('en');
    $r66pRender = static function (string $page, array $session): string {
        $_SESSION = $session;
        ob_start();
        try { $page(); } finally { $html = (string)ob_get_clean(); }
        return $html;
    };
    assert_equals([true, true, false, false],
        [str_contains($r66pRender('pageShipping', $r66pSkOnly), 'data-provider-every-store'), str_contains($r66pRender('pagePayments', $r66pSkOnly), 'data-provider-every-store'),
            str_contains($r66pRender('pageShipping', $r66pSharing), 'data-provider-every-store'), str_contains($r66pRender('pagePayments', $r66pSharing), 'data-provider-every-store')],
        'R66 providers: the Shipping and Payments pages tell the one-store manager the settings are shared');
} catch (Throwable $e) {
    assert_true(false, 'R66 providers (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    $_SESSION = $r66pSession;
    $r66pStoresProp->setValue(null, $r66pStoresBefore);
    I18n::setLocale($r66pLocale);
    Bootstrap::initStoreContext('/', '', 'default');
}

// Every write handler checks it before writing (their exit cannot run here: read from the source).
$r66pSource = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Operations.php');
$r66pHandlers = ['handleShippingMethodSave', 'handleShippingMethodDelete', 'handleShippingZoneSave', 'handleShippingZoneDelete', 'handleShippingCountrySave',
    'handleShippingCountryDelete', 'handleShippingRateSave', 'handleShippingRateDelete', 'handlePaymentMethodSave', 'handlePaymentMethodDelete',
    'handlePaymentCountrySave', 'handlePaymentCountryDelete', 'handlePaymentShippingSave', 'handlePaymentShippingDelete'];
$r66pUnguarded = [];
foreach ($r66pHandlers as $r66pHandler) {
    $r66pPerm = str_starts_with($r66pHandler, 'handleShipping') ? 'shipping' : 'payments';
    if (!preg_match('/function ' . $r66pHandler . '\(\): void \{\s*(?:\n\s*)?providerSettingsRequire\(\'' . $r66pPerm . '\.manage\', \'admin\.php\?p=' . $r66pPerm . '\'\);/', $r66pSource)) $r66pUnguarded[] = $r66pHandler;
}
assert_equals([], $r66pUnguarded, 'R66 providers: every shipping/payment settings handler checks the permission in every store sharing the providers first');
assert_true(str_contains($r66pSource, "AdminStoreScope::canEveryProviderStore(\$permission, StoreContext::current()->providerId(), Bootstrap::stores(), \$_SESSION)"),
    'R66 providers: the check is against the active store\'s provider scope');

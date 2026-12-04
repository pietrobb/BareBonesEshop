<?php

// R72 (review round 31, medium 8): a cart filled in the EUR store, opened in the CZ store, holds a product without a CZK
// price (Cart::UNAVAILABLE_CURRENCY). The cart showed its 20 € as "20 Kč" with a 0 Kč total and a checkout button, and the
// checkout crashed with a 500 ("Financial snapshot requires at least one item": the VAT preview of no lines).
echo "\n--- R72 store UX: a line not sold in the store's currency (cart, checkout) ---\n";

$r72uRoot = dirname(TEST_CLI_DIR);
$r72uSample = json_decode((string)file_get_contents($r72uRoot . '/stores.example.json'), true);
$r72uSample['stores']['cz']['legal']['iban'] = 'CZ65 0800 0000 1920 0014 5399';
$r72uStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
[$r72uSavedStores, $r72uPrevious, $r72uLocale, $r72uSession, $r72uGlobalT] = [$r72uStoresProp->getValue(), StoreContext::current(), I18n::locale(), $_SESSION ?? [], $GLOBALS['t'] ?? null];
[$r72uSavedDb, $r72uSavedDriver] = [Db::get(), Db::driver()];
$r72uDbPath = test_fixture_path('r72-store-ux');
$r72uDb = new PDO('sqlite:' . $r72uDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
try {
    (new Migrator($r72uDb, $r72uRoot . '/migrations', $r72uDbPath . '.lock'))->apply(static fn($m) => null);
    Db::init($r72uDb, 'sqlite');
    $r72uStoresProp->setValue(null, $r72uSample);
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    I18n::setLocale('cs');
    foreach ([[97921, 'R72U-PRICED'], [97922, 'R72U-EUR-ONLY']] as [$r72uId, $r72uSku]) {
        $r72uDb->prepare("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy, weight_g)
            VALUES (?, 'default', 1, ?, ?, ?, 'simple', 2000, 'eur', 'active', 5, 'deny', 500)")->execute([$r72uId, $r72uSku, strtolower($r72uSku), $r72uSku]);
    }
    $r72uDb->exec("INSERT INTO price_lists (store_id, code, name, currency, customer_group_id, priority, active) VALUES ('cz', 'r72u-czk', 'Ceník CZK', 'CZK', NULL, 0, 1)");
    $r72uDb->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, 97921, NULL, 1, 49900)')->execute([(int)$r72uDb->lastInsertId()]);
    StoreContext::activate(StoreContext::resolve($r72uSample, null, null, 'cz', 'storefront'));
    if (!function_exists('renderCart')) require_once $r72uRoot . '/src/Entrypoints/Storefront/CheckoutPages.php';
    $GLOBALS['t'] = static fn(string $key): string => I18n::t($key);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.9.72';

    // Only the euro line: said why, no koruna price, no checkout button; the checkout says nothing can be ordered.
    Security::sessionStart(); // as the storefront bootstrap does before the cart is read
    $_SESSION = ['csrf_token' => 'r72u', 'cart' => ['p_97922' => ['product_id' => 97922, 'variant_id' => null, 'qty' => 1]]];
    $r72uHtml = renderCart();
    assert_equals([true, false, false, true],
        [str_contains($r72uHtml, I18n::t('cart.unavailable_currency')), str_contains($r72uHtml, I18n::price(2000, 'czk')), str_contains($r72uHtml, 'class="btn-checkout"'), str_contains($r72uHtml, I18n::t('cart.nothing_to_order'))],
        'R72 medium 8: a cart line without a CZK price says "not sold in this store", shows no koruna price and offers no checkout (was: "20 Kč", 0 Kč and the button)');
    try {
        $r72uCheckout = renderCheckout();
        $r72uOutcome = str_contains($r72uCheckout, I18n::t('checkout.error.no_available_items')) ? 'explained' : 'other page';
    } catch (Throwable $e) {
        $r72uOutcome = get_class($e) . ': ' . $e->getMessage();
    }
    assert_equals('explained', $r72uOutcome, 'R72 medium 8: the checkout of such a cart says no product can be ordered (was: a 500 from the VAT preview of no lines)');

    // With a koruna line too: the euro line is labelled, the koruna one priced. R73 (review round 31, medium 8): no checkout
    // until the euro line is removed or saved for later (the order refuses it), and the cart says so.
    $_SESSION['cart']['p_97921'] = ['product_id' => 97921, 'variant_id' => null, 'qty' => 1];
    $r72uHtml = renderCart();
    assert_equals([true, true, false],
        [str_contains($r72uHtml, I18n::t('cart.unavailable_currency')), str_contains($r72uHtml, I18n::price(49900, 'czk')), str_contains($r72uHtml, 'class="btn-checkout"')],
        'R72 medium 8: next to a koruna line the euro line is labelled (R73 medium 8: and the cart offers no checkout the order would refuse)');

    // R72 medium 9: a store added in the admin is not public until published; without a delivery method its cart says so.
    $r72uStoresFile = test_fixture_path('r72-store-ux-stores') . '.json';
    file_put_contents($r72uStoresFile, json_encode($r72uSample));
    StoreSettings::setPathForTesting($r72uStoresFile);
    try {
        $r72uAdded = StoreSettings::addStore(['id' => 'r72n', 'name' => 'R72 new', 'url_prefix' => '/r72n', 'default_locale' => 'cs', 'currency' => 'czk']);
        $r72uNew = StoreSettings::load()['stores']['r72n'] ?? [];
    } finally {
        StoreSettings::setPathForTesting(null);
        @unlink($r72uStoresFile);
    }
    assert_equals([true, false], [$r72uAdded['ok'], StoreContext::isPublicConfig($r72uNew)],
        'R72 medium 9: a store added in the admin is not public until the merchant publishes it (was: on the live store switcher at once)');
    $r72uWithNew = $r72uSample;
    $r72uWithNew['stores']['r72n'] = $r72uNew + ['public' => true]; // published, to see its storefront
    $r72uStoresProp->setValue(null, $r72uWithNew);
    $r72uDb->exec("INSERT INTO price_lists (store_id, code, name, currency, customer_group_id, priority, active) VALUES ('r72n', 'r72n-czk', 'R72N', 'CZK', NULL, 0, 1)");
    $r72uDb->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, 97921, NULL, 1, 49900)')->execute([(int)$r72uDb->lastInsertId()]);
    StoreContext::activate(StoreContext::resolve($r72uWithNew, null, null, 'r72n', 'storefront'));
    $_SESSION = ['csrf_token' => 'r72u', 'cart' => ['p_97921' => ['product_id' => 97921, 'variant_id' => null, 'qty' => 3]]];
    $r72uGoods = CheckoutService::availableItems(Cart::enriched()['items']);
    $r72uQuote = ShippingService::cartQuote($r72uGoods, 3 * 49900, (string)CheckoutService::formState([], false)['country']);
    $r72uHtml = renderCart();
    assert_equals([[], false, false, true], [$r72uQuote['rates'], $r72uQuote['deliverable'] ?? true, str_contains($r72uHtml, I18n::t('free_shipping')), str_contains($r72uHtml, I18n::t('shipping_unavailable'))],
        'R72 medium 9: a cart of goods the store has no delivery method for says delivery is not available (was: "free shipping")');
    StoreContext::activate(StoreContext::resolve($r72uSample, null, null, 'cz', 'storefront'));
    $r72uStoresProp->setValue(null, $r72uSample);

    // R72 medium 10: a price-list paste with one bad line comes back as typed, with the reason (child process: a save redirects and exits).
    StoreContext::activate(StoreContext::resolve($r72uSample, null, null, 'default', 'storefront'));
    $r72uList = (int)(PricingAdmin::savePriceList(0, ['name' => 'R72U list', 'code' => 'r72u-list', 'currency' => 'EUR', 'customer_group_id' => '', 'priority' => '0', 'valid_from' => '', 'valid_to' => '', 'active' => '1'])['id'] ?? 0);
    $r72uSaved = PricingAdmin::savePrices($r72uList, ['prices' => 'R72U-PRICED | 1 | 18.00']);
    assert_true($r72uList > 0 && $r72uSaved['ok'], 'R72 medium 10: the price list and its first price are saved (' . ($r72uSaved['message'] ?? '') . ')');
    $r72uChild = test_fixture_path('r72-store-ux-child') . '.php';
    file_put_contents($r72uChild, <<<'PHP'
<?php
[, $root, $dbPath, $listId] = $argv;
require $root . '/src/autoload.php';
$db = new PDO('sqlite:' . $dbPath);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
Db::init($db, 'sqlite');
I18n::setLocale('en');
$stores = json_decode((string)file_get_contents($root . '/stores.example.json'), true);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores);
StoreContext::activate(StoreContext::resolve($stores, null, null, 'default', 'storefront'));
foreach (['Shared', 'Taxonomy', 'PricingRules'] as $module) require_once $root . "/src/Entrypoints/Admin/{$module}.php";
Security::sessionStart();
$_SESSION = ['csrf_token' => 'r72u'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_GET = ['id' => $listId];
$_POST = ['csrf_token' => 'r72u', 'prices' => "R72U-PRICED | 1 | 17.00\r\nR72U-EUR-ONLY | 1 | 15.00\r\nR72U-NO-SUCH-SKU | 1 | 3.00"];
register_shutdown_function(static function (): void {
    if (!defined('R72U_DONE')) echo 'R72URESULT' . json_encode(['outcome' => 'redirected', 'flash' => $_SESSION['flash'] ?? null]);
});
handlePriceListPrices();
ob_start();
pagePriceLists();
$page = (string)ob_get_clean();
define('R72U_DONE', true);
echo 'R72URESULT' . json_encode(['outcome' => 'shown', 'flash' => $_SESSION['flash'] ?? null,
    'textarea' => preg_match('~<textarea id="pl-prices"[^>]*>(.*?)</textarea>~s', $page, $m) ? html_entity_decode($m[1], ENT_QUOTES) : null]);
PHP);
    $r72uOut = [];
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $r72uChild, $r72uRoot, $r72uDbPath, (string)$r72uList])) . ' 2>&1', $r72uOut);
    $r72uRaw = implode("\n", $r72uOut);
    $r72uAt = strrpos($r72uRaw, 'R72URESULT');
    $r72uResult = $r72uAt === false ? ['raw' => substr($r72uRaw, 0, 600)] : (array)json_decode(substr($r72uRaw, $r72uAt + 10), true);
    assert_equals(['shown', "R72U-PRICED | 1 | 17.00\nR72U-EUR-ONLY | 1 | 15.00\nR72U-NO-SUCH-SKU | 1 | 3.00", true],
        [$r72uResult['outcome'] ?? null, $r72uResult['textarea'] ?? null, !empty($r72uResult['flash'])],
        'R72 medium 10: a paste refused for one line is shown again as typed, with the reason (was: the saved prices reloaded, the paste lost) ' . json_encode($r72uResult));
    assert_equals("R72U-PRICED | 1 | 18.00", PricingAdmin::priceLines($r72uList), 'R72 medium 10: nothing of the refused paste is saved');
    @unlink($r72uChild);
} finally {
    $GLOBALS['t'] = $r72uGlobalT;
    $_SESSION = $r72uSession;
    I18n::setLocale($r72uLocale);
    $r72uStoresProp->setValue(null, $r72uSavedStores);
    StoreContext::activate($r72uPrevious);
    Db::init($r72uSavedDb, $r72uSavedDriver);
    $r72uDb = null;
    foreach (['', '-wal', '-shm', '.lock'] as $r72uSuffix) @unlink($r72uDbPath . $r72uSuffix);
}

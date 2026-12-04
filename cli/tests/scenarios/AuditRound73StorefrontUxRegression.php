<?php

// R73 (review round 31, medium 8 and lows 18, 21, 22, 23): storefront UX.
// - Medium 8: a cart with a product not sold in the store's currency next to one that is (SK cart opened in the CZ store)
//   offered the checkout, listed the phone at "0 Kč" and the order said "products in different currencies"; the reason
//   sat in the price column a phone hides.
// - Low 18: a cart with nothing to order, and the JS checkout without a delivery method, read "Free shipping".
// - Low 21: the credit-limit notice for purchase on invoice was only server-rendered (the JSON payment methods lacked it).
// - Low 22: the erase word needed its diacritics ("VYMAZAT" refused) and the message said "in capitals".
// (Low 23, the withdrawal IBAN field, is checked in AuditRound71WithdrawalRegression with its form.)
echo "\n--- R73 storefront UX: not sold here, no delivery, invoice credit notice, erase word ---\n";

$r73uRoot = dirname(TEST_CLI_DIR);
$r73uSample = json_decode((string)file_get_contents($r73uRoot . '/stores.example.json'), true);
$r73uSample['stores']['cz']['legal']['iban'] = 'CZ65 0800 0000 1920 0014 5399';
$r73uStoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
[$r73uSavedStores, $r73uPrevious, $r73uLocale, $r73uSession, $r73uGlobalT, $r73uGet] = [$r73uStoresProp->getValue(), StoreContext::current(), I18n::locale(), $_SESSION ?? [], $GLOBALS['t'] ?? null, $_GET];
[$r73uSavedDb, $r73uSavedDriver] = [Db::get(), Db::driver()];
$r73uDbPath = test_fixture_path('r73-store-ux');
$r73uDb = new PDO('sqlite:' . $r73uDbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$r73uFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 storefront {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
try {
    (new Migrator($r73uDb, $r73uRoot . '/migrations', $r73uDbPath . '.lock'))->apply(static fn($m) => null);
    Db::init($r73uDb, 'sqlite');
    $r73uStoresProp->setValue(null, $r73uSample);
    ConsentService::setDefinitionsForTesting([]);
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    I18n::setLocale('cs');
    foreach ([[97931, 'R73U-PHONE', 'R73U Phone', 5], [97932, 'R73U-SHIRT', 'R73U Shirt', 5], [97933, 'R73U-GONE', 'R73U Sold out', 0]] as [$r73uId, $r73uSku, $r73uName, $r73uStock]) {
        $r73uDb->prepare("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy, weight_g)
            VALUES (?, 'default', 1, ?, ?, ?, 'simple', 2000, 'eur', 'active', ?, 'deny', 500)")->execute([$r73uId, $r73uName, strtolower($r73uSku), $r73uSku, $r73uStock]);
    }
    $r73uDb->exec("INSERT INTO price_lists (store_id, code, name, currency, customer_group_id, priority, active) VALUES ('cz', 'r73u-czk', 'Ceník CZK', 'CZK', NULL, 0, 1)");
    $r73uList = (int)$r73uDb->lastInsertId();
    foreach ([97932, 97933] as $r73uId) $r73uDb->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, ?, NULL, 1, 49900)')->execute([$r73uList, $r73uId]);
    StoreContext::activate(StoreContext::resolve($r73uSample, null, null, 'cz', 'storefront'));
    if (!function_exists('renderCart')) require_once $r73uRoot . '/src/Entrypoints/Storefront/CheckoutPages.php';
    if (!function_exists('checkoutExecute')) require_once $r73uRoot . '/src/Http/ApiHandlers.php';
    $GLOBALS['t'] = static fn(string $key): string => I18n::t($key);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.9.73';
    Security::sessionStart();
    $r73uLine = static fn(int $id): array => ['product_id' => $id, 'variant_id' => null, 'qty' => 1];
    $r73uNamed = sprintf(I18n::t('cart.not_sold_here_lines'), '„R73U Phone“');

    // Medium 8: the phone (no CZK price) first, then the shirt (499 Kč).
    $_SESSION = ['csrf_token' => 'r73u', 'cart' => ['p_97931' => $r73uLine(97931), 'p_97932' => $r73uLine(97932)]];
    $r73uCart = Cart::enriched();
    assert_equals(['czk', 49900], [strtolower((string)$r73uCart['currency']), (int)$r73uCart['subtotal']],
        'R73 medium 8: the cart is in koruna and its subtotal is the shirt (the phone not sold here counts for nothing)');
    $r73uHtml = renderCart();
    preg_match('~<tr><td><a href="[^"]*" class="prod-name">R73U Phone</a>.*?</tr>~s', $r73uHtml, $r73uRow);
    $r73uRow = $r73uRow[0] ?? '';
    assert_equals([false, true, true, true, false], [
        str_contains($r73uHtml, 'class="btn-checkout"'), str_contains($r73uHtml, htmlspecialchars($r73uNamed, ENT_QUOTES)) || str_contains($r73uHtml, $r73uNamed),
        str_contains($r73uHtml, I18n::price(49900, 'czk')),
        (bool)preg_match('~class="prod-sku">R73U-PHONE</div><div class="cart-unavailable">' . preg_quote(I18n::t('cart.unavailable_currency'), '~') . '</div>~', $r73uRow),
        (bool)preg_match('~<td class="col-price">[^<]*<span class="cart-unavailable">~', $r73uRow)],
        'R73 medium 8: the cart offers no checkout, names the line to remove, and shows why under the product name (the price column is hidden at 375 px) — was: "K pokladně", the reason in td.col-price');
    try {
        $r73uCheckout = renderCheckout();
        $r73uOutcome = str_contains($r73uCheckout, htmlspecialchars($r73uNamed, ENT_QUOTES)) || str_contains($r73uCheckout, $r73uNamed) ? 'named' : 'other page';
    } catch (Throwable $e) {
        $r73uOutcome = get_class($e) . ': ' . $e->getMessage();
    }
    assert_equals('named', $r73uOutcome, 'R73 medium 8: the checkout page of such a cart names the line not sold here (was: the form with "R73U Phone … 0 Kč")');
    $r73uRefused = checkoutExecute(['name' => 'R73U Buyer', 'email' => 'r73u@example.test', 'phone' => '+420 601 123 456', 'street' => 'Václavské nám. 1', 'city' => 'Praha',
        'zip' => '11000', 'country' => 'CZ', 'payment_method' => 'bank_transfer']);
    http_response_code(200);
    assert_equals(['checkout.error.not_sold_here', $r73uNamed], [$r73uRefused['error_code'] ?? null, $r73uRefused['error'] ?? null],
        'R73 medium 8: the order names the line not sold here (was: 422 "products in different currencies")');
    // R74 (review round 32, low 17): saved for later, as the cart advises, the phone says it is not sold here, without a euro price.
    $r74uSaved = SavedForLater::saveFromCart('p_97931');
    $r74uRow = array_values(array_filter(SavedForLater::view(null, '/cart', 'r73u')['items'], static fn(array $item): bool => $item['sku'] === 'R73U-PHONE'))[0] ?? [];
    assert_equals([true, I18n::t('cart.unavailable_currency'), '', false], [$r74uSaved['ok'] ?? null, $r74uRow['unavailable'] ?? null, $r74uRow['price'] ?? null, $r74uRow['can_move'] ?? null],
        'R74 low 17: a line saved for later that this store does not sell says so, without a price in euros (was: "Momentálně nedostupné", 142,69 € in the CZK store)');
    SavedForLater::clear();

    // A sold-out line is not in the checkout summary (was: "R73U Sold out … 0 Kč").
    $_SESSION = ['csrf_token' => 'r73u', 'cart' => ['p_97932' => $r73uLine(97932), 'p_97933' => $r73uLine(97933)]];
    try {
        $r73uCheckout = renderCheckout();
        $r73uSummary = [str_contains($r73uCheckout, 'R73U Shirt'), str_contains($r73uCheckout, 'R73U Sold out')];
    } catch (Throwable $e) {
        $r73uSummary = [get_class($e) . ': ' . $e->getMessage()];
    }
    assert_equals([true, false], $r73uSummary, 'R73 medium 8: the checkout summary lists what is ordered, not a sold-out line at 0 Kč');

    // Low 18: nothing to order is no "free shipping".
    $_SESSION = ['csrf_token' => 'r73u', 'cart' => ['p_97931' => $r73uLine(97931)]];
    $r73uHtml = renderCart();
    assert_equals([false, true], [str_contains($r73uHtml, I18n::t('free_shipping')), str_contains($r73uHtml, I18n::t('cart.nothing_to_order'))],
        'R73 low 18: a cart with nothing to order shows no "free shipping" (was: "Doprava zdarma" over a phone not sold here)');

    // Low 21: the JSON payment methods carry the credit-limit notice of a company buyer.
    StoreContext::activate(StoreContext::resolve($r73uSample, null, null, 'default', 'storefront'));
    I18n::setLocale('en');
    $r73uDb->exec("UPDATE payment_methods SET active = 1, min_amount = 0, max_amount = NULL, fixed_fee = 0 WHERE store_id = 'default' AND code = 'invoice'");
    $r73uDb->exec("INSERT INTO payment_method_countries (store_id, method_code, country) SELECT 'default', 'invoice', 'SK' WHERE NOT EXISTS (SELECT 1 FROM payment_method_countries WHERE store_id = 'default' AND method_code = 'invoice' AND country = 'SK')");
    $r73uDb->exec("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('default', 'r73u-co', 'R73U s.r.o.', 'approved', 10000, 14, 1, 1)");
    $r73uDb->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', 'r73u-member@example.test', '!test!', 'R73U Member', ?, 'active')")->execute([(int)$r73uDb->lastInsertId()]);
    $_SESSION = ['csrf_token' => 'r73u', 'customer_id' => (int)$r73uDb->lastInsertId(), 'cart' => ['p_97932' => $r73uLine(97932)]];
    $r73uMethods = static function (int $amount): array {
        $_GET = ['country' => 'SK', 'currency' => 'eur', 'amount' => (string)$amount, 'shipping_method' => 'r73u-ship'];
        $result = apiPaymentMethods();
        return [in_array('invoice', array_column($result['methods'] ?? [], 'service_type'), true), $result['invoice_over_limit'] ?? null];
    };
    assert_equals([[true, ''], [false, I18n::format('checkout.invoice_over_limit', ['credit' => I18n::price(10000, 'eur')])]], [$r73uMethods(9000), $r73uMethods(12000)],
        'R73 low 21: the JSON payment methods say why purchase on invoice is missing over the credit left (was: only the server-rendered page)');

    // Low 18 + 21 in Chromium: the shipped storefront.js with the server-rendered checkout.
    if (getenv('R37_NODE')) {
        $r73uPage = '<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body><script>window.BareBonesStorefront = '
            . json_encode(['currency' => 'eur', 'priceFormat' => ['decimals' => 2, 'decimal' => ',', 'thousands' => ' ', 'symbol' => '€', 'position' => 'after'], 'text' => ['free' => 'Free', 'freeShipping' => I18n::t('free_shipping'), 'selectShipping' => 'Select a delivery method', 'shippingUnavailable' => I18n::t('shipping_unavailable'), 'paymentLoading' => '…', 'shippingLoading' => '…']])
            . '</script>' . Template::render('storefront/checkout', ['address_required' => true, 'subtotal_cents' => 10000, 'subtotal' => '100,00 €', 'total' => '100,00 €', 'total_cents' => 10000,
                'shipping' => '—', 'payment_fee' => 'Free', 'values' => [], 'invalid' => [], 'country_options' => [['code' => 'SK', 'name' => 'Slovakia', 'selected' => true]], 'csrf_token' => 'r73u', 't' => I18n::all()])
            . '<script src="/assets/storefront.js"></script></body></html>';
        $r73uScript = 'const fixture = ' . json_encode(['page' => $r73uPage, 'source' => file_get_contents($r73uRoot . '/themes/default/assets/storefront.js'),
            'notice' => 'R73U over the credit', 'playwright' => getenv('R37_PLAYWRIGHT') ?: '@playwright/test']) . ";\n" . file_get_contents($r73uRoot . '/tests/e2e/r73-checkout-js.cjs');
        $r73uLog = test_fixture_path('r73-store-ux-browser') . '.log';
        $r73uProc = proc_open([getenv('R37_NODE'), '-'], [0 => ['pipe', 'r'], 1 => ['file', $r73uLog, 'w'], 2 => ['file', $r73uLog, 'a']], $r73uPipes);
        fwrite($r73uPipes[0], $r73uScript);
        fclose($r73uPipes[0]);
        $r73uExit = proc_close($r73uProc);
        echo (string)file_get_contents($r73uLog);
        assert_equals(0, $r73uExit, 'R73 lows 18 and 21: Chromium — no delivery method reads "—", the invoice credit notice follows the payment methods');
        @unlink($r73uLog);
    } else {
        echo "  [SKIP] R73 Chromium: set R37_NODE and optionally R37_PLAYWRIGHT\n";
    }
} catch (Throwable $e) {
    $r73uFail('cart/checkout', $e);
} finally {
    http_response_code(200);
    $_GET = $r73uGet;
    $GLOBALS['t'] = $r73uGlobalT;
    $_SESSION = $r73uSession;
    I18n::setLocale($r73uLocale);
    $r73uStoresProp->setValue(null, $r73uSavedStores);
    StoreContext::activate($r73uPrevious);
    Db::init($r73uSavedDb, $r73uSavedDriver);
    $r73uDb = null;
    foreach (['', '-wal', '-shm', '.lock'] as $r73uSuffix) @unlink($r73uDbPath . $r73uSuffix);
}

// Low 22: the erase word with or without its diacritics, in any case; the message does not ask for capitals.
I18n::setLocale('sk');
assert_equals([true, true, true, false, false], [AccountViewModel::eraseConfirmed('VYMAZAŤ'), AccountViewModel::eraseConfirmed('VYMAZAT'), AccountViewModel::eraseConfirmed(' vymazat '),
    AccountViewModel::eraseConfirmed('DELETE'), AccountViewModel::eraseConfirmed('')],
    'R73 low 22: "VYMAZAT" confirms the erasure like "VYMAZAŤ" (was: refused, the message said capitals)');
I18n::setLocale('de');
assert_true(AccountViewModel::eraseConfirmed('loschen'), 'R73 low 22: "loschen" confirms a German erasure ("LÖSCHEN")');
assert_equals([true, true, false], [AccountViewModel::eraseConfirmed('LOESCHEN'), AccountViewModel::eraseConfirmed(' Löschen '), AccountViewModel::eraseConfirmed('LOESCHE')],
    'R74 low 16: "LOESCHEN" (ö written out) confirms a German erasure (was: refused)');
foreach (['sk' => 'veľkými', 'cs' => 'velkými', 'en' => 'uppercase', 'de' => 'Großbuchstaben', 'es' => 'mayúsculas', 'hu' => 'nagybetű', 'pl' => 'wielkimi'] as $r73uLang => $r73uCaps) {
    $r73uText = (string)((require $r73uRoot . "/lang/{$r73uLang}.php")['account.gdpr_erase_confirm_required'] ?? '');
    assert_true($r73uText !== '' && !str_contains($r73uText, $r73uCaps), "R73 low 22: the {$r73uLang} erase message does not ask for capitals ({$r73uText})");
}
I18n::setLocale($r73uLocale);

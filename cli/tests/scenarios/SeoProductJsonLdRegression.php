<?php

// Merchant-listing fields of the Product JSON-LD from the store setting seo.product (MerchantListingJsonLd): Search
// Console reported "Missing field shippingDetails (in offers)" on aeon.sk once an upgrade dropped its own copy of them.
// With the setting: shipping, return policy, condition, brand and ISBN GTIN fallbacks for printed and digital products;
// without it: the Product JSON-LD of before. Invalid parts are left out and named by the doctor.
echo "\n--- seo.product: merchant listing fields of the Product JSON-LD ---\n";

$spjFail = static function (string $what, Throwable $e): void {
    assert_true(false, "seo.product {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$spjStoresProperty = new ReflectionProperty(Bootstrap::class, 'stores');
$spjStoresBefore = Bootstrap::stores();
$spjWithSeo = static function (mixed $seo) use ($spjStoresProperty, $spjStoresBefore): void {
    $stores = $spjStoresBefore;
    unset($stores['stores']['default']['seo']);
    if ($seo !== null) $stores['stores']['default']['seo'] = $seo;
    $stores['stores']['default']['currency'] = 'eur';
    $stores['stores']['default']['legal']['country'] = 'SK';
    $spjStoresProperty->setValue(null, $stores);
    Bootstrap::initStoreContext('/', '', 'default');
};
$spjLd = static fn(int $id): array => StorefrontViewModel::product(Products::byId($id))['page']['seo']['json_ld'][0] ?? [];
// aeon.sk's live setting (bb-runtime/stores.json, 2026-12-11).
$spjAeon = ['product' => ['brand' => 'AEON', 'gtin_attribute' => 'isbn',
    'shipping' => ['country' => 'SK', 'rate_minor' => 350, 'handling_days' => [0, 0], 'transit_days' => [1, 2]],
    'return_policy' => ['days' => 14, 'method' => 'ReturnByMail', 'fees' => 'ReturnFeesCustomerResponsibility']]];

$spjCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
// Fixed ids: an auto-assigned id follows the highest fixed id of earlier scenarios and collides with later ones.
$pdo->exec("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, weight_g, attrs) VALUES
    (98921, 'default', {$spjCategory}, 'SPJ-BOOK', 'spj-book', 'simple', 'SPJ Printed Book', 2398, 'eur', 5, 'active', 'continue', 450, '{\"isbn\":\"978-80-89285-15-0\"}'),
    (98922, 'default', {$spjCategory}, 'SPJ-EBOOK', 'spj-ebook', 'digital', 'SPJ E-book', 990, 'eur', 0, 'active', 'continue', 0, '{\"isbn\":\"978-80-89285-15-0\"}'),
    (98923, 'default', {$spjCategory}, 'SPJ-FMT', 'spj-formats', 'simple', 'SPJ Book Formats', 1290, 'eur', 0, 'active', 'deny', 400, '{\"isbn\":\"978-80-89285-15-1\"}')");
$pdo->exec("INSERT INTO variants (id, product_id, sku, name, attrs, price_absolute, stock, sort_order, digital) VALUES
    (98931, 98923, 'SPJ-FMT-EBOOK', 'eBook', '{\"format\":\"eBook\"}', 499, 0, 0, 1)");
$pdo->exec("INSERT INTO digital_assets (sku, storage_path, download_name, content_type) VALUES ('SPJ-FMT-EBOOK', 'default/spj-formats.epub', 'spj-formats.epub', 'application/epub+zip')");

try {
    // --- without seo.product: the Product JSON-LD of before, key for key ---
    $spjWithSeo(null);
    $spjPlain = $spjLd(98921);
    assert_equals(['@context', '@type', 'name', 'description', 'sku', 'url', 'offers'], array_keys($spjPlain),
        'seo.product: without the setting the Product JSON-LD has no brand, GTIN or other added field');
    assert_equals(['@type', 'price', 'priceCurrency', 'availability', 'url'], array_keys((array)($spjPlain['offers'] ?? [])),
        'seo.product: without the setting the offer has no itemCondition, shippingDetails or return policy');
    $spjWithSeo([]);
    assert_equals($spjPlain, $spjLd(98921), 'seo.product: an empty seo block renders the same JSON-LD as none');
    $spjWithSeo(['product' => null]);
    assert_equals($spjPlain, $spjLd(98921), 'seo.product: seo.product null renders the same JSON-LD as none');
    $spjWithSeo('oops');
    assert_equals($spjPlain, $spjLd(98921), 'seo.product: a seo value that is no object is ignored, the page still renders');

    // --- aeon.sk's setting: a printed book ---
    $spjWithSeo($spjAeon);
    $spjBook = $spjLd(98921);
    assert_equals(['@type' => 'Brand', 'name' => 'AEON'], $spjBook['brand'] ?? null, 'seo.product: a product without a brand gets the store brand');
    assert_equals('9788089285150', $spjBook['gtin13'] ?? null, 'seo.product: the ISBN attribute with hyphens becomes gtin13');
    assert_equals('https://schema.org/NewCondition', $spjBook['offers']['itemCondition'] ?? null, 'seo.product: the offer is new by default');
    assert_equals([
        '@type' => 'OfferShippingDetails',
        'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => '3.50', 'currency' => 'EUR'],
        'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'SK'],
        'deliveryTime' => ['@type' => 'ShippingDeliveryTime',
            'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 0, 'unitCode' => 'DAY'],
            'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => 1, 'maxValue' => 2, 'unitCode' => 'DAY']],
    ], $spjBook['offers']['shippingDetails'] ?? null, 'seo.product: a printed book ships to SK for 3.50 EUR in 0 + 1-2 days');
    assert_equals([
        '@type' => 'MerchantReturnPolicy', 'applicableCountry' => 'SK',
        'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow', 'merchantReturnDays' => 14,
        'returnMethod' => 'https://schema.org/ReturnByMail', 'returnFees' => 'https://schema.org/ReturnFeesCustomerResponsibility',
    ], $spjBook['offers']['hasMerchantReturnPolicy'] ?? null, 'seo.product: a printed book can be returned by mail within 14 days');
    $spjStripped = $spjBook;
    unset($spjStripped['brand'], $spjStripped['gtin13'], $spjStripped['offers']['itemCondition'], $spjStripped['offers']['shippingDetails'], $spjStripped['offers']['hasMerchantReturnPolicy']);
    assert_equals($spjPlain, $spjStripped, 'seo.product: the setting only adds fields, every field of before keeps its value');

    // --- a digital product: free and instant, no return policy ---
    $spjEbook = $spjLd(98922);
    assert_equals(['0.00', 0, 0], [$spjEbook['offers']['shippingDetails']['shippingRate']['value'] ?? null,
        $spjEbook['offers']['shippingDetails']['deliveryTime']['transitTime']['minValue'] ?? null,
        $spjEbook['offers']['shippingDetails']['deliveryTime']['transitTime']['maxValue'] ?? null],
        'seo.product: an e-book is delivered at 0 without transit');
    assert_true(!isset($spjEbook['offers']['hasMerchantReturnPolicy']), 'seo.product: an e-book carries no return policy');
    assert_equals('9788089285150', $spjEbook['gtin13'] ?? null, 'seo.product: an e-book gets its ISBN as GTIN too');

    // --- the offered variant is a download; an ISBN with a wrong check digit is not published ---
    $spjFormats = $spjLd(98923);
    assert_equals('0.00', $spjFormats['offers']['shippingDetails']['shippingRate']['value'] ?? null, 'seo.product: a page offering its e-book variant ships at 0');
    assert_true(!isset($spjFormats['offers']['hasMerchantReturnPolicy']), 'seo.product: a page offering its e-book variant carries no return policy');
    assert_true(!isset($spjFormats['gtin13']), 'seo.product: an ISBN with a wrong check digit is not published as a GTIN');

    // --- partial and invalid settings: only the valid parts, and the doctor names the rest ---
    $spjWithSeo(['product' => ['shipping' => ['country' => 'sk', 'rate_minor' => 0], 'return_policy' => ['days' => 30, 'fees' => 'FreeReturn']]]);
    $spjPartial = $spjLd(98921);
    assert_equals([null, null, 'SK', '0.00', false], [$spjPartial['brand'] ?? null, $spjPartial['gtin13'] ?? null,
        $spjPartial['offers']['shippingDetails']['shippingDestination']['addressCountry'] ?? null,
        $spjPartial['offers']['shippingDetails']['shippingRate']['value'] ?? null, isset($spjPartial['offers']['shippingDetails']['deliveryTime'])],
        'seo.product: free shipping without delivery times; no brand or GTIN fallback unless set');
    assert_equals([30, 'https://schema.org/FreeReturn', 'SK'], [$spjPartial['offers']['hasMerchantReturnPolicy']['merchantReturnDays'] ?? null,
        $spjPartial['offers']['hasMerchantReturnPolicy']['returnFees'] ?? null, $spjPartial['offers']['hasMerchantReturnPolicy']['applicableCountry'] ?? null],
        'seo.product: a free 30-day return policy in the shipping country');
    $spjBad = ['product' => ['brand' => '', 'gtin_attribute' => 'is bn', 'item_condition' => 'Mint',
        'shipping' => ['country' => 'SVK', 'rate_minor' => 350], 'return_policy' => ['days' => 14, 'fees' => 'ReturnShippingFees']]];
    $spjWithSeo($spjBad);
    $spjInvalid = $spjLd(98921);
    assert_equals(['https://schema.org/NewCondition', false, false, false, false], [$spjInvalid['offers']['itemCondition'] ?? null,
        isset($spjInvalid['brand']), isset($spjInvalid['gtin13']), isset($spjInvalid['offers']['shippingDetails']), isset($spjInvalid['offers']['hasMerchantReturnPolicy'])],
        'seo.product: invalid parts are left out, never guessed');
    $spjWithSeo(['product' => ['shipping' => ['country' => 'SK', 'rate_minor' => 3.5]]]);
    assert_true(!isset($spjLd(98921)['offers']['shippingDetails']), 'seo.product: a rate that is not whole minor units is left out (3.5 is not 3.50 EUR)');
    $spjWithSeo(['product' => ['shipping' => ['country' => 'SK', 'rate_minor' => 350, 'transit_days' => [3, 1]]]]);
    assert_true(!isset($spjLd(98921)['offers']['shippingDetails']), 'seo.product: a reversed day range leaves shipping out');

    assert_equals([], MerchantListingJsonLd::problems($spjAeon['product']), 'seo.product doctor: aeon.sk\'s setting is valid');
    assert_equals(5, count(MerchantListingJsonLd::problems($spjBad['product'])), 'seo.product doctor: each invalid part is named (' . implode(' | ', MerchantListingJsonLd::problems($spjBad['product'])) . ')');
    assert_equals([null, null], [Setup::seoProductCheck('default', []), Setup::seoProductCheck('default', ['seo' => []])], 'seo.product doctor: a store without the setting is not checked');
    assert_equals(['pass', 'warn', 'warn'], [Setup::seoProductCheck('default', ['seo' => $spjAeon])['status'] ?? null,
        Setup::seoProductCheck('default', ['seo' => $spjBad])['status'] ?? null, Setup::seoProductCheck('default', ['seo' => 'x'])['status'] ?? null],
        'seo.product doctor: a valid setting passes, an invalid one warns');
} catch (Throwable $e) {
    $spjFail('product JSON-LD', $e);
} finally {
    $spjStoresProperty->setValue(null, $spjStoresBefore);
    Bootstrap::initStoreContext('/', '', 'default');
}

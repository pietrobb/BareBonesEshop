<?php
/** BareBones Shop — JSON API handler functions loaded by the thin router. */

function apiUnknownAction(): array {
    http_response_code(404);
    return ['error' => 'Unknown action'];
}

function apiCategories(): array {
    $locale = I18n::locale();
    $cached = Cache::readCatalogJson(Cache::localePath($locale, 'categories.json'), 3600);
    if ($cached) return $cached;

    $tree = Categories::tree();
    // Translate & enrich
    $tree = array_map(function($cat) {
        $cat = I18n::category($cat);
        $cat = Categories::enrich($cat);
        if (!empty($cat['children'])) {
            $cat['children'] = array_map(function($child) {
                return Categories::enrich(I18n::category($child));
            }, $cat['children']);
        }
        return $cat;
    }, $tree);

    $result = ['categories' => $tree];
    Cache::writeJson(Cache::localePath($locale, 'categories.json'), $result);
    return $result;
}

function apiProducts(): array {
    $catSlug = Security::slug($_GET['cat'] ?? '');
    $page = max(1, min(Search::MAX_PAGE, Security::int($_GET['page'] ?? 1)));
    $sort = Security::slug($_GET['sort'] ?? 'price_asc');
    $filtersJson = Security::str($_GET['filters'] ?? '{}', '{}');
    $filters = json_decode($filtersJson, true, 4);
    if (!is_array($filters)) $filters = [];
    // {"attr": "value"} or {"attr": ["v1", "v2"]} only: deeper nesting used to reach a string-typed tokenizer (500).
    foreach ($filters as $values) {
        if (is_array($values) && array_filter($values, static fn($value): bool => !is_scalar($value)) !== []) {
            http_response_code(400);
            return ['error' => 'Invalid filters', 'products' => [], 'total' => 0];
        }
    }
    $priceMin = isset($_GET['price_min']) ? max(0, Security::int($_GET['price_min'])) : null;
    $priceMax = isset($_GET['price_max']) ? max(0, Security::int($_GET['price_max'])) : null;

    $cfg = require AppConfig::path(dirname(__DIR__, 2));
    $perPage = $cfg['per_page'] ?? 24;

    // Get category
    $category = Categories::bySlug($catSlug);
    if (!$category) {
        return ['error' => 'Category not found', 'products' => [], 'total' => 0];
    }

    // Personalized price lists and promotions must never share a guest cache entry.
    $locale = I18n::locale();
    $cacheable = empty($_SESSION['customer_id']) && empty($filters) && $page === 1
        && !$priceMin && !$priceMax && $sort === 'price_asc';
    if ($cacheable) {
        $cached = Cache::readCatalogJson(Cache::localePath($locale, "cat/{$catSlug}/page-1.json"), 3600);
        if ($cached) return apiPublicProducts($cached);
    }

    $data = Products::byCategory($category['id'], $page, $perPage, $sort, $filters, $priceMin, $priceMax);

    $data['products'] = array_map('apiPublicProduct', Products::enrichMany(array_map([I18n::class, 'product'], $data['products'])));

    $data['category'] = Categories::enrich(I18n::category($category));

    if ($cacheable) {
        Cache::writeJson(Cache::localePath($locale, "cat/{$catSlug}/page-1.json"), $data);
    }

    return $data;
}

/**
 * R57 (review round 22, S1): a product as the storefront API returns it, without the raw filter_tags and translations
 * columns (filter tags written before R56 still carried admin-only attribute values, e.g. a paid file's URL). Applied to
 * cached responses too, which older versions wrote with them.
 */
function apiPublicProduct(mixed $product): mixed {
    if (!is_array($product)) return $product;
    unset($product['filter_tags'], $product['translations']);
    // R58 (review round 23, low): and without admin-only attributes, also in a cached response written before R56 or under
    // a spelling the check missed then ("download  url"). Was: a cached product returned its attrs/attributes as cached.
    if (is_array($product['attrs'] ?? null)) $product['attrs'] = CatalogAttributes::publicMap($product['attrs']);
    if (is_array($product['attributes'] ?? null)) $product['attributes'] = CatalogAttributes::publicRows($product['attributes']);
    return $product;
}

/** @param array<string, mixed> $data a response with a products list */
function apiPublicProducts(array $data): array {
    if (is_array($data['products'] ?? null)) $data['products'] = array_map('apiPublicProduct', $data['products']);
    return $data;
}

function apiProduct(): array {
    $slug = Security::slug($_GET['slug'] ?? '');
    if (!$slug) return ['error' => 'Missing slug'];

    $locale = I18n::locale();

    // Personalized prices must neither read nor populate the shared guest cache.
    $cacheable = empty($_SESSION['customer_id']);
    if ($cacheable) {
        $cached = Cache::readCatalogJson(Cache::localePath($locale, "product/{$slug}.json"), 3600);
        if ($cached) return ['product' => apiPublicProduct($cached['product'] ?? null)] + $cached;
    }

    $product = Products::bySlug($slug);
    if (!$product) return ['error' => 'Product not found'];

    $product = apiPublicProduct(Products::enrich(I18n::product($product)));
    $product['variants'] = Products::variants($product['id']);
    $product['attributes'] = Products::attrs($product['id']);

    $result = ['product' => $product];

    if ($cacheable) Cache::writeJson(Cache::localePath($locale, "product/{$slug}.json"), $result);
    return $result;
}

function apiSearch(): array {
    $q = trim(Security::str($_GET['q'] ?? ''));
    $page = max(1, min(Search::MAX_PAGE, Security::int($_GET['page'] ?? 1)));

    if (strlen($q) < 2) {
        return ['products' => [], 'total' => 0, 'query' => $q];
    }

    $data = Adapters::search()->search($q, ['page' => $page]);
    $data['products'] = array_map('apiPublicProduct', Products::enrichMany(array_map([I18n::class, 'product'], $data['products'])));

    return $data;
}

function apiSearchSuggest(): array {
    $q = trim(Security::str($_GET['q'] ?? ''));
    if (strlen($q) < 2) return [];
    // url: the store-aware product link, so the theme never builds paths itself.
    return array_map(static fn(array $row): array => $row + ['url' => StorefrontViewModel::productUrl((string)($row['slug'] ?? ''))], Adapters::search()->suggest($q, 5));
}

function apiValidateCoupon(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $code = trim(Security::str($input['code'] ?? ''));
    $subtotal = Security::int($input['subtotal'] ?? 0);
    $email = Security::email($input['email'] ?? '') ?? null;

    if (!$code) return ['valid' => false, 'error' => 'Coupon code is required'];
    if (!CheckoutService::couponAttemptAllowed()) {
        http_response_code(429);
        return ['valid' => false, 'error' => 'Too many attempts'];
    }

    // Same inputs and rules as checkout: the cart's available goods, its automatic promotions, then the coupon.
    $items = array_values(array_filter(Cart::enriched()['items'] ?? [], static fn(array $item): bool => $item['available'] ?? true));
    if ($items) $subtotal = (int)array_sum(array_column($items, 'total'));
    $promotionDiscount = 0;
    $cartCurrency = $items ? strtolower((string)($items[0]['currency'] ?? 'eur')) : null;
    $autoRules = Pricing::autoCartRules($subtotal, $items, !empty($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : null, $cartCurrency);
    foreach ($autoRules as $rule) {
        $promotionDiscount += max(0, (int)($rule['discount'] ?? 0));
    }
    $result = CheckoutService::couponFor($code, $subtotal, $promotionDiscount, $email, $cartCurrency ?? StoreContext::current()->currency(), $items, $autoRules);
    if (!Pricing::couponApplies($result)) {
        // Unknown, expired, not yet valid and already used codes look the same; the minimum order and the products a
        // coupon is limited to are only checked for an otherwise valid code.
        return ['valid' => false, 'error' => in_array($result['error'] ?? '', ['Minimum order not met', 'Not for these products'], true) ? $result['error'] : 'Invalid coupon'];
    }
    $combined = Pricing::combineDiscounts((int)$result['discount'], (string)($result['stacking'] ?? 'stack'), $promotionDiscount);
    if ((int)$result['discount'] > 0 && $combined['coupon'] === 0) {
        return ['valid' => false, 'error' => 'Coupon cannot be combined with the current promotion'];
    }

    return [
        'valid'    => true,
        'code'     => $code,
        'discount' => $combined['coupon'],
        'free_shipping' => !empty($result['free_shipping']),
        'name'     => $result['name'] ?? $code,
    ];
}

function apiReviewSubmit(): array {
    $input = json_decode((string)file_get_contents('php://input'), true);
    $result = reviewSubmitResult(is_array($input) ? $input : $_POST);
    // The product page form also works without JavaScript: a plain form POST that names its product page
    // goes back there (303) with a flash message instead of showing this JSON.
    $returnTo = !is_array($input) ? Security::safeLocalPath($_POST['return_to'] ?? '', '') : '';
    if ($returnTo !== '' && str_starts_with($returnTo, '/')) {
        $_SESSION['review_flash'] = ['ok' => !empty($result['ok']), 'error' => (string)($result['error'] ?? '')];
        http_response_code(303);
        header('Location: ' . $returnTo . '#reviews');
    }
    return $result;
}

function reviewSubmitResult(array $input): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }
    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }
    // Stricter throttle than the generic api bucket — review POSTs are a spam target.
    // Reviews are moderated (always land pending), so a modest per-minute/IP cap suffices.
    if (!Security::rateLimit('review_submit', 20)) {
        http_response_code(429);
        return ['ok' => false, 'error' => 'rate_limited'];
    }

    $productId = Security::int($input['product_id'] ?? 0);
    $product = $productId > 0 ? Products::byId($productId) : null;
    // Only products shoppers can see may collect reviews (not drafts or archived ones).
    if (!$product || ($product['status'] ?? '') !== 'active') {
        return ['ok' => false, 'error' => 'invalid_product'];
    }

    $data = [
        'rating' => Security::int($input['rating'] ?? 0),
        'title'  => Security::str($input['title'] ?? ''),
        'body'   => Security::str($input['body'] ?? ''),
    ];

    // Logged-in customer: attribute the review and use the account name.
    $customerId = (int)($_SESSION['customer_id'] ?? 0);
    if ($customerId > 0) {
        $data['customer_id'] = $customerId;
        $c = Customers::byId($customerId);
        $data['author_name'] = trim((string)($c['name'] ?? '')) !== ''
            ? mb_substr(trim((string)$c['name']), 0, Reviews::MAX_AUTHOR)
            : Security::str($input['author_name'] ?? '');
    } else {
        $data['author_name'] = Security::str($input['author_name'] ?? '');
    }

    $error = Reviews::validationError($productId, $data);
    if ($error !== null) return ['ok' => false, 'error' => $error];
    // One review per product per customer within the window. Guests are keyed by their session
    // (one IP can be a whole office or a CDN edge) plus a coarse per-IP cap. Check first and record
    // only an accepted review, so refused retries never extend the block.
    $buckets = reviewDuplicateBuckets($productId, $customerId);
    foreach ($buckets as [$bucket, $max, $bindIp]) {
        if (!Security::rateLimitAllows($bucket, $max, Reviews::DUPLICATE_WINDOW, $bindIp)) {
            http_response_code(429);
            header('Retry-After: ' . Reviews::DUPLICATE_WINDOW);
            return ['ok' => false, 'error' => 'duplicate_review'];
        }
    }

    [$ok, $id, $err] = Reviews::submit($productId, $data);
    if (!$ok) {
        return ['ok' => false, 'error' => $err];
    }
    foreach ($buckets as [$bucket, , $bindIp]) {
        Security::rateLimitRecord($bucket, $bindIp);
    }
    // Reviews always land as pending — never visible until an admin approves.
    return ['ok' => true, 'id' => $id, 'status' => 'pending'];
}

/**
 * Duplicate-review buckets as [action, max hits per Reviews::DUPLICATE_WINDOW, bind to client IP].
 * Customers: one per account. Guests: one per session and Reviews::GUEST_IP_CAP per client IP
 * (without a session, only the IP cap applies). $sessionId defaults to the active session's id.
 *
 * @return list<array{0:string,1:int,2:bool}>
 */
function reviewDuplicateBuckets(int $productId, int $customerId, ?string $sessionId = null): array {
    if ($customerId > 0) {
        return [['review_once_' . $productId . '_c' . $customerId, 1, false]];
    }
    $buckets = [];
    $sid = $sessionId ?? (session_status() === PHP_SESSION_ACTIVE ? (string)session_id() : '');
    if ($sid !== '') {
        $buckets[] = ['review_once_' . $productId . '_s' . hash('sha256', $sid), 1, false];
    }
    $buckets[] = ['review_once_' . $productId . '_ip', Reviews::GUEST_IP_CAP, true];
    return $buckets;
}

function apiWishlist(): array {
    // Read-only: current owner's saved product ids + count.
    return [
        'ok'    => true,
        'ids'   => Wishlist::ids(),
        'count' => Wishlist::count(),
    ];
}

function apiWishlistToggle(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }
    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $productId = Security::int($input['product_id'] ?? 0);
    $product = $productId > 0 ? Products::byId($productId) : null;
    // Adding needs an active product; removing an entry whose product was since archived stays possible.
    if (!$product || (($product['status'] ?? '') !== 'active' && !Wishlist::has($productId))) {
        return ['ok' => false, 'error' => 'invalid_product'];
    }

    $state = Wishlist::toggle($productId);
    return [
        'ok'      => true,
        'state'   => $state,            // 'added' | 'removed'
        'in_list' => $state === 'added',
        'count'   => Wishlist::count(),
    ];
}

function apiFilters(): array {
    $catSlug = Security::slug($_GET['cat'] ?? '');
    $category = Categories::bySlug($catSlug);
    if (!$category) return ['filters' => []];

    $locale = I18n::locale();
    $cached = Cache::readCatalogJson(Cache::localePath($locale, "cat/{$catSlug}/filters.json"), 3600);
    // R58 (review round 23, low): a cached answer is filtered as a fresh one, without the admin-only attributes.
    if ($cached) return ['filters' => array_values(array_filter((array)($cached['filters'] ?? []),
        static fn(mixed $filter): bool => is_array($filter) && !CatalogAttributes::isAdminOnly((string)($filter['attr_name'] ?? ''))))] + $cached;

    $raw = Products::filterValues($category['id']);

    // Translate labels
    $filters = [];
    foreach ($raw as $attrName => $options) {
        $filters[] = [
            'attr_name' => $attrName,
            'label'     => I18n::attrLabel($attrName),
            'options'   => array_map(function($opt) use ($attrName) {
                return [
                    'value' => $opt['value'],
                    'label' => I18n::attr($attrName, $opt['value']),
                    'count' => $opt['count'],
                ];
            }, $options),
        ];
    }

    $result = ['filters' => $filters];
    Cache::writeJson(Cache::localePath($locale, "cat/{$catSlug}/filters.json"), $result);
    return $result;
}

function apiCart(): array {
    return Cart::enriched();
}

function apiCartAdd(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $productId = Security::int($input['product_id'] ?? 0);
    $variantId = isset($input['variant_id']) ? Security::int($input['variant_id']) : 0;
    $qty = max(1, min(99, Security::int($input['qty'] ?? 1)));

    if ($productId <= 0) {
        return ['error' => 'Invalid product'];
    }

    // Same validation as the storefront form: a product with variants needs one of its own variants.
    $result = Cart::addValidated($productId, $variantId > 0 ? $variantId : null, $qty);
    if (!$result['ok']) {
        if ($result['error'] === 'product_invalid') return ['error' => 'Product not found'];
        http_response_code($result['error'] === 'variant_required' ? 422 : 409);
        return ['error' => I18n::t($result['error']), 'code' => $result['error']];
    }

    return ['success' => true, 'cart' => apiCart()];
}

function apiCartUpdate(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $key = is_array($input) ? ($input['key'] ?? '') : '';
    if (!is_string($key) || !preg_match('/^(p|v)_\d{1,10}$/', $key)) {
        http_response_code(400);
        return ['error' => 'Invalid cart key'];
    }
    $qty = min(99, Security::int($input['qty'] ?? 0));

    Cart::update($key, $qty);

    return ['success' => true, 'cart' => apiCart()];
}

function apiCartRestore(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }

    // R18: a restore holds at most Cart::MAX_RESTORE_LINES entries; a body far beyond that is not even decoded.
    $body = (string)file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($body) > 65536) {
        http_response_code(413);
        return ['error' => 'Cart too large'];
    }
    $input = json_decode($body, true) ?? [];
    if (!is_array($input)) return ['error' => 'Invalid data'];

    Cart::restore($input);

    return ['success' => true, 'cart' => apiCart()];
}

function apiCartEnriched(): array {
    return Cart::enriched();
}

function apiShippingMethods(): array {
    return apiShippingRates();
}

function apiShippingRates(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    $country = strtoupper(trim(Security::str($_GET['country'] ?? StoreContext::current()->marketCountry())));
    if (!preg_match('/^[A-Z]{2}$/', $country)) {
        return ['error' => 'Invalid country'];
    }
    // A goods amount of 0 (a coupon covering the whole cart) is a real amount, not a missing one.
    $subtotalGiven = isset($_GET['subtotal']) && $_GET['subtotal'] !== '';
    $subtotal = Security::int($_GET['subtotal'] ?? 0);
    // Priced in the order's VAT scenario (country + optional buyer VAT ID): reverse charge and export are charged net.
    $vat = CheckoutService::previewVatContext($country, apiPreviewVatId(), '', apiPreviewBillingCountry(), apiPreviewCompany(), apiPreviewResidence());
    $cart = Cart::enriched($vat['context']);
    $cart['items'] = CheckoutService::availableItems($cart['items'] ?? []); // weight, units and promotions of what checkout orders
    if (cartIsDigitalOnly($cart['items'])) {
        return [
            'country' => $country,
            'vat_scenario' => (string)$vat['scenario']['scenario'],
            'vat_id_notice' => CheckoutService::vatIdNotice($vat, (string)$vat['scenario']['scenario']),
            'goods_subtotal' => (int)($cart['subtotal'] ?? 0),
            'weight_g' => 0,
            'volume_cm3' => 0,
            'delivery_type' => 'digital',
            'methods' => shippingMethodsWithDeliveryLabel([digitalDeliveryRate()]),
        ];
    }
    $weightG = Security::int($_GET['weight_g'] ?? 0);
    $volumeCm3 = Security::int($_GET['volume_cm3'] ?? 0);
    $cod = !empty($_GET['cod']) && $_GET['cod'] !== '0';

    if ($weightG <= 0) {
        $metrics = shippingCartMetrics($cart['items']);
        $subtotal = $subtotalGiven ? $subtotal : (int)($cart['subtotal'] ?? 0);
        $weightG = $metrics['weight_g'];
        $volumeCm3 = $metrics['volume_cm3'];
    }

    $physicalQty = ShippingService::physicalQuantity($cart['items']);
    $methods = ShippingService::calculateRates($country, $weightG, $subtotal, $cod, $volumeCm3, $physicalQty, isset($cart['currency']) ? (string)$cart['currency'] : null);
    // An automatic free-shipping promotion waives the carriage as checkout does: cash on delivery keeps its surcharge.
    $customerId = (int)($_SESSION['customer_id'] ?? 0);
    if (CheckoutService::discountPreview(CheckoutService::acceptedCoupon(), (int)($cart['subtotal'] ?? 0), null, $cart['items'], $customerId ?: null)['free_shipping']) {
        $methods = array_map(static fn(array $method): array => ['price' => ShippingService::freeShippingPrice($method)] + $method, $methods);
    }
    // As checkout bills it: the price is the carriage; a COD surcharge is listed apart (it is part of the COD payment fee).
    $methods = array_map(static fn(array $method): array => ['price' => (int)$method['price'] - CheckoutService::rateCodSurcharge($method, $cod)] + $method, $methods);
    $methods = CheckoutService::chargedQuote(['rates' => $methods], $vat, (string)($cart['currency'] ?? 'eur'))['rates'];
    $unitsToFree = ShippingService::unitsToFreeShipping($methods, $physicalQty);
    return [
        'country' => $country,
        'vat_scenario' => (string)$vat['scenario']['scenario'],
        // R66: the VAT ID's warning; another one than the page shows re-renders the checkout (storefront.js).
        'vat_id_notice' => CheckoutService::vatIdNotice($vat, (string)$vat['scenario']['scenario']),
        'goods_subtotal' => (int)($cart['subtotal'] ?? 0),
        'weight_g' => $weightG,
        'volume_cm3' => $volumeCm3,
        'physical_qty' => $physicalQty,
        'units_to_free_shipping' => $unitsToFree,
        'free_shipping_hint' => ShippingService::freeShippingHint($unitsToFree),
        'methods' => shippingMethodsWithDeliveryLabel($methods),
    ];
}

/** Buyer VAT ID of a preview request (?vat_id=), normalized like the checkout form's; '' when absent or malformed. */
function apiPreviewVatId(): string {
    $raw = is_string($_GET['vat_id'] ?? null) ? mb_substr($_GET['vat_id'], 0, 40) : '';
    $vatId = strtoupper((string)preg_replace('/[\s.-]+/', '', $raw));
    return preg_match('/^[A-Z]{2}[A-Z0-9+*]{6,14}$/', $vatId) ? $vatId : '';
}

/** R38 (low): buyer company of a preview request (?company=), checked against the VAT ID holder VIES names. */
function apiPreviewCompany(): string {
    $raw = is_string($_GET['company'] ?? null) ? mb_substr($_GET['company'], 0, 191) : '';
    return mb_check_encoding($raw, 'UTF-8') ? trim($raw) : '';
}

/** R33: billing country of a preview request (?billing_country=, a download is taxed there); '' when absent or not offered. */
function apiPreviewBillingCountry(): string {
    $country = is_string($_GET['billing_country'] ?? null) ? strtoupper(trim($_GET['billing_country'])) : '';
    return array_key_exists($country, ShippingService::billingCountries()) ? $country : '';
}

/** R39: country of residence declared in a preview request (?residence_country=, CheckoutService::digitalResidence()). */
function apiPreviewResidence(): string {
    $country = is_string($_GET['residence_country'] ?? null) ? strtoupper(trim($_GET['residence_country'])) : '';
    return preg_match('/^[A-Z]{2}$/', $country) ? $country : '';
}

/** Rates with their localized delivery time (delivery_label) next to the raw delivery_days. */
function shippingMethodsWithDeliveryLabel(array $methods): array {
    return array_map(static fn(array $method): array => $method + ['delivery_label' => ShippingService::deliveryLabel($method['delivery_days'] ?? '')], $methods);
}

function apiPaymentMethods(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    $country = strtoupper(trim(Security::str($_GET['country'] ?? StoreContext::current()->marketCountry())));
    if (!preg_match('/^[A-Z]{2}$/', $country)) {
        return ['error' => 'Invalid country'];
    }
    $amount = Security::int($_GET['amount'] ?? 0);
    $shippingMethod = Security::code($_GET['shipping_method'] ?? '');
    // Fees as the order charges them in its VAT scenario (country + optional buyer VAT ID).
    $vat = CheckoutService::previewVatContext($country, apiPreviewVatId(), $shippingMethod, apiPreviewBillingCountry(), apiPreviewCompany(), apiPreviewResidence());
    $cart = Cart::enriched($vat['context']);
    $cart['items'] = CheckoutService::availableItems($cart['items'] ?? []);
    // R69 (review round 28, low): without one, the cart's currency (the charged one), else the store's (was: EUR).
    $currency = strtolower(trim(Security::str($_GET['currency'] ?? ($cart['items'][0]['currency'] ?? StoreContext::current()->currency()))));
    if (!preg_match('/^[a-z]{3}$/', $currency)) {
        return ['error' => 'Invalid currency'];
    }
    $digitalOnly = cartIsDigitalOnly($cart['items']);
    if ($digitalOnly) {
        $shippingMethod = 'digital';
        // The goods amount after discounts is respected (0 = a coupon covers the cart); only a missing one falls back to the cart.
        if (!isset($_GET['amount']) || $_GET['amount'] === '') $amount = (int)($cart['subtotal'] ?? 0);
    }
    $customerId = (int)($_SESSION['customer_id'] ?? 0);
    $methods = $digitalOnly && $amount === 0
        ? [freeDigitalPayment()]
        : PaymentService::availableMethods($country, $currency, $amount, $shippingMethod, $customerId > 0 ? $customerId : null);
    // R68 (review round 27, low): a Z-BOX chosen in the Packeta widget (pickup_group, as the widget reported it) is offered no
    // cash on delivery the sender cannot send there; the order checks the point itself again (ShippingService::pickupCodError()).
    $zbox = !$digitalOnly && ($_GET['pickup_group'] ?? '') === 'zbox' && !PacketaSettings::codAllowedAt(['group' => 'zbox']);
    if ($digitalOnly || $zbox) {
        $methods = array_values(array_filter($methods, static fn(array $method): bool => ($method['service_type'] ?? '') !== 'cod'));
    }
    $methods = CheckoutService::chargedFees($methods, $vat);
    // With the selected rate's price (?shipping=, in amount) each method also carries the shipping the order charges
    // with it; cash on delivery bills the carrier's COD surcharge (kept under free shipping) inside its one COD fee
    // (cod_surcharge = the part of the fee that is the carrier's), priced on the amount including it.
    $shipping = !$digitalOnly && $shippingMethod !== '' && is_string($_GET['shipping'] ?? null) && $_GET['shipping'] !== ''
        ? max(0, Security::int($_GET['shipping'])) : null;
    if ($shipping !== null) {
        $goods = max(0, $amount - $shipping);
        $freeShipping = CheckoutService::discountPreview(CheckoutService::acceptedCoupon(), (int)($cart['subtotal'] ?? 0), null, $cart['items'], $customerId ?: null)['free_shipping'];
        foreach ($methods as &$method) {
            $method['shipping'] = $shipping;
            if (($method['service_type'] ?? '') !== 'cod') continue;
            $preview = CheckoutService::paymentPreview($cart['items'], $goods, $country, $currency, $shippingMethod, $shipping, $freeShipping, (string)$method['code'], $customerId ?: null, $vat);
            if (($preview['selected']['code'] ?? null) !== $method['code']) continue;
            $method['shipping'] = (int)$preview['shipping'];
            $method['fee'] = (int)$preview['selected']['fee'];
            $method['cod_surcharge'] = (int)($preview['selected']['cod_surcharge'] ?? 0);
        }
        unset($method);
    }

    return [
        'country' => $country,
        'vat_scenario' => (string)$vat['scenario']['scenario'],
        // R66: the VAT ID's warning; another one than the page shows re-renders the checkout (storefront.js).
        'vat_id_notice' => CheckoutService::vatIdNotice($vat, (string)$vat['scenario']['scenario']),
        'currency' => $currency,
        'amount' => $amount,
        'shipping_method' => $shippingMethod,
        'methods' => $methods,
        // R73 (review round 31, low 21): why purchase on invoice is missing, as the server-rendered checkout says it (was: the
        // method vanished without a word after a delivery change in JS).
        'invoice_over_limit' => CheckoutService::invoiceOverLimitNotice($methods, $customerId > 0 ? $customerId : null, $country, $currency, $shippingMethod, $amount,
            static fn(int $cents): string => I18n::price($cents, $currency)),
        // No method: what the buyer can do about it (another delivery, or the store's e-mail).
        'unavailable' => $methods !== [] ? '' : CheckoutService::paymentUnavailableMessage($cart['items'], $shipping !== null ? max(0, $amount - $shipping) : $amount,
            $country, $currency, $digitalOnly ? '' : $shippingMethod, $customerId > 0 ? $customerId : null),
    ];
}

function apiConsentDefinitions(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }
    $country = strtoupper(trim(Security::str($_GET['country'] ?? '')));
    $cart = Cart::enriched();
    return ['consents' => array_values(CheckoutService::consentDefinitions(preg_match('/^[A-Z]{2}$/', $country) ? $country : '', $cart['items'] ?? []))];
}

function apiCheckout(?array $runtimeConfig = null): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'Method not allowed'];
    }

    if (!Security::csrfValidate()) return checkoutRefusal('checkout_csrf_error', 403);

    if (!Security::checkoutAllowed()) return checkoutRefusal('checkout_too_many_attempts');

    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    if (!is_array($input)) return checkoutRefusal('checkout.failed', 400);
    return CheckoutService::execute($input, $runtimeConfig);
}

/**
 * A refused checkout: error_code is the stable lang key, error its message in the shopper's locale
 * (the HTML checkout shows it, JSON clients may translate error_code themselves).
 */
function checkoutRefusal(string $code, ?int $status = null, array $extra = []): array {
    if ($status !== null) http_response_code($status);
    return ['success' => false, 'error' => I18n::t($code), 'error_code' => $code] + $extra;
}

function checkoutExecute(array $input, ?array $runtimeConfig = null): array {
    // Name, contact and address fields reach e-mails, invoices and carrier labels: no control characters.
    $input = OrderAddress::flattenBillingInput($input);
    foreach (['name', 'phone', 'street', 'city', 'zip', 'company', 'billing_name', 'billing_street', 'billing_city', 'billing_zip'] as $field) {
        if (is_string($input[$field] ?? null)) $input[$field] = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $input[$field]);
    }
    // R19: a refusal names the field ("Some field is too long" did not say which).
    $label = static fn(string $field): string => str_starts_with($field, 'billing_')
        ? I18n::t('checkout_billing_heading') . ': ' . I18n::t(substr($field, 8))
        : I18n::t($field === 'company' ? 'checkout_company' : $field);
    // R33: bytes that are not UTF-8 are refused at the field; json_encode() of the address failed on them (the order
    // then kept no address on SQLite) and the billing fields ended in a generic error.
    foreach (array_keys(CheckoutService::FIELD_MAX_LENGTH) as $field) {
        if (str_starts_with($field, 'billing_') && !OrderAddress::billingRequested($input)) continue;
        // R59 (review round 24, low): a line or paragraph separator (U+2028, U+2029) is refused, as the address book does
        // (Customers::addressErrors()). Was: kept inside the street and printed on the label and the invoice.
        if (is_string($input[$field] ?? null) && (!mb_check_encoding($input[$field], 'UTF-8') || preg_match('/[\x{2028}\x{2029}]/u', $input[$field]) === 1)) {
            return ['error' => I18n::format('checkout.error.field_invalid_named', ['field' => $label($field)])]
                + checkoutRefusal('checkout.error.field_invalid', 422, ['field' => $field]);
        }
    }
    $input = CheckoutService::withoutBidiControls($input);
    // R58 (review round 23, low N2): the address and company trimmed of invisible characters (Security::typedText()), so
    // one of them alone (U+200B, U+3164, a combining mark) is missing, not a blank street on the label and the invoice.
    foreach (['street', 'city', 'zip', 'company'] as $field) {
        if (is_string($input[$field] ?? null)) $input[$field] = Security::typedText($input[$field]);
    }
    // R18: unbounded lengths reached VARCHAR(191) columns (MySQL refused the order: an incident, not a message).
    foreach (CheckoutService::FIELD_MAX_LENGTH as $field => $max) {
        if (str_starts_with($field, 'billing_') && !OrderAddress::billingRequested($input)) continue;
        if (is_string($input[$field] ?? null) && mb_strlen(trim($input[$field])) > $max) {
            return ['error' => I18n::format('checkout.error.field_too_long_named', ['field' => $label($field), 'max' => $max])]
                + checkoutRefusal('checkout.error.field_too_long', 422, ['field' => $field, 'max_length' => $max]);
        }
    }
    $name = Security::typedText(Security::str($input['name'] ?? '')); // R57 (low): invisible or combining characters alone are no name
    $email = Security::email($input['email'] ?? '');
    $phone = trim(Security::str($input['phone'] ?? ''));
    $country = strtoupper(trim(Security::str($input['country'] ?? StoreContext::current()->marketCountry())));
    if (!preg_match('/^[A-Z]{2}$/', $country)) return checkoutRefusal('checkout.error.invalid_country');
    $shippingMethod = Security::code($input['shipping_method'] ?? '');
    $paymentMethod = $input['payment_method'] ?? 'stripe';
    $loggedInCustomerId = !empty($_SESSION['customer_id']) ? (int)$_SESSION['customer_id'] : null;

    // R72 (review round 31, low 16): the refusal names the field that is wrong (was: "Name and e-mail are required" for
    // "jana@"), and a phone without digits ("abc") is refused, not printed on the carrier label.
    if (!$name) return checkoutRefusal('checkout.error.name_required', 422, ['field' => 'name']);
    if (!$email) return checkoutRefusal(trim(Security::str($input['email'] ?? '')) === '' ? 'checkout.error.email_required' : 'checkout.error.email_invalid', 422, ['field' => 'email']);
    if ($phone !== '' && !CheckoutService::phoneLooksValid($phone)) return checkoutRefusal('checkout.error.phone_invalid', 422, ['field' => 'phone']);
    // Orders per buyer: 3 placed orders in 30 minutes. Only a created order counts (its slot, reserved before Orders::create, is given back when that fails), and a
    // guest's e-mail is counted per IP: a stranger posting someone's address must not lock that buyer out of checkout.
    $checkoutSubjectIp = empty($_SESSION['customer_id']);
    $checkoutSubject = 'checkout_subject_' . ($checkoutSubjectIp ? 'email_' . hash('sha256', strtolower($email)) : 'customer_' . (int)$_SESSION['customer_id']);
    if (!Security::rateLimitAllows($checkoutSubject, 3, 1800, $checkoutSubjectIp)) {
        http_response_code(429);
        header('Retry-After: 1800');
        return checkoutRefusal('checkout_too_many_attempts');
    }

    // $cfg must be loaded here: apiCheckout is a function, the file-scope $cfg is not
    // visible (it used to be silently undefined → seller always 'SK', OSS always off,
    // admin notification never sent). Seller identity lives per-store in stores.json.
    $cfg = $runtimeConfig ?? require AppConfig::path(dirname(__DIR__, 2));
    $synthetic = SyntheticCheckout::isRequest($cfg);

    // Capture email for abandoned cart recovery — only with the shopper's reminder consent.
    if (!$synthetic) Cart::setEmail($email, CheckoutService::cartReminderConsent($input, $country));

    if (!preg_match('/^[a-z0-9_-]{2,40}$/', $paymentMethod)) return checkoutRefusal('checkout.error.invalid_payment_method');

    // VAT context — resolve scenario before enriching cart so per-line VAT is captured.
    StoreContext::current()->assertPermission('tax');
    // Company buyer: name, IČO, DIČ and IČ DPH go onto the order address the invoice is issued to.
    $buyerCompany = CheckoutService::buyerCompany($input);
    if ($buyerCompany['error'] !== null) {
        http_response_code(422);
        return ['success' => false, 'error' => $buyerCompany['error']];
    }
    // R31: another billing address than the delivery one. Shipping, pick-up points and VAT on goods keep the delivery
    // country; R33: a download is supplied where the buyer lives, the billing country.
    $billing = OrderAddress::billingFromInput($input);
    if ($billing['error'] !== null) return checkoutRefusal((string)$billing['error_code'], 422);
    $vatId = $buyerCompany['vat_id'];
    // The previews price with the same scenario (CheckoutService::vatContext), so they show what this charges. R36: the
    // sale that passes the OSS threshold (below, thresholdVat()) only re-splits the same gross; the checkout page decides
    // it as this does, the JSON previews estimate it on the cart lines (they do not know the shipping and fee chosen).
    $declaredResidence = is_string($input['residence_country'] ?? null) ? $input['residence_country'] : '';
    $vat = CheckoutService::vatContext($country, $vatId, $shippingMethod, true, CheckoutService::orderVatIdStatus($vatId), (string)($billing['address']['country'] ?? ''), (string)($buyerCompany['fields']['company'] ?? ''), $declaredResidence, CheckoutService::ipCountry(StoreContext::current()->config()));
    // R39 (low): billing and delivery countries contradict on where the buyer of an e-book lives; the checkout form asks
    // (CheckoutService::digitalResidence()). A client without that field (an older theme, the API) keeps the billing country.
    if ($vat['residence_required'] && array_key_exists('residence_country', $input)) return checkoutRefusal('checkout.error.residence_required', 422);
    [$vatContext, $vatScenario, $sellerCountry, $taxProviderCode] = [$vat['context'], $vat['scenario'], $vat['seller_country'], $vat['tax_provider']];
    [$vatIdValid, $vatIdStatus] = [$vat['vat_id_valid'], $vat['vat_id_status']];
    // R33 (low): an IČ DPH VIES answered is not valid is not printed on the invoice as the buyer's VAT registration.
    // R65: one of the seller's state stays, as unverified (a domestic sale).
    $buyerCompany['fields'] = CheckoutService::withoutInvalidVatId($buyerCompany['fields'], $vatIdStatus, $sellerCountry);
    $taxProvider = Adapters::tax($taxProviderCode);
    if ($vatId !== '') {
        // Persist VAT ID on logged-in customer so future orders remember it
        Security::sessionStart();
        if (!empty($_SESSION['customer_id'])) {
            Customers::update((int)$_SESSION['customer_id'], [
                'vat_id'           => $vatId,
                'vat_country'      => substr($vatId, 0, 2),
                // R23: stored in UTC like every timestamp (I18n::dateTime reads it as UTC; local time showed it hours off).
                'vat_validated_at' => $vatIdValid ? gmdate('Y-m-d H:i:s') : null,
            ]);
        }
    }

    // Cart preview and the immutable order snapshot use the same canonical
    // provider inputs. No downstream consumer resolves the scenario again.
    $cart = Cart::enriched($vatContext);
    if (empty($cart['items'])) return checkoutRefusal('cart_empty');
    $availableItems = array_values(array_filter($cart['items'], static fn(array $item): bool => $item['available'] ?? true));
    // A line not priced in the store's currency is refused, never silently left out of the order. R73 (review round 31,
    // medium 8): named, as the cart names it (was: "different currencies" for a product this store does not sell at all).
    $notSoldHere = CheckoutService::notSoldHereMessage($cart['items']);
    if ($notSoldHere !== '') return ['error' => $notSoldHere] + checkoutRefusal('checkout.error.not_sold_here', 422);
    // One order is charged in one currency; a mixed cart is refused, never summed into the first line's currency.
    if (count(array_unique(array_map(static fn(array $item): string => strtolower((string)($item['currency'] ?? 'eur')), $availableItems))) > 1) {
        return checkoutRefusal('checkout.error.mixed_currency', 422);
    }
    if (empty($availableItems)) return checkoutRefusal('checkout.error.no_available_items');
    $cart['items'] = $availableItems;
    $cart['subtotal'] = array_sum(array_column($availableItems, 'total'));
    $digitalOnly = cartIsDigitalOnly($availableItems);
    if ($digitalOnly) {
        $shippingMethod = 'digital';
    } elseif (trim((string)($input['street'] ?? '')) === '' || trim((string)($input['city'] ?? '')) === '' || trim((string)($input['zip'] ?? '')) === '') {
        return checkoutRefusal('checkout.error.address_required');
    } elseif ($phone === '' && CheckoutService::phoneRequired()) {
        // Goods that travel need a phone: the carrier texts the pick-up code (aeon.sk order 33 reached its Packeta
        // point without one). An order of downloads only keeps it optional.
        return checkoutRefusal('checkout.error.phone_required', 422, ['field' => 'phone']);
    } elseif (($zip = OrderAddress::postcode(trim(Security::str($input['zip'])), $country)) === null) {
        return checkoutRefusal('checkout.error.zip_invalid', 422, ['field' => 'zip']); // R58 (low N2): SK/CZ five digits
    } elseif (!array_key_exists($country, ShippingService::destinationCountries())) {
        // Only countries the checkout offers; a wildcard zone price is not a destination by itself.
        return checkoutRefusal('checkout.error.shipping_unavailable');
    }
    $deliveryZip = $digitalOnly ? '' : $zip; // R58: a Slovak or Czech one as its five digits

    $consentContext = [
        'country' => $country,
        'product_types' => array_values(array_unique(array_column($cart['items'], 'product_type'))),
    ];
    $submittedConsents = is_array($input['consents'] ?? null) ? $input['consents'] : [];
    $consentErrors = ConsentService::validate($submittedConsents, $consentContext);
    if ($consentErrors) {
        return checkoutRefusal('checkout.consent_required', 422, ['consent_errors' => $consentErrors]);
    }

    // Automatic promotions first; the coupon is then priced on what they leave (CheckoutService::couponFor).
    $cartCurrency = strtolower((string)($cart['items'][0]['currency'] ?? 'eur'));
    $autoRules = Pricing::autoCartRules($cart['subtotal'], $cart['items'], $loggedInCustomerId, $cartCurrency);
    $promotionDiscount = 0;
    foreach ($autoRules as $rule) {
        $promotionDiscount += max(0, (int)($rule['discount'] ?? 0));
    }

    // Apply coupon if provided
    $couponCode = trim(Security::str($input['coupon_code'] ?? ''));
    $couponDiscount = 0;
    $couponStacking = 'stack';
    $couponFreeShipping = false;
    $couponLines = null; // the whole discount by line, for a coupon limited to products
    if ($couponCode) {
        $couponResult = CheckoutService::couponFor($couponCode, $cart['subtotal'], $promotionDiscount, $email, $cartCurrency, $cart['items'], $autoRules);
        if (Pricing::couponApplies($couponResult)) {
            $couponLines = $couponResult['line_discounts'] ?? null;
            $couponDiscount = (int)$couponResult['discount'];
            $couponStacking = (string)($couponResult['stacking'] ?? 'stack');
            $couponFreeShipping = !empty($couponResult['free_shipping']);
        } else {
            $couponError = CheckoutService::couponErrorKey((string)($couponResult['error'] ?? ''));
            return ['success' => false, 'error' => sprintf(I18n::t($couponError), $couponCode), 'error_code' => $couponError];
        }
    }
    $combinedDiscounts = Pricing::combineDiscounts($couponDiscount, $couponStacking, $promotionDiscount);
    if ($couponDiscount > 0 && $combinedDiscounts['coupon'] === 0) {
        return ['success' => false, 'error' => sprintf(I18n::t('coupon_not_combinable'), $couponCode), 'error_code' => 'coupon_not_combinable'];
    }
    $promotionDiscount = $combinedDiscounts['promotion'];
    $totalDiscount = min($cart['subtotal'], $couponDiscount + $promotionDiscount);
    $promotionFreeShipping = $couponFreeShipping || Pricing::freeShippingEarned($cart['subtotal'] - $totalDiscount, $cart['items'], $loggedInCustomerId, $cartCurrency);

    $metrics = shippingCartMetrics($cart['items']);
    $totalWeight = $digitalOnly ? 0 : $metrics['weight_g'];
    $totalVolume = $digitalOnly ? 0 : $metrics['volume_cm3'];
    // Free shipping "from X" is earned by what the buyer pays for the goods, i.e. after discounts.
    $selectedRate = $digitalOnly
        ? digitalDeliveryRate()
        : ShippingService::selectRate($shippingMethod, $country, $totalWeight, $cart['subtotal'] - $totalDiscount, PaymentService::isCashOnDelivery($paymentMethod), $totalVolume, ShippingService::physicalQuantity($cart['items']), $cartCurrency);
    // R35 (low): a method that delivers but not cash on delivery (in-store pickup) is a payment problem, not "no delivery".
    if (!$selectedRate && PaymentService::isCashOnDelivery($paymentMethod)
        && ShippingService::selectRate($shippingMethod, $country, $totalWeight, $cart['subtotal'] - $totalDiscount, false, $totalVolume, ShippingService::physicalQuantity($cart['items']), $cartCurrency)) {
        return checkoutRefusal('checkout.error.cod_unavailable');
    }
    if (!$selectedRate) return checkoutRefusal('checkout.error.shipping_unavailable');
    if (!$digitalOnly) {
        // Point-delivery carriers: the chosen pick-up point must be on the carrier's list for this address.
        $pickupInput = $input['pickup_point'] ?? '';
        // A point chosen in the carrier's widget (Packeta) is checked with the same weight. R68 (review round 27, low): the
        // posted pickup_point_label is shopper text and never names the point.
        $pickup = ShippingService::choosePickupPoint($selectedRate, $country, $deliveryZip, is_string($pickupInput) ? $pickupInput : '', ['weight_g' => $totalWeight]);
        if ($pickup['error'] !== null) return checkoutRefusal((string)$pickup['error']);
        $codError = ShippingService::pickupCodError($selectedRate, $pickup['point'], PaymentService::isCashOnDelivery($paymentMethod));
        if ($codError !== null) return checkoutRefusal($codError);
        if ($pickup['point'] !== null) $selectedRate['pickup_point'] = $pickup['point'];
        // R68 (review round 27, medium 2): the carrier also checks the delivery address (Packeta home delivery's limits).
        $carrierError = ShippingService::checkoutError($selectedRate, $country, $phone, ['street' => trim(Security::str($input['street'] ?? '')), 'city' => trim(Security::str($input['city'] ?? '')),
            'name' => $name, 'email' => $email]);
        if ($carrierError !== null) return checkoutRefusal($carrierError);
    }
    // Free shipping waives the carriage, not the cash-on-delivery surcharge, which is billed as part of the COD fee.
    $codSurcharge = CheckoutService::rateCodSurcharge($selectedRate, PaymentService::isCashOnDelivery($paymentMethod));
    $shippingCost = $promotionFreeShipping ? 0 : (int)$selectedRate['price'] - $codSurcharge;
    // Shipping rates include domestic VAT like catalog prices; zero-rated sales are charged them net.
    $shippingCost = CheckoutService::chargedShipping($shippingCost, $vat, $cartCurrency);
    $codSurcharge = CheckoutService::chargedShipping($codSurcharge, $vat, $cartCurrency);
    if (!$digitalOnly) {
        // R69 (review round 28, medium 3/4): the cheapest standard delivery offered with this order, as charged — what a
        // withdrawal refunds of the delivery at most (Withdrawal::cheapestStandardDelivery()), at this order's prices.
        $standard = ShippingService::cheapestStandardPrice(ShippingService::calculateRates($country, $totalWeight, $cart['subtotal'] - $totalDiscount, false,
            $totalVolume, ShippingService::physicalQuantity($cart['items']), $cartCurrency));
        if ($standard !== null) $selectedRate['standard_delivery'] = CheckoutService::chargedShipping($standard, $vat, $cartCurrency);
    }

    $currency = $cart['items'][0]['currency'] ?? 'eur';
    $paymentBaseAmount = max(0, $cart['subtotal'] - $totalDiscount) + $shippingCost + $codSurcharge;
    $freeDigitalOrder = $digitalOnly && $paymentBaseAmount === 0;
    if ($freeDigitalOrder) {
        $paymentMethod = 'free';
        $selectedPayment = freeDigitalPayment();
    } else {
        $selectedPayment = PaymentService::selectMethod($paymentMethod, $country, $currency, $paymentBaseAmount, $selectedRate['method_code'], $loggedInCustomerId);
    }
    if (!$selectedPayment || ($digitalOnly && ($selectedPayment['service_type'] ?? '') === 'cod')) {
        return checkoutRefusal('checkout.error.payment_unavailable');
    }
    if ($synthetic && empty($selectedPayment['requires_online'])) {
        // The smoke test exists to prove the gateway redirect; anything else would be a real order.
        return checkoutRefusal('checkout.error.synthetic_requires_online', 422);
    }
    $paymentFee = (int)CheckoutService::chargedFees([$selectedPayment], $vat)[0]['fee'] + $codSurcharge;
    $selectedPayment = CheckoutService::withCodSurcharge($selectedPayment, $codSurcharge);
    $providerCodes = [
        'tax' => $taxProviderCode,
        'payment' => (string)$selectedPayment['provider'],
        'shipping' => (string)($selectedRate['provider'] ?? $selectedRate['carrier'] ?? 'none'),
        'mail' => Adapters::defaultProviderCode('mail'),
    ];
    if (Adapters::integration() !== null) $providerCodes['erp'] = Adapters::defaultProviderCode('erp');
    $snapshotAmounts = [
        'discount' => $totalDiscount,
        'line_discounts' => $couponLines ?? ($promotionDiscount > 0 && class_exists('Promotions') ? Promotions::lineDiscounts($autoRules, $availableItems) : []),
        'shipping' => $shippingCost,
        'payment_fee' => $paymentFee,
        'currency' => $currency,
        'effective_date' => ShopTime::date('Y-m-d'),
        'providers' => $providerCodes,
    ];
    // R36: the sale that passes the OSS threshold is decided on all it is invoiced at, shipping and fee included.
    try {
        [$vat, $availableItems] = CheckoutService::thresholdVat($vat, $availableItems, $snapshotAmounts);
    } catch (OssThresholdUnavailableException $e) {
        // R38 (low): no order on an unknown VAT (was: the seller's VAT, silently); the count failure is a critical incident.
        return checkoutRefusal('checkout.error.vat_unavailable');
    }
    // R49 (low): the sale that passes the threshold re-prices lines that keep their net abroad; a percentage discount
    // follows the goods it is taken from (was: 10 % of the price before, 24,00 € off instead of 24,60 €).
    $repricedSubtotal = array_sum(array_column($availableItems, 'total'));
    if ($repricedSubtotal !== $cart['subtotal'] && $totalDiscount > 0) {
        $autoRules = Pricing::autoCartRules($repricedSubtotal, $availableItems, $loggedInCustomerId, $cartCurrency);
        $promotionDiscount = array_sum(array_map(static fn(array $rule): int => max(0, (int)($rule['discount'] ?? 0)), $autoRules));
        if ($couponDiscount > 0) {
            $couponResult = CheckoutService::couponFor($couponCode, $repricedSubtotal, $promotionDiscount, $email, $cartCurrency, $availableItems, $autoRules);
            if (Pricing::couponApplies($couponResult)) [$couponDiscount, $couponLines] = [(int)$couponResult['discount'], $couponResult['line_discounts'] ?? null];
        }
        $promotionDiscount = Pricing::combineDiscounts($couponDiscount, $couponStacking, $promotionDiscount)['promotion'];
        $totalDiscount = min($repricedSubtotal, $couponDiscount + $promotionDiscount);
        $snapshotAmounts['discount'] = $totalDiscount;
        $snapshotAmounts['line_discounts'] = $couponLines ?? ($promotionDiscount > 0 && class_exists('Promotions') ? Promotions::lineDiscounts($autoRules, $availableItems) : []);
    }
    [$vatContext, $vatScenario] = [$vat['context'], $vat['scenario']];
    $financialSnapshot = $taxProvider::buildSnapshot($availableItems, $vatContext, $snapshotAmounts);
    // R34: the no-JS form posts the total it showed. Another shipping, payment or country picked without "Recalculate"
    // re-prices the order: it is shown again for confirmation instead of being charged at a total the buyer never saw.
    $quotedTotal = $input['quoted_total'] ?? null;
    if (is_string($quotedTotal) && ctype_digit($quotedTotal) && (int)$quotedTotal !== (int)$financialSnapshot['totals']['gross']) {
        return checkoutRefusal('checkout.error.total_changed');
    }

    // Attach logged-in customer_id if a session is active (guest checkout keeps customer_id=null)
    Security::sessionStart();

    // Nothing is delivered for downloads: the address typed is the one the invoice is issued to (was: dropped).
    if ($digitalOnly) $billing['address'] ??= OrderAddress::billingOfDownloads($input, $name, $country);

    $customer = [
        'customer_id'    => $loggedInCustomerId,
        'consents' => $submittedConsents,
        'consent_context' => $consentContext,
        'name'           => $name,
        'email'          => $email,
        'phone'          => $phone,
        // The company belongs to whoever is invoiced: the billing address when one is given, else the delivery one.
        'address'        => [
            'street'  => $digitalOnly ? '' : trim(Security::str($input['street'] ?? '')),
            'city'    => $digitalOnly ? '' : trim(Security::str($input['city'] ?? '')),
            'zip'     => $deliveryZip,
            'country' => $country,
        ] + ($billing['address'] === null ? $buyerCompany['fields'] : []),
        'billing_address' => $billing['address'] === null ? null : $billing['address'] + $buyerCompany['fields'],
        'currency'       => $currency,
        'locale'         => I18n::locale(),
        'shipping_cost'  => $shippingCost,
        'payment_fee'    => $paymentFee,
        'payment_method_snapshot' => json_encode($selectedPayment, JSON_UNESCAPED_UNICODE),
        'shipping_method'=> $selectedRate['method_code'],
        'shipping_zone'  => $selectedRate['zone_code'] ?? '',
        'shipping_weight_g' => $totalWeight,
        'shipping_rate_snapshot' => json_encode($selectedRate, JSON_UNESCAPED_UNICODE),
        'tax_amount'     => $financialSnapshot['totals']['vat'],
        'coupon_discount'=> $totalDiscount,
        'financial_snapshot' => $financialSnapshot,
        'vat_id'         => $vatId,
        'vat_country'    => $vatId !== '' ? substr($vatId, 0, 2) : '',
        'vat_id_status'  => $vatIdStatus,
        'vat_scenario'   => $vatScenario['scenario'],
        // Buyer note from the HTML form and JSON API: plain text, control characters removed, bounded.
        'notes'          => is_string($input['notes'] ?? null)
            ? mb_substr(trim((string)preg_replace('/[^\P{C}\n\t]/u', '', $input['notes'])), 0, 2000)
            : '',
        'is_synthetic'   => $synthetic,
    ];

    // Pass coupon info for atomic recording inside the order transaction
    $coupon = ($couponCode && ($couponDiscount > 0 || $couponFreeShipping))
        ? ['code' => $couponCode, 'discount' => $couponDiscount]
        : null;

    // R51 (low): the order's slot is taken atomically before it is created and given back when it is not: two concurrent
    // checkouts both passed the check above with 2 of 3 orders and placed a fourth (the hit was recorded after create).
    $checkoutSlot = Security::rateLimitReserve($checkoutSubject, 3, 1800, $checkoutSubjectIp);
    if ($checkoutSlot === null) {
        http_response_code(429);
        header('Retry-After: 1800');
        return checkoutRefusal('checkout_too_many_attempts');
    }
    try {
        try {
            $orderId = Orders::create($availableItems, $customer, $paymentMethod, $coupon);
        } catch (Throwable $e) {
            Security::rateLimitRelease($checkoutSlot);
            throw $e;
        }

        if ($freeDigitalOrder) {
            PaymentService::updatePaymentStatus($orderId, 'paid');
            OrderWorkflow::transition($orderId, 'paid', 'Free digital order');
        }

        AbandonedCarts::markConverted($orderId);
        Cart::clear();
        unset($_SESSION[CheckoutService::DRAFT_KEY]);
        // Invalidate the submitted CSRF value after the irreversible create so
        // an exact browser/network replay cannot reserve stock a second time.
        Security::rotateCsrfToken();

        $order = Orders::byId($orderId);
        $orderItems = Orders::items($orderId);
        $confirmationToken = CheckoutSession::createConfirmation($orderId, CheckoutSession::browserSessionId());
        // COD/bank transfer: the confirmation goes out now; online payments and free digital orders get it with
        // the payment (OrderWorkflow::handlePaid), so it never promises an order the payment did not confirm.
        try {
            if (!OrderWorkflow::confirmedAtPayment($order)) {
                JobQueue::push('email_send', ['template' => 'order_confirmation', 'to' => $email, 'order_id' => $orderId]);
            }
            // Merchant hears about every order at creation, including unpaid bank transfers.
            if (!$synthetic) JobQueue::push('merchant_notify', ['order_id' => $orderId, 'event' => 'created'], 6);
        } catch (Throwable $e) {
            IncidentMonitor::report('checkout.notification_failed', 'notification', 'critical', ['order_id' => $orderId, 'exception' => $e]);
        }

        $result = [
            'success'      => true,
            'order_id'     => $orderId,
            'order_number' => $order['order_number'],
            'total'        => (int)$order['total'],
            'confirmation_token' => $confirmationToken,
        ];
        $bankTransfer = BankTransferInstructions::forApi($order);
        if ($bankTransfer !== null) $result['bank_transfer'] = $bankTransfer;

        // For online payments, create a payment session
        if (!empty($selectedPayment['requires_online'])) {
            try {
                $paymentProvider = (string)$selectedPayment['provider'];
                $payment = Adapters::payment($paymentProvider);
                // The order's store (domain + url_prefix): its return pages find the store-scoped order, and its
                // webhook endpoint verifies with the store's provider scope.
                $baseUrl = AbandonedCarts::storeBaseUrl(StoreContext::current()->id(), Security::appUrl($cfg));
                $session = PaymentService::initiate([
                    'order_id'       => $orderId,
                    'order_number'   => $order['order_number'],
                    'total'          => (int)$order['total'],
                    'customer_email' => $email,
                    'customer_name'  => (string)($order['customer_name'] ?? ''),
                    'locale'         => (string)($order['locale'] ?? ''),
                    'currency'       => $order['currency'] ?? 'eur',
                    'items'          => $orderItems,
                    'shipping_cost'  => (int)$order['shipping_cost'],
                    'financial_snapshot_id' => $financialSnapshot['fingerprint'],
                    'success_url'    => Template::withOrderLang($baseUrl . '/?page=order-done&order=' . rawurlencode($order['order_number']) . '&confirmation_token=' . rawurlencode($confirmationToken), $order) . '&session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url'     => Template::withOrderLang($baseUrl . '/?page=checkout-cancel&order=' . rawurlencode($order['order_number']), $order),
                    // Provider-specific notification endpoint (PayU notifyUrl, GoPay notification_url, ...).
                    'notify_url'     => ApiRoute::paymentWebhook($baseUrl, $paymentProvider),
                ], $payment, $paymentProvider);
                $result['payment_url'] = $session['url'];
                $result['session_id'] = $session['session_id'];
                CheckoutSession::rememberPendingPayment($orderId, (string)$order['order_number'], (string)$session['url'], $confirmationToken);

                // Persist the provider session separately so payment_id may later
                // be replaced by the payment intent without losing ownership proof.
                if (!empty($session['session_id'])) {
                    CheckoutSession::bind($orderId, (string)$session['session_id'], $paymentProvider, session_id());
                    Db::get()->prepare("UPDATE orders SET payment_id = :pid WHERE id = :id")
                        ->execute([':pid' => $session['session_id'], ':id' => $orderId]);
                }
            } catch (\Throwable $e) {
                // Payment adapter error — order still created, log and return
                IncidentMonitor::report('payment.session_failed', 'payment', 'critical', ['order_id' => $orderId, 'exception' => $e]);
                // The order page and the admin show the payment as failed instead of an endless "awaiting payment".
                try {
                    PaymentService::updatePaymentStatus($orderId, 'failed', 'payment.session_failed', [], 'pending');
                } catch (\Throwable $statusError) {
                    Logger::phpLog('Checkout: could not mark the payment of order #' . $orderId . ' failed: ' . $statusError->getMessage());
                }
                $result['payment_error'] = I18n::t('checkout.error.payment_session_failed');
                $result['payment_error_code'] = 'checkout.error.payment_session_failed';
            }
        }
        if ($synthetic) {
            SyntheticCheckout::close($orderId);
            $result['synthetic'] = true;
        }

        return $result;
    } catch (CreditLimitExceededException $e) {
        // R50: another order of the company used the credit meanwhile; the buyer picks another payment method.
        return checkoutRefusal('checkout.error.credit_limit');
    } catch (OrderRejectedException $e) {
        Cart::removeUnavailable([]);
        return checkoutRefusal('stock_changed');
    } catch (VatChangedException $e) {
        // R36 (low): another order passed the OSS threshold meanwhile; the buyer sees the new total before confirming.
        VatService::reset();
        return checkoutRefusal('checkout.error.vat_changed');
    } catch (OssThresholdUnavailableException $e) {
        // R38 (low): the VAT of this sale is unknown (the OSS threshold count failed; a critical incident is open).
        VatService::reset();
        return checkoutRefusal('checkout.error.vat_unavailable');
    } catch (CouponRejectedException $e) {
        // Same refusal as a used-up code at pricing time (no oracle): a concurrent order took the last use.
        return ['success' => false, 'error' => sprintf(I18n::t('coupon_invalid'), $couponCode), 'error_code' => 'coupon_invalid'];
    }
}

function cartIsDigitalOnly(array $items): bool {
    if (empty($items)) return false;
    foreach ($items as $item) {
        if (!VariantAvailability::isDigitalType((string)($item['product_type'] ?? ''))) return false;
    }
    return true;
}

/** Country where the goods are supplied for VAT: collected in the seller's own store, they are supplied there. */
function vatSupplyCountry(?array $shippingRate, string $customerCountry, string $sellerCountry): string {
    return ($shippingRate['carrier'] ?? '') === 'pickup' ? $sellerCountry : $customerCountry;
}

function digitalDeliveryRate(): array {
    return [
        'method_code' => 'digital',
        'carrier' => 'digital',
        'provider' => 'none',
        'label' => I18n::t('checkout.digital.label'),
        'description' => I18n::t('checkout.digital.description'),
        'service_type' => 'digital',
        'zone_code' => 'digital',
        'price' => 0,
        'cod_surcharge' => 0,
        'delivery_days' => I18n::t('checkout.digital.delivery_days'),
        'cod' => false,
    ];
}

function freeDigitalPayment(): array {
    return [
        'code' => 'free',
        'provider' => 'none',
        'label' => I18n::t('checkout.free_payment.label'),
        'description' => I18n::t('checkout.free_payment.description'),
        'service_type' => 'free',
        'requires_online' => false,
        'fee' => 0,
    ];
}

function shippingCartMetrics(array $items): array {
    $productIds = array_unique(array_column($items, 'product_id'));
    $weights = [];
    $attrs = [];
    if (!empty($productIds)) {
        $ph = implode(',', array_fill(0, count($productIds), '?'));
        $stmt = Db::get()->prepare("SELECT id, weight_g, attrs FROM products WHERE id IN ({$ph})");
        $stmt->execute(array_values($productIds));
        while ($row = $stmt->fetch()) {
            $pid = (int)$row['id'];
            $weights[$pid] = (int)($row['weight_g'] ?? 0);
            $attrs[$pid] = json_decode($row['attrs'] ?? '{}', true) ?: [];
        }
    }

    $weightG = 0;
    $volumeCm3 = 0;
    foreach ($items as $item) {
        $pid = (int)$item['product_id'];
        $qty = (int)$item['qty'];
        $itemWeight = array_key_exists('weight_g', $item) ? (int)$item['weight_g'] : ($weights[$pid] ?? 0);
        $weightG += $itemWeight * $qty;
        $length = (int)($item['length_mm'] ?? 0);
        $width = (int)($item['width_mm'] ?? 0);
        $height = (int)($item['height_mm'] ?? 0);
        $a = $attrs[$pid] ?? [];
        $itemVolume = $length > 0 && $width > 0 && $height > 0
            ? intdiv($length * $width * $height, 1000)
            : (int)($a['volume_cm3'] ?? 0);
        $volumeCm3 += $itemVolume * $qty;
    }

    return ['weight_g' => $weightG, 'volume_cm3' => $volumeCm3];
}

function apiWebhookStripe(): array {
    $payload = file_get_contents('php://input');
    $sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $cfg = require AppConfig::path(dirname(__DIR__, 2));
    $secret = $cfg['stripe_webhook_secret'] ?? '';

    if (strlen((string)$secret) < 16 || trim((string)$secret) !== (string)$secret) {
        http_response_code(503);
        return ['error' => 'Webhook not configured'];
    }

    if (!(new StripePayment(['stripe_webhook_secret' => (string)$secret]))->verifySignature((string)$payload, (string)$sigHeader)) {
        http_response_code(400);
        return ['error' => 'Invalid signature'];
    }

    $event = json_decode($payload, true);
    if (!$event || empty($event['id']) || empty($event['type'])) {
        http_response_code(400);
        return ['error' => 'Invalid payload'];
    }

    $eventKey = 'payment_stripe_' . $event['id'];
    $claim = Idempotency::webhookAlreadyProcessed($event['id']) ? 'done' : Idempotency::claim($eventKey);
    if ($claim === 'in_flight') return paymentWebhookInFlightResponse();
    if ($claim === 'done') return ['status' => 'already_processed'];

    try {
        $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
        if (StripeEventOwner::foreign((string)$event['type'], $object, StripePayment::marker($cfg))) {
            Idempotency::complete($eventKey);
            return ['status' => 'ignored'];
        }
        $resolvedStore = match($event['type']) {
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded' => onPaymentCompleted($event['data']['object'] ?? []),
            'checkout.session.async_payment_failed' => onAsyncPaymentFailed($event['data']['object'] ?? []),
            'charge.refunded'            => onChargeRefunded($event['data']['object'] ?? []),
            // R38 (medium 6): a dashboard refund is booked by its id from refund.created — the charge.refunded that also
            // reports it waits for the refund list, which may stay unavailable until Stripe stops redelivering it.
            'refund.created',
            'refund.updated',
            'charge.refund.updated'      => onRefundUpdated($event['data']['object'] ?? [], (string)$event['id']),
            'charge.dispute.created'     => onDisputeCreated($event['data']['object'] ?? []),
            default                      => null,
        };
        if ($resolvedStore !== null) PaymentWebhookRouting::resolved('stripe', (string)$event['id'], $resolvedStore);
    } catch (PaymentWebhookUnresolved $e) {
        Idempotency::unmark($eventKey);
        return paymentWebhookParkedResponse(PaymentWebhookRouting::park('stripe', (string)$event['id'], (string)$event['type'], $e));
    } catch (PaymentWebhookDeferred $e) {
        Idempotency::unmark($eventKey);
        $deferred = PaymentWebhookRouting::defer('stripe', (string)$event['id'], (string)$event['type'], $e);
        $dead = $deferred['status'] === 'dead' && !$e->explained;
        $report = static fn() => IncidentMonitor::report($dead ? 'payment.webhook_deferred_dead' : 'payment.webhook_deferred', 'webhook', $dead ? 'critical' : 'warning', [
            'event' => (string)$event['id'], 'type' => (string)$event['type'], 'reason' => $e->getMessage(),
            'order_id' => $e->orderId, 'order_number' => $e->orderNumber, 'attempts' => $deferred['attempts']]);
        $e->storeId !== '' ? PaymentWebhookRouting::within($e->storeId, $report) : $report();
        // Still 503 when dead: a later redelivery that can book the refund closes the event (PaymentWebhookRouting::resolved()).
        http_response_code(503);
        return ['error' => 'Event deferred', 'retry' => true];
    } catch (\Throwable $e) {
        // Unmark so Stripe can retry the webhook
        Idempotency::unmark($eventKey);
        IncidentMonitor::report('payment.webhook_failed', 'webhook', 'critical', ['exception' => $e]);
        http_response_code(500);
        return ['error' => 'Processing failed'];
    }
    Idempotency::complete($eventKey);

    return ['status' => 'ok'];
}

/** Unresolved retry → 503 so the provider redelivers; exhausted → 202, persisted as a webhook incident. */
function paymentWebhookParkedResponse(array $parked): array {
    if ($parked['status'] === 'dead') {
        http_response_code(202);
        return ['status' => 'parked'];
    }
    http_response_code(503);
    return ['error' => 'Order not resolvable yet', 'retry' => true];
}

/** Another request is processing the same event right now → 409 so the provider redelivers it later. */
function paymentWebhookInFlightResponse(): array {
    http_response_code(409);
    return ['error' => 'Event is being processed', 'retry' => true];
}

/** Stripe handlers return the store that owned the order, or null when the event needs no order. */
function onPaymentCompleted(array $session): ?string {
    if (isset($session['payment_status']) && $session['payment_status'] !== 'paid') return null;
    $sessionId = (string)($session['id'] ?? '');
    $target = PaymentWebhookRouting::locate(array_filter([
        'order_id' => (int)($session['metadata']['order_id'] ?? 0),
        'session_id' => $sessionId,
        'order_number' => (string)($session['client_reference_id'] ?? ''),
    ]), 'stripe');
    PaymentWebhookRouting::within($target['store_id'], static fn() => applyStripePaymentCompleted($session, $sessionId, $target['id']));
    return $target['store_id'];
}

function applyStripePaymentCompleted(array $session, string $sessionId, int $orderId): void {
    // Like the generic path in PaymentService: a capture without amount or currency is unverified, never paid.
    if (!isset($session['amount_total'])) throw new RuntimeException("Stripe amount missing or mismatched for order #{$orderId}");
    if (!isset($session['currency'])) throw new RuntimeException("Stripe currency missing or mismatched for order #{$orderId}");

    $paymentRef = (string)($session['payment_intent'] ?? $sessionId);
    // R14 T18: decided under the order lock. Two sessions completing at once both read "pending": the later one
    // overwrote payment_id and its second capture was never reported.
    $db = Db::get();
    $db->beginTransaction();
    try {
        Orders::lockWithin($orderId);
        $order = Orders::byId($orderId) ?: throw new RuntimeException("Order #{$orderId} vanished during Stripe webhook");
        // R60 (review round 25, medium 5): compared with the order read under its lock. Compared before it, an admin edit
        // of the pending order (20 € → 35 €) committing in between marked it paid at 35 € for the 20 € session.
        if ((int)$session['amount_total'] !== (int)$order['total']
            || strtolower((string)$session['currency']) !== strtolower((string)$order['currency'])) {
            $db->rollBack();
            if (!IncidentMonitor::reportedForOrder('payment.amount_mismatch', $orderId)) {
                IncidentMonitor::report('payment.amount_mismatch', 'payment', 'critical', ['order_id' => $orderId]);
            }
            throw new RuntimeException("Stripe amount or currency mismatched for order #{$orderId}");
        }
        // A second session paid for an already settled order: alert, and keep the recorded payment_id refunds use.
        if (in_array((string)($order['payment_status'] ?? 'pending'), ['paid', 'refund_pending', 'partially_refunded', 'refunded', 'disputed'], true)
            && PaymentService::reportForeignCapture($order, [$paymentRef, $sessionId])) {
            $db->commit();
            return;
        }
        if ($paymentRef !== '') Orders::setPaymentId($orderId, $paymentRef);
        if ($sessionId !== '') CheckoutSession::markCompleted($sessionId, 'stripe');

        // R40 (low): refunded already (the refund came first, PaymentService::settleLateCapture()): the payment stays so.
        $late = in_array((string)($order['payment_status'] ?? 'pending'), ['partially_refunded', 'refunded'], true);
        if (!$late && ($order['payment_status'] ?? 'pending') !== 'paid') {
            PaymentService::transitionPayment(
                $orderId,
                'paid',
                'checkout.session.completed',
                (int)$session['amount_total'],
                'stripe_checkout_' . ($sessionId ?: $paymentRef),
                ['session_id' => $sessionId, 'payment_id' => $paymentRef]
            );
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if ($late) PaymentService::settleLateCapture($orderId, 'Stripe webhook: ' . $sessionId);
    else PaymentService::settleCapture($orderId, 'Stripe webhook: ' . $sessionId);
    CardCountry::queue($orderId, $paymentRef);
}

function onChargeRefunded(array $charge): ?string {
    $paymentIntent = (string)($charge['payment_intent'] ?? '');
    if ($paymentIntent === '') return null;
    $target = PaymentWebhookRouting::locate(['payment_id' => $paymentIntent], 'stripe');
    try {
        PaymentWebhookRouting::within($target['store_id'], static fn() => applyStripeChargeRefunded($charge, $paymentIntent, $target['id']));
    } catch (PaymentWebhookDeferred $e) {
        throw $e->forOrder($target['id']);
    }
    return $target['store_id'];
}

function applyStripeChargeRefunded(array $charge, string $paymentIntent, int $orderId): void {
    $order = Orders::byId($orderId);
    if (!$order) throw new RuntimeException("Order #{$orderId} vanished during Stripe webhook");

    $refundedAmount = (int)($charge['amount_refunded'] ?? 0);
    $orderTotal = (int)$order['total'];
    $chargeId = (string)($charge['id'] ?? $paymentIntent);
    // R27: without the refund ids nothing is booked — the event is deferred and Stripe redelivers it (with backoff, for
    // three days); refund.updated and the refund worker book each refund by its id meanwhile. Was: the summed amount was
    // booked provisionally against the shop's refunds in flight and corrected later, which left the ledger off Stripe.
    $refunds = stripeChargeRefunds($charge);
    // R39 (low): every refund the charge reports is booked already (by its id: refund.created, the refund worker): nothing
    // waits for the list. Was: deferred until dead, then a critical incident on every redelivery for booked money.
    if ($refunds === null && $refundedAmount > 0 && PaymentService::refundedAmount($orderId) >= $refundedAmount) $refunds = [];
    if ($refunds === null) {
        $deferred = new PaymentWebhookDeferred("Refunds of Stripe charge {$chargeId} cannot be listed");
        // R40 (low): what the ledger lacks is the shop's own refunds in flight (booked by id when they settle): a stalled
        // list then raised a critical "book the refund by hand" for money no one had to book.
        // R42 (low 8): only a request whose job reached Stripe (requestedRefundAtProvider()); one still queued is not it.
        $deferred->explained = PaymentService::refundedAmount($orderId) + PaymentService::requestedRefundAtProvider($order)
            + PaymentService::unbookedCreditAmount($orderId) >= $refundedAmount;
        throw $deferred;
    }

    AuditLog::log('order_refund', (int)$order['id'], '', (string)$refundedAmount,
        'Stripe refund: ' . AuditLogLabels::amount($refundedAmount, $order['currency'] ?? 'eur') . ' of ' . AuditLogLabels::amount($orderTotal, $order['currency'] ?? 'eur'));

    $fullRefund = $refundedAmount >= $orderTotal;
    $eventPayload = ['charge_id' => $chargeId, 'cumulative_amount' => $refundedAmount];
    // One ledger row per Stripe refund id, shared with the refund worker: whichever books it first wins.
    foreach (stripeRefundPositions($refunds) as [$refund, $position]) {
        $refundId = (string)($refund['id'] ?? '');
        // Only money Stripe has returned: a pending refund (SEPA, bank transfers) may still fail; refund.updated books it.
        if ($refundId === '' || (int)($refund['amount'] ?? 0) <= 0 || (string)($refund['status'] ?? '') !== 'succeeded') continue;
        PaymentService::bookProviderRefund($orderId, 'stripe', $refundId, (int)$refund['amount'], 'charge.refunded', 'stripe_refund_' . $refundId,
            $eventPayload + ['refund_position' => $position] + stripeRefundKey($refund));
    }

    // amount_refunded counts pending refunds too: the order closes only once the ledger holds all of it.
    if ($fullRefund && PaymentService::refundableBalance($orderId) === 0) {
        $order = Orders::byId($orderId) ?: $order;
        if (OrderWorkflow::canTransition((string)$order['status'], 'refunded')) {
            OrderWorkflow::transition($orderId, 'refunded', 'Stripe full refund: ' . AuditLogLabels::amount((int)$refundedAmount, $order['currency'] ?? 'eur'));
        } else {
            FulfillmentDispatcher::queue('refunded', $order);
        }
    }
}

/**
 * The refunds of a refunded charge: embedded in the event (older API versions), else listed through
 * the Stripe API. Null when neither is available; the event is then deferred (R27).
 *
 * @return list<array<string, mixed>>|null
 */
function stripeChargeRefunds(array $charge): ?array {
    $embedded = $charge['refunds'] ?? null;
    if (is_array($embedded) && is_array($embedded['data'] ?? null) && empty($embedded['has_more'])) {
        return array_values(array_filter($embedded['data'], 'is_array'));
    }
    try {
        $gateway = Adapters::payment('stripe');
    } catch (\RuntimeException $e) {
        return null;
    }
    if (!$gateway instanceof StripePayment) return null;
    try {
        return $gateway->chargeRefunds((string)($charge['id'] ?? ''));
    } catch (\RuntimeException $e) {
        Logger::exception('payment.stripe_refund_list_unavailable', $e, ['charge_id' => (string)($charge['id'] ?? '')]);
        return null; // R27: Stripe unreachable or the list incomplete: deferred like a list that is not available
    }
}

/**
 * Oldest first, as [refund, position]: a refund booked up to 2.1.2 without its id is identified before newer ones
 * (identifiesLegacyRefundWithin()). R30: the position is the refund's place in the charge's refunded total
 * (amount_refunded counts pending refunds, not failed or canceled ones), which tells a refund a 2.0.x booking of that
 * total covered from a later one.
 *
 * @param list<array<string, mixed>> $refunds
 * @return list<array{0: array<string, mixed>, 1: int}>
 */
function stripeRefundPositions(array $refunds): array {
    usort($refunds, static fn(array $a, array $b): int => (int)($a['created'] ?? 0) <=> (int)($b['created'] ?? 0));
    $position = 0;
    $placed = [];
    foreach ($refunds as $refund) {
        if (!in_array((string)($refund['status'] ?? ''), ['failed', 'canceled'], true)) $position += max(0, (int)($refund['amount'] ?? 0));
        $placed[] = [$refund, $position];
    }
    return $placed;
}

/**
 * R25: the shop's refund key a Stripe refund carries in its metadata (StripePayment::performRefund()), as the booking payload
 * expects it. R29: with the refund's creation time, which tells a refund booked up to 2.1.2 without its id from a newer one.
 */
function stripeRefundKey(array $refund): array {
    $key = $refund['metadata'][StripePayment::REFUND_KEY_METADATA] ?? null;
    $created = (int)($refund['created'] ?? 0);
    return (is_string($key) && $key !== '' ? ['refund_key' => $key] : []) + ($created > 0 ? ['refund_created' => $created] : []);
}

/** A Stripe refund was created or changed state (refund.created, refund.updated / charge.refund.updated): book it once it succeeded, release it when it failed. */
function onRefundUpdated(array $refund, string $eventId): ?string {
    $paymentIntent = (string)($refund['payment_intent'] ?? '');
    $status = (string)($refund['status'] ?? '');
    if ($paymentIntent === '' || !in_array($status, ['succeeded', 'failed', 'canceled'], true)) return null;
    $target = PaymentWebhookRouting::locate(['payment_id' => $paymentIntent], 'stripe');
    try {
        PaymentWebhookRouting::within($target['store_id'], static fn() => applyStripeRefundUpdated($refund, $eventId, $target['id']));
    } catch (PaymentWebhookDeferred $e) {
        throw $e->forOrder($target['id']);
    }
    return $target['store_id'];
}

function applyStripeRefundUpdated(array $refund, string $eventId, int $orderId): void {
    $refundId = (string)($refund['id'] ?? '');
    $amount = (int)($refund['amount'] ?? 0);
    if ($refundId === '' || $amount <= 0) return;
    $payload = ['charge_id' => (string)($refund['charge'] ?? ''), 'refund_status' => (string)$refund['status']];
    if ($refund['status'] === 'succeeded') {
        // Same key as charge.refunded books it under: whichever event comes first moves the money.
        try {
            PaymentService::bookProviderRefund($orderId, 'stripe', $refundId, $amount, 'refund.succeeded', 'stripe_refund_' . $refundId, $payload + stripeRefundKey($refund));
        } catch (PaymentWebhookDeferred $e) {
            // R32 (low): a refund 2.0.x booked while it was still pending gets no further charge.refunded to wait for, so
            // its refund.updated was answered 503 for the three days Stripe redelivers it. The charge's refunds are listed
            // here instead; only when Stripe cannot list them does the event wait.
            $position = null;
            $chargeId = (string)($refund['charge'] ?? '');
            foreach ($chargeId === '' ? [] : stripeRefundPositions(stripeChargeRefunds(['id' => $chargeId]) ?? []) as [$listed, $place]) {
                if ((string)($listed['id'] ?? '') === $refundId) $position = $place;
            }
            if ($position === null) throw $e;
            PaymentService::bookProviderRefund($orderId, 'stripe', $refundId, $amount, 'refund.succeeded', 'stripe_refund_' . $refundId,
                $payload + ['refund_position' => $position] + stripeRefundKey($refund));
        }
        $order = Orders::byId($orderId);
        if ($order && (string)$order['payment_status'] === 'refunded' && OrderWorkflow::canTransition((string)$order['status'], 'refunded')) {
            OrderWorkflow::transition($orderId, 'refunded', "Stripe refund {$refundId} succeeded");
        }
        return;
    }
    PaymentService::providerRefundFailed($orderId, 'stripe', $refundId, $amount, 'stripe_refund_failed_' . $refundId, $payload + ['event_id' => $eventId]);
}

/**
 * A delayed payment method (SEPA Direct Debit) failed after the session completed unpaid. The payment is marked
 * failed at once; the order then expires like any unpaid checkout (Orders::expirePending()), releasing its stock.
 */
function onAsyncPaymentFailed(array $session): ?string {
    $sessionId = (string)($session['id'] ?? '');
    $target = PaymentWebhookRouting::locate(array_filter([
        'order_id' => (int)($session['metadata']['order_id'] ?? 0),
        'session_id' => $sessionId,
        'order_number' => (string)($session['client_reference_id'] ?? ''),
    ]), 'stripe');
    PaymentWebhookRouting::within($target['store_id'], static fn() => applyStripeAsyncPaymentFailed($session, $sessionId, $target['id']));
    return $target['store_id'];
}

function applyStripeAsyncPaymentFailed(array $session, string $sessionId, int $orderId): void {
    $order = Orders::byId($orderId);
    if (!$order || !in_array((string)($order['payment_status'] ?? ''), ['pending', 'authorized'], true)) return;
    // A session the shop did not open, for another amount or currency: another application's order of the same number.
    if (CheckoutSession::resolveOrderId($sessionId, 'stripe') !== $orderId
        && ((int)($session['amount_total'] ?? $order['total']) !== (int)$order['total']
            || strtolower((string)($session['currency'] ?? $order['currency'])) !== strtolower((string)$order['currency']))) {
        Logger::phpLog("Stripe failed payment {$sessionId} does not match order #{$orderId}; ignored");
        return;
    }
    PaymentService::transitionPayment($orderId, 'failed', 'payment.failed', 0, 'stripe_async_failed_' . $sessionId,
        ['session_id' => $sessionId, 'payment_id' => (string)($session['payment_intent'] ?? '')]);
}

function onDisputeCreated(array $dispute): ?string {
    $paymentIntent = (string)($dispute['payment_intent'] ?? '');
    if ($paymentIntent === '') return null;
    $target = PaymentWebhookRouting::locate(['payment_id' => $paymentIntent], 'stripe');
    PaymentWebhookRouting::within($target['store_id'], static fn() => applyStripeDisputeCreated($dispute, $paymentIntent, $target['id']));
    return $target['store_id'];
}

function applyStripeDisputeCreated(array $dispute, string $paymentIntent, int $orderId): void {
    $order = Orders::byId($orderId);
    if (!$order) throw new RuntimeException("Order #{$orderId} vanished during Stripe webhook");
    AuditLog::log('order_dispute', $orderId, $order['status'], 'disputed', 'Stripe dispute: ' . ($dispute['id'] ?? ''));
    if (($order['payment_status'] ?? '') !== 'disputed'
        && PaymentService::canPaymentTransition((string)($order['payment_status'] ?? 'pending'), 'disputed')) {
        PaymentService::transitionPayment(
            $orderId,
            'disputed',
            'charge.dispute.created',
            (int)($dispute['amount'] ?? $order['total']),
            'stripe_dispute_' . (string)($dispute['id'] ?? $paymentIntent)
        );
    }
    FulfillmentDispatcher::queue('disputed', $order);
}

// ============================================================
// Generic Payment Webhook Handler (Stripe, PayU, Mock)
// Usage: POST /api/v1/webhooks/payment/<provider> (stripe, comgate, gopay, thepay, mock, ...)
// ============================================================

function apiWebhookPayment(): array {
    $provider = Security::clean($_GET['provider'] ?? '');
    if (!$provider || !preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/D', $provider)) {
        http_response_code(400);
        return ['error' => 'Invalid provider'];
    }
    // Stripe has its own verified processing and claim/retry path.
    if ($provider === 'stripe') return apiWebhookStripe();
    $pulled = apiWebhookPulledNotification($provider);
    if ($pulled !== null) return $pulled;

    $rawPayload = file_get_contents('php://input');
    if (!$rawPayload) {
        http_response_code(400);
        return ['error' => 'Empty payload'];
    }

    $parsed = json_decode($rawPayload, true);
    if ($parsed === null) {
        http_response_code(400);
        return ['error' => 'Invalid JSON'];
    }

    // Resolve the exact registered provider. Mock remains an explicit dev-only bypass.
    $cfg = require AppConfig::path(dirname(__DIR__, 2));
    if ($provider === 'mock'
        && ($cfg['adapters']['payment'] ?? '') !== 'MockPayment'
        && empty($cfg['allow_mock_webhook'])) {
        http_response_code(400);
        return ['error' => "Unknown provider: {$provider}"];
    }
    try {
        $definition = Adapters::registry('payment')[$provider] ?? null;
        if (!$definition) throw new RuntimeException('Provider is not registered');
        $headerName = (string)($definition['signature_header'] ?? '');
        if (!preg_match('/^HTTP_[A-Z0-9_]+$/', $headerName)) {
            throw new RuntimeException('Provider signature header is not configured');
        }
        $gateway = Adapters::payment($provider);
        $sigHeader = (string)($_SERVER[$headerName] ?? '');
    } catch (\Throwable $e) {
        http_response_code(400);
        return ['error' => "Unknown provider: {$provider}"];
    }

    try {
        $result = PaymentService::handleWebhook(
            rawPayload:    $rawPayload,
            sigHeader:     $sigHeader,
            parsedPayload: $parsed,
            gateway:       $gateway,
            providerName:  $provider,
        );
    } catch (\RuntimeException $e) {
        if (str_contains($e->getMessage(), 'signature')) {
            http_response_code(400);
            return ['error' => 'Invalid signature'];
        }
        IncidentMonitor::report('payment.webhook_failed', 'webhook', 'critical', ['exception' => $e]);
        http_response_code(500);
        return ['error' => 'Processing failed'];
    }

    if (isset($result['parked'])) return paymentWebhookParkedResponse($result['parked']);
    if (!empty($result['retry'])) return paymentWebhookInFlightResponse();
    return ['status' => $result['duplicate'] ?? false ? 'already_processed' : 'ok'];
}

/**
 * Reference notifications (GoPay GET ?id=…, Comgate push): answered only for providers that verify
 * every notification through their authenticated API. Returns null for signed-webhook providers.
 * 400 = the provider does not confirm the payment (nothing changes); 500 = retry later.
 */
function apiWebhookPulledNotification(string $provider): ?array {
    try {
        if (!isset(Adapters::registry('payment')[$provider])) return null;
        $gateway = Adapters::payment($provider);
    } catch (\Throwable $e) {
        Logger::exception('payment.webhook_gateway_unavailable', $e, ['provider' => $provider]);
        return null;
    }
    if (!$gateway instanceof PullVerifiedNotificationAdapter) return null;

    // Query string, form body or JSON body (Comgate REST push); only scalar values reach the adapter.
    $json = json_decode((string)file_get_contents('php://input'), true);
    $notification = array_filter(
        array_diff_key($_GET + $_POST + (is_array($json) ? $json : []), ['action' => true, 'provider' => true]),
        'is_scalar'
    );
    try {
        $result = PaymentService::handlePulledNotification($notification, $gateway, $provider);
    } catch (PaymentNotificationUnverified $e) {
        Logger::phpLog("webhook_payment [{$provider}] unverified notification: " . $e->getMessage());
        http_response_code(400);
        return ['error' => 'Invalid notification'];
    } catch (\Throwable $e) {
        Logger::phpLog("webhook_payment [{$provider}] error: " . $e->getMessage());
        // Same critical incident as the signed-webhook path: a verified payment event the shop could not apply.
        IncidentMonitor::report('payment.webhook_failed', 'webhook', 'critical', ['exception' => $e]);
        http_response_code(500);
        return ['error' => 'Processing failed'];
    }
    if (isset($result['parked'])) return paymentWebhookParkedResponse($result['parked']);
    if (!empty($result['retry'])) return paymentWebhookInFlightResponse();
    return ['status' => $result['duplicate'] ?? false ? 'already_processed' : 'ok'];
}

function apiWebhookShipping(): array {
    $carrier = Security::clean($_GET['carrier'] ?? '');
    // Carrier codes allow "-" (HttpShipping's default is http-carrier), as adapter codes do.
    if (!$carrier || !preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $carrier)) {
        http_response_code(400);
        return ['error' => 'Invalid carrier'];
    }

    $rawPayload = file_get_contents('php://input');
    if (!$rawPayload) {
        http_response_code(400);
        return ['error' => 'Empty payload'];
    }

    $parsed = json_decode($rawPayload, true);
    if ($parsed === null) {
        http_response_code(400);
        return ['error' => 'Invalid JSON'];
    }

    // Signature header varies by carrier
    $sigHeader = match($carrier) {
        'packeta' => $_SERVER['HTTP_X_PACKETA_SIGNATURE'] ?? '',
        'gls'     => $_SERVER['HTTP_X_GLS_SIGNATURE'] ?? '',
        default   => $_SERVER['HTTP_X_SHIPPING_SIGNATURE'] ?? '',
    };

    try {
        $result = ShippingService::handleTrackingWebhook($carrier, $parsed, $sigHeader, $rawPayload, (string)($_SERVER['HTTP_X_SHIPPING_TIMESTAMP'] ?? ''));
    } catch (ShippingWebhookConfigurationError $e) {
        // Our own misconfiguration: not the carrier's fault, so not "Invalid signature"; the carrier retries.
        IncidentMonitor::report('shipping.webhook_misconfigured', 'webhook', 'critical', ['exception' => $e]);
        http_response_code(503);
        return ['error' => 'Webhook not configured'];
    } catch (\RuntimeException $e) {
        if (str_contains($e->getMessage(), 'signature')) {
            http_response_code(400);
            return ['error' => 'Invalid signature'];
        }
        IncidentMonitor::report('shipping.webhook_failed', 'webhook', 'critical', ['exception' => $e]);
        http_response_code(500);
        return ['error' => 'Processing failed'];
    }
    if (!empty($result['retry'])) return paymentWebhookInFlightResponse();
    // A 200 told the carrier the event was delivered while no parcel took it: it was lost. Non-2xx makes the
    // carrier redeliver (the label may be recorded meanwhile); the incident shows the operator the AWB is unmatched.
    if (in_array($result['reason'] ?? '', ['unknown_awb', 'ambiguous_awb'], true)) {
        IncidentMonitor::report('shipping.webhook_' . $result['reason'], 'webhook', 'warning');
        http_response_code($result['reason'] === 'unknown_awb' ? 404 : 409);
        return ['error' => $result['reason'] === 'unknown_awb' ? 'Unknown tracking number' : 'Tracking number matches more than one parcel'];
    }

    return $result;
}

// ============================================================
// Product specification (parametric) API handlers
// ============================================================

function apiParametricSearch(): array {
    $catId = Security::int($_GET['category_id'] ?? 0);
    if (!$catId) return ['error' => 'category_id required'];

    $page = max(1, min(Search::MAX_PAGE, Security::int($_GET['page'] ?? 1)));
    $sort = Security::clean($_GET['sort'] ?? 'price_asc');
    $lang = I18n::locale();

    $priceMin = !empty($_GET['price_min']) ? Security::int($_GET['price_min']) : null;
    $priceMax = !empty($_GET['price_max']) ? Security::int($_GET['price_max']) : null;

    // Parse spec filters from query params: spec[Material]=cotton&spec[Size][]=M
    $specFilters = [];
    if (!empty($_GET['spec']) && is_array($_GET['spec'])) {
        foreach ($_GET['spec'] as $name => $val) {
            $name = Security::clean($name);
            if (is_array($val)) {
                $specFilters[$name] = array_map([Security::class, 'clean'], $val);
            } else {
                $specFilters[$name] = [Security::clean($val)];
            }
        }
    }

    $result = Products::parametricSearch($catId, $page, 24, $sort, $specFilters, $priceMin, $priceMax, $lang);
    $result['products'] = array_map('apiPublicProduct', Products::enrichMany($result['products']));
    return $result;
}

function apiProductSpecs(): array {
    $id = Security::int($_GET['id'] ?? 0);
    if (!$id) return ['error' => 'id required'];
    $lang = I18n::locale();
    return ['specifications' => Products::specifications($id, $lang)];
}

/** Browser CSP violation reports; no CSRF (browsers send them without page context). */
function apiCspReport(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'POST required'];
    }
    if (!Security::rateLimit('csp_report', 30) || !Security::rateLimit('csp_report_global', 600, 60, false)) {
        http_response_code(429);
        return ['error' => 'Too many requests'];
    }
    $body = (string)file_get_contents('php://input', false, null, 0, CspReports::MAX_BODY_BYTES + 1);
    CspReports::ingest($body);
    http_response_code(202);
    return ['ok' => true];
}

/** R64: a shop-script error in the customer's browser (storefront.js), see ClientErrorReports. */
function apiClientError(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'POST required'];
    }
    if (!Security::rateLimit('client_error', 10) || !Security::rateLimit('client_error_global', 300, 60, false)) {
        http_response_code(429);
        return ['error' => 'Too many requests'];
    }
    $body = (string)file_get_contents('php://input', false, null, 0, ClientErrorReports::MAX_BODY_BYTES + 1);
    // R66: the shop's hosts from its configuration, never the Host header the sender chooses.
    ClientErrorReports::ingest($body, ClientErrorReports::shopHosts());
    http_response_code(202);
    return ['ok' => true];
}

function apiCookieConsent(): array {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        return ['error' => 'POST required'];
    }
    if (!Security::csrfValidate()) {
        http_response_code(403);
        return ['error' => 'Invalid CSRF token'];
    }
    $cats = [
        'necessary' => true, // always
        'analytics' => !empty($_POST['analytics']),
        'marketing' => !empty($_POST['marketing']),
    ];
    // The banner sends GdprService's own method names; the short legacy spellings map onto them.
    $method = Security::str($_POST['method'] ?? 'preferences', 'preferences');
    $method = ['accept_all' => 'banner_accept_all', 'reject_all' => 'banner_reject_all'][$method] ?? $method;
    if (!in_array($method, ['banner_accept_all', 'banner_reject_all', 'preferences'], true)) {
        $method = 'preferences';
    }
    $cid = (int)($_SESSION['customer_id'] ?? 0);
    GdprService::logCookieConsent([
        'customer_id' => $cid > 0 ? $cid : null,
        'session_id'  => Security::sessionKey() ?: null,
        'ip'          => Security::clientIp(),
        'user_agent'  => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        'categories'  => $cats,
        'method'      => $method,
    ]);
    return ['ok' => true, 'categories' => $cats, 'method' => $method];
}

function apiPage(): array {
    $slug = Security::slug($_GET['slug'] ?? '');
    if (!$slug) return ['error' => 'slug required'];
    $stmt = Db::get()->prepare("SELECT * FROM pages WHERE store_id = :store AND slug = :slug AND status = 'active'");
    $stmt->execute([':store' => StoreContext::current()->id(), ':slug' => $slug]);
    $page = $stmt->fetch();
    if (!$page) { http_response_code(404); return ['error' => 'Page not found']; }
    // Translate if non-default locale
    $tr = json_decode($page['translations'] ?? '{}', true);
    $locale = I18n::locale();
    if ($locale !== I18n::sysDefault() && isset($tr[$locale])) {
        if (!empty($tr[$locale]['title'])) $page['title'] = $tr[$locale]['title'];
        if (!empty($tr[$locale]['body'])) $page['body'] = $tr[$locale]['body'];
    }
    return ['page' => ['slug' => $page['slug'], 'title' => $page['title'], 'body' => Security::sanitizeRichHtml((string)($page['body'] ?? ''))]];
}

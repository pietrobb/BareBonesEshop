<?php
/** Canonical, theme-facing storefront data contract. */
final class StorefrontViewModel
{
    public static function product(array $row): array
    {
        $source = self::enrichedProduct($row);
        $productId = (int)$source['id'];
        $categories = self::categories($productId);
        $attributes = self::attributes($productId);
        $variants = array_map(
            static fn(array $variant): array => self::variant($source, $variant),
            Products::variants($productId)
        );
        $availability = self::availability($source);
        foreach ($variants as $index => $variant) {
            $variants[$index]['selected'] = false;
            if (!$availability['purchasable'] && $variant['availability']['purchasable']) $availability = $variant['availability'];
        }
        // ?variant=<id> (the merchant feeds link each variant so) opens the page on that variant, at its price.
        $requested = is_string($_GET['variant'] ?? null) && ctype_digit($_GET['variant']) ? (int)$_GET['variant'] : 0;
        $price = self::price($source);
        $purchasable = array_keys(array_filter($variants, static fn(array $v): bool => $v['availability']['purchasable']));
        // R23: also one that cannot be bought now: the feed lists it out of stock at its price, and the page showed
        // another variant's price instead.
        $chosen = array_values(array_filter(array_keys($variants), static fn(int $i): bool => $variants[$i]['id'] === $requested))[0] ?? null;
        if ($chosen !== null) {
            $price = self::price(['price' => $variants[$chosen]['price_amount_minor'], 'currency' => strtolower($variants[$chosen]['currency'])]);
        }
        $chosen ??= $purchasable[0] ?? null;
        if ($chosen !== null) {
            $variants[$chosen]['selected'] = true;
            $availability = $variants[$chosen]['availability'];
        }
        $images = self::images($source);
        $url = self::productUrl((string)$source['slug']);
        // Structured data and og:image are read off-site: absolute URLs from app_url (never the Host header).
        $appUrl = rtrim((string)((require AppConfig::path(dirname(__DIR__)))['app_url'] ?? ''), '/');
        $absolute = static fn(string $local): string => $appUrl === '' || $local === '' || preg_match('#^https?://#i', $local)
            ? $local : $appUrl . Template::seoPath($local);
        $absoluteUrl = $absolute($url);
        $currency = strtoupper((string)($source['currency'] ?? StoreContext::current()->currency()));
        // All relation cards are built in one batch (one enrichment context, one availability query).
        $relationRows = Products::typedRelations($productId, 100);
        $relationCards = self::productCards($relationRows);
        $relations = [];
        foreach ($relationRows as $index => $relation) {
            $relations[(string)$relation['relation_type']][] = $relationCards[$index];
        }
        if (empty($relations['related'])) {
            $relations['related'] = array_values(self::productCards(Products::related($productId, 4)));
        }

        $breadcrumbs = [[
            'label' => I18n::t('home'),
            'url' => Template::storeUrl('/'),
            'current' => false,
        ]];
        foreach ($categories as $category) {
            $breadcrumbs[] = [
                'label' => $category['name'],
                'url' => $category['url'],
                'current' => false,
            ];
        }
        $breadcrumbs[] = ['label' => (string)$source['name'], 'url' => '', 'current' => true];

        $product = [
            'id' => $productId,
            'slug' => (string)$source['slug'],
            'sku' => (string)$source['sku'],
            'type' => (string)($source['product_type'] ?? 'simple'),
            'name' => (string)$source['name'],
            'summary' => (string)($source['summary'] ?? ''),
            'description_html' => Security::sanitizeRichHtml((string)($source['description'] ?? '')),
            'url' => $url,
            'currency' => $currency,
            'price' => $price,
            'availability' => $availability,
            'images' => $images,
            'categories' => $categories,
            'attributes' => $attributes,
            'custom_fields' => self::customFields($source['attrs'] ?? []),
            'variants' => $variants,
            'requires_variant' => $variants !== [],
            'relations' => $relations,
            'cart_form' => self::cartForm(),
            // R10 UX8: out of stock (not merely unpriced in this store) → "notify me when back in stock".
            'back_in_stock' => !$availability['purchasable'] && Pricing::soldInStore($currency) && BackInStock::offered($source) ? [
                'action' => Template::storeUrl('/?page=stock-notify'), 'csrf_token' => Security::csrfToken(),
                'email' => (string)(Customers::current()['email'] ?? ''),
            ] : null,
        ];

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product['name'],
            'description' => $product['summary'],
            'sku' => $product['sku'],
            'url' => $absoluteUrl,
        ];
        // No offer where the store does not sell it (no price in the store's currency).
        if ($product['price']['sold_in_store']) {
            $jsonLd['offers'] = [
                '@type' => 'Offer',
                'price' => Money::decimal($product['price']['amount_minor'], $currency),
                'priceCurrency' => $currency,
                'availability' => $availability['schema'],
                'url' => $absoluteUrl,
            ];
        }
        if ($images !== []) {
            $jsonLd['image'] = array_map($absolute, array_column($images, 'url'));
        }
        $brand = self::brandName((int)($source['brand_id'] ?? 0));
        if ($brand !== '') $jsonLd['brand'] = ['@type' => 'Brand', 'name' => $brand];
        $gtin = (string)($source['gtin'] ?? '');
        if (preg_match('/^(\d{8}|\d{12,14})$/', $gtin)) $jsonLd['gtin' . strlen($gtin)] = $gtin;
        if (trim((string)($source['mpn'] ?? '')) !== '') $jsonLd['mpn'] = trim((string)$source['mpn']);
        // Merchant listings (shipping, returns, brand/GTIN fallbacks) from the store's seo.product; the offer is digital
        // when the product is, or when its offered variant is a download (an e-book of a printed book).
        $store = StoreContext::current();
        $seo = $store->config()['seo'] ?? null;
        $jsonLd = MerchantListingJsonLd::apply($jsonLd, $product, is_array($seo) ? ($seo['product'] ?? null) : null,
            VariantAvailability::isDigitalType($product['type']) || ($chosen !== null && !empty($variants[$chosen]['digital'])),
            $store->currency(), (string)($store->legal()['country'] ?? ''));

        $model = [
            'page' => [
                'type' => 'product',
                'template' => 'product',
                'title' => $product['name'],
                'seo' => [
                    'title' => trim((string)($source['seo_title'] ?? '')) ?: $product['name'],
                    'description' => trim((string)($source['meta_description'] ?? '')) ?: $product['summary'],
                    'canonical_url' => $url,
                    'alternate_paths' => self::productAlternatePaths($row),
                    'image_url' => $absolute($images[0]['url'] ?? ''),
                    'json_ld' => [$jsonLd, JsonLd::breadcrumbList(array_map(
                        static fn(array $item): array => ['name' => $item['current'] ? $product['name'] : $item['label'], 'url' => $item['url'] !== '' ? Template::seoPath($item['url']) : ''],
                        $breadcrumbs
                    ), $appUrl)],
                ],
                'breadcrumbs' => $breadcrumbs,
            ],
            'product' => $product,
            'extensions' => [],
            't' => I18n::all(),
        ];
        $model['extensions'] = StorefrontViewModelRegistry::extensions('product', [
            'source' => $source,
            'model' => $model,
        ]);
        $reviews = $model['extensions']['reviews']['product'] ?? [];
        if (!empty($reviews['count'])) {
            $model['page']['seo']['json_ld'][0]['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => (float)$reviews['average'],
                'reviewCount' => (int)$reviews['count'],
            ];
        }
        return $model;
    }

    public static function productCard(array $row): array
    {
        return self::productCards([$row])[0];
    }

    /**
     * Card models for a listing with a constant query budget: rows that are not enriched yet share
     * one Products::enrichMany() context (categories, price lists, promotions) and purchasability
     * is one batched lookup. Keys and order of $rows are preserved.
     */
    public static function productCards(array $rows): array
    {
        if ($rows === []) return [];
        $products = [];
        $raw = [];
        foreach ($rows as $key => $row) {
            $row = I18n::product($row);
            if (!is_array($row['images'] ?? null) || !is_array($row['attrs'] ?? null)) $raw[$key] = $row;
            else $products[$key] = $row;
        }
        if ($raw !== []) $products = Products::enrichMany($raw) + $products;
        $ids = array_map(static fn(array $product): int => (int)$product['id'], $products);
        $purchasable = VariantAvailability::purchasableMany($ids);
        // A product whose stock is held by its variants (sizes, or an e-book next to its print editions) is listed by them.
        $variantStates = VariantAvailability::variantStatesMany($ids);
        $withVariants = self::productsWithVariants($ids);
        $cartForm = self::cartForm();
        $cards = [];
        foreach (array_keys($rows) as $key) {
            $product = $products[$key];
            $state = $variantStates[(int)$product['id']] ?? null;
            if ($state !== null) $product['stock'] = $state['quantity'];
            $images = self::images($product);
            $cards[$key] = [
                'id' => (int)$product['id'],
                'slug' => (string)$product['slug'],
                'sku' => (string)$product['sku'],
                'type' => (string)($product['product_type'] ?? 'simple'),
                'name' => (string)$product['name'],
                'summary' => (string)($product['summary'] ?? ''),
                // The product's own attrs (author, brand, ...) as on the product page, for a card subtitle.
                'custom_fields' => self::customFields($product['attrs'] ?? []),
                'url' => self::productUrl((string)$product['slug']),
                'price' => self::price($product),
                'availability' => $state !== null
                    ? self::availability($product, null, $state['purchasable'], $state['in_stock'])
                    : self::availability($product, null, $purchasable[(int)$product['id']] ?? false),
                'image' => $images[0] ?? null,
                // A product with variants is bought on its page (Cart::addValidated refuses it without one).
                'requires_variant' => isset($withVariants[(int)$product['id']]),
                'cart_form' => $cartForm,
            ];
        }
        return $cards;
    }

    /**
     * Target of the theme's add-to-cart forms: the storefront cart POST (index.php, store prefix included)
     * that works without JavaScript and redirects back to the page the form is on.
     * @return array{action: string, csrf_token: string, redirect: string}
     */
    public static function cartForm(): array
    {
        $home = Template::storeUrl('/');
        return [
            'action' => $home,
            'csrf_token' => Security::csrfToken(),
            'redirect' => Security::safeLocalPath($_SERVER['REQUEST_URI'] ?? '', $home),
        ];
    }

    /**
     * Ids (as keys) of the given products that have variants, in one query per 500 ids.
     * @param array<int> $productIds
     * @return array<int, true>
     */
    private static function productsWithVariants(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter($productIds, static fn(int $id): bool => $id > 0)));
        $result = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = Db::get()->prepare('SELECT DISTINCT product_id FROM variants WHERE product_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $result[(int)$id] = true;
        }
        return $result;
    }

    public static function home(): array
    {
        $storeConfig = StoreContext::current()->config();
        $themePage = (array)(Template::loadLayouts()['pages']['homepage'] ?? []);
        $pageConfig = (array)($storeConfig['storefront']['pages']['home'] ?? $themePage);
        $sections = self::pageSections((array)($pageConfig['sections'] ?? []), ['page_type' => 'home']);
        $title = trim((string)($pageConfig['title'] ?? '')) ?: I18n::t('home');
        return [
            'page' => [
                'slug' => '', 'type' => 'home', 'template' => 'homepage',
                'layout' => self::slug((string)($pageConfig['layout'] ?? 'storefront'), 'storefront'),
                'title' => $title,
                'seo' => ['title' => $title, 'description' => (string)($pageConfig['description'] ?? ''), 'canonical_url' => Template::storeUrl('/'), 'image_url' => '', 'json_ld' => []],
                'breadcrumbs' => [], 'sections' => $sections,
            ],
            'sections' => $sections,
            'extensions' => StorefrontViewModelRegistry::extensions('home', ['sections' => $sections]),
            't' => I18n::all(),
        ];
    }

    public static function cmsPage(array $row): array
    {
        $body = Security::sanitizeRichHtml((string)($row['body'] ?? ''));
        $sections = self::pageSections($row['sections'] ?? '[]', ['page_type' => 'cms', 'source' => $row]);
        if ($sections === []) {
            $sections = self::pageSections([[
                'id' => 'content', 'type' => 'rich-text',
                'content' => ['heading' => (string)$row['title'], 'body_html' => $body],
            ]], ['page_type' => 'cms', 'source' => $row]);
        }
        $url = Template::storeUrl('/page/' . rawurlencode((string)$row['slug']));
        $description = trim((string)($row['meta_description'] ?? '')) ?: mb_substr(trim(strip_tags($body)), 0, 320);
        $model = [
            'page' => [
                'slug' => (string)$row['slug'],
                'type' => (string)($row['page_type'] ?? 'content'),
                'template' => self::slug((string)($row['template'] ?? 'cms'), 'cms'),
                'layout' => self::slug((string)($row['layout'] ?? 'storefront'), 'storefront'),
                'title' => (string)$row['title'],
                'body_html' => $body,
                'seo' => [
                    'title' => trim((string)($row['seo_title'] ?? '')) ?: (string)$row['title'],
                    'description' => $description,
                    'canonical_url' => $url,
                    'image_url' => '',
                    'json_ld' => [],
                ],
                'breadcrumbs' => [
                    ['label' => I18n::t('home'), 'url' => Template::storeUrl('/'), 'current' => false],
                    ['label' => (string)$row['title'], 'url' => '', 'current' => true],
                ],
                'sections' => $sections,
            ],
            'sections' => $sections,
            'extensions' => [],
            't' => I18n::all(),
        ];
        $model['extensions'] = StorefrontViewModelRegistry::extensions('cms_page', ['source' => $row, 'model' => $model]);
        return $model;
    }

    private static function enrichedProduct(array $row): array
    {
        $row = I18n::product($row);
        if (!is_array($row['images'] ?? null) || !is_array($row['attrs'] ?? null)) {
            return Products::enrich($row);
        }
        $row['description'] = Security::sanitizeRichHtml((string)($row['description'] ?? ''));
        unset($row['cost_price']);
        return $row;
    }

    private static function price(array $product): array
    {
        $amount = max(0, (int)($product['price'] ?? 0));
        $compare = isset($product['compare_price']) && (int)$product['compare_price'] > $amount
            ? (int)$product['compare_price']
            : null;
        $currency = (string)($product['currency'] ?? '') ?: StoreContext::current()->currency();
        // R29: not sold in this store without a price in its currency: no price in another currency (was: "12,90 €"
        // next to "Not available" in the PLN store). The availability label says why.
        $sold = Pricing::soldInStore($currency);
        return [
            'amount_minor' => $amount,
            'formatted' => $sold ? I18n::price($amount, $currency) : '',
            'compare_amount_minor' => $compare,
            'compare_formatted' => $compare === null || !$sold ? '' : I18n::price($compare, $currency),
            'vat_note' => $sold ? self::vatNote() : '',
            'sold_in_store' => $sold,
        ];
    }

    /**
     * What the shown price contains (DE PAngV § 3: "inkl. MwSt., zzgl. Versandkosten"; elsewhere the same as good
     * practice). A seller outside the EU VAT system gets none; one not registered for VAT says it charges none.
     */
    private static function vatNote(): string
    {
        $legal = StoreContext::current()->sellerLegal();
        if (!VatService::isEuCountry(strtoupper((string)($legal['country'] ?? '')))) return '';
        $registered = StoreSettings::vatRegistered($legal);
        return I18n::t($registered ? 'price_incl_vat' : 'price_no_vat');
    }

    private static function availability(array $product, ?int $variantId = null, ?bool $purchasable = null, ?bool $inStock = null): array
    {
        $digital = VariantAvailability::isDigitalType((string)($product['product_type'] ?? ''));
        $quantity = max(0, (int)($product['stock'] ?? 0));
        $purchasable ??= VariantAvailability::isPurchasable((int)$product['id'], $variantId);
        // Shown, but not sold in this store without a price in its currency (Pricing::soldInStore, Cart refuses it).
        $priced = Pricing::soldInStore((string)($product['currency'] ?? StoreContext::current()->currency()));
        $purchasable = $purchasable && $priced;
        $inStock ??= $digital || $quantity > 0;
        // Purchasable without stock means the inventory policy sells ahead of it (backorder or preorder).
        $schema = !$purchasable ? 'OutOfStock'
            : ($inStock ? 'InStock' : (($product['inventory_policy'] ?? '') === Inventory::PREORDER ? 'PreOrder' : 'BackOrder'));
        return [
            'purchasable' => $purchasable,
            'tracks_stock' => !$digital,
            'in_stock' => $inStock,
            'quantity' => $quantity,
            'label' => !$priced ? I18n::t('product_unavailable')
                : ($purchasable && $inStock ? I18n::t('in_stock') : ($purchasable ? I18n::t('available') : I18n::t('out_of_stock'))),
            'schema' => 'https://schema.org/' . $schema,
        ];
    }

    /** A variant of an enriched product as the product page offers it: its own price and availability (also the feed's). */
    public static function variant(array $product, array $variant): array
    {
        $variantProduct = $product;
        $variantProduct['stock'] = (int)($variant['stock'] ?? 0);
        $digital = (int)($variant['digital'] ?? 0) === 1;
        if ($digital) $variantProduct['product_type'] = 'digital';
        if (($variant['inventory_policy'] ?? 'inherit') !== 'inherit') $variantProduct['inventory_policy'] = $variant['inventory_policy'];
        $delta = (int)($variant['price_delta'] ?? 0);
        $amount = $variant['price_absolute'] !== null
            ? (int)$variant['price_absolute']
            : (int)$product['price'] + $delta;
        $currency = (string)($product['currency'] ?? StoreContext::current()->currency());
        if (isset($product['catalog_price'])) {
            // The store's price list sells the product in its currency; the surcharge is a catalog-currency amount,
            // so the variant is priced as the cart will price it (its own row, or the catalog price when it has none).
            $catalog = $product['catalog_price'];
            $priced = Pricing::applyPriceList(['id' => (int)$product['id'], 'currency' => $catalog['currency'],
                'price' => $variant['price_absolute'] !== null ? (int)$variant['price_absolute'] : (int)$catalog['price'] + $delta],
                (int)$variant['id'], 1, (int)($_SESSION['customer_id'] ?? 0) ?: null);
            [$amount, $currency] = [Money::round((int)$priced['price'], (string)$priced['currency']), (string)$priced['currency']];
            $delta = $currency === (string)$product['currency'] ? $amount - (int)$product['price'] : 0;
        }
        $variantProduct['currency'] = $currency;
        return [
            'id' => (int)$variant['id'],
            'sku' => (string)$variant['sku'],
            'name' => (string)$variant['name'],
            'attributes' => self::customFields(json_decode((string)($variant['attrs'] ?? '{}'), true) ?: []),
            'price_delta_minor' => $delta,
            'price_amount_minor' => max(0, $amount),
            'price_formatted' => Pricing::soldInStore($currency) ? I18n::price(max(0, $amount), $currency) : '',
            'currency' => strtoupper($currency),
            'digital' => $digital,
            'availability' => self::availability($variantProduct, (int)$variant['id']),
        ];
    }

    private static function categories(int $productId): array
    {
        $result = [];
        foreach (Products::categoryIds($productId) as $categoryId) {
            $row = Categories::byId($categoryId);
            if (!$row) continue;
            $row = I18n::category($row);
            $result[] = [
                'id' => (int)$row['id'],
                'name' => (string)$row['name'],
                'slug' => (string)$row['slug'],
                'url' => Template::storeUrl('/category/' . rawurlencode((string)$row['slug'])), // the router resolves slugs, not nested paths
            ];
        }
        return $result;
    }

    private static function attributes(int $productId): array
    {
        $rows = Products::attrs($productId);
        $specifications = [];
        foreach (array_unique([I18n::locale(), StoreContext::current()->defaultLocale(), 'en', 'sk']) as $locale) {
            $specifications = Products::specifications($productId, $locale);
            if ($specifications !== []) break;
        }
        foreach ($specifications as $specification) {
            $rows[] = [
                'attr_name' => $specification['criteria_name'],
                'attr_value' => $specification['criteria_value'],
                'numeric_val' => $specification['numeric_val'],
            ];
        }
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            $label = (string)$row['attr_name'];
            $value = (string)$row['attr_value'];
            $key = $label . "\0" . $value;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $result[] = [
                'code' => self::slug(Str::normalizeToken($label), 'attribute'),
                'label' => I18n::attrLabel($label),
                'value' => I18n::attr($label, $value),
                'numeric_value' => $row['numeric_val'] === null ? null : (float)$row['numeric_val'],
                'group' => null,
            ];
        }
        return $result;
    }

    private static function brandName(int $brandId): string
    {
        if ($brandId <= 0) return '';
        $stmt = Db::get()->prepare('SELECT name FROM brands WHERE id = :id AND store_id = :catalog AND active = 1');
        $stmt->execute([':id' => $brandId, ':catalog' => StoreContext::current()->catalogId()]);
        return (string)($stmt->fetchColumn() ?: '');
    }

    private static function images(array $product): array
    {
        $rows = is_array($product['images'] ?? null)
            ? $product['images']
            : (json_decode((string)($product['images'] ?? '[]'), true) ?: []);
        $alts = is_array($product['image_alts'] ?? null) ? $product['image_alts'] : (json_decode((string)($product['image_alts'] ?? ''), true) ?: []);
        $result = [];
        foreach (array_values($rows) as $index => $image) {
            $data = is_array($image) ? $image : ['url' => (string)$image];
            $raw = trim((string)($data['url'] ?? ''));
            if ($raw === '' || $raw === 'placeholder.jpg') continue;
            $alt = trim((string)($alts[$raw] ?? ''));
            if ($alt === '') $alt = trim((string)($data['alt'] ?? ''));
            // Feeds often carry alt:"" — fall back to the product name so the image is never announced as nameless.
            if ($alt === '') $alt = trim((string)($product['name'] ?? ''));
            $result[] = [
                'url' => self::imageUrl($raw, 'full'),
                'thumbnail_url' => self::imageUrl((string)($data['thumbnail_url'] ?? $raw), 'thumb'),
                'alt' => $alt,
                'primary' => isset($data['primary']) ? (bool)$data['primary'] : $index === 0,
            ];
        }
        return $result;
    }

    private static function customFields(mixed $value): array
    {
        if (is_string($value)) $value = json_decode($value, true) ?: [];
        if (!is_array($value)) return [];
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,79}$/', $key) || CatalogAttributes::isAdminOnly($key)) continue;
            if (is_scalar($item) || $item === null) $result[$key] = $item;
            elseif (is_array($item)) $result[$key] = self::safeData($item);
        }
        return $result;
    }

    private static function pageSections(mixed $encoded, array $context): array
    {
        try {
            // Rows saved before *url validation render with the offending URL blanked, not as a link.
            $sections = json_decode(ContentService::sanitizeSections($encoded, true), true, 32, JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException|JsonException $exception) {
            return [];
        }
        foreach ($sections as $index => $section) {
            $source = $section['data_source'] ?? null;
            $provided = is_array($source)
                ? StorefrontSectionRegistry::resolve((string)$source['provider'], (array)$source['parameters'], $context + ['section' => $section])
                : [];
            $sections[$index]['data'] = array_replace_recursive($provided, (array)$section['data']);
        }
        return $sections;
    }

    private static function safeData(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (!is_int($key) && (!is_string($key) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,79}$/', $key))) continue;
            if (is_array($value)) $result[$key] = self::safeData($value);
            elseif (is_scalar($value) || $value === null) $result[$key] = is_string($value) ? trim($value) : $value;
        }
        return $result;
    }

    /**
     * Prefix-less product path per hreflang locale: the slug I18n::product() gives that language (its translated
     * slug, else the base slug), so an alternate is the page's canonical URL in that language, not this one's slug.
     * @return array<string, string>
     */
    private static function productAlternatePaths(array $row): array
    {
        $translations = json_decode((string)($row['translations'] ?? '{}'), true);
        $hreflang = Bootstrap::hreflangAlternates('/');
        $paths = [];
        // R59 (review round 24, finding 6): by hreflang code (de-AT) and by locale (de, which the regional alternates use).
        foreach (array_keys($hreflang['alternates'] + $hreflang['secondary']) as $code) {
            $locale = (string)($hreflang['locales'][(string)$code] ?? $code);
            $slug = is_array($translations) ? (string)($translations[$locale]['slug'] ?? '') : '';
            $paths[(string)$code] = $paths[$locale] = UrlAliases::outbound('/product/' . rawurlencode($slug !== '' ? $slug : (string)$row['slug']));
        }
        return $paths;
    }

    public static function productUrl(string $slug): string
    {
        return Template::storeUrl('/product/' . rawurlencode($slug));
    }

    /** Canonical category listing URL (the /category/{slug} route StorefrontSeo::categoryPath() declares). */
    public static function categoryUrl(string $slug): string
    {
        return Template::storeUrl('/category/' . rawurlencode($slug));
    }

    /**
     * Storefront URL of a stored product image reference (HTTP(S) URL, local path, or uploads file). An http:// URL
     * is served as https:// (the browser blocks mixed content). For an upload of the local storage (/uploads/...) a
     * smaller size uses the resized copy the image_resize job wrote next to it, once it exists: cards and thumbnail
     * strips get the 600 px "medium" copy instead of the full original.
     */
    public static function imageUrl(string $value, string $size = 'full'): string
    {
        $value = trim($value);
        if (preg_match('#^https?://#i', $value)) return (string)preg_replace('#^http://#i', 'https://', $value);
        if (str_starts_with($value, '/')) {
            $variant = ['thumb' => 'medium', 'medium' => 'medium', 'large' => 'large'][$size] ?? null;
            if ($variant !== null && preg_match('#^/uploads/((?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+)\.(jpe?g|png|gif|webp)$#', $value, $m)
                && is_file(dirname(__DIR__) . "/uploads/{$m[1]}-{$variant}.{$m[2]}")) {
                return Template::url("/uploads/{$m[1]}-{$variant}.{$m[2]}");
            }
            return Template::url($value);
        }
        $segments = array_values(array_filter(explode('/', str_replace('\\', '/', $value)), static fn(string $part): bool => $part !== ''));
        if ($segments === [] || in_array('..', $segments, true)) return '';
        return Template::url('/uploads/' . $size . '/' . implode('/', array_map('rawurlencode', $segments)));
    }

    private static function slug(string $value, string $fallback): string
    {
        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,79}$/', $value) ? $value : $fallback;
    }
}

<?php
/**
 * Sitemap — dynamic multi-locale XML sitemap generator.
 *
 * Emits one <url> entry per (canonical path × store locale, and × further store language as ?lang=), each carrying the
 * full set of <xhtml:link rel="alternate" hreflang="…"> alternates plus an
 * x-default, so search engines see every localized variant of every page.
 *
 * Canonical (locale-neutral, prefix-less) paths covered:
 *   /                       homepage
 *   /category/{slug}        every category
 *   /product/{slug}         every active product
 *   /page/{slug}            every active CMS page
 *
 * The generation is pure (string in, string out) so it can be unit-tested
 * without an HTTP round-trip.
 */
class Sitemap {

    /** url_prefix of the default store (for hreflang=x-default). */
    public static function xDefaultPrefix(): string {
        return Bootstrap::hreflangAlternates('/')['xDefaultPrefix'];
    }

    /**
     * Collect every canonical (prefix-less) path that should appear in the
     * sitemap for one store (default: the active store). Always includes the
     * homepage; categories/products come from the store's catalog, CMS pages
     * from the store itself. Missing tables are skipped gracefully.
     */
    public static function paths(?StoreContext $store = null): array {
        $store ??= StoreContext::current();
        $paths = ['/'];

        try {
            $db = Db::get();
            $queries = [
                '/category/' => ["SELECT slug FROM categories WHERE store_id = :store AND slug IS NOT NULL AND slug != '' ORDER BY slug", $store->catalogId()],
                '/product/' => ["SELECT slug FROM products WHERE store_id = :store AND status = 'active' AND slug IS NOT NULL AND slug != '' ORDER BY slug", $store->catalogId()],
                '/page/' => ["SELECT slug FROM pages WHERE store_id = :store AND status = 'active' AND slug IS NOT NULL AND slug != '' ORDER BY slug", $store->id()],
            ];
            foreach ($queries as $route => [$sql, $owner]) {
                $stmt = $db->prepare($sql);
                $stmt->execute([':store' => $owner]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $slug) $paths[] = $route . $slug;
            }
        } catch (\Throwable $ignore) {
            /* fresh install — tables may not exist yet; homepage alone is valid */
        }

        return array_values(array_unique(array_map([UrlAliases::class, 'outbound'], $paths)));
    }

    /**
     * Storefront stores in config order: store id => locale, url_prefix, catalog and page owner.
     * hreflang alternates are emitted only between stores that serve the path.
     * @return array<string, array{locale: string, code: ?string, prefix: string, catalog: string, id: string}>
     */
    private static function stores(): array {
        $config = Bootstrap::stores();
        // R59 (review round 24, finding 6): the hreflang code of each store's own language (de-AT next to de-DE).
        $hreflang = Bootstrap::hreflangAlternates('/', false);
        $codes = [];
        foreach (array_keys($hreflang['alternates']) as $code) $codes[(string)$hreflang['stores'][(string)$code]] = (string)$code;
        $stores = [];
        foreach (array_keys($config['stores'] ?? []) as $storeId) {
            try {
                $store = StoreContext::resolve($config, '/', '', (string)$storeId);
            } catch (InvalidArgumentException) {
                continue; // store without a storefront channel has no public URLs
            }
            if (!$store->isPublic()) continue;
            $stores[(string)$storeId] = [
                'locale' => (string)($store->config()['default_locale'] ?? 'en'),
                // R65 (review round 25, medium 6): null for a store without an hreflang code of its own (a second store of
                // one language and country), as its pages. Was: its locale ("de"), a code no page announces.
                'code' => $codes[(string)$storeId] ?? null,
                // R66: that store's pages announce themselves under the shared code (Bootstrap::hreflangAlternates()).
                'self_code' => $hreflang['shadowed'][(string)$storeId] ?? null,
                'prefix' => (string)($store->config()['url_prefix'] ?? ''),
                'catalog' => $store->catalogId(),
                'id' => $store->id(),
                'config' => $store->config(),
            ];
        }
        return $stores;
    }

    /**
     * R23 (T19): store id => the base its URLs are on. A store on its own domain is there (Security::storeAppUrl);
     * the others share app_url, or $base when $base is no store's own domain (or without app_url). Only the stores
     * on $base get <loc> entries in this sitemap (a sitemap lists its own host); every alternate is on its store's base.
     * @return array<string, string>
     */
    private static function bases(array $stores, string $base): array {
        $appUrl = Security::configuredAppUrl();
        $own = [];
        foreach ($stores as $storeId => $store) {
            $domainBase = Security::storeAppUrl($appUrl ?? $base, $store['config']);
            if ($domainBase !== rtrim($appUrl ?? $base, '/')) $own[(string)$storeId] = $domainBase;
        }
        $shared = in_array($base, $own, true) && $appUrl !== null ? rtrim($appUrl, '/') : $base;
        $bases = [];
        foreach (array_keys($stores) as $storeId) $bases[(string)$storeId] = $own[(string)$storeId] ?? $shared;
        return $bases;
    }

    /** Protocol limits per sitemap file (sitemaps.org): 50,000 <url> entries and 50 MB uncompressed. */
    public const MAX_URLS = 50000;
    public const MAX_BYTES = 50000000;
    private static int $maxUrls = self::MAX_URLS;
    private static int $maxBytes = self::MAX_BYTES;

    /** Test hook: a lower per-file limit exercises the sitemap index without 50k rows. */
    public static function setMaxUrlsForTesting(?int $max): void {
        self::$maxUrls = $max === null ? self::MAX_URLS : max(1, $max);
    }

    /** Test hook: a lower per-file byte limit exercises size-based splitting without 50 MB of XML. */
    public static function setMaxBytesForTesting(?int $max): void {
        self::$maxBytes = $max === null ? self::MAX_BYTES : max(1, $max);
    }

    private const URLSET_OPEN = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
    private const URLSET_CLOSE = "</urlset>\n";

    /**
     * Render the sitemap XML for the given absolute base (scheme + host + install path, no
     * trailing slash), e.g. "https://shop.example". Part 0 is /sitemap.xml: the full urlset while
     * it fits MAX_URLS and MAX_BYTES, otherwise a <sitemapindex> of /sitemap-1.xml … /sitemap-N.xml (parts 1..N).
     * @throws OutOfRangeException for a part that does not exist
     */
    public static function xml(string $base, int $part = 0): string {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) throw new RuntimeException('Unable to create sitemap stream');
        self::write($stream, $base, $part);
        rewind($stream);
        $xml = (string)stream_get_contents($stream);
        fclose($stream);
        return $xml;
    }

    /**
     * Stream one sitemap document (see xml()) into $out.
     * @param resource $out
     * @throws OutOfRangeException for a part that does not exist
     */
    public static function write($out, string $base, int $part = 0): void {
        $base = rtrim($base, '/');
        $stores = self::stores();
        // Every hreflang alternate repeats in each store's <url>, so with several stores 50,000 URLs reached 45 MB:
        // parts are cut by both limits, which needs one pass over the entries to number them.
        $parts = 0;
        foreach (self::partEntries($stores, $base) as [$number]) $parts = $number;
        $parts = max(1, $parts);
        if ($part < 0 || $part > $parts || ($part > 0 && $parts === 1)) throw new OutOfRangeException('Unknown sitemap part');
        if ($part === 0 && $parts > 1) {
            $e = static fn(string $s): string => htmlspecialchars(MarketingFeed::xmlText($s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            fwrite($out, '<?xml version="1.0" encoding="UTF-8"?>' . "\n");
            fwrite($out, '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n");
            for ($number = 1; $number <= $parts; $number++) {
                fwrite($out, '  <sitemap><loc>' . $e($base . '/sitemap-' . $number . '.xml') . "</loc></sitemap>\n");
            }
            fwrite($out, "</sitemapindex>\n");
            return;
        }

        fwrite($out, self::URLSET_OPEN);
        $wanted = max(1, $part);
        foreach (self::partEntries($stores, $base) as [$number, $entry]) {
            if ($number > $wanted) break;
            if ($number === $wanted) fwrite($out, $entry);
        }
        fwrite($out, self::URLSET_CLOSE);
    }

    /**
     * Every <url> entry with the number of the part it belongs to: a new part starts when the current one has
     * MAX_URLS entries or the next entry would take the file (with its urlset wrapper) past MAX_BYTES.
     * @return Generator<int, array{0: int, 1: string}>
     */
    private static function partEntries(array $stores, string $base): Generator {
        // R23: quotes are escaped too (a CSV slug with " ended the href attribute and broke the sitemap).
        $e = static fn(string $s): string => htmlspecialchars(MarketingFeed::xmlText($s), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $defaultStore = (string)(Bootstrap::stores()['default_store'] ?? '');
        $wrapper = strlen(self::URLSET_OPEN) + strlen(self::URLSET_CLOSE);
        [$number, $count, $bytes] = [1, 0, $wrapper];
        $versions = self::languageVersions($stores);
        $bases = self::bases($stores, $base);
        foreach (self::entries($stores) as [$path, $storeIds, $localized]) {
            $pathIn = static fn(string $locale): string => $localized[$locale] ?? $path;
            $urls = [];
            $alternates = [];
            foreach ($storeIds as $storeId) {
                $urls[$storeId] = $bases[$storeId] . $stores[$storeId]['prefix'] . $pathIn($stores[$storeId]['locale']);
                if ($stores[$storeId]['code'] !== null) $alternates[$stores[$storeId]['code']] ??= $urls[$storeId];
            }
            // R22: a store's further languages are pages of their own (?lang=), announced by the page's hreflang
            // (Seo::head()); the sitemap listed only each store's default language.
            $languageUrls = [];
            foreach ($storeIds as $storeId) {
                foreach ($versions[$storeId] ?? [] as $code => $locale) {
                    $languageUrls[$storeId][] = $alternates[$code] ??= $bases[$storeId] . Bootstrap::withLang($stores[$storeId]['prefix'] . $pathIn($locale), $locale);
                }
            }
            $linksOf = static function (array $alternates) use ($e, $urls, $defaultStore): string {
                $links = '';
                foreach ($alternates as $altLocale => $altUrl) {
                    $links .= '    <xhtml:link rel="alternate" hreflang="' . $e((string)$altLocale)
                        . '" href="' . $e($altUrl) . "\"/>\n";
                }
                if (isset($urls[$defaultStore])) {
                    $links .= '    <xhtml:link rel="alternate" hreflang="x-default" href="' . $e($urls[$defaultStore]) . "\"/>\n";
                }
                return $links;
            };
            $links = $linksOf($alternates);
            $locs = [];
            foreach ($urls as $storeId => $url) {
                if ($bases[$storeId] !== $base) continue;
                $selfCode = $stores[$storeId]['self_code'] ?? null;
                $locs[] = [$url, $selfCode === null ? $links : $linksOf(array_replace($alternates, [$selfCode => $url]))];
            }
            foreach ($languageUrls as $storeId => $list) if ($bases[$storeId] === $base) foreach ($list as $url) $locs[] = [$url, $links];
            foreach ($locs as [$url, $urlLinks]) {
                $entry = "  <url>\n" . '    <loc>' . $e($url) . "</loc>\n" . $urlLinks . "  </url>\n";
                if ($count > 0 && ($count >= self::$maxUrls || $bytes + strlen($entry) > self::$maxBytes)) {
                    [$number, $count, $bytes] = [$number + 1, 0, $wrapper];
                }
                $count++;
                $bytes += strlen($entry);
                yield [$number, $entry];
            }
        }
    }

    /** Rows of one product keyset chunk (products.slug is globally unique, so it is the cursor). */
    private const PRODUCT_CHUNK = 1000;

    /**
     * R22: hreflang code => locale of each store's further languages, as Bootstrap::hreflangAlternates() announces
     * them on the page: a language no store has as its own by its locale, the others language-region qualified.
     * @return array<string, array<string, string>> store id => [hreflang code => locale]
     */
    private static function languageVersions(array $stores): array {
        // R23: by store id, not url_prefix: two stores on their own domains may both have the empty prefix.
        $hreflang = Bootstrap::hreflangAlternates('/', false);
        $versions = [];
        foreach ($hreflang['secondary'] as $locale => $prefix) {
            $storeId = $hreflang['stores'][(string)$locale] ?? null;
            if ($storeId !== null && isset($stores[$storeId])) $versions[$storeId][(string)$locale] = (string)$locale;
        }
        foreach ($hreflang['regional'] as $code => $target) {
            $storeId = $hreflang['stores'][(string)$code] ?? null;
            if ($storeId !== null && isset($stores[$storeId])) $versions[$storeId][(string)$code] = (string)$target['locale'];
        }
        return $versions;
    }

    /**
     * Every sitemap path, streamed: [prefix-less path, ids of the stores serving it, path per locale where a translated
     * slug differs]. Homepage, then categories, products and CMS pages by slug. Products are read in keyset chunks,
     * never all at once: 200k products × several stores used to exhaust the memory limit.
     * @return Generator<int, array{0: string, 1: list<string>, 2: array<string, string>}>
     */
    private static function entries(array $stores): Generator {
        $owners = static function (string $kind) use ($stores): array {
            $byOwner = [];
            foreach ($stores as $storeId => $store) $byOwner[$store[$kind]][] = (string)$storeId;
            return $byOwner;
        };
        yield ['/', array_map('strval', array_keys($stores)), []];

        $catalogs = $owners('catalog');
        foreach (self::slugOwners("SELECT DISTINCT slug, store_id FROM categories WHERE slug IS NOT NULL AND slug != ''", array_keys($catalogs)) as $slug => $catalogIds) {
            $serving = array_merge(...array_map(static fn(string $catalog): array => $catalogs[$catalog], $catalogIds));
            yield [UrlAliases::outbound('/category/' . $slug), self::inStoreOrder($serving, $stores), []];
        }
        foreach (self::products(array_keys($catalogs)) as $row) {
            $translations = str_contains((string)$row['translations'], '"slug"') ? json_decode((string)$row['translations'], true) : null;
            $localized = [];
            foreach (is_array($translations) ? $translations : [] as $locale => $fields) {
                $slug = is_array($fields) ? (string)($fields['slug'] ?? '') : '';
                if ($slug !== '' && $slug !== $row['slug']) $localized[(string)$locale] = UrlAliases::outbound('/product/' . rawurlencode($slug));
            }
            yield [UrlAliases::outbound('/product/' . $row['slug']), $catalogs[(string)$row['store_id']], $localized];
        }
        $pageOwners = $owners('id');
        foreach (self::slugOwners("SELECT DISTINCT slug, store_id FROM pages WHERE status = 'active' AND slug IS NOT NULL AND slug != ''", array_keys($pageOwners)) as $slug => $ownerIds) {
            $serving = array_merge(...array_map(static fn(string $owner): array => $pageOwners[$owner], $ownerIds));
            yield [UrlAliases::outbound('/page/' . $slug), self::inStoreOrder($serving, $stores), []];
        }
    }

    /**
     * Slug => owner ids (catalogs or stores) for the small per-owner tables (categories, CMS pages), in slug order.
     * @return array<string, list<string>>
     */
    private static function slugOwners(string $sql, array $owners): array {
        if (!$owners) return [];
        $params = [];
        foreach (array_values($owners) as $i => $owner) $params[":o{$i}"] = (string)$owner;
        $grouped = [];
        try {
            $stmt = Db::get()->prepare($sql . ' AND store_id IN (' . implode(', ', array_keys($params)) . ')');
            $stmt->execute($params);
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) $grouped[(string)$row['slug']][] = (string)$row['store_id'];
        } catch (\Throwable) {
            return []; // fresh install — the table may not exist yet
        }
        ksort($grouped, SORT_STRING);
        return $grouped;
    }

    /**
     * Active products of the given catalogs in slug order, PRODUCT_CHUNK rows per query.
     * @return Generator<int, array{slug: string, store_id: string, translations: ?string}>
     */
    private static function products(array $catalogs): Generator {
        if (!$catalogs) return;
        $params = [];
        foreach (array_values($catalogs) as $i => $catalog) $params[":c{$i}"] = (string)$catalog;
        $sql = "SELECT slug, store_id, translations FROM products WHERE status = 'active' AND slug IS NOT NULL AND slug != ''
            AND store_id IN (" . implode(', ', array_keys($params)) . ')';
        $after = null;
        do {
            try {
                $stmt = Db::get()->prepare($sql . ($after === null ? '' : ' AND slug > :after') . ' ORDER BY slug LIMIT ' . self::PRODUCT_CHUNK);
                $stmt->execute($after === null ? $params : $params + [':after' => $after]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable) {
                return; // fresh install — no products table yet
            }
            foreach ($rows as $row) yield $row;
            $after = $rows ? (string)$rows[count($rows) - 1]['slug'] : null;
        } while (count($rows) === self::PRODUCT_CHUNK);
    }

    /** @return list<string> the given store ids in store config order */
    private static function inStoreOrder(array $storeIds, array $stores): array {
        return array_values(array_intersect(array_keys($stores), $storeIds));
    }
}

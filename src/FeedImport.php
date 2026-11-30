<?php
/**
 * BareBones Shop — Feed Import Engine
 *
 * Downloads XML/CSV feeds, maps fields to internal format,
 * upserts products and updates warehouse stock.
 *
 * Supports:
 * - XML feeds: <SHOP><SHOPITEM> (Heureka/NeoSolar standard)
 * - CSV feeds: header row with mapped column names
 * - Field mapping via JSON: {"ITEM_ID": "sku", "PRODUCTNAME": "name", ...}
 * - Stock sync per warehouse
 * - Scheduled via cron (cli/feed-sync.php)
 */
class FeedImport {

    /** Full upsert: create or update products with every mapped field, then set the warehouse stock. */
    public const MODE_UPSERT = 'upsert';
    /** Existing products of the catalog: update the price and the warehouse stock, never create or touch content. */
    public const MODE_PRICE_STOCK = 'price_stock';
    /** Existing products/variants of the catalog: only the warehouse stock changes; nothing is created or overwritten. */
    public const MODE_STOCK_ONLY = 'stock_only';
    /** The import modes the admin form offers, Warehouse::saveFeed() accepts and applyItems() implements. */
    public const MODES = [self::MODE_UPSERT, self::MODE_PRICE_STOCK, self::MODE_STOCK_ONLY];
    /** Item errors (not counting refused prices) after which a sync stops. */
    private const ERROR_LIMIT = 100;
    /** Feed items imported in one transaction (applyItems()). */
    private const ITEM_BATCH = 500;
    private const PRICE_FIELDS = ['price', 'compare_price'];
    /** mapFields() key listing the item's refused prices. */
    private const REFUSED = "\0refused_prices";

    /**
     * Sync a single feed of the active store: download → parse → import products → update stock
     */
    public static function sync(int $feedId, bool $verbose = false): array {
        $feed = Warehouse::feedById($feedId);
        if (!$feed) {
            return ['error' => "Feed #{$feedId} not found"];
        }
        if (!$feed['enabled']) {
            return ['skipped' => true, 'reason' => 'Feed is disabled'];
        }

        $result = [
            'feed_id'   => $feedId,
            'feed_code' => $feed['code'],
            'imported'  => 0,
            'stock_updated' => 0,
            'skipped'   => 0,
            'errors'    => [],
        ];

        $fieldMap = json_decode($feed['field_map'], true) ?: [];
        if (empty($fieldMap)) {
            $result['error'] = 'Empty field_map — cannot map feed fields to product fields';
            Warehouse::updateFeedStatus($feedId, 'error: no field_map', 0);
            return $result;
        }
        if (!in_array($feed['import_mode'] ?? '', self::MODES, true)) {
            $result['error'] = 'Unknown import mode: ' . ($feed['import_mode'] ?? '');
            Warehouse::updateFeedStatus($feedId, 'error: bad import mode', 0);
            return $result;
        }

        // Download feed
        if ($verbose) echo "  Downloading {$feed['url']}...\n";
        $xml = self::download($feed['url']);
        if ($xml === false) {
            $result['error'] = 'Failed to download feed';
            Warehouse::updateFeedStatus($feedId, 'error: download failed', 0);
            return $result;
        }
        if ($verbose) echo "  Downloaded " . strlen($xml) . " bytes\n";

        $result = self::importDocument($feed, $xml, $result);
        if (isset($result['error'])) return $result;

        if ($verbose) {
            echo "  Imported: {$result['imported']}, Stock: {$result['stock_updated']}, " .
                 "Skipped: {$result['skipped']}, Errors: " . count($result['errors']) . "\n";
        }

        return $result;
    }

    /**
     * Parse a downloaded feed document per the feed's format and import it (applyItems). CSV rows that cannot be read
     * are reported as errors and mark the sync incomplete, so no product is zeroed for a row the parser lost.
     */
    public static function importDocument(array $feed, string $body, ?array $result = null): array {
        $result ??= ['feed_id' => (int)$feed['id'], 'feed_code' => $feed['code'], 'imported' => 0, 'stock_updated' => 0, 'skipped' => 0, 'errors' => []];
        if ($feed['format'] === 'xml') {
            $items = self::parseXml($body);
        } elseif ($feed['format'] === 'csv') {
            $rejected = [];
            $items = self::parseCsv($body, $rejected);
            foreach ($rejected as $line) $result['errors'][] = "CSV row {$line}: column count does not match the header";
            $result['rows_dropped'] = count($rejected);
        } else {
            $result['error'] = "Unsupported format: {$feed['format']}";
            Warehouse::updateFeedStatus((int)$feed['id'], 'error: bad format', 0);
            return $result;
        }
        return self::applyItems($feed, $items, $result);
    }

    /**
     * Import parsed feed items into the active store per the feed's import mode and book the stock into the feed's
     * warehouse; records the feed status. The feed must belong to the active store (Warehouse::feedById()).
     */
    public static function applyItems(array $feed, array $items, ?array $result = null): array {
        $feedId = (int)$feed['id'];
        $result ??= ['feed_id' => $feedId, 'feed_code' => $feed['code'], 'imported' => 0, 'stock_updated' => 0, 'skipped' => 0, 'errors' => []];
        $importMode = (string)($feed['import_mode'] ?? '');
        if (!in_array($importMode, self::MODES, true)) throw new InvalidArgumentException("Unknown feed import mode: {$importMode}");
        $fieldMap = json_decode((string)$feed['field_map'], true) ?: [];
        // R21: a stock-only sync never reads a price (a price it would refuse dropped the item's stock).
        $itemMap = $importMode !== self::MODE_STOCK_ONLY ? $fieldMap : array_filter($fieldMap,
            static fn($target): bool => in_array(is_array($target) ? ($target['field'] ?? null) : $target, ['sku', 'stock'], true));

        // Import products + collect stock data
        $db = Db::get();
        $startedAt = Import::dbNow($db);
        // Rows the parser could not read are still listed by the supplier: nothing may be zeroed then either.
        $complete = empty($result['rows_dropped']);
        $result['prices_refused'] = 0;
        $state = ['result' => $result, 'stock' => [], 'listed' => [], 'item_errors' => count($result['errors']), 'cut_short' => false];
        // R65 (review round 25, M2): in batches of ITEM_BATCH items, each one transaction with its SKUs locked up front in
        // checkout's order (Inventory::lockStockSkus()) and run again in full after a deadlock (Db::retryDeadlocks()).
        // Was: one transaction for the whole feed, products locked in feed order: after a deadlock MariaDB had rolled it
        // all back, ROLLBACK TO SAVEPOINT failed (1305) and the sync died; 18 000 items outlasted the 50 s lock wait.
        try {
            foreach (array_chunk($items, self::ITEM_BATCH, true) as $batch) {
                $state = Db::retryDeadlocks(static fn(): array => self::applyBatch($batch, $fieldMap, $itemMap, $importMode, $state, $db), $db);
                if ($state['cut_short']) break;
                Db::yieldWriteLock();
            }
        } catch (Throwable $e) {
            // R66 (review round 26, low): the batches before the failing one stay committed: their pages must not stay cached.
            if ($state['result']['imported'] > 0) Import::catalogWritten($db, $startedAt);
            throw $e;
        }
        ['result' => $result, 'stock' => $stockMap, 'listed' => $listed, 'cut_short' => $cutShort] = $state;
        if ($cutShort) $complete = false;

        // A full upsert creates products and moves them between categories, as a CSV import does. Counted after the
        // commit: the recount must not hold the feed's write transaction (and its locks) open.
        if ($importMode === self::MODE_UPSERT && $result['imported'] > 0) Import::recountCategories($db);
        if ($result['imported'] > 0) Import::catalogWritten($db, $startedAt);

        // Update warehouse stock
        if (!empty($stockMap)) {
            $result['stock_updated'] = Warehouse::bulkSetStock(
                (int)$feed['warehouse_id'],
                $stockMap
            );
        }
        // Cut short by the error limit or rows lost in parsing: those products are still listed, so nothing is zeroed.
        $result['stock_zeroed'] = $complete ? self::zeroUnlisted($feed, $fieldMap, $listed) : 0;

        // R21: a sync with refused items is not "ok" (it read "ok with N errors"; 51 of 400 items imported looked fine).
        $result['incomplete'] = $cutShort;
        $status = 'ok';
        if ($result['errors'] !== []) {
            $status = ($cutShort ? 'stopped after ' : 'partial: ') . count($result['errors']) . ' errors'
                . ($result['prices_refused'] > 0 ? " ({$result['prices_refused']} prices refused)" : '');
        }
        Warehouse::updateFeedStatus($feedId, $status, $result['imported'], $result['errors']);
        return $result;
    }

    /**
     * One batch of applyItems() in the open transaction: $state (result, stock, listed, item_errors, cut_short) after it.
     * A failing item rolls back to its savepoint; a deadlock ended the whole transaction and is thrown.
     */
    private static function applyBatch(array $batch, array $fieldMap, array $itemMap, string $importMode, array $state, PDO $db): array {
        $skus = [];
        foreach ($batch as $raw) {
            foreach (self::sourcesOf('sku', $fieldMap) as $source) {
                if (is_string($raw[$source] ?? null) && trim($raw[$source]) !== '') $skus[] = trim($raw[$source]);
            }
        }
        Inventory::lockStockSkus($skus);
        foreach ($batch as $i => $raw) {
            $db->exec('SAVEPOINT row_import');
            try {
                // Listed even when the row then fails: only products absent from the feed lose their stock.
                foreach (self::sourcesOf('sku', $fieldMap) as $source) {
                    if (is_string($raw[$source] ?? null) && trim($raw[$source]) !== '') $state['listed'][trim($raw[$source])] = true;
                }
                $mapped = self::mapFields($raw, $itemMap);
                if (empty($mapped['sku'])) {
                    $db->exec('RELEASE SAVEPOINT row_import');
                    $state['result']['skipped']++;
                    continue;
                }
                $state['listed'][(string)$mapped['sku']] = true;
                // R21: a price that is not one (ambiguous "199.000", finer than a cent) is reported and left out; the
                // product keeps its price, its stock still syncs, and it does not count towards the error limit.
                $refused = self::takePrices($mapped);
                // R22: "price and stock" never writes a compare price, and a SKU not in the catalog is skipped below:
                // "price kept" was listed for products that do not exist and when the price itself was updated.
                if ($importMode === self::MODE_PRICE_STOCK) unset($refused['compare_price']);
                $isNew = $refused !== [] && !self::productInCatalog((string)$mapped['sku'], $db);
                if ($refused !== [] && ($importMode === self::MODE_UPSERT || !$isNew)) {
                    $state['result']['prices_refused']++;
                    $outcome = $isNew ? 'product not created' : (isset($refused['price']) ? 'price kept' : 'compare price kept');
                    $state['result']['errors'][] = Str::clip("Item #{$i} (SKU " . Str::clip((string)$mapped['sku'], 64) . "): price refused, {$outcome}: "
                        . implode('; ', $refused));
                    if ($isNew) {
                        $db->exec('RELEASE SAVEPOINT row_import');
                        continue;
                    }
                }

                if ($importMode === self::MODE_UPSERT) {
                    // Full upsert — create or update product with all fields. The stock goes only into the feed's
                    // warehouse below: the product import would book it into the default warehouse as well.
                    Import::importProduct(array_diff_key($mapped, ['stock' => true]), $db);
                } elseif (!($importMode === self::MODE_PRICE_STOCK
                    // Only update price + stock for existing products — never create or overwrite content
                    ? self::updatePriceOnly($mapped, $db)
                    // Only the warehouse stock of an existing product or variant SKU of this catalog
                    : self::skuInCatalog((string)$mapped['sku'], $db))) {
                    // Unknown here (or another catalog's SKU): no stock for this warehouse either.
                    $db->exec('RELEASE SAVEPOINT row_import');
                    $state['result']['skipped']++;
                    continue;
                }
                $state['result']['imported']++;

                // Collect stock for warehouse update
                if (isset($mapped['stock'])) {
                    $state['stock'][$mapped['sku']] = (int)$mapped['stock'];
                }

                $db->exec('RELEASE SAVEPOINT row_import');
            } catch (\Throwable $e) {
                if (Db::deadlocked($e)) throw $e; // the savepoint went with the transaction: the batch runs again
                $db->exec('ROLLBACK TO SAVEPOINT row_import');
                $state['result']['errors'][] = Str::clip("Item #{$i}: {$e->getMessage()}");
                if (++$state['item_errors'] > self::ERROR_LIMIT) {
                    $state['cut_short'] = true;
                    break;
                }
            }
        }

        return $state;
    }

    /**
     * Sync all enabled feeds of every store (optionally only those due by schedule). Each feed runs inside the store
     * context of its warehouse, so products, slugs and stock land in that store's catalog and ledger.
     */
    public static function syncAll(bool $verbose = false, bool $respectSchedule = true): array {
        $feeds = Warehouse::allFeedsAllStores();
        $results = [];

        foreach ($feeds as $feed) {
            if (!$feed['enabled']) continue;

            if ($respectSchedule && $feed['last_sync']) {
                if (!self::isDue($feed['schedule'], $feed['last_sync'])) {
                    if ($verbose) echo "[{$feed['code']}] Not due yet, skipping\n";
                    continue;
                }
            }

            if ($verbose) echo "[{$feed['code']}] Syncing ({$feed['store_id']})...\n";
            try {
                $results[$feed['code']] = self::syncInStore((string)$feed['store_id'], (int)$feed['id'], $verbose);
            } catch (\Throwable $e) {
                // F5: isolate per-feed failures (e.g. parseXml throw, network error)
                // so one bad feed does NOT abort syncAll and skip the remaining feeds.
                $results[$feed['code']] = [
                    'feed_id'       => (int)$feed['id'],
                    'feed_code'     => $feed['code'],
                    'imported'      => 0,
                    'stock_updated' => 0,
                    'skipped'       => 0,
                    'errors'        => [],
                    'error'         => 'sync failed: ' . $e->getMessage(),
                ];
                Warehouse::updateFeedStatus((int)$feed['id'], 'error: ' . substr($e->getMessage(), 0, 100), 0);
                if ($verbose) echo "[{$feed['code']}] FAILED: {$e->getMessage()}\n";
            }
        }

        return $results;
    }

    /** Run sync() for a feed inside a store of its warehouse's catalog (the previous context is restored afterwards). */
    public static function syncInStore(string $catalog, int $feedId, bool $verbose = false): array {
        return PaymentWebhookRouting::within(Warehouse::catalogStoreId($catalog), static fn(): array => self::sync($feedId, $verbose));
    }

    /** @return list<string> the feed fields mapped onto the product field $field */
    private static function sourcesOf(string $field, array $fieldMap): array {
        $sources = [];
        foreach ($fieldMap as $source => $target) {
            if ($target === $field || (is_array($target) && ($target['field'] ?? null) === $field)) $sources[] = (string)$source;
        }
        return $sources;
    }

    /**
     * A product the supplier no longer lists has nothing left in the feed's warehouse: its count drops to the units
     * open orders reserve there. Only for a feed that maps stock, listed at least one product and is the warehouse's
     * only feed (another feed's products must not be zeroed). Returns the number of SKUs zeroed.
     */
    private static function zeroUnlisted(array $feed, array $fieldMap, array $listed): int {
        $warehouseId = (int)$feed['warehouse_id'];
        if ($listed === [] || self::sourcesOf('stock', $fieldMap) === [] || count(Warehouse::feedsByWarehouse($warehouseId)) !== 1) return 0;
        $stmt = Db::get()->prepare('SELECT sku FROM warehouse_stock WHERE warehouse_id = :wh AND qty > reserved');
        $stmt->execute([':wh' => $warehouseId]);
        $zero = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sku) {
            if (!isset($listed[(string)$sku])) $zero[(string)$sku] = 0;
        }
        return $zero === [] ? 0 : Warehouse::bulkSetStock($warehouseId, $zero);
    }

    /**
     * The item's prices as cents (a plain mapping carries the feed's text); a value that is not a price is dropped from
     * $mapped. Returns the reasons of the refused ones by field, also of those price_to_cents refused in mapFields().
     * @return array<string, string>
     */
    private static function takePrices(array &$mapped): array {
        $refused = $mapped[self::REFUSED] ?? [];
        unset($mapped[self::REFUSED]);
        foreach (self::PRICE_FIELDS as $field) {
            if (!isset($mapped[$field]) || is_int($mapped[$field])) continue;
            try {
                $mapped[$field] = Import::parsePriceToCents((string)$mapped[$field]);
            } catch (InvalidArgumentException $e) {
                unset($mapped[$field]);
                $refused[$field] = self::refusal($e);
            }
        }
        return $refused;
    }

    /** R22: the hint to declare the decimal mark belongs to a feed; a CSV import has no such setting. */
    private static function refusal(InvalidArgumentException $e): string {
        $message = $e->getMessage();
        return str_ends_with($message, ' or 199000)')
            ? substr($message, 0, -1) . ', or declare the feed\'s decimal mark: "transform": "price_to_cents", "decimal": "," or ".")'
            : $message;
    }

    /**
     * R22: a "decimal" the price reading does not know was saved and only refused every price at the next sync. Returns
     * the feed field whose mapping declares an unknown decimal mark, or one on a mapping that is not price_to_cents.
     */
    public static function badDecimalMapping(array $fieldMap): ?string {
        foreach ($fieldMap as $source => $target) {
            if (!is_array($target) || !array_key_exists('decimal', $target)) continue;
            if (!in_array($target['decimal'], ['.', ','], true) || ($target['transform'] ?? null) !== 'price_to_cents') return (string)$source;
        }
        return null;
    }

    private static function productInCatalog(string $sku, PDO $db): bool {
        $stmt = $db->prepare('SELECT 1 FROM products WHERE sku = :sku AND store_id = :catalog');
        $stmt->execute([':sku' => $sku, ':catalog' => StoreContext::current()->catalogId()]);
        return $stmt->fetchColumn() !== false;
    }

    /** True when the SKU is a product or a variant of a product of the active catalog. */
    private static function skuInCatalog(string $sku, PDO $db): bool {
        if (self::productInCatalog($sku, $db)) return true;
        $stmt = $db->prepare('SELECT 1 FROM variants v JOIN products p ON p.id = v.product_id WHERE v.sku = :sku AND p.store_id = :catalog');
        $stmt->execute([':sku' => $sku, ':catalog' => StoreContext::current()->catalogId()]);
        return $stmt->fetchColumn() !== false;
    }

    // ─── Download ────────────────────────────────────────────

    /** price_stock mode: update the price of an existing product in the current catalog; false when the SKU is not there. */
    private static function updatePriceOnly(array $mapped, PDO $db): bool {
        $params = [':sku' => $mapped['sku'], ':catalog' => StoreContext::current()->catalogId()];
        $existing = $db->prepare("SELECT * FROM products WHERE sku = :sku AND store_id = :catalog");
        $existing->execute($params);
        $row = $existing->fetch();
        if (!$row) return false;
        $updates = [];
        $priceCents = isset($mapped['price']) ? Import::assertVariantFloor((int)$row['id'], Import::parsePriceToCents($mapped['price'])) : null;
        // R18: the same price again is not a change (no updated_at bump, so feeds and sitemaps are not rebuilt).
        if ($priceCents !== null && $priceCents !== (int)$row['price']) {
            $updates[] = 'price = :price';
            $params[':price'] = $priceCents;
            // Set old price as compare_price if price dropped
            if ($priceCents < (int)$row['price'] && (int)$row['price'] > 0) {
                $updates[] = 'compare_price = :cprice';
                $params[':cprice'] = (int)$row['price'];
            }
        }
        if (!empty($updates)) {
            $updates[] = "updated_at = " . (Db::isSqlite() ? "datetime('now')" : "NOW()");
            $db->prepare("UPDATE products SET " . implode(', ', $updates) . " WHERE sku = :sku AND store_id = :catalog")
               ->execute($params);
            PriceHistory::record([(int)$row['id']], $db);
            Products::recordUpdated((int)$row['id'], $row);
        }
        return true;
    }

    private static function download(string $url): string|false {
        $endpoint = self::publicFeedEndpoint($url);
        if ($endpoint === null || !function_exists('curl_init')) return false;

        $maxBytes = 10 * 1024 * 1024;
        $data = '';
        $ip = str_contains($endpoint['ip'], ':') ? '[' . $endpoint['ip'] . ']' : $endpoint['ip'];
        $ch = curl_init($url);
        if ($ch === false) return false;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_USERAGENT => 'BareBones Shop Feed Sync/1.0',
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_RESOLVE => ["{$endpoint['host']}:{$endpoint['port']}:{$ip}"],
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$data, $maxBytes): int {
                if (strlen($data) + strlen($chunk) > $maxBytes) return 0;
                $data .= $chunk;
                return strlen($chunk);
            },
        ]);

        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $ok !== false && $status >= 200 && $status < 300 ? $data : false;
    }

    private static function publicFeedEndpoint(string $url): ?array {
        if ($url === '' || preg_match('/[\\x00-\\x20\\x7F\\\\]/', $url)) return null;
        $parts = parse_url($url);
        if (!is_array($parts)) return null;

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || str_contains($host, '%')) {
            return null;
        }

        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (($scheme === 'http' && $port !== 80) || ($scheme === 'https' && $port !== 443)) return null;

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            if (strlen($host) > 253 || preg_match('/^[0-9.]+$/', $host)
                || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host)) {
                return null;
            }
            foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) $ips[] = $ip;
            }
            if (!$ips) $ips = gethostbynamel($host) ?: [];
        }

        $ips = array_values(array_unique($ips));
        if (!$ips) return null;
        foreach ($ips as $ip) {
            if (!self::isPublicFeedIp($ip)) return null;
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** R57: also the store domain test's (StoreSettings): a host that resolves to a non-public address is not asked. */
    public static function isPublicFeedIp(string $ip): bool {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
        $packed = inet_pton($ip);
        if ($packed === false) return false;
        if (strlen($packed) === 4) {
            // Non-global IPv4 space that PHP's private/reserved flags do not cover.
            $long = unpack('N', $packed)[1];
            foreach ([
                ['100.64.0.0', 10],  // RFC 6598 carrier-grade NAT (provider-internal hosts)
                ['192.0.0.0', 24],   // RFC 6890 IETF protocol assignments
                ['198.18.0.0', 15],  // RFC 2544 benchmarking
                // R58 (review round 23, low N1): documentation (RFC 5737) and multicast space are no web server either.
                ['192.0.2.0', 24], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4],
            ] as [$network, $bits]) {
                $mask = (-1 << (32 - $bits)) & 0xFFFFFFFF;
                if (($long & $mask) === (ip2long($network) & $mask)) return false;
            }
            return true;
        }

        foreach ([
            [hex2bin('0064ff9b0000000000000000'), 12], // RFC 6052 well-known NAT64 /96
            [hex2bin('0064ff9b0001'), 6],                 // RFC 8215 local-use NAT64 /48
            [hex2bin('000000000000000000000000'), 12], // IPv4-compatible /96
            [hex2bin('00000000000000000000ffff'), 12], // IPv4-mapped /96
            [hex2bin('2002'), 2],                       // 6to4 /16
            [hex2bin('20010000'), 4],                   // Teredo /32
        ] as [$prefix, $length]) {
            if (substr($packed, 0, $length) === $prefix) return false;
        }
        // R58 (low N1): multicast ff00::/8 and the deprecated site-local fec0::/10.
        $first = ord($packed[0]);
        return $first !== 0xFF && !($first === 0xFE && (ord($packed[1]) & 0xC0) === 0xC0);
    }

    // ─── XML Parser (<SHOP><SHOPITEM>) ───────────────────────

    private static function parseXml(string $xml): array {
        // Clean up common issues
        $xml = preg_replace('/&(?!amp;|lt;|gt;|quot;|apos;|#)/', '&amp;', $xml);

        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        if ($doc === false) {
            $err = libxml_get_last_error();
            throw new \RuntimeException('XML parse error: ' . ($err ? $err->message : 'unknown'));
        }

        $items = [];

        // Support <SHOP><SHOPITEM> (Heureka standard)
        $shopItems = $doc->SHOPITEM ?? $doc->item ?? $doc->product ?? [];

        foreach ($shopItems as $node) {
            $item = [];
            foreach ($node->children() as $child) {
                $name = $child->getName();
                // Handle multiple elements with same name (e.g., IMGURL_ALTERNATIVE)
                if (isset($item[$name])) {
                    if (!is_array($item[$name])) {
                        $item[$name] = [$item[$name]];
                    }
                    $item[$name][] = trim((string)$child);
                } else {
                    $item[$name] = trim((string)$child);
                }
            }
            $items[] = $item;
        }

        return $items;
    }

    // ─── CSV Parser ──────────────────────────────────────────

    /**
     * Parse CSV records, including quoted fields that span lines. Records whose column count differs from the header
     * are not imported; their 1-based record numbers go into $rejected.
     *
     * @param list<int> $rejected
     */
    private static function parseCsv(string $data, array &$rejected = []): array {
        if (str_starts_with($data, "\xEF\xBB\xBF")) $data = substr($data, 3);
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $data);
        rewind($stream);

        $header = fgetcsv($stream, null, ',', '"', '\\');
        if (!is_array($header) || $header === [null]) {
            fclose($stream);
            return [];
        }
        $header = array_map(static fn($h) => trim((string)$h), $header);
        $items = [];
        $record = 0;
        while (($row = fgetcsv($stream, null, ',', '"', '\\')) !== false) {
            if (count($row) === 1 && trim((string)$row[0]) === '') continue; // blank line
            $record++;
            if (count($row) === count($header)) {
                $items[] = array_combine($header, array_map(static fn($v) => (string)$v, $row));
            } else {
                $rejected[] = $record;
            }
        }
        fclose($stream);
        return $items;
    }

    // ─── Field Mapping ───────────────────────────────────────

    /**
     * Map feed fields to internal product fields using field_map.
     *
     * field_map example:
     * {
     *   "ITEM_ID": "sku",
     *   "PRODUCTNAME": "name",
     *   "CATEGORY_TEXT": {"field": "category", "separator": " | "},
     *   "PRICE_VAT": {"field": "price", "transform": "price_to_cents"},
     *   "STORE": {"field": "stock", "transform": "boolean_stock", "default_qty": 10},
     *   "IMGURL": "image",
     *   "IMGURL_ALTERNATIVE": {"field": "image", "append": true},
     *   "DESCRIPTION": "description",
     *   "DESCRIPTION_SHORT": "summary",
     *   "WEIGHT": {"field": "weight_g", "transform": "weight_to_grams"},
     *   "MANUFACTURER": "attr:manufacturer",
     *   "EAN": "attr:ean",
     *   "PN": "attr:part_number"
     * }
     */
    private static function mapFields(array $raw, array $fieldMap): array {
        $mapped = [];
        $images = [];

        foreach ($fieldMap as $srcField => $target) {
            $value = $raw[$srcField] ?? null;
            // R23: a CSV cell of spaces is empty as well (an XML value is trimmed when read): a price "  " was read as 0,
            // so an existing product became free and a new one was created free with the sync "ok".
            if ($value === null || (is_string($value) && trim($value) === '')) continue;

            // Simple mapping: "ITEM_ID": "sku"
            if (is_string($target)) {
                if ($target === 'image') {
                    $images = array_merge($images, is_array($value) ? $value : [$value]);
                } else {
                    $mapped[$target] = $value;
                }
                continue;
            }

            // Complex mapping with transforms
            if (!is_array($target)) continue;
            $destField = $target['field'] ?? null;
            if (!$destField) continue;

            $transform = $target['transform'] ?? null;
            try {
                $transformed = self::transform($value, $transform, $target);
            } catch (InvalidArgumentException $e) {
                // A refused price is left out (and reported by applyItems): the item's stock still syncs.
                if (!in_array($destField, self::PRICE_FIELDS, true)) throw $e;
                $mapped[self::REFUSED][$destField] = self::refusal($e);
                continue;
            }

            if ($destField === 'image') {
                $append = $target['append'] ?? false;
                $vals = is_array($transformed) ? $transformed : [$transformed];
                $images = array_merge($images, $vals);
            } elseif (isset($mapped[$destField]) && ($target['append'] ?? false)) {
                $mapped[$destField] .= "\n" . $transformed;
            } else {
                $mapped[$destField] = $transformed;
            }
        }

        if (!empty($images)) {
            $mapped['image'] = implode('|', array_filter($images));
        }

        return $mapped;
    }

    /** Apply transforms to field values */
    private static function transform(mixed $value, ?string $transform, array $config): mixed {
        if ($transform === null) return $value;

        return match ($transform) {
            // "39,73" → 3973, "1 299,00 Kč" → 129900 (cents); "decimal": "." or "," declares the feed's price format
            // (R21), so "12.500" is read as 12,50 or 12 500 instead of being refused as ambiguous.
            'price_to_cents' => Import::parsePriceToCents((string)$value, isset($config['decimal']) ? (string)$config['decimal'] : null),

            // "0,23kg" → 230 (grams)
            'weight_to_grams' => (int)round(floatval(str_replace(',', '.', preg_replace('/[^0-9,.]/', '', $value))) * 1000),

            // "1" → stock qty; "0" → 0; configurable default for "in stock"
            'boolean_stock' => ((int)$value > 0) ? (int)($config['default_qty'] ?? 10) : 0,

            // "Fotovoltaika | Karavány" → "Fotovoltaika/Karavány"
            'category_path' => str_replace(
                $config['separator'] ?? ' | ',
                '/',
                trim($value)
            ),

            // "27. 03. 2026" → "2026-03-27"
            'date_cz' => self::parseCzDate($value),

            // Strip HTML tags
            'strip_tags' => strip_tags($value),

            // Pass through
            default => $value,
        };
    }

    /** Parse Czech/Slovak date format "27. 03. 2026" or "27.03.2026" → "2026-03-27" */
    private static function parseCzDate(string $date): string {
        $date = str_replace(' ', '', $date);
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/', $date, $m)) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
        }
        return $date;
    }

    // ─── Schedule Check ──────────────────────────────────────

    /**
     * Check if a cron schedule is due based on last_sync time.
     * F6: a real cron evaluator. The previous heuristic only understood "*\/N",
     * so fixed-time schedules ("0 0 * * *", "30 8 * * 1") silently fell back to a
     * 1-hour interval and ran hourly. We now answer the precise question: did a
     * minute matching the cron expression occur in the window (last_sync, now]?
     * R11: on the shop's wall clock (ShopTime::zone()) and through DST changes the way cron does: a fixed local time
     * the autumn change repeats runs once (its first occurrence), fixed local times the spring change skips run in the
     * first minute after it; schedules with a wildcard minute or hour simply follow the wall clock (R14 T13).
     */
    private static function isDue(string $schedule, string $lastSync): bool {
        $last = strtotime($lastSync . ' UTC');
        if (!$last) return true;

        $parts = preg_split('/\s+/', trim($schedule));
        if (count($parts) !== 5) return true; // invalid schedule → always run

        $now = ShopTime::now();
        $offset = self::offsetLookup(ShopTime::zone(), max($last, $now - 367 * 86400) - 2 * 86400, $now);
        // Walk minute-by-minute backwards from now; if a scheduled minute exists
        // after last_sync, the feed is due. Bounded to ~1 year of look-back so a
        // rare schedule with no recent match terminates instead of spinning.
        $cursor = $now - ($now % 60);
        $limit  = 366 * 24 * 60;
        for ($i = 0; $i <= $limit; $i++, $cursor -= 60) {
            if ($cursor <= $last) return false;       // no match in (last, now]
            if (self::cronDueAt($parts, $cursor, $offset)) return true;
        }
        return false;
    }

    /**
     * Whether cron runs $parts in the UTC minute $ts: its local wall-clock minute matches and is not the repeat of a
     * minute the autumn change already showed, or it is the first minute after the spring change and a skipped local
     * minute matches.
     */
    private static function cronDueAt(array $parts, int $ts, callable $offset): bool {
        $current = $offset($ts);
        $wall = $ts + $current;
        // Only fixed-time jobs get the DST adjustments (as cron does): a wildcard minute or hour ("*/15 * * * *",
        // "0 * * * *") runs on the new wall clock — in both passes of a repeated hour, with no catch-up for a skipped one.
        if (str_starts_with(trim($parts[0]), '*') || str_starts_with(trim($parts[1]), '*')) return self::cronMatchesWall($parts, $wall);
        $earlier = $offset($ts - 7200);
        if ($earlier > $current) {
            $first = $wall - $earlier;
            if ($first < $ts && $offset($first) === $earlier) return false;   // second pass of a repeated local minute
        }
        if (self::cronMatchesWall($parts, $wall)) return true;
        $previous = $offset($ts - 60);
        if ($current > $previous) {
            for ($skipped = $ts - 60 + $previous + 60; $skipped < $wall; $skipped += 60) {
                if (self::cronMatchesWall($parts, $skipped)) return true;
            }
        }
        return false;
    }

    /** UTC offset (seconds) of $zone at a unix time in [$from, $to], from the zone's transitions (fast per-minute lookup). */
    private static function offsetLookup(DateTimeZone $zone, int $from, int $to): callable {
        $transitions = $zone->getTransitions($from, $to) ?: [['ts' => $from, 'offset' => $zone->getOffset(new DateTimeImmutable('@' . $from))]];
        return static function (int $ts) use ($transitions, $zone): int {
            $offset = null;
            foreach ($transitions as $transition) {
                if ((int)$transition['ts'] > $ts) break;
                $offset = (int)$transition['offset'];
            }
            return $offset ?? $zone->getOffset(new DateTimeImmutable('@' . $ts));
        };
    }

    /** True if the 5 cron fields all match a local wall-clock time given as seconds since 1970-01-01 00:00 local. */
    private static function cronMatchesWall(array $parts, int $wall): bool {
        $domRestricted = ($parts[2] !== '*');
        $dowRestricted = ($parts[4] !== '*');
        $domMatch = self::cronField($parts[2], (int)gmdate('j', $wall));
        $dowMatch = self::cronField($parts[4], (int)gmdate('w', $wall)); // 0=Sun..6=Sat
        // Vixie-cron rule: when BOTH day-of-month and day-of-week are restricted,
        // the day matches if EITHER matches; otherwise both must match.
        $dayMatch = ($domRestricted && $dowRestricted) ? ($domMatch || $dowMatch) : ($domMatch && $dowMatch);

        return self::cronField($parts[0], (int)gmdate('i', $wall))   // minute 0-59
            && self::cronField($parts[1], (int)gmdate('G', $wall))   // hour 0-23
            && $dayMatch
            && self::cronField($parts[3], (int)gmdate('n', $wall));  // month 1-12
    }

    /** Match a single cron field against a value. Supports *, a, a-b, a,b, *\/n, a-b/n. */
    private static function cronField(string $field, int $value): bool {
        foreach (explode(',', $field) as $part) {
            $part = trim($part);
            if ($part === '') continue;
            $step  = 1;
            $range = $part;
            if (str_contains($part, '/')) {
                [$range, $st] = explode('/', $part, 2);
                $step = max(1, (int)$st);
            }
            if ($range === '*') {
                if ($value % $step === 0) return true;
                continue;
            }
            if (str_contains($range, '-')) {
                [$lo, $hi] = explode('-', $range, 2);
                $lo = (int)$lo; $hi = (int)$hi;
                if ($value >= $lo && $value <= $hi && (($value - $lo) % $step) === 0) return true;
                continue;
            }
            $num = (int)$range;
            if ($step === 1) {
                if ($value === $num) return true;
            } elseif ($value >= $num && (($value - $num) % $step) === 0) {
                return true;
            }
        }
        return false;
    }
}

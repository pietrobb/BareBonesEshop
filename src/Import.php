<?php
/**
 * BareBones Shop — Product Import
 * CSV/JSON import with UPSERT, auto-category creation, filter_tags generation.
 */
class Import {
    public const MAX_FILE_BYTES = 50 * 1024 * 1024;
    public const MAX_ROW_BYTES = 1024 * 1024;
    public const MAX_COLUMNS = 256;
    public const MAX_ROWS = 100000;

    /**
     * R59 (review round 24, low): an uploaded CSV whose cell holds a control byte (0x01, DEL, NUL) is sniffed as binary,
     * so the upload check refused the whole file with no row and an English reason. Those bytes become ESC (still a
     * control character, but text to the sniffer): the file is accepted and importRow() refuses just the rows holding
     * one, by their line, in the admin's language. Tab, line breaks and the bytes of UTF-8/Windows-1250 text stay.
     */
    public static function neutralizeControlBytes(string $path): void {
        $content = @file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES + 1);
        if (!is_string($content) || strlen($content) > self::MAX_FILE_BYTES) return;
        if (preg_match('/[\x00-\x08\x0E-\x1A\x1C-\x1F\x7F]/', $content) !== 1) return;
        file_put_contents($path, (string)preg_replace('/[\x00-\x08\x0E-\x1A\x1C-\x1F\x7F]/', "\x1B", $content));
    }

    /**
     * Import products from CSV file
     * CSV format: sku,name,category,price,stock,summary,image,attr:color,attr:size,...
     * Translations: name_en, name_de, summary_en, slug_en, etc.
     * The file should be UTF-8 (a BOM is skipped); a non-UTF-8 file is read as Windows-1250 (Excel SK/CZ
     * "CSV") and the result's 'encoding' says so, or it is rejected with 'encoding' => 'invalid'.
     */
    public static function csv(string $filePath, ?string $productTypeOverride = null): array {
        if (!is_file($filePath) || is_link($filePath)) {
            return ['success' => false, 'imported' => 0, 'errors' => ["File not found or unsafe: {$filePath}"]];
        }
        $fileSize = filesize($filePath);
        if ($fileSize === false || $fileSize <= 0 || $fileSize > self::MAX_FILE_BYTES) {
            return ['success' => false, 'imported' => 0, 'errors' => ['CSV size must be between 1 byte and 50 MB']];
        }

        $handle = fopen($filePath, 'rb');
        if (!$handle) {
            return ['success' => false, 'imported' => 0, 'errors' => ["Cannot open file: {$filePath}"]];
        }
        $openedStat = fstat($handle);
        if ($openedStat === false || ($openedStat['mode'] & 0170000) !== 0100000
            || $openedStat['size'] <= 0 || $openedStat['size'] > self::MAX_FILE_BYTES) {
            fclose($handle);
            return ['success' => false, 'imported' => 0, 'errors' => ['CSV file changed or is not a safe regular file']];
        }

        // Strip UTF-8 BOM if present (Excel exports)
        $dataStart = fread($handle, 3) === "\xEF\xBB\xBF" ? 3 : 0;
        fseek($handle, $dataStart);

        // Excel in SK/CZ locales saves "CSV" as Windows-1250: stored as-is, those bytes are invalid UTF-8
        // that escaping and JSON encoding turn into empty pages and empty API responses.
        $encoding = 'utf-8';
        $content = (string)stream_get_contents($handle);
        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = function_exists('iconv') ? @iconv('CP1250', 'UTF-8', $content) : false;
            fclose($handle);
            if ($converted === false || !mb_check_encoding($converted, 'UTF-8')) {
                return ['success' => false, 'imported' => 0, 'errors' => ['CSV is not valid UTF-8 (nor Windows-1250); save it as "CSV UTF-8" and import again'], 'encoding' => 'invalid'];
            }
            $handle = fopen('php://temp', 'w+b');
            if (!$handle) return ['success' => false, 'imported' => 0, 'errors' => ['Cannot buffer the converted CSV']];
            fwrite($handle, $converted);
            unset($converted);
            $encoding = 'windows-1250';
        }
        unset($content);
        fseek($handle, $encoding === 'utf-8' ? $dataStart : 0);

        // R50 (setup): Excel in SK/CZ/DE/PL/HU locales saves "CSV" with semicolons; the header line decides the
        // delimiter (an Excel "sep=;" first line names it). The result's 'delimiter' says which one was read.
        [$delimiter, $sepLine] = self::detectDelimiter($handle);

        // Read header
        $header = fgetcsv($handle, self::MAX_ROW_BYTES, $delimiter, '"', '');
        if (!$header) {
            fclose($handle);
            return ['success' => false, 'imported' => 0, 'errors' => ['Empty CSV or invalid format']];
        }
        $header = array_map('trim', $header);
        $headerNamesValid = !array_filter($header, static fn($name) => strlen($name) > 128);
        if (count($header) > self::MAX_COLUMNS || in_array('', $header, true)
            || count(array_unique($header)) !== count($header) || !$headerNamesValid
            || !in_array('sku', $header, true) || !in_array('name', $header, true)) {
            fclose($handle);
            return ['success' => false, 'imported' => 0, 'errors' => ['CSV header is invalid, duplicated, missing sku/name, or exceeds limits']];
        }

        $db = Db::get();
        $imported = 0;
        $errors = [];
        $noDownload = [];
        $missingImages = [];
        $batchSize = 500;
        $batch = 0;
        $limitExceeded = false;

        // A long import must keep its worker lease. The heartbeat runs only between batches, never
        // inside the open batch transaction: on the same PDO it would hold the queue row lock until
        // the commit (blocking other workers' expired-claim recovery) and be lost on a rollback.
        // A lost lease (JobLeaseLost) aborts the import: the worker that took the job over re-imports the remaining rows.
        $heartbeat = static fn() => JobQueue::heartbeat();
        try {
            $heartbeat();
        } catch (Throwable $e) {
            fclose($handle);
            throw $e;
        }
        $startedAt = self::dbNow($db);
        $lineNum = $sepLine ? 2 : 1; // header = line 1 (2 after a "sep=" line)
        // R65 (review round 25, M2): the rows of a batch are read first, then imported in one transaction with their SKUs
        // locked up front in checkout's order (Inventory::lockStockSkus()); one MySQL picked as a deadlock victim runs again
        // in full (Db::retryDeadlocks()). Was: rows imported as read, each product locked before its stock; after a deadlock
        // MariaDB had rolled the whole transaction back, so ROLLBACK TO SAVEPOINT failed (1305) and the import died.
        $pending = [];

        try {
            while (($row = fgetcsv($handle, self::MAX_ROW_BYTES, $delimiter, '"', '')) !== false) {
                $lineNum++;
                // Commit in batches for performance (counting every row, so a run of bad rows heartbeats too)
                if (++$batch > $batchSize) {
                    self::flushBatch($pending, $imported, $errors, $noDownload, $missingImages, $db, $productTypeOverride);
                    $heartbeat();
                    $batch = 1;
                }
                if ($lineNum > self::MAX_ROWS + 1) {
                    self::flushBatch($pending, $imported, $errors, $noDownload, $missingImages, $db, $productTypeOverride);
                    $errors[] = 'CSV exceeds the 100000 row limit; earlier committed batches remain imported';
                    $limitExceeded = true;
                    break;
                }
                $fields = count($row) === count($header) ? array_combine($header, array_map([self::class, 'csvCellDecode'], $row)) : null;
                // R66 (review round 26, medium 10): a variant row of the products export (variant_of = its product's SKU) updates
                // that variant (importVariantRow()). Was (R65): skipped without a word, so its edited price and stock were lost.
                $pending[] = [$lineNum, $fields];
            }
            self::flushBatch($pending, $imported, $errors, $noDownload, $missingImages, $db, $productTypeOverride);
        } catch (Throwable $e) {
            // R66 (review round 26, low): the batches before the failing one stay committed: their pages must not stay cached.
            fclose($handle);
            if ($imported > 0) self::catalogWritten($db, $startedAt);
            throw $e;
        }
        fclose($handle);

        // Recount category products
        self::recountCategories($db);

        Db::optimize($db);
        if ($imported > 0) self::catalogWritten($db, $startedAt);

        return [
            'success'  => !$limitExceeded,
            'imported' => $imported,
            'errors'   => $errors,
            'encoding' => $encoding, // 'windows-1250' when the file was converted
            'delimiter' => $delimiter,
            'no_download' => $noDownload, // downloadable SKUs imported without an active file (first 50)
            'missing_images' => $missingImages, // SKUs imported with an image file the shop does not have (first 50)
        ];
    }

    /**
     * Import the read rows of one batch in a transaction that runs again in full when MySQL picks it as a deadlock victim.
     * @param list<array{0:int,1:?array}> $pending emptied
     * @param list<string> $errors
     * @param list<string> $noDownload
     * @param list<string> $missingImages
     */
    private static function flushBatch(array &$pending, int &$imported, array &$errors, array &$noDownload, array &$missingImages, PDO $db, ?string $productTypeOverride): void {
        if ($pending === []) return;
        $rows = $pending;
        $room = 50 - count($noDownload);
        [$batchImported, $batchErrors, $batchNoDownload, $batchMissingImages] = Db::retryDeadlocks(
            static fn(): array => self::importBatch($rows, $db, $productTypeOverride, $room), $db);
        $imported += $batchImported;
        array_push($errors, ...$batchErrors);
        array_push($noDownload, ...$batchNoDownload);
        array_push($missingImages, ...array_slice($batchMissingImages, 0, max(0, 50 - count($missingImages))));
        $pending = [];
        Db::yieldWriteLock();
    }

    /**
     * One batch of import() rows ([line, data], data null for a row of the wrong column count) in the open transaction.
     * A row that fails rolls back to its savepoint and is reported; a deadlock ends the whole transaction and is thrown.
     * @param list<array{0:int,1:?array}> $rows
     * @return array{0:int,1:list<string>,2:list<string>,3:list<string>} rows imported, errors, downloadable SKUs without a file, SKUs with a missing image
     */
    private static function importBatch(array $rows, PDO $db, ?string $productTypeOverride, int $noDownloadRoom): array {
        $imported = 0;
        $errors = [];
        $noDownload = [];
        $missingImages = [];
        $skus = [];
        foreach ($rows as [, $data]) {
            if ($data !== null && is_string($data['sku'] ?? null) && trim($data['sku']) !== '') $skus[] = trim($data['sku']);
        }
        Inventory::lockStockSkus($skus);
        foreach ($rows as [$lineNum, $data]) {
            if ($data === null) {
                $errors[] = "Line {$lineNum}: column count mismatch";
                continue;
            }
            try {
                $db->exec('SAVEPOINT row_import');
                if (trim((string)($data['variant_of'] ?? '')) !== '') {
                    self::importVariantRow($data, $db);
                    $db->exec('RELEASE SAVEPOINT row_import');
                    $imported++;
                    continue;
                }
                if ($productTypeOverride) $data['product_type'] = $productTypeOverride;
                $rowType = self::importProduct($data, $db);
                $db->exec('RELEASE SAVEPOINT row_import');
                $imported++;
                // R57 (review round 22, low): a downloadable product without its file is "sold out" until one is uploaded.
                $rowSku = trim((string)($data['sku'] ?? ''));
                if ($rowType === 'downloadable' && count($noDownload) < $noDownloadRoom && !VariantAvailability::hasDownload($rowSku)) $noDownload[] = $rowSku;
                // R72 (review round 31, low 15): an image named by a file the shop does not have is reported (was: imported
                // as a broken image without a word).
                if (array_key_exists('image', $data) && self::missingImages((string)$data['image']) !== []) $missingImages[] = $rowSku;
            } catch (\Throwable $e) {
                if (Db::deadlocked($e)) throw $e; // the savepoint went with the transaction: Db::retryDeadlocks() runs the batch again
                $db->exec('ROLLBACK TO SAVEPOINT row_import');
                $errors[] = Str::clip("Line {$lineNum} (SKU: " . Str::clip((string)($data['sku'] ?? '?'), 64) . "): " . $e->getMessage());
            }
        }
        return [$imported, $errors, $noDownload, $missingImages];
    }

    /**
     * The images of an image cell that point at a local file the shop does not have: a bare name (uploads/full/<name>,
     * StorefrontViewModel::imageUrl()) or an /uploads/ path. URLs are not fetched.
     * @return list<string>
     */
    public static function missingImages(string $cell): array {
        $root = dirname(__DIR__);
        $missing = [];
        foreach (self::pipeList($cell) as $image) {
            $image = trim((string)$image);
            if ($image === '' || preg_match('#^https?://#i', $image)) continue;
            $path = str_starts_with($image, '/') ? $root . $image : $root . '/uploads/full/' . ltrim(str_replace('\\', '/', $image), '/');
            if (str_contains($image, '..') || !is_file($path)) $missing[] = $image;
        }
        return $missing;
    }

    /**
     * The delimiter of the CSV whose header line starts at the handle's position: an Excel "sep=X" line names it (and is
     * skipped); otherwise the most frequent of , ; and tab outside quotes in the header line ("," on a tie or none).
     * Leaves the handle at the header line; [1] is true when a "sep=" line was skipped.
     * @param resource $handle
     * @return array{0: string, 1: bool}
     */
    private static function detectDelimiter($handle): array
    {
        $start = ftell($handle);
        $line = (string)fgets($handle, self::MAX_ROW_BYTES);
        if (preg_match('/^sep=([,;\t|])\r?\n?$/', $line, $m)) return [$m[1], true]; // the handle is past the sep= line
        fseek($handle, (int)$start);
        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;
        for ($i = 0, $n = strlen($line); $i < $n; $i++) {
            $char = $line[$i];
            if ($char === '"') $quoted = !$quoted;
            elseif (!$quoted && isset($counts[$char])) $counts[$char]++;
        }
        arsort($counts, SORT_NUMERIC); // stable: "," stays first on a tie
        $best = (string)array_key_first($counts);
        return [$counts[$best] > 0 ? $best : ',', false];
    }

    /**
     * Import a single product from an associative array (CSV row or mapped feed item).
     * A new SKU is created with defaults for absent columns. An existing SKU changes only the
     * columns present in $data, so an edited "Export CSV" file (a subset of the columns) never
     * wipes the description, images, tags, category or attributes it does not carry.
     */
    /**
     * $createOnly (API POST /products): the SKU must be new. R23: on MySQL two concurrent creates both saw no product
     * and the second upsert overwrote the first, still answering 201; a plain INSERT waits for the first and fails on
     * the unique SKU instead (PDOException 23000), an existing product is a DomainException.
     */
    /** @return string the product's type after the import */
    public static function importProduct(array $data, ?PDO $db = null, bool $createOnly = false): string {
        $db = $db ?? Db::get();
        // product.updated is recorded with the change: a lone call runs in its own transaction.
        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) $db->beginTransaction();
        try {
            $productType = self::importRow($data, $db, $createOnly);
            if ($ownsTransaction) $db->commit();
            return $productType;
        } catch (Throwable $e) {
            if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** @phpstan-impure writes the product (and may end the transaction on a driver error) */
    private static function importRow(array $data, PDO $db, bool $createOnly = false): string {
        // R54 (review round 19, low): names and summaries without bidi controls (Security::plainText()).
        foreach ($data as $key => $value) {
            // R57 (review round 22, low): trimmed of invisible characters, so a name of them alone is missing (Security::typedText()).
            if (!is_string($value) || !preg_match('/^(name|summary)(_[a-z]{2})?$/', (string)$key)) continue;
            // R58 (review round 23, low N4): a name's line breaks and tabs (a multi-line CSV cell) are spaces; other control
            // characters are refused below.
            if (str_starts_with((string)$key, 'name')) $value = (string)preg_replace('/[\t\r\n]+/', ' ', $value);
            $data[$key] = Security::typedText($value);
        }
        // Required fields
        $sku  = trim($data['sku'] ?? '');
        $name = trim($data['name'] ?? '');
        if (!$sku || !$name) {
            throw new \InvalidArgumentException("Missing required field: sku or name");
        }
        // R58 (review round 23, low N4): a name with a control character inside ("\x01", ESC, DEL, U+2028) is refused.
        foreach ($data as $key => $value) {
            if (is_string($value) && preg_match('/^name(_[a-z]{2})?$/', (string)$key) && Security::hasControlCharacters($value)) {
                throw new \InvalidArgumentException("Invalid {$key}: control characters are not allowed");
            }
        }

        $catalog = self::assertSkuInCatalog($sku, $db);
        $stmt = $db->prepare("SELECT * FROM products WHERE sku = :sku AND store_id = :catalog");
        $stmt->execute([':sku' => $sku, ':catalog' => $catalog]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($existing && $createOnly) throw new \DomainException("SKU '{$sku}' already exists");
        if ($existing) {
            $productId = (int)$existing['id'];
            $productType = self::updateProduct($existing, $data, $db);
        } else {
            $productType = self::productType($data['product_type'] ?? ''); // R56: an empty template cell is "simple"
            $productId = self::createProduct($data, $productType, $db, $createOnly);
        }

        // Optional per-product stock alert thresholds; an empty cell resets to the config default.
        foreach (['stock_low_threshold', 'stock_critical_threshold'] as $column) {
            if (!array_key_exists($column, $data)) continue;
            $value = trim((string)$data[$column]);
            $value = $value === '' ? null : max(0, (int)$value);
            if ($existing && ($existing[$column] === null ? null : (int)$existing[$column]) === $value) continue;
            $db->prepare("UPDATE products SET {$column} = :value WHERE id = :id")
                ->execute([':value' => $value, ':id' => $productId]);
        }
        // The stock column is "available"; with warehouses a change is booked in the ledger (source of truth).
        if (array_key_exists('stock', $data) && trim((string)$data['stock']) !== ''
            && (!$existing || (int)$existing['stock'] !== (int)$data['stock'])) {
            Products::setAvailableStock($sku, $productType, (int)$data['stock'], 'import', 'csv_import');
        }

        // Base columns are SK by CSV import convention; per-locale slugs come from the translations.
        if (!$existing || array_key_exists('slug', $data)) {
            $stmt = $db->prepare("SELECT slug FROM products WHERE id = :id");
            $stmt->execute([':id' => $productId]);
            self::registerSlug((string)$stmt->fetchColumn(), 'sk', 'product', $productId, $db);
        }
        foreach (self::gatherTranslations($data) as $locale => $tr) {
            if (!empty($tr['slug'])) {
                self::registerSlug($tr['slug'], $locale, 'product', $productId, $db);
            }
        }
        if ($existing) Products::recordUpdated($productId, $existing);
        return $productType;
    }

    /**
     * SKUs are unique across all catalogs, so a SKU owned by another catalog must never be
     * created or upserted here: that would overwrite the other store's product. Returns the current catalog.
     */
    private static function assertSkuInCatalog(string $sku, PDO $db): string {
        $catalog = StoreContext::current()->catalogId();
        $stmt = $db->prepare("SELECT store_id FROM products WHERE sku = :sku");
        $stmt->execute([':sku' => $sku]);
        $owner = $stmt->fetchColumn();
        if ($owner !== false && (string)$owner !== $catalog) {
            throw new \RuntimeException("SKU '{$sku}' belongs to another catalog");
        }
        // Same rule as the product and variant editors (SkuGuard): a variant's SKU is never a product SKU too.
        if ($owner === false && SkuGuard::taken($sku)) {
            throw new \RuntimeException("SKU '{$sku}' is already used by a variant");
        }
        return $catalog;
    }

    private static function createProduct(array $data, string $productType, PDO $db, bool $createOnly = false): int {
        $sku = trim($data['sku']);
        $name = trim($data['name']);
        // A missing price is an error, not a free product; a free one says 0.
        if (trim((string)($data['price'] ?? '')) === '') throw new \InvalidArgumentException('Missing required field: price');
        $attrs = [];
        foreach ($data as $key => $value) {
            if (str_starts_with($key, 'attr:') && $value !== '') $attrs[substr($key, 5)] = $value;
        }
        $vatClass = self::vatClassCell($data);
        self::upsertProduct(($vatClass !== null ? ['vat_class' => $vatClass] : []) + [
            'sku'           => $sku,
            'slug'          => trim($data['slug'] ?? '') ?: self::productSlug($name, $sku),
            'product_type'  => $productType,
            'name'          => $name,
            'category_id'   => self::ensureCategory(trim($data['category'] ?? 'uncategorized'), $db),
            'price'         => self::parsePriceToCents($data['price']),
            'compare_price' => !empty($data['compare_price']) ? self::parsePriceToCents($data['compare_price']) : null,
            'stock'         => (int)($data['stock'] ?? 0),
            'status'        => self::productStatus((string)($data['status'] ?? ''), 'active'),
            'summary'       => trim($data['summary'] ?? ''),
            'description'   => trim($data['description'] ?? ''),
            'images'        => self::pipeList($data['image'] ?? ''),
            'attrs'         => $attrs,
            'tags'          => self::pipeList($data['tags'] ?? ''),
            'filter_tags'   => self::buildFilterTagsFromAttrs($attrs),
            'weight_g'      => (int)($data['weight_g'] ?? 0),
            'translations'  => self::gatherTranslations($data),
        ], $db, $createOnly);

        $stmt = $db->prepare("SELECT id FROM products WHERE sku = :sku AND store_id = :catalog");
        $stmt->execute([':sku' => $sku, ':catalog' => StoreContext::current()->catalogId()]);
        $productId = (int)$stmt->fetchColumn();
        self::syncProductAttrs($productId, $attrs, $db);
        return $productId;
    }

    /**
     * R66 (review round 26, medium 10): a variant row of the products export (ProductExport: variant_of = the product's SKU,
     * sku = the variant's, price = its effective price, status = the product's or the variant's availability) updates that
     * variant of the product: its name (column variant), price (a changed one is stored as the variant's own price), stock
     * (booked like the product's, through the warehouse ledger), availability and weight. Only what differs is written. A
     * variant the product does not have is refused: new variants need attributes, added in the product editor.
     */
    private static function importVariantRow(array $data, PDO $db): void {
        $parentSku = trim((string)$data['variant_of']);
        $sku = trim((string)($data['sku'] ?? ''));
        if ($sku === '') throw new \InvalidArgumentException('Missing required field: sku');
        $stmt = $db->prepare('SELECT * FROM products WHERE sku = :sku AND store_id = :catalog');
        $stmt->execute([':sku' => $parentSku, ':catalog' => StoreContext::current()->catalogId()]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) throw new \InvalidArgumentException("variant_of '{$parentSku}' is not a product of this catalog");
        $stmt = $db->prepare('SELECT * FROM variants WHERE product_id = :product AND sku = :sku');
        $stmt->execute([':product' => (int)$product['id'], ':sku' => $sku]);
        $variant = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$variant) throw new \InvalidArgumentException("Product '{$parentSku}' has no variant '{$sku}': add new variants in the product editor");
        $cell = static fn(string $key): string => trim((string)($data[$key] ?? ''));
        $set = [];
        $name = Security::typedText((string)preg_replace('/[\t\r\n]+/', ' ', $cell('variant')));
        if ($name !== '' && Security::hasControlCharacters($name)) throw new \InvalidArgumentException('Invalid variant: control characters are not allowed');
        if ($name !== '' && $name !== (string)$variant['name']) $set['name'] = mb_substr($name, 0, 255);
        if ($cell('price') !== '') {
            $price = self::parsePriceToCents($cell('price'));
            $effective = $variant['price_absolute'] !== null ? (int)$variant['price_absolute'] : (int)$product['price'] + (int)$variant['price_delta'];
            if ($price !== $effective) $set['price_absolute'] = $price;
        }
        if ($cell('status') !== '') {
            $status = strtolower($cell('status'));
            $availability = in_array($status, VariantAvailability::statuses(), true) ? $status : VariantAvailability::ACTIVE;
            if ($availability !== (string)$variant['availability']) $set['availability'] = $availability;
        }
        if ($cell('weight_g') !== '') {
            if (!ctype_digit($cell('weight_g'))) throw new \InvalidArgumentException('Invalid weight_g');
            $weight = (int)$cell('weight_g');
            if ($weight !== ((int)$variant['weight_g'] > 0 ? (int)$variant['weight_g'] : (int)$product['weight_g'])) $set['weight_g'] = $weight;
        }
        if ($set !== []) {
            $db->prepare('UPDATE variants SET ' . implode(', ', array_map(static fn(string $c): string => "{$c} = :{$c}", array_keys($set))) . ' WHERE id = :id')
                ->execute(array_combine(array_map(static fn(string $c): string => ":{$c}", array_keys($set)), array_values($set)) + [':id' => (int)$variant['id']]);
            AuditLog::log('product', (int)$product['id'], ['variant' => $sku] + array_intersect_key($variant, $set), ['variant' => $sku] + $set, 'CSV import');
            // R68 (review round 27, low): the product is stamped changed, so catalogWritten() rebuilds the public feeds and
            // sitemaps with the variant's new price or name (was: variants only, the feeds kept the old ones until their TTL).
            $db->prepare('UPDATE products SET updated_at = ' . Db::now() . ' WHERE id = :id')->execute([':id' => (int)$product['id']]);
        }
        if ($cell('stock') !== '' && !VariantAvailability::isDigitalType((string)$product['product_type']) && (int)($variant['digital'] ?? 0) !== 1) {
            if (!ctype_digit($cell('stock'))) throw new \InvalidArgumentException('Invalid stock');
            $stock = (int)$cell('stock');
            $current = Warehouse::ledgered($sku) ? Warehouse::totalAvailable($sku) : (int)$variant['stock'];
            if ($stock !== $current) {
                // R68: as a product's stock-only change (updateProduct()): stock_updated_at, and the feeds when it goes in or out of stock.
                $db->prepare('UPDATE products SET stock_updated_at = ' . Db::now() . ' WHERE id = :id')->execute([':id' => (int)$product['id']]);
                if (($current > 0) !== ($stock > 0)) Cache::catalogChanged();
                if (Products::setAvailableStock($sku, (string)$product['product_type'], $stock, 'import', 'csv_import')) {
                    Warehouse::syncProductStock([$sku]);
                } else {
                    $db->prepare('UPDATE variants SET stock = :stock WHERE id = :id')->execute([':stock' => $stock, ':id' => (int)$variant['id']]);
                    Inventory::movement(null, $sku, 'import', $stock - (int)$variant['stock'], 0, $stock, 0, 'csv_import', null, null, ['variant_id' => (int)$variant['id']]);
                }
            }
        }
    }

    /** Update only the columns present in $data that differ from the stored row; returns the product type. */
    private static function updateProduct(array $existing, array $data, PDO $db): string {
        $has = static fn(string $key): bool => array_key_exists($key, $data);
        $json = static fn($stored): array => is_array($d = json_decode((string)$stored, true)) ? $d : [];
        $name = trim($data['name']);
        $set = ['name' => $name];
        if ($has('slug')) $set['slug'] = trim((string)$data['slug']) ?: self::productSlug($name, (string)$existing['sku']);
        if ($has('product_type')) $set['product_type'] = self::productType($data['product_type']);
        // R65: an empty category cell (the export of a product without one) keeps the product's category.
        if ($has('category') && trim((string)$data['category']) !== '') $set['category_id'] = self::ensureCategory(trim((string)$data['category']) ?: 'uncategorized', $db);
        if ($has('price') && trim((string)$data['price']) !== '') $set['price'] = self::assertVariantFloor((int)$existing['id'], self::parsePriceToCents($data['price']));
        if ($has('compare_price')) $set['compare_price'] = !empty($data['compare_price']) ? self::parsePriceToCents($data['compare_price']) : null;
        if ($has('stock') && trim((string)$data['stock']) !== '') $set['stock'] = (int)$data['stock'];
        if ($has('status')) $set['status'] = self::productStatus((string)$data['status'], (string)$existing['status']);
        if ($has('summary')) $set['summary'] = trim((string)$data['summary']);
        if ($has('description')) $set['description'] = Security::sanitizeRichHtml(trim((string)$data['description']));
        if ($has('weight_g') && trim((string)$data['weight_g']) !== '') $set['weight_g'] = (int)$data['weight_g'];
        if (($vatClass = self::vatClassCell($data)) !== null) $set['vat_class'] = $vatClass;

        $lists = [];
        if ($has('image')) $lists['images'] = self::pipeList($data['image']);
        if ($has('tags')) $lists['tags'] = self::pipeList($data['tags']);

        // attr:* and name_xx/summary_xx/... columns: a value sets the entry, an empty cell removes it.
        $attrs = $json($existing['attrs'] ?? null);
        $attrsGiven = false;
        $translations = $json($existing['translations'] ?? null);
        $translationsGiven = false;
        foreach ($data as $key => $value) {
            $value = trim((string)$value);
            if (str_starts_with($key, 'attr:')) {
                $attrsGiven = true;
                if ($value === '') unset($attrs[substr($key, 5)]);
                else $attrs[substr($key, 5)] = $value;
            } elseif (preg_match('/^(name|summary|description|slug)_([a-z]{2})$/', $key, $m)) {
                $translationsGiven = true;
                if ($value === '') unset($translations[$m[2]][$m[1]]);
                else $translations[$m[2]][$m[1]] = $m[1] === 'description' ? Security::sanitizeRichHtml($value) : $value;
                if (empty($translations[$m[2]])) unset($translations[$m[2]]);
            }
        }
        if ($attrsGiven) $lists['attrs'] = $attrs;
        if ($translationsGiven) $lists['translations'] = $translations;

        $changes = [];
        foreach ($set as $column => $value) {
            $before = $existing[$column] ?? null;
            if ($before === null ? $value !== null : (string)$before !== (string)$value) $changes[$column] = $value;
        }
        foreach ($lists as $column => $value) {
            if ($json($existing[$column] ?? null) != $value) $changes[$column] = json_encode($value);
        }
        if (isset($changes['attrs'])) $changes['filter_tags'] = self::buildFilterTagsFromAttrs($attrs);

        if ($changes) {
            $assignments = implode(', ', array_map(static fn(string $c): string => "{$c} = :{$c}", array_keys($changes)));
            $params = [':id' => (int)$existing['id']];
            foreach ($changes as $column => $value) $params[":{$column}"] = $value;
            // R19: a stock-only change moves stock_updated_at, not updated_at (the feed and sitemap fingerprint): 5 → 7 pieces
            // rebuilt every feed. Going in or out of stock is shown by the feeds, so that marks them changed.
            $touched = array_keys($changes) === ['stock'] ? 'stock_updated_at' : 'updated_at';
            $db->prepare("UPDATE products SET {$assignments}, {$touched} = " . Db::now() . " WHERE id = :id")->execute($params);
            if (isset($changes['price'])) PriceHistory::record([(int)$existing['id']], $db);
            if ($touched === 'stock_updated_at' && ((int)$existing['stock'] > 0) !== ((int)$changes['stock'] > 0)) Cache::catalogChanged();
        }
        if (isset($changes['attrs'])) self::syncProductAttrs((int)$existing['id'], $attrs, $db);

        return (string)($set['product_type'] ?? $existing['product_type'] ?? 'simple');
    }

    /**
     * R50 (high 3): the row's vat_class (books, food, reduced, ...), null when the column is absent or empty (a new
     * product is "standard", an existing one keeps its class). An unknown class fails the row instead of taxing at 23 %.
     */
    private static function vatClassCell(array $data): ?string {
        if (!array_key_exists('vat_class', $data)) return null;
        $class = VatService::normalizeProductClass($data['vat_class']);
        if ($class === null) throw new \InvalidArgumentException('Unknown vat_class "' . trim((string)$data['vat_class']) . '" (allowed: ' . implode(', ', VatService::productClasses()) . ')');
        return $class === '' ? null : $class;
    }

    /** "a.jpg|b.jpg" → ['a.jpg', 'b.jpg'] */
    private static function pipeList($value): array {
        return array_values(array_filter(array_map('trim', explode('|', (string)$value)), 'strlen'));
    }

    /**
     * UPSERT product — works on both SQLite and MySQL
     */
    /** $insertOnly: a plain INSERT, failing on an existing SKU (see importProduct's $createOnly). */
    public static function upsertProduct(array $data, ?PDO $db = null, bool $insertOnly = false): void {
        $db = $db ?? Db::get();
        // R21: an ERP row's price went into the column as sent ("abc" or -5 on SQLite, which keeps any value).
        $data['price'] = self::centsField($data['price'] ?? null, 'price');
        $data['compare_price'] = ($data['compare_price'] ?? null) === null ? null : self::centsField($data['compare_price'], 'compare_price');
        $catalog = self::assertSkuInCatalog((string)$data['sku'], $db);
        $stockBefore = $db->prepare('SELECT stock FROM products WHERE sku = :sku AND store_id = :catalog');
        $stockBefore->execute([':sku' => $data['sku'], ':catalog' => $catalog]);
        $stockBefore = $stockBefore->fetchColumn();
        // MySQL's ON DUPLICATE KEY fires on any unique key: a slug held by another SKU would overwrite that product.
        $data['slug'] = self::freeProductSlug((string)$data['slug'], (string)$data['sku'], $db);
        $data['description'] = Security::sanitizeRichHtml((string)($data['description'] ?? ''));
        foreach (($data['translations'] ?? []) as $locale => $translation) {
            if (isset($translation['description'])) {
                $data['translations'][$locale]['description'] = Security::sanitizeRichHtml((string)$translation['description']);
            }
        }

        // R18: an ERP or feed sync that sends the product unchanged keeps its updated_at (the feed and sitemap cache
        // fingerprint reads it), and a stock-only change moves stock_updated_at instead. Both are assigned first: MySQL
        // evaluates SET left to right, so they still compare the old row.
        $columns = ['slug' => 'slug', 'product_type' => 'ptype', 'name' => 'name', 'category_id' => 'cat', 'price' => 'price',
            'compare_price' => 'cprice', 'stock' => 'stock', 'status' => 'status', 'summary' => 'summary', 'description' => 'desc',
            'images' => 'images', 'attrs' => 'attrs', 'tags' => 'tags', 'filter_tags' => 'ftags', 'weight_g' => 'weight',
            'translations' => 'translations'];
        // R50 (high 3): vat_class only when the caller sets it — a feed or ERP sync without it keeps the merchant's class.
        if (isset($data['vat_class'])) $columns['vat_class'] = 'vatclass';
        $sqlite = Db::isSqlite();
        $new = static fn(string $column): string => $sqlite ? "excluded.{$column}" : "VALUES({$column})";
        $same = static fn(string $column): string => $sqlite ? "products.{$column} IS {$new($column)}" : "{$column} <=> {$new($column)}";
        $content = implode(' AND ', array_map($same, array_diff(array_keys($columns), ['stock'])));
        $now = Db::now();
        $assignments = array_merge(
            ["updated_at = CASE WHEN {$content} THEN updated_at ELSE {$now} END",
                "stock_updated_at = CASE WHEN {$same('stock')} THEN stock_updated_at ELSE {$now} END"],
            array_map(static fn(string $column): string => "{$column} = {$new($column)}", array_keys($columns))
        );
        // R19: a new product is priced in its catalog's currency (a CSV, API or feed product in a HUF catalog was stored as
        // EUR, 12 990 Ft became 12 990,00 €); an existing product keeps its currency.
        $stmt = $db->prepare('INSERT INTO products (store_id, sku, currency, ' . implode(', ', array_keys($columns)) . ')
            VALUES (:catalog, :sku, :currency, ' . implode(', ', array_map(static fn(string $p): string => ":{$p}", $columns)) . ')
            ' . ($insertOnly ? '' : ($sqlite ? 'ON CONFLICT(sku) DO UPDATE SET ' : 'ON DUPLICATE KEY UPDATE ') . implode(', ', $assignments)));

        $stmt->execute([
            ':catalog'      => $catalog,
            ':sku'          => $data['sku'],
            ':currency'     => Warehouse::catalogCurrency($catalog),
            ':slug'         => $data['slug'],
            ':ptype'        => $data['product_type'] ?? 'simple',
            ':name'         => $data['name'],
            ':cat'          => $data['category_id'],
            ':price'        => $data['price'],
            ':cprice'       => $data['compare_price'],
            ':stock'        => $data['stock'],
            ':status'       => $data['status'] ?? 'active',
            ':summary'      => $data['summary'] ?? '',
            ':desc'         => $data['description'] ?? '',
            ':images'       => json_encode($data['images'] ?? []),
            ':attrs'        => json_encode($data['attrs'] ?? []),
            ':tags'         => json_encode($data['tags'] ?? []),
            ':ftags'        => $data['filter_tags'] ?? '',
            ':weight'       => $data['weight_g'] ?? 0,
            ':translations' => json_encode($data['translations'] ?? []),
        ] + (isset($columns['vat_class']) ? [':vatclass' => (string)$data['vat_class']] : []));
        $id = $db->prepare('SELECT id FROM products WHERE sku = :sku AND store_id = :catalog');
        $id->execute([':sku' => $data['sku'], ':catalog' => $catalog]);
        $productId = (int)$id->fetchColumn();
        PriceHistory::record([$productId], $db);
        Search::refreshNames([$productId], $db);
        // R19: a stock-only change keeps updated_at (above); going in or out of stock is shown by the feeds.
        if ($stockBefore !== false && ((int)$stockBefore > 0) !== ((int)$data['stock'] > 0)) Cache::catalogChanged($catalog);
    }

    /** $slug, or "$slug-2", "$slug-3"… when another SKU already owns it (product slugs are unique across catalogs). */
    private static function freeProductSlug(string $slug, string $sku, PDO $db): string {
        $owner = $db->prepare('SELECT sku FROM products WHERE slug = :slug');
        for ($n = 1, $candidate = $slug; ; $candidate = $slug . '-' . ++$n) {
            $owner->execute([':slug' => $candidate]);
            $ownerSku = $owner->fetchColumn();
            if ($ownerSku === false || (string)$ownerSku === $sku) return $candidate;
        }
    }

    /**
     * Ensure category exists, auto-create from path like "oblecenie/tricka"
     */
    public static function ensureCategory(string $path, ?PDO $db = null): int {
        $db = $db ?? Db::get();
        $catalog = StoreContext::current()->catalogId();
        $parts = array_filter(array_map('trim', explode('/', $path)));
        if (empty($parts)) $parts = ['uncategorized'];

        $parentId = null;
        $parentSlug = null;
        $parentPath = null;
        $depth = 0;
        $categoryId = 0;

        foreach ($parts as $part) {
            $slug = self::categorySlug($part);
            $fullPath = $parentPath === null ? $slug : $parentPath . '/' . $slug;

            // Imported products land in the current catalog, so their categories must too:
            // other catalogs may own a category with the same slug and parent level.
            // The storefront addresses a category by its slug alone (/category/{slug}), so a subcategory whose slug
            // another category of the catalog already has gets its parent's slug in front ("women-accessories").
            $qualified = $parentSlug === null ? $slug : $parentSlug . '-' . $slug;
            if ($parentId === null) {
                $stmt = $db->prepare("SELECT id, slug, path FROM categories WHERE slug = :slug AND parent_id IS NULL AND store_id = :catalog");
                $stmt->execute([':slug' => $slug, ':catalog' => $catalog]);
            } else {
                $stmt = $db->prepare("SELECT id, slug, path FROM categories WHERE (slug IN (:slug, :qualified) OR slug LIKE :numbered ESCAPE '!')
                    AND parent_id = :parent AND store_id = :catalog ORDER BY slug = :slug2 DESC, slug = :qualified2 DESC, id");
                $stmt->execute([':slug' => $slug, ':qualified' => $qualified, ':numbered' => Db::likeLiteral($qualified) . '-%',
                    ':parent' => $parentId, ':catalog' => $catalog, ':slug2' => $slug, ':qualified2' => $qualified]);
            }
            $existing = false;
            foreach ($stmt->fetchAll() as $row) {
                if ($row['slug'] === $slug || $row['slug'] === $qualified || preg_match('/^' . preg_quote($qualified, '/') . '-\d+$/', (string)$row['slug'])) {
                    $existing = $row;
                    break;
                }
            }

            if ($existing) {
                $categoryId = (int)$existing['id'];
                $slug = (string)$existing['slug'];
                $fullPath = (string)$existing['path'];
            } else {
                if ($parentId !== null) $slug = self::freeCategorySlug($db, $catalog, $slug, $qualified);
                $fullPath = $parentPath === null ? $slug : $parentPath . '/' . $slug;
                $stmt = $db->prepare("
                    INSERT INTO categories (store_id, slug, name, parent_id, path, depth, sort_order)
                    VALUES (:catalog, :slug, :name, :parent, :path, :depth, 0)
                ");
                $stmt->execute([
                    ':catalog' => $catalog,
                    ':slug'   => $slug,
                    ':name'   => $part,
                    ':parent' => $parentId,
                    ':path'   => $fullPath,
                    ':depth'  => $depth,
                ]);
                $categoryId = (int)$db->lastInsertId();
            }

            $parentId = $categoryId;
            $parentSlug = $slug;
            $parentPath = $fullPath;
            $depth++;
        }

        return $categoryId;
    }

    /** $slug if no category of the catalog has it, else the parent-qualified slug, numbered when even that is taken. */
    private static function freeCategorySlug(PDO $db, string $catalog, string $slug, string $qualified): string {
        $stmt = $db->prepare('SELECT 1 FROM categories WHERE store_id = :catalog AND slug = :slug');
        $taken = static function (string $candidate) use ($stmt, $catalog): bool {
            $stmt->execute([':catalog' => $catalog, ':slug' => $candidate]);
            return $stmt->fetchColumn() !== false;
        };
        foreach ([$slug, $qualified] as $candidate) {
            if (!$taken($candidate)) return $candidate;
        }
        $n = 2;
        while ($taken($qualified . '-' . $n)) $n++;
        return $qualified . '-' . $n;
    }

    /**
     * Sync product_attrs table for a product
     */
    public static function syncProductAttrs(int $productId, array $attrs, ?PDO $db = null): void {
        $db = $db ?? Db::get();

        // Delete existing attrs
        $stmt = $db->prepare("DELETE FROM product_attrs WHERE product_id = :pid");
        $stmt->execute([':pid' => $productId]);

        // Insert new attrs
        $stmt = $db->prepare("INSERT INTO product_attrs (product_id, attr_name, attr_value, numeric_val)
            VALUES (:pid, :name, :value, :numval)");

        foreach ($attrs as $name => $value) {
            $numericVal = is_numeric($value) ? (float)$value : null;
            $stmt->execute([
                ':pid'    => $productId,
                ':name'   => $name,
                ':value'  => (string)$value,
                ':numval' => $numericVal,
            ]);
        }
    }

    /**
     * R57 (review round 22, N4): a product type of catalog.json, matched without regard to case ("Downloadable"); empty is
     * "simple". Was: any text stored, so "Downloadable" was sold as a physical product and "<script>" was kept.
     */
    private static function productType(mixed $value): string {
        $type = strtolower(trim(is_scalar($value) ? (string)$value : ''));
        if ($type === '') return 'simple';
        if (!array_key_exists($type, ImportTemplates::types())) {
            throw new \InvalidArgumentException('Unknown product type "' . Str::clip(preg_replace('/[^\p{L}\p{N} _.-]/u', '?', (string)$value) ?? '', 40)
                . '"; use one of: ' . implode(', ', array_keys(ImportTemplates::types())));
        }
        return $type;
    }

    /**
     * Build filter_tags string for FTS-based faceted filtering
     */
    public static function buildFilterTagsFromAttrs(array $attrs): string {
        $tags = '';
        foreach (CatalogAttributes::publicMap($attrs) as $name => $value) {
            if (!is_scalar($value)) continue;
            $n = self::normalizeToken((string)$name);
            $v = self::normalizeToken((string)$value);
            if ($n && $v) {
                $tags .= "attr_{$n}_{$v} ";
            }
        }
        return trim($tags);
    }

    /**
     * Register slug for uniqueness checking
     */
    public static function registerSlug(string $slug, string $locale, string $entity, int $entityId, ?PDO $db = null): void {
        $db = $db ?? Db::get();

        // Check for conflicts with a different entity
        $check = $db->prepare("SELECT entity_id FROM slug_registry WHERE slug = :slug AND locale = :locale AND entity = :entity AND entity_id != :eid");
        $check->execute([':slug' => $slug, ':locale' => $locale, ':entity' => $entity, ':eid' => $entityId]);
        if ($check->fetch()) {
            throw new \RuntimeException("Slug '{$slug}' ({$locale}) is already used by another {$entity}");
        }

        // Safe to upsert for the same entity_id (re-import of same product). The row carries the active catalog:
        // storefront lookups (Products::bySlug) only resolve slugs registered for the catalog being browsed.
        $stmt = $db->prepare((Db::isSqlite() ? 'INSERT OR REPLACE' : 'REPLACE') . "
            INTO slug_registry (slug, locale, entity, entity_id, store_id)
            VALUES (:slug, :locale, :entity, :eid, :catalog)
        ");
        $stmt->execute([
            ':slug'    => $slug,
            ':locale'  => $locale,
            ':entity'  => $entity,
            ':eid'     => $entityId,
            ':catalog' => StoreContext::current()->catalogId(),
        ]);
    }

    /**
     * Recount products per category (including subtree totals via materialized path), all or only $ids.
     * Paths are unique only within a catalog, so the subtree is matched in the category's own store.
     */
    public static function recountCategories(?PDO $db = null, ?array $ids = null): void {
        $db = $db ?? Db::get();
        // One pass over the (product, category) pairs instead of one product scan per category: a product counts once
        // in its primary category, in every linked one (as Products::byCategoryTree() lists it) and in their ancestors.
        // Ancestors come from the materialized path, within the category's own catalog.
        $categories = $db->query('SELECT id, path, store_id, product_count FROM categories')->fetchAll(PDO::FETCH_ASSOC);
        $byPath = [];
        foreach ($categories as $category) $byPath[(string)$category['store_id']][(string)$category['path']] = (int)$category['id'];
        $targets = $ids === null ? array_fill_keys(array_map('intval', array_column($categories, 'id')), true)
            : array_fill_keys(array_map('intval', $ids), true);
        $ancestors = []; // category id => the target categories it counts in (itself and its ancestors)
        foreach ($categories as $category) {
            $up = [];
            $prefix = '';
            foreach (explode('/', (string)$category['path']) as $segment) {
                $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
                $id = $byPath[(string)$category['store_id']][$prefix] ?? null;
                if ($id !== null && isset($targets[$id])) $up[] = $id;
            }
            if (isset($targets[(int)$category['id']]) && !in_array((int)$category['id'], $up, true)) $up[] = (int)$category['id'];
            if ($up) $ancestors[(int)$category['id']] = $up;
        }

        $counts = array_fill_keys(array_keys($targets), 0);
        if ($ancestors) {
            $filter = count($ancestors) === count($categories) ? '' : implode(',', array_keys($ancestors));
            $pairs = $db->query("SELECT p.id AS pid, p.category_id AS cid FROM products p WHERE p.status = 'active' AND p.category_id IS NOT NULL"
                . ($filter !== '' ? " AND p.category_id IN ({$filter})" : '')
                . " UNION ALL SELECT pc.product_id AS pid, pc.category_id AS cid FROM product_categories pc
                    JOIN products p ON p.id = pc.product_id WHERE p.status = 'active'"
                . ($filter !== '' ? " AND pc.category_id IN ({$filter})" : '')
                . ' ORDER BY pid');
            $current = null;
            $seen = [];
            foreach ($pairs as $pair) {
                if ((int)$pair['pid'] !== $current) {
                    foreach ($seen as $id => $_) $counts[$id]++;
                    $current = (int)$pair['pid'];
                    $seen = [];
                }
                foreach ($ancestors[(int)$pair['cid']] ?? [] as $id) $seen[$id] = true;
            }
            foreach ($seen as $id => $_) $counts[$id]++;
        }

        $stored = array_column($categories, 'product_count', 'id');
        $update = $db->prepare('UPDATE categories SET product_count = :n WHERE id = :id');
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            foreach ($counts as $id => $count) {
                if (array_key_exists($id, $stored) && ($stored[$id] === null || (int)$stored[$id] !== $count)) $update->execute([':n' => $count, ':id' => $id]);
            }
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if ($own) Db::rollBackOpen($db);
            throw $e;
        }
    }

    // ============================================================
    // Helpers
    // ============================================================

    /** Gather translations from column names like name_en, name_de, summary_en, slug_en */
    private static function gatherTranslations(array $data): array {
        $translations = [];
        $translatableFields = ['name', 'summary', 'description', 'slug'];

        foreach ($data as $key => $value) {
            if ($value === '') continue;
            foreach ($translatableFields as $field) {
                if (preg_match('/^' . preg_quote($field) . '_([a-z]{2})$/', $key, $m)) {
                    $locale = $m[1];
                    $translations[$locale][$field] = trim($value);
                }
            }
        }

        return $translations;
    }

    /** Undo Security::csvCell(): the export prefixes formula-like cells with an apostrophe (R68: and CsvExport::cell()'s ZIPs and phones). */
    public static function csvCellDecode(string $value): string {
        if (strlen($value) > 1 && $value[0] === "'" && CsvExport::cell(substr($value, 1)) === $value) return substr($value, 1);
        return $value;
    }

    /** A new base price for an existing product; refused when a variant priced by a negative delta would go below zero. */
    public static function assertVariantFloor(int $productId, int $cents): int {
        $floor = ProductVariants::minBasePrice($productId);
        if ($cents < $floor) throw new \InvalidArgumentException("Price must be at least " . self::formatCents($floor) . " (a variant discount would make its price negative)");
        return $cents;
    }

    /** Price in cents → the CSV format read by parsePriceToCents(): 2398 → "23.98". */
    public static function formatCents(int $cents): string {
        return number_format($cents / 100, 2, '.', '');
    }

    /**
     * Convert a price in major units to cents: "19.90" → 1990, "1 299,00" / "1.299,00" / "1,299.00" → 129900,
     * "€24.90" / "24,90 EUR" / "1 299,- Kč" → the number without the currency. With both separators the last one is
     * the decimal mark; one kind repeated is a thousands separator. An int is already cents. An empty value is 0;
     * anything else that is not a price, and a negative price, is refused.
     * R18: above MAX_CENTS is refused ("184467440737095516.16" overflowed to 0 and imported an active product for
     * free), and a thousands separator must group three digits ("5..0" is not 50.00). R20: a non-zero part finer than
     * a cent ("0.125") is refused as the admin price field refuses it. R21: a single separator before exactly three
     * digits ("199.000", "2.000", "12,990") is refused in every currency, as the admin price field refuses it: it is
     * 199 or 199 000, and reading it either way (R19 grouped it in CZK/HUF, R20 read it as decimals in EUR) priced
     * products 1000× too high or too low without a word. $decimalMark ('.' or ',', a feed's declared price format)
     * reads it without guessing: the other separator is then digit grouping.
     */
    public static function parsePriceToCents($price, ?string $decimalMark = null): int {
        if (is_int($price)) {
            $cents = $price;
        } else {
            $raw = trim((string)$price);
            if ($raw === '') return 0;
            $shown = Str::clip($raw, 60);
            // Currency signs and codes around the number, the Czech/Slovak ",-" for whole amounts, digit grouping.
            $s = trim(preg_replace('/\p{Sc}|(?<![\p{L}\d])(?:[A-Za-z]{3}|K[čc]|z[łl]|Ft|kr|lei)(?![\p{L}\d])/u', '', $raw) ?? '');
            $s = preg_replace("/[\\s\\x{00A0}\\x{202F}']+/u", '', preg_replace('/[.,]-$/', '', $s) ?? '') ?? '';
            if (!preg_match('/^-?\d[\d.,]*$/', $s)) throw new \InvalidArgumentException("Not a price: {$shown}");
            $lastComma = strrpos($s, ',');
            $lastDot = strrpos($s, '.');
            $grouping = null;
            if ($decimalMark !== null) {
                if ($decimalMark !== '.' && $decimalMark !== ',') throw new \InvalidArgumentException("Unknown decimal mark: {$decimalMark}");
                $decimal = $decimalMark;
                $other = $decimal === ',' ? '.' : ',';
                $lastDecimal = strrpos($s, $decimal);
                if (substr_count($s, $decimal) > 1 || ($lastDecimal !== false && strrpos($s, $other) > $lastDecimal)) {
                    throw new \InvalidArgumentException("Not a price: {$shown} (the decimal mark is \"{$decimal}\")");
                }
                if (str_contains($s, $other)) $grouping = $other;
                if ($lastDecimal === false) $decimal = '';
            } elseif ($lastComma !== false && $lastDot !== false) {
                $decimal = $lastComma > $lastDot ? ',' : '.';
                $grouping = $decimal === ',' ? '.' : ',';
            } else {
                $decimal = $lastComma !== false ? ',' : '.';
                if (substr_count($s, $decimal) > 1) {
                    [$grouping, $decimal] = [$decimal, ''];
                } elseif (preg_match('/^-?[1-9]\d{0,2}[.,]\d{3}$/', $s)) {
                    // "0.125" (a leading zero) and "1299.000" (four digits before it) are decimals; "199.000" is not known.
                    throw new \InvalidArgumentException("Not a price: {$shown} (ambiguous: write e.g. 199.00 or 199000)");
                }
            }
            if ($grouping !== null) {
                $whole = $decimal === '' ? $s : substr($s, 0, (int)strrpos($s, $decimal));
                $sep = preg_quote($grouping, '/');
                // R22: grouped digits never start with a zero: with the decimal mark "," a "0.500" is not 500,00.
                if (!preg_match('/^-?[1-9]\d{0,2}(?:' . $sep . '\d{3})+$/', $whole)) throw new \InvalidArgumentException("Not a price: {$shown}");
                $s = str_replace($grouping, '', $s);
            }
            if ($decimal !== '') $s = str_replace($decimal, '.', $s);
            if (!preg_match('/^-?\d+(?:\.(\d+))?$/', $s, $digits)) throw new \InvalidArgumentException("Not a price: {$shown}");
            // R20: as in the admin price field, a part finer than a cent is refused, not rounded: "1.234 €" may be 1 234 €
            // or 1,234 €. Zeros past the cent are an ERP's fixed three decimals ("12.500" is 12,50).
            if (isset($digits[1]) && rtrim(substr($digits[1], 2), '0') !== '') {
                throw new \InvalidArgumentException("Not a price: {$shown} (finer than a cent, write e.g. 1234.00 or 1.23)");
            }
            // Bounded before the int cast, which wraps a float beyond PHP_INT_MAX (to 0 and the like).
            $float = round((float)$s * 100);
            $cents = $float < 0 ? -1 : ($float > self::MAX_CENTS ? self::MAX_CENTS + 1 : (int)$float);
        }
        if ($cents < 0) throw new \InvalidArgumentException('Price must not be negative');
        if ($cents > self::MAX_CENTS) throw new \InvalidArgumentException('Price must not exceed ' . self::formatCents(self::MAX_CENTS));
        return $cents;
    }

    /** The database clock, the one updated_at is stamped with. */
    public static function dbNow(PDO $db): string {
        return (string)$db->query('SELECT ' . Db::now())->fetchColumn();
    }

    /**
     * After an import or feed sync committed: catalog pages are stale; feeds and sitemaps too when a product changed.
     * R18 left them to MAX(updated_at), but a row is stamped when written, not when committed: a feed rebuilt during a
     * long sync (MySQL keeps reading the old rows) after a later admin edit kept that edit's MAX at the commit, and
     * the old price stayed in the public feed until its TTL (15 min). A product stamped since $since bumps them now.
     */
    public static function catalogWritten(PDO $db, string $since): void {
        $catalog = StoreContext::current()->catalogId();
        $changed = $db->prepare('SELECT 1 FROM products WHERE store_id = :catalog AND updated_at >= :since LIMIT 1');
        $changed->execute([':catalog' => $catalog, ':since' => $since]);
        Cache::catalogChanged($catalog, $changed->fetchColumn() !== false);
    }

    /** An upserted price is integer cents (the ERP contract): an int or a string of digits, within 0..MAX_CENTS. */
    private static function centsField(mixed $value, string $field): int {
        if (is_string($value) && preg_match('/^\d{1,10}$/', $value)) $value = (int)$value;
        if (!is_int($value) || $value < 0 || $value > self::MAX_CENTS) {
            throw new \InvalidArgumentException("Invalid {$field}: " . (is_scalar($value) ? Str::clip(var_export($value, true), 60) : get_debug_type($value)) . ' (integer cents expected)');
        }
        return $value;
    }

    /** The largest amount in cents a price may have (fits MySQL INT columns with room to spare). */
    public const MAX_CENTS = 2000000000;

    /** Generate URL-safe slug with proper Central European transliteration */
    public static function slugify(string $text): string {
        return Str::slug($text);
    }

    /** A product's slug from its name; a name with nothing to transliterate (e.g. Japanese) falls back to the SKU. */
    private static function productSlug(string $name, string $sku): string {
        return self::slugify($name) ?: (self::slugify($sku) ?: 'p-' . substr(sha1($sku), 0, 12));
    }

    /** A category's slug from its name; one with nothing to transliterate gets a stable one of its own, never "". */
    private static function categorySlug(string $name): string {
        return self::slugify($name) ?: 'c-' . substr(sha1($name), 0, 10);
    }

    private const PRODUCT_STATUSES = ['active', 'draft', 'archived'];

    /** The status column: active, draft or archived in any case; an empty cell keeps $default (new product: active). */
    private static function productStatus(string $value, string $default): string {
        $status = strtolower(trim($value));
        if ($status === '') return $default;
        if (!in_array($status, self::PRODUCT_STATUSES, true)) {
            throw new \InvalidArgumentException('Invalid status "' . trim($value) . '" (use ' . implode(', ', self::PRODUCT_STATUSES) . ')');
        }
        return $status;
    }

    /** Normalize string for FTS token */
    private static function normalizeToken(string $s): string {
        return Str::normalizeToken($s);
    }
}

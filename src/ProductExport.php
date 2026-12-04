<?php
/**
 * Products CSV of the current catalog in the Import::csv() format (prices in euros), so an edited export can be imported
 * back. Every cell goes through Security::csvCell.
 * R65 (review round 25, medium 9): a UTF-8 BOM first (Excel read diacritics as Windows-1250), the category path the import
 * takes, and each variant as a row after its product (variant_of = the product's SKU, variant = its name; the import skips
 * those rows: variants are edited in the product editor). Was: products only, no category.
 */
final class ProductExport {
    public const COLUMNS = ['sku', 'name', 'slug', 'product_type', 'price', 'compare_price', 'stock', 'status', 'summary', 'weight_g',
        'stock_low_threshold', 'stock_critical_threshold', 'vat_class', 'category', 'variant', 'variant_of'];

    /** Write the products (and their variants) matching the admin list's search and status; returns the number of rows. */
    public static function writeCsv($out, string $search = '', string $statusFilter = ''): int {
        $where = 'p.store_id = :store';
        $params = [':store' => StoreContext::current()->catalogId()];
        if ($search !== '') {
            // R73 low 24: the same case folding as the admin product list (Db::lower), so the export matches what it shows.
            $where .= ' AND (' . Db::lower('p.name') . " LIKE :q ESCAPE '!' OR p.sku LIKE :q2 ESCAPE '!')";
            $params[':q'] = '%' . Db::likeLiteral(mb_strtolower($search)) . '%';
            $params[':q2'] = '%' . Db::likeLiteral($search) . '%';
        }
        if ($statusFilter !== '') { $where .= ' AND p.status = :status'; $params[':status'] = $statusFilter; }

        // Each product's row (k = 0), then one per variant (k = 1). Every table is read once: MySQL refuses a TEMPORARY
        // table read twice in one query. Unbuffered on MySQL: rows stream to the CSV instead of the whole catalog being held.
        $variant = static fn(string $product, string $variant): string => "CASE WHEN kind.k = 0 THEN {$product} ELSE {$variant} END";
        $stmt = Db::executeUnbuffered("SELECT " . $variant('p.sku', 'v.sku') . " AS sku, p.name, " . $variant('p.slug', "''") . " AS slug, p.product_type,
                " . $variant('p.price', 'COALESCE(v.price_absolute, p.price + v.price_delta)') . " AS price, " . $variant('p.compare_price', 'NULL') . " AS compare_price,
                " . $variant('p.stock', 'v.stock') . " AS stock, " . $variant('p.status', "CASE WHEN v.availability = 'active' THEN p.status ELSE v.availability END") . " AS status,
                p.summary, " . $variant('p.weight_g', 'CASE WHEN v.weight_g > 0 THEN v.weight_g ELSE p.weight_g END') . " AS weight_g,
                p.stock_low_threshold, p.stock_critical_threshold, p.vat_class, c.path AS category,
                " . $variant("''", 'v.name') . " AS variant, " . $variant("''", 'p.sku') . " AS variant_of
            FROM products p
            JOIN (SELECT 0 AS k UNION ALL SELECT 1 AS k) kind ON 1 = 1
            LEFT JOIN variants v ON kind.k = 1 AND v.product_id = p.id
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE {$where} AND (kind.k = 0 OR v.id IS NOT NULL)
            ORDER BY p.id, kind.k, COALESCE(v.sort_order, 0), v.id", $params);

        fwrite($out, "\xEF\xBB\xBF");
        // A failure mid-stream is logged, raised as an incident and thrown (CsvExportTruncated).
        return CsvExport::stream($out, $stmt, self::COLUMNS, static function (array $row): array {
            // R68 (review round 27, low): a decimal comma and SKUs with a leading zero kept as text for Excel (CsvExport::money(), cell()).
            $row['price'] = CsvExport::money((int)$row['price']);
            if ($row['compare_price'] !== null) $row['compare_price'] = CsvExport::money((int)$row['compare_price']);
            return array_values(array_map(static fn($cell): string => CsvExport::cell($cell === null ? '' : (string)$cell), $row));
        }, 'products');
    }
}

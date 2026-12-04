<?php
/**
 * BareBones Shop — Full-Text Search
 * Abstraction over SQLite FTS5 and MySQL FULLTEXT.
 */
class Search {
    /** Largest whole-currency price filter: keeps the *100 cents conversion far from integer overflow. */
    public const MAX_PRICE_FILTER = 100000000;
    /**
     * Search products
     */
    public const SORTS = ['relevance', 'price_asc', 'price_desc', 'name_asc', 'name_desc', 'newest'];

    /** Search-page sort and filters from a query string: whole-currency price inputs become cents, unknown sorts fall back to relevance. */
    public static function filtersFromQuery(array $get): array {
        $sort = in_array($get['sort'] ?? '', self::SORTS, true) ? (string)$get['sort'] : 'relevance';
        $number = static fn(string $key): ?int => isset($get[$key]) && is_scalar($get[$key]) && trim((string)$get[$key]) !== '' ? max(0, min(self::MAX_PRICE_FILTER, Security::int($get[$key]))) : null;
        $pmin = $number('pmin');
        $pmax = $number('pmax');
        $cat = (int)($number('cat') ?? 0);
        return [
            'sort' => $sort, 'sorts' => self::SORTS, 'pmin' => $pmin, 'pmax' => $pmax, 'cat' => $cat,
            'opts' => ['sort' => $sort, 'price_min' => $pmin === null ? null : $pmin * 100, 'price_max' => $pmax === null ? null : $pmax * 100, 'category_ids' => $cat > 0 ? [$cat] : []],
        ];
    }

    /**
     * Search products.
     * $opts: sort (one of SORTS, default relevance), price_min/price_max (cents), category_ids (int[]; empty = all).
     * The result carries a 'categories' facet (id, name, slug, count) of the matches before the category filter.
     */
    public static function query(string $q, int $page = 1, int $perPage = 24, array $opts = []): array {
        $q = trim($q);
        if ($q === '') return ['products' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'pages' => 0, 'categories' => []];
        $page = max(1, min(self::MAX_PAGE, $page));
        try {
            return self::runQuery($q, $page, $perPage, $opts, false);
        } catch (PDOException $e) {
            // A query the full-text engine still refuses must not become a 500: degrade to a LIKE scan.
            Logger::phpLog('[Search] full-text query failed, using LIKE fallback: ' . $e->getMessage());
            return self::runQuery($q, $page, $perPage, $opts, true);
        }
    }

    /**
     * R50 (review round 20, medium): the names and summaries of a product's translations as plain text — what
     * products.search_names holds so the full-text index also finds the Czech name in the Czech store.
     */
    public static function translatedNames(mixed $translations): string {
        $map = is_array($translations) ? $translations : json_decode((string)$translations, true);
        if (!is_array($map)) return '';
        $texts = [];
        foreach ($map as $fields) {
            if (!is_array($fields)) continue;
            foreach (['name', 'summary'] as $key) {
                $text = is_scalar($fields[$key] ?? null) ? trim((string)$fields[$key]) : '';
                if ($text !== '') $texts[$text] = true;
            }
        }
        return mb_substr(implode(' ', array_keys($texts)), 0, 60000);
    }

    /**
     * Rewrite products.search_names of $productIds (every product when empty) from their translations; returns the rows
     * changed. updated_at is kept: the text is derived, the product did not change for feeds and the API.
     */
    public static function refreshNames(array $productIds = [], ?PDO $db = null): int {
        $db ??= Db::get();
        // A signed update migrates under the old release's Db (v2.0.0 has no hasColumn()); its migration added the column.
        if (in_array('hasColumn', get_class_methods(Db::class), true) && !Db::hasColumn('products', 'search_names', $db)) return 0;
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn(int $id): bool => $id > 0)));
        $update = $db->prepare('UPDATE products SET search_names = ?, updated_at = updated_at WHERE id = ?');
        $changed = 0;
        $after = 0;
        while (true) {
            if ($productIds !== []) {
                $batch = array_splice($ids, 0, 500);
                if ($batch === []) break;
                $stmt = $db->prepare('SELECT id, translations, search_names FROM products WHERE id IN (' . implode(', ', array_fill(0, count($batch), '?')) . ')');
                $stmt->execute($batch);
            } else {
                $stmt = $db->prepare('SELECT id, translations, search_names FROM products WHERE id > ? ORDER BY id LIMIT 500');
                $stmt->execute([$after]);
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if ($rows === []) break;
            // R51 (review round 51, low): one commit per batch, not per product (100 000 autocommitted updates took
            // minutes on MySQL, each waiting for its log flush). Inside a caller's transaction its commit applies.
            $own = !$db->inTransaction();
            if ($own) $db->beginTransaction();
            try {
                foreach ($rows as $row) {
                    $after = max($after, (int)$row['id']);
                    $names = self::translatedNames($row['translations'] ?? '');
                    if ($names === (string)($row['search_names'] ?? '')) continue;
                    $update->execute([$names, (int)$row['id']]);
                    $changed++;
                }
                if ($own) $db->commit();
            } catch (Throwable $e) {
                if ($own) $db->rollBack();
                throw $e;
            }
        }
        return $changed;
    }

    /** The columns of the full-text index the search reads (search_names once its migration has run). */
    private static function textColumns(): array {
        return Db::hasColumn('products', 'search_names') ? ['name', 'sku', 'summary', 'tags', 'search_names'] : ['name', 'sku', 'summary', 'tags'];
    }

    /**
     * An FTS5 query limited to textColumns(). R57 (review round 22, S1): was every column, filter_tags too, so a prefix
     * search ("attr_download_url_https_…_zq") read a hidden attribute value character by character.
     */
    private static function textColumnsOnly(string $ftsQuery): string {
        return '{' . implode(' ', self::textColumns()) . '} : (' . $ftsQuery . ')';
    }

    /** MATCH(...) over textColumns() (MySQL). */
    private static function matchColumns(): string {
        return implode(', ', array_map(static fn(string $c): string => 'p.' . $c, self::textColumns()));
    }

    /** Highest result page a request may ask for; larger values only produce huge OFFSETs (or int overflow). */
    public const MAX_PAGE = 10000;

    /** Categories listed in the search facet. */
    public const FACET_LIMIT = 30;

    private static function runQuery(string $q, int $page, int $perPage, array $opts, bool $like): array {
        $db = Db::get();
        $offset = ($page - 1) * $perPage;
        $sort = in_array($opts['sort'] ?? '', self::SORTS, true) ? (string)$opts['sort'] : 'relevance';
        $params = [':store' => StoreContext::current()->catalogId()];
        $rank = '';
        if ($like) {
            $from = 'FROM products p';
            $where = "p.store_id = :store AND p.status = 'active'";
            foreach (array_slice(preg_split('/\s+/u', $q) ?: [], 0, 8) as $i => $word) {
                // R73 (review round 31, low 24): case-folded for non-ASCII letters too (Db::lower), as the FTS index it stands in for.
                $pattern = '%' . Db::likeLiteral(mb_strtolower($word)) . '%';
                $alternatives = [];
                foreach (self::textColumns() as $j => $column) {
                    $alternatives[] = Db::lower("p.{$column}") . " LIKE :like{$i}_{$j} ESCAPE '!'";
                    $params[":like{$i}_{$j}"] = $pattern;
                }
                $where .= ' AND (' . implode(' OR ', $alternatives) . ')';
            }
            $select = 'p.*';
            $relevance = 'p.name ASC, p.id ASC';
        } elseif (Db::isSqlite()) {
            // CROSS JOIN pins the FTS table as the outer loop: with a plain JOIN the planner may scan
            // every product and run one FTS lookup per row (tens of seconds at 50k products for "?q=a").
            $from = "FROM products_fts fts CROSS JOIN products p ON p.id = fts.rowid";
            $where = "products_fts MATCH :q AND p.store_id = :store AND p.status = 'active'";
            $params[':q'] = self::textColumnsOnly(self::sanitizeFtsQuery($q));
            $select = 'p.*, rank';
            $relevance = 'rank';
        } else {
            $from = 'FROM products p';
            [$match, $params, $rank] = self::mysqlMatch($q, $params);
            $where = "{$match} AND p.store_id = :store AND p.status = 'active'";
            $select = $rank === '' ? 'p.*' : 'p.*, MATCH(' . self::matchColumns() . ') AGAINST(:q_rel) AS relevance';
            $relevance = $rank === '' ? 'p.name ASC, p.id ASC' : 'relevance DESC';
        }
        if (isset($opts['price_min']) && $opts['price_min'] !== null) { $where .= ' AND p.price >= :pmin'; $params[':pmin'] = (int)$opts['price_min']; }
        if (isset($opts['price_max']) && $opts['price_max'] !== null) { $where .= ' AND p.price <= :pmax'; $params[':pmax'] = (int)$opts['price_max']; }

        // The category facet lists the FACET_LIMIT largest categories (a one-letter query on a big catalog listed
        // every category on the page); a selected category outside them is still listed so it can be cleared.
        $facetSql = "SELECT c.id, c.name, c.slug, COUNT(*) AS cnt {$from} JOIN categories c ON c.id = p.category_id WHERE {$where}";
        $facet = $db->prepare("{$facetSql} GROUP BY c.id, c.name, c.slug ORDER BY cnt DESC, c.name LIMIT " . self::FACET_LIMIT);
        $facet->execute($params);
        $facetRows = $facet->fetchAll();
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', (array)($opts['category_ids'] ?? [])), static fn(int $id): bool => $id > 0)));
        $missing = array_slice(array_values(array_diff($categoryIds, array_map(static fn(array $row): int => (int)$row['id'], $facetRows))), 0, self::FACET_LIMIT);
        if ($missing !== []) {
            $selected = $db->prepare("{$facetSql} AND c.id IN (" . implode(', ', array_map(static fn(int $i): string => ':facet' . $i, array_keys($missing))) . ") GROUP BY c.id, c.name, c.slug");
            $selectedParams = $params;
            foreach ($missing as $i => $id) $selectedParams[':facet' . $i] = $id;
            $selected->execute($selectedParams);
            $facetRows = array_merge($facetRows, $selected->fetchAll());
        }
        $categories = array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'slug' => (string)$row['slug'], 'count' => (int)$row['cnt']], $facetRows);

        if ($categoryIds) {
            $marks = [];
            foreach ($categoryIds as $i => $id) { $marks[] = ':cat' . $i; $params[':cat' . $i] = $id; }
            $where .= ' AND p.category_id IN (' . implode(', ', $marks) . ')';
        }

        $stmt = $db->prepare("SELECT COUNT(*) {$from} WHERE {$where}");
        $stmt->execute($params);
        $total = (int)$stmt->fetchColumn();

        $orderBy = match ($sort) {
            'price_asc' => 'p.price ASC, p.id ASC',
            'price_desc' => 'p.price DESC, p.id ASC',
            'name_asc' => 'p.name ASC, p.id ASC',
            'name_desc' => 'p.name DESC, p.id ASC',
            'newest' => 'p.created_at DESC, p.id DESC',
            default => $relevance,
        };
        $stmt = $db->prepare("SELECT {$select} {$from} WHERE {$where} ORDER BY {$orderBy} LIMIT :limit OFFSET :offset");
        $fetch = $params + [':limit' => $perPage, ':offset' => $offset];
        if ($rank !== '') $fetch[':q_rel'] = $rank;
        foreach ($fetch as $name => $value) $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        $stmt->execute();
        $products = $stmt->fetchAll();

        return [
            'products'   => $products,
            'total'      => $total,
            'page'       => $page,
            'per_page'   => $perPage,
            'pages'      => (int)ceil($total / $perPage),
            'query'      => $q,
            'categories' => $categories,
        ];
    }

    /**
     * Autocomplete suggestions (prefix search)
     */
    public static function suggest(string $prefix, int $limit = 5): array {
        $db = Db::get();
        $prefix = trim($prefix);
        if (strlen($prefix) < 2) return [];

        if (Db::isSqlite()) {
            $ftsQuery = self::textColumnsOnly('"' . self::escFts($prefix) . '" *');
            $stmt = $db->prepare("
                SELECT DISTINCT p.name, p.slug
                FROM products_fts fts
                CROSS JOIN products p ON p.id = fts.rowid
                WHERE products_fts MATCH :q AND p.store_id = :store AND p.status = 'active'
                ORDER BY rank
                LIMIT :limit
            ");
            $stmt->execute([':q' => $ftsQuery, ':store' => StoreContext::current()->catalogId(), ':limit' => $limit]);
        } else {
            [$match, $params] = self::mysqlMatch($prefix, [':store' => StoreContext::current()->catalogId()]);
            $stmt = $db->prepare("
                SELECT DISTINCT p.name, p.slug
                FROM products p
                WHERE {$match}
                  AND p.store_id = :store AND p.status = 'active'
                LIMIT :limit
            ");
            foreach ($params + [':limit' => $limit] as $name => $value) $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            $stmt->execute();
        }

        return $stmt->fetchAll();
    }

    /**
     * Sanitize FTS5 query — protect against FTS injection
     */
    private static function sanitizeFtsQuery(string $q): string {
        $q = preg_replace('/["\*\(\)\{\}\[\]:^~]/', ' ', $q);
        $q = preg_replace('/\b(AND|OR|NOT|NEAR)\b/i', '', $q);
        // Every token is a quoted FTS5 string: a raw "t-shirt", "3.5", "o'neil" or "a,b" is FTS5 syntax
        // (column filter, bareword error) and used to fail the whole search with an SQL error.
        // Tokens without a letter or digit ("%", "/") would be empty phrases that match nothing.
        $words = array_values(array_filter(preg_split('/\s+/u', trim($q)) ?: [], static fn(string $w): bool => preg_match('/[\p{L}\p{N}]/u', $w) === 1));
        if ($words === []) return '""';
        $quoted = array_map(static fn(string $w): string => '"' . str_replace('"', '""', $w) . '"', $words);
        // Prefix match for last word (autocomplete effect)
        $quoted[count($quoted) - 1] .= ' *';
        return implode(' ', $quoted);
    }

    /** Escape a single term for FTS */
    private static function escFts(string $s): string {
        return preg_replace('/["\*\(\)\{\}\[\]:^~]/', '', $s);
    }

    /** InnoDB's default full-text stopwords: never indexed, so they cannot be required in a MATCH. */
    private const MYSQL_STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is',
        'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];
    /** innodb_ft_min_token_size default: shorter tokens are not in the full-text index. */
    private const MYSQL_MIN_TOKEN = 3;

    /**
     * MySQL condition with the SQLite FTS semantics: every word must match, the last one as a prefix. A word the
     * full-text index can find ("shirt", "red") is a required boolean-mode term; one it cannot ("TV", the SKU
     * "AB-12", "wi-fi", a stopword) is a LIKE on the searched columns. Returns [condition, params, relevance query]
     * where the relevance query is '' when no word went through the index.
     */
    private static function mysqlMatch(string $q, array $params): array {
        $words = array_values(array_filter(array_slice(preg_split('/\s+/u', trim($q)) ?: [], 0, 8),
            static fn(string $w): bool => preg_match('/[\p{L}\p{N}]/u', $w) === 1));
        $required = [];
        $conditions = [];
        foreach ($words as $i => $word) {
            $tokens = preg_split('/[^\p{L}\p{N}_]+/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $indexed = array_filter($tokens, static fn(string $t): bool => mb_strlen($t) >= self::MYSQL_MIN_TOKEN && !in_array(mb_strtolower($t), self::MYSQL_STOPWORDS, true));
            if (count($indexed) === count($tokens)) {
                foreach ($tokens as $j => $token) $required[] = '+' . $token . ($i === count($words) - 1 && $j === count($tokens) - 1 ? '*' : '');
                continue;
            }
            $word = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word) ?? $word;
            $alternatives = [];
            foreach (self::textColumns() as $j => $column) {
                $alternatives[] = "p.{$column} LIKE :mlike{$i}_{$j} ESCAPE '!'";
                $params[":mlike{$i}_{$j}"] = '%' . Db::likeLiteral($word) . '%';
            }
            $conditions[] = '(' . implode(' OR ', $alternatives) . ')';
        }
        if ($required !== []) {
            array_unshift($conditions, 'MATCH(' . self::matchColumns() . ') AGAINST(:q IN BOOLEAN MODE)');
            $params[':q'] = implode(' ', $required);
        }
        if ($conditions === []) $conditions[] = '1 = 0';
        $rank = implode(' ', array_map(static fn(string $t): string => rtrim(ltrim($t, '+'), '*'), $required));
        return [implode(' AND ', $conditions), $params, $rank];
    }
}

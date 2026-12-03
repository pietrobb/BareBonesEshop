<?php
/**
 * Admin catalog editor reads/writes bound to the active store's catalog_scope:
 * categories, digital assets (owned through their product or variant SKU) and category links of the shared attribute vocabulary.
 */
final class CatalogScope {
    /** Rows of a query whose only parameter is :catalog (the active catalog scope). */
    public static function rows(string $sql, array $params = []): array {
        $stmt = Db::get()->prepare($sql);
        $stmt->execute($params + [':catalog' => StoreContext::current()->catalogId()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function categories(): array {
        return self::rows('SELECT id, name, path FROM categories WHERE store_id = :catalog ORDER BY path, name');
    }

    /** R65 (review round 25, low UX): id => the category's name after its parents' ("Furniture › Table tops"), not its slug path. */
    public static function categoryLabels(): array {
        $categories = self::categories();
        $names = array_column($categories, 'name', 'path');
        $labels = [];
        foreach ($categories as $c) {
            $parts = explode('/', (string)($c['path'] ?? ''));
            $chain = [];
            foreach ($parts as $i => $part) $chain[] = (string)($names[implode('/', array_slice($parts, 0, $i + 1))] ?? $part);
            $labels[(int)$c['id']] = ($c['path'] ?? '') === '' ? (string)$c['name'] : implode(' › ', $chain);
        }
        return $labels;
    }

    public static function activeProductIds(): array {
        return array_map('intval', array_column(self::rows("SELECT id FROM products WHERE store_id = :catalog AND status = 'active'"), 'id'));
    }

    /** A product's or a variant's SKU of the active catalog (a digital asset can belong to an e-book variant). */
    public static function ownsSku(string $sku): bool {
        return (bool)self::rows('SELECT 1 AS owned FROM products WHERE sku = :sku AND store_id = :catalog
            UNION ALL SELECT 1 FROM variants v JOIN products p ON p.id = v.product_id WHERE v.sku = :vsku AND p.store_id = :vcatalog',
            [':sku' => $sku, ':vsku' => $sku, ':vcatalog' => StoreContext::current()->catalogId()]);
    }

    private const OWNED_ASSET = '(EXISTS (SELECT 1 FROM products p WHERE p.sku = %1$s.sku AND p.store_id = :catalog)
        OR EXISTS (SELECT 1 FROM variants v JOIN products vp ON vp.id = v.product_id WHERE v.sku = %1$s.sku AND vp.store_id = :catalog2))';

    public static function digitalAssets(): array {
        return self::rows('SELECT da.*, (SELECT COUNT(*) FROM digital_entitlements de WHERE de.asset_id = da.id) AS entitlement_count
            FROM digital_assets da WHERE ' . sprintf(self::OWNED_ASSET, 'da') . '
            ORDER BY da.sku, da.asset_key', [':catalog2' => StoreContext::current()->catalogId()]);
    }

    /** False when the asset is not one of the active catalog's. */
    public static function setDigitalAssetActive(int $id, int $active): bool {
        $owned = 'id = :id AND ' . sprintf(self::OWNED_ASSET, 'digital_assets');
        $catalog = StoreContext::current()->catalogId();
        if (!self::rows("SELECT 1 AS owned FROM digital_assets WHERE {$owned}", [':id' => $id, ':catalog2' => $catalog])) return false;
        Db::get()->prepare('UPDATE digital_assets SET active = :active, updated_at = ' . Db::now() . " WHERE {$owned}")
            ->execute([':active' => $active, ':id' => $id, ':catalog' => $catalog, ':catalog2' => $catalog]);
        return true;
    }

    /**
     * Attribute definitions with the names of the active catalog's categories they are linked to. R72 (review round 31,
     * low 14): joined here, not by GROUP_CONCAT(c.name, ', '): on MySQL that concatenates the separator into every value
     * ("Clothing, ,T-shirts, ,").
     */
    public static function attributesWithCategories(): array {
        $names = [];
        foreach (self::rows('SELECT ca.attribute_id, c.name FROM category_attributes ca JOIN categories c ON c.id = ca.category_id
            WHERE c.store_id = :catalog ORDER BY c.name') as $link) {
            $names[(int)$link['attribute_id']][] = (string)$link['name'];
        }
        $attributes = Db::get()->query('SELECT * FROM attribute_definitions ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn(array $a): array => $a + ['category_names' => implode(', ', $names[(int)$a['id']] ?? [])], $attributes);
    }

    public static function attributeCategoryIds(int $attributeId): array {
        return array_column(self::rows('SELECT ca.category_id FROM category_attributes ca JOIN categories c ON c.id = ca.category_id
            WHERE ca.attribute_id = :aid AND c.store_id = :catalog', [':aid' => $attributeId]), 'category_id');
    }

    /** Replace the attribute's links to active-catalog categories; other catalogs keep their links. */
    public static function replaceAttributeCategories(int $attributeId, mixed $submitted): void {
        $db = Db::get();
        $owned = array_map('intval', array_column(self::categories(), 'id'));
        $selected = array_intersect(array_unique(array_map('intval', is_array($submitted) ? $submitted : [])), $owned);
        $db->prepare('DELETE FROM category_attributes WHERE attribute_id = :aid AND category_id IN (SELECT id FROM categories WHERE store_id = :catalog)')
            ->execute([':aid' => $attributeId, ':catalog' => StoreContext::current()->catalogId()]);
        $insert = $db->prepare('INSERT INTO category_attributes (category_id, attribute_id) VALUES (:cid, :aid)');
        foreach ($selected as $categoryId) $insert->execute([':cid' => $categoryId, ':aid' => $attributeId]);
    }

    /**
     * Write the enum values of an attribute (value => sort order). The vocabulary is shared by every catalog: while
     * another catalog uses the attribute ($shared), values are only added or re-sorted, never deleted.
     */
    public static function saveAttributeOptions(int $attributeId, array $options, bool $shared): void {
        $db = Db::get();
        $existing = [];
        $stmt = $db->prepare('SELECT id, value FROM attribute_options WHERE attribute_id = :aid');
        $stmt->execute([':aid' => $attributeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $existing[(string)$row['value']] = (int)$row['id'];
        if (!$shared) {
            $db->prepare('DELETE FROM attribute_options WHERE attribute_id = :aid')->execute([':aid' => $attributeId]);
            $existing = [];
        }
        $insert = $db->prepare('INSERT INTO attribute_options (attribute_id, value, sort_order) VALUES (:aid, :val, :sort)');
        $resort = $db->prepare('UPDATE attribute_options SET sort_order = :sort WHERE id = :id');
        foreach ($options as $value => $sort) {
            if (isset($existing[$value])) $resort->execute([':sort' => $sort, ':id' => $existing[$value]]);
            else $insert->execute([':aid' => $attributeId, ':val' => $value, ':sort' => $sort]);
        }
    }

    /** Enum values of an attribute in display order. */
    public static function attributeOptionValues(int $attributeId): array {
        $stmt = Db::get()->prepare('SELECT value FROM attribute_options WHERE attribute_id = :aid ORDER BY sort_order, value');
        $stmt->execute([':aid' => $attributeId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function attributeUsedByOtherCatalog(int $attributeId): bool {
        return (bool)self::rows('SELECT 1 AS used FROM category_attributes ca JOIN categories c ON c.id = ca.category_id
            WHERE ca.attribute_id = :aid AND c.store_id != :catalog', [':aid' => $attributeId]);
    }

    /**
     * Whether saving $old as name/slug/type/unit is refused because another catalog uses the attribute: its identity
     * (slug, type) never changes, and only the owner (who administers every catalog) may rename it or change its unit —
     * product values are stored under the attribute name, so one store's admin would rename the other store's too.
     */
    public static function sharedAttributeChangeRefused(int $attributeId, array $old, string $name, string $slug, string $type, string $unit): bool {
        if (!self::attributeUsedByOtherCatalog($attributeId)) return false;
        if ($slug !== (string)($old['slug'] ?? '') || $type !== (string)($old['type'] ?? '')) return true;
        $renamed = $name !== (string)($old['name'] ?? '') || $unit !== (string)($old['unit'] ?? '');
        return $renamed && Security::adminRole() !== 'owner';
    }

    /** After a rename, product values (product_specifications, keyed by the name) follow it in every catalog using the attribute. */
    public static function renameAttributeValues(int $attributeId, string $oldName, string $newName): void {
        if ($oldName === $newName) return;
        Db::get()->prepare("UPDATE product_specifications SET criteria_name = :new WHERE criteria_name = :old
                AND product_id IN (SELECT p.id FROM products p JOIN category_attributes ca ON ca.category_id = p.category_id WHERE ca.attribute_id = :aid)")
            ->execute([':new' => $newName, ':old' => $oldName, ':aid' => $attributeId]);
    }
}

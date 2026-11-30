<?php
/** Inventory policies, auditable movements, bundles and minimal procurement. */
class Inventory {
    public const DENY = 'deny';
    public const BACKORDER = 'backorder';
    public const PREORDER = 'preorder';

    /**
     * Order-flow movements (checkout reservations and shortfalls, their releases, shipments of reserved goods):
     * frequent, so they make the catalog caches stale only when they flip availability (in stock <-> out of stock).
     */
    private const ORDER_FLOW_MOVEMENTS = ['reserve', 'release', self::BACKORDER, self::PREORDER, 'reserve_legacy_variant', 'shipment'];

    /**
     * The warehouse_stock index every locking read of a SKU's stock rows goes through on MySQL (lockSkus()): the sku
     * index, whose entries a stock change never moves. Not idx_wstock_store_sku: it holds qty and reserved, so each
     * reservation or shipment re-inserted its entry into a gap another transaction's next-key lock held (1213).
     */
    public const STOCK_LOCK_INDEX = 'idx_wstock_sku';

    public static function movement(
        ?int $warehouseId,
        string $sku,
        string $type,
        int $quantityDelta,
        int $reservedDelta,
        int $onHandAfter,
        int $reservedAfter,
        ?string $referenceType = null,
        string|int|null $referenceId = null,
        ?string $idempotencyKey = null,
        array $metadata = []
    ): bool {
        $stmt = Db::get()->prepare("INSERT INTO stock_movements
            (store_id, warehouse_id, sku, movement_type, quantity_delta, reserved_delta,
             on_hand_after, reserved_after, reference_type, reference_id, idempotency_key, metadata)
            VALUES (:store, :warehouse, :sku, :type, :quantity, :reserved, :on_hand, :reserved_after,
                    :reference_type, :reference_id, :idempotency, :metadata)");
        $stmt->execute([
            ':store' => StoreContext::current()->id(),
            ':warehouse' => $warehouseId,
            ':sku' => $sku,
            ':type' => $type,
            ':quantity' => $quantityDelta,
            ':reserved' => $reservedDelta,
            ':on_hand' => $onHandAfter,
            ':reserved_after' => $reservedAfter,
            ':reference_type' => $referenceType,
            ':reference_id' => $referenceId === null ? null : (string)$referenceId,
            ':idempotency' => $idempotencyKey,
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        // Every ledger movement re-checks the SKU's alert level asynchronously (worker job). Cached product pages
        // and listings show availability: any other movement (admin, import, feed/ERP, receipt, return) makes them
        // stale, an order-flow one only when it empties or refills its stock row (Warehouse::syncProductStock()
        // checks the SKU's totals too).
        StockAlerts::touch($sku);
        $availableAfter = $onHandAfter - $reservedAfter;
        $availableBefore = $availableAfter - $quantityDelta + $reservedDelta;
        // R18: the public feeds and sitemaps show availability only, and a recount to the same number (every feed/ERP
        // sync books one per SKU) changes nothing at all.
        $flipped = ($availableBefore > 0) !== ($availableAfter > 0);
        if ($flipped) Cache::catalogChanged();
        elseif (!in_array($type, self::ORDER_FLOW_MOVEMENTS, true) && ($quantityDelta !== 0 || $reservedDelta !== 0)) Cache::catalogChanged(null, false);
        if ($availableBefore <= 0 && $availableAfter > 0) BackInStock::touch($sku); // R10 UX8: shoppers waiting for it
        return $stmt->rowCount() === 1;
    }

    /**
     * A digital line reserves nothing, but still carries the product's required personalization; a bundle cannot be a
     * download (its components are physical stock, which a digital line would never reserve).
     */
    public static function assertDigitalLine(array $item): void {
        $productId = (int)$item['product_id'];
        self::validatePersonalization($productId, (array)($item['attrs'] ?? []));
        if (self::bundleComponents($productId)) throw new InvalidArgumentException('A bundle cannot be sold as a digital line');
    }

    /** Reserve a sellable line and return a frozen allocation snapshot. */
    /**
     * R50 (low): MySQL locks the stock rows of every SKU a cart reserves (bundle components included) up front, in SKU
     * order. Reserved line by line in cart order, two carts holding the same items in reverse order deadlocked (503).
     */
    public static function lockCartSkus(array $cartItems): void {
        if (!Db::isMysql()) return;
        $skus = [];
        foreach ($cartItems as $item) {
            if (VariantAvailability::isDigitalItem($item)) continue;
            $components = self::bundleComponents((int)($item['product_id'] ?? 0));
            foreach ($components ?: [['sku' => (string)($item['sku'] ?? '')]] as $component) $skus[(string)$component['sku']] = true;
        }
        self::lockSkus(array_keys($skus));
    }

    /**
     * R51: a cancellation or return locks the stock rows of its lines the way checkout does (lockCartSkus()), up front
     * in SKU order. Released line by line in order-line order, a cancellation running against a checkout of the same
     * items in another order deadlocked on MySQL, and the checkout answered 500.
     */
    public static function lockOrderSkus(array $orderItems): void {
        if (!Db::isMysql()) return;
        $skus = [];
        foreach ($orderItems as $item) {
            if (self::isDigitalLine($item)) continue;
            foreach (self::reservationLines($item) as $line) $skus[(string)$line['sku']] = true;
        }
        self::lockSkus(array_keys($skus));
    }

    /**
     * R60 (review round 25, low): an admin edit of an order's lines (Orders::replaceItems()) locks the SKUs of the lines
     * it releases and of the lines it reserves in one pass, in SKU order like checkout. Was: the old lines were released
     * one by one and the new ones locked after, so an edit holding X and waiting for A deadlocked with a checkout holding
     * A and waiting for X (19 of 236 checkouts failed after three tries).
     */
    public static function lockEditSkus(array $orderItems, array $cartItems): void {
        if (!Db::isMysql()) return;
        $skus = [];
        foreach ($orderItems as $item) {
            if (self::isDigitalLine($item)) continue;
            foreach (self::reservationLines($item) as $line) $skus[(string)$line['sku']] = true;
        }
        foreach ($cartItems as $item) {
            if (VariantAvailability::isDigitalItem($item)) continue;
            $components = self::bundleComponents((int)($item['product_id'] ?? 0));
            foreach ($components ?: [['sku' => (string)($item['sku'] ?? '')]] as $component) $skus[(string)$component['sku']] = true;
        }
        self::lockSkus(array_keys($skus));
    }

    /**
     * R63 (review round 28, finding 13): a feed sync (Warehouse::bulkSetStock()) locks its SKUs the way checkout does,
     * through the same index and in the same order. Was: through the (warehouse_id, sku) key in feed order, so a checkout
     * holding the sku index entry waited for the row the feed held, and the feed's stock sum waited for that index entry.
     * R65 (review round 25, M2): $owners (skuOwners(), read before the transaction) skips the plain read of the SKUs'
     * products and variants, which on MySQL would fix the transaction's snapshot before their rows are locked.
     * @param list<string> $skus
     * @param array{0:list<int>,1:list<int>}|null $owners
     */
    public static function lockStockSkus(array $skus, ?array $owners = null): void {
        if (!Db::isMysql()) return;
        self::lockSkus(array_values(array_unique(array_map('strval', $skus))), $owners);
    }

    /**
     * The ids of the products and variants of these SKUs in the active catalog (a variant's product included).
     * @param list<string> $skus
     * @return array{0:list<int>,1:list<int>} product ids, variant ids
     */
    public static function skuOwners(array $skus): array {
        $skus = array_values(array_unique(array_map('strval', $skus)));
        if ($skus === []) return [[], []];
        $catalog = StoreContext::current()->catalogId();
        $in = implode(', ', array_map(static fn(int $i): string => ":s{$i}", array_keys($skus)));
        $variantIn = implode(', ', array_map(static fn(int $i): string => ":v{$i}", array_keys($skus)));
        $params = [':catalog' => $catalog, ':catalog2' => $catalog];
        foreach ($skus as $i => $sku) $params[":s{$i}"] = $params[":v{$i}"] = $sku;
        $find = Db::get()->prepare("SELECT 'p' AS kind, id, id AS product_id FROM products WHERE store_id = :catalog AND sku IN ({$in})
            UNION ALL SELECT 'v', v.id, v.product_id FROM variants v JOIN products p ON p.id = v.product_id
            WHERE p.store_id = :catalog2 AND v.sku IN ({$variantIn})");
        $find->execute($params);
        $products = [];
        $variants = [];
        foreach ($find->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $products[(int)$row['product_id']] = (int)$row['product_id'];
            if ($row['kind'] === 'v') $variants[(int)$row['id']] = (int)$row['id'];
        }
        return [array_values($products), array_values($variants)];
    }

    /**
     * R59 (review round 24): after the stock rows, the product and variant rows of these SKUs are locked too, each table
     * in id order. Warehouse::syncProductStock() writes products.stock_updated_at and variants.stock line by line in cart
     * order, so two carts holding variants of the same products in reverse order (A-red, B-red / B-blue, A-blue) share
     * no stock row but deadlocked on the product rows (1213, the checkout answered 503).
     * @param list<string> $skus
     * @param array{0:list<int>,1:list<int>}|null $owners
     */
    private static function lockSkus(array $skus, ?array $owners = null): void {
        if ($skus === []) return;
        sort($skus, SORT_STRING);
        $db = Db::get();
        $catalog = StoreContext::current()->catalogId();
        // R65 (review round 25, M2): through one named index (STOCK_LOCK_INDEX), the one Warehouse::reserve() and
        // totalAvailable() lock through as well. Was: whichever index the optimizer picked (sku, or store_id+sku), so two
        // transactions could hold the entries of different indexes of the same rows and wait for each other.
        $stmt = $db->prepare('SELECT id FROM warehouse_stock' . Db::forceIndex('warehouse_stock', self::STOCK_LOCK_INDEX, $db)
            . ' WHERE store_id = :store AND sku = :sku ORDER BY warehouse_id FOR UPDATE');
        foreach ($skus as $sku) {
            $stmt->execute([':store' => $catalog, ':sku' => $sku]);
            $stmt->fetchAll();
        }
        [$products, $variants] = $owners ?? self::skuOwners($skus);
        sort($products);
        sort($variants);
        $lockProduct = $db->prepare('SELECT id FROM products WHERE id = :id FOR UPDATE');
        foreach ($products as $id) {
            $lockProduct->execute([':id' => $id]);
            $lockProduct->fetchAll();
        }
        $lockVariant = $db->prepare('SELECT id FROM variants WHERE id = :id FOR UPDATE');
        foreach ($variants as $id) {
            $lockVariant->execute([':id' => $id]);
            $lockVariant->fetchAll();
        }
    }

    public static function reserveLine(array $item, int $quantity): array {
        $productId = (int)$item['product_id'];
        $variantId = !empty($item['variant_id']) ? (int)$item['variant_id'] : null;
        self::validatePersonalization($productId, (array)($item['attrs'] ?? []));

        $components = self::bundleComponents($productId);
        if ($components) {
            // Its download would never be delivered (downloads follow the bundle's SKU) while its "stock" got shipped.
            if (VariantAvailability::hasDigitalComponent($productId)) throw new InvalidArgumentException('A bundle with a digital component cannot be sold');
            $snapshots = [];
            $reserved = $quantity;
            $backordered = 0;
            $preorderAt = null;
            foreach ($components as $component) {
                $required = $quantity * (int)$component['quantity'];
                $snapshot = self::reserveSku(
                    (int)$component['component_product_id'],
                    (int)$component['component_variant_id'] > 0 ? (int)$component['component_variant_id'] : null,
                    (string)$component['sku'],
                    $required
                );
                $snapshot['quantity_per_bundle'] = (int)$component['quantity'];
                // R53: a component's own catalog price weighs its share of the set's price (Fulfillment::shippedShare()).
                $snapshot['unit_price'] = max(0, (int)$component['unit_price']);
                $snapshots[] = $snapshot;
                if ($snapshot['backordered_qty'] > 0) {
                    $backordered = max($backordered, (int)ceil($snapshot['backordered_qty'] / max(1, (int)$component['quantity'])));
                }
                $preorderAt = self::laterDate($preorderAt, $snapshot['preorder_at']);
            }
            $reserved = max(0, $quantity - $backordered);
            return [
                'allocations' => [],
                'bundle_components' => $snapshots,
                'reserved_qty' => $reserved,
                'backordered_qty' => $backordered,
                'preorder_at' => $preorderAt,
            ];
        }

        $snapshot = self::reserveSku($productId, $variantId, (string)$item['sku'], $quantity);
        return [
            'allocations' => $snapshot['allocations'],
            'bundle_components' => [],
            'reserved_qty' => $snapshot['reserved_qty'],
            'backordered_qty' => $snapshot['backordered_qty'],
            'preorder_at' => $snapshot['preorder_at'],
        ];
    }

    /**
     * Whether an order line is digital content, as frozen on the line when the order was placed (order_items.digital):
     * an admin switching the product type or the variant's digital flag later changes neither its stock nor its
     * shipping. Lines from before the column (NULL) fall back to the catalog.
     */
    public static function isDigitalLine(array $orderItem): bool {
        if (isset($orderItem['digital'])) return (int)$orderItem['digital'] === 1;
        return VariantAvailability::isDigitalItem($orderItem);
    }

    /** Frozen component/allocation lines encoded on an order item; none for digital content (nothing reserved or shipped). */
    public static function reservationLines(array $orderItem): array {
        if (self::isDigitalLine($orderItem)) return [];
        $attrs = json_decode((string)($orderItem['attrs'] ?? '{}'), true) ?: [];
        if (!empty($attrs['_bundle_components'])) return $attrs['_bundle_components'];
        $allocations = $attrs['_inventory_allocations'] ?? $attrs['_warehouse_allocations'] ?? [];
        if (!$allocations && !empty($orderItem['variant_id'])) {
            // Pre-ledger orders decremented variant stock at checkout without an allocation snapshot.
            $allocations[] = [
                'warehouse_id' => null, 'warehouse_code' => null,
                'qty' => (int)$orderItem['quantity'], 'status' => 'legacy_variant',
            ];
        }
        return [[
            'product_id' => (int)$orderItem['product_id'],
            'variant_id' => $orderItem['variant_id'] === null ? null : (int)$orderItem['variant_id'],
            'sku' => (string)$orderItem['sku'],
            'allocations' => $allocations,
            'reserved_qty' => (int)($orderItem['reserved_qty'] ?? $orderItem['quantity']),
            'backordered_qty' => (int)($orderItem['backordered_qty'] ?? 0),
            'preorder_at' => $orderItem['preorder_at'] ?? null,
        ]];
    }

    public static function releaseOrderItem(array $orderItem, string|int $referenceId): void {
        $hasAllocationSnapshot = false;
        $shippedLeft = [];
        foreach (self::reservationLines($orderItem) as $line) {
            foreach ($line['allocations'] ?? [] as $allocation) {
                $hasAllocationSnapshot = true;
                $status = (string)($allocation['status'] ?? 'reserved');
                $warehouseId = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                $remaining = (int)$allocation['qty'] - self::takeShipped($shippedLeft, (int)$orderItem['id'], (string)$line['sku'], $warehouseId, (int)$allocation['qty']);
                if ($remaining <= 0) continue;
                $allocation['qty'] = $remaining;
                if ($status === 'reserved' && $warehouseId !== null) {
                    Warehouse::release((string)$line['sku'], [$allocation], 'order', $referenceId);
                } elseif ($status === 'legacy_variant') {
                    self::restoreLegacyVariant($line, $remaining, 'release', $referenceId);
                }
            }
        }
        if (!$hasAllocationSnapshot && empty($orderItem['variant_id'])) {
            Products::incrementStock((int)$orderItem['product_id'], (int)$orderItem['quantity']);
        }
    }

    /**
     * Whole-order return. Units already received through RMA were dispositioned there (restocked
     * once, or discarded) and are skipped in the allocation order returnOrderItemQuantity() uses.
     */
    public static function returnOrderItem(array $orderItem, string|int $referenceId): void {
        $hasShipmentHistory = self::hasShipmentHistory((int)$orderItem['id']);
        $rmaReceived = self::rmaReceivedQuantity((int)$orderItem['id']);
        $hasAllocationSnapshot = false;
        $shippedLeft = [];
        foreach (self::reservationLines($orderItem) as $line) {
            $skip = $rmaReceived * max(1, (int)($line['quantity_per_bundle'] ?? 1));
            foreach ($line['allocations'] ?? [] as $allocation) {
                $hasAllocationSnapshot = true;
                $status = (string)($allocation['status'] ?? 'reserved');
                $warehouseId = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                $quantity = $hasShipmentHistory
                    ? self::takeShipped($shippedLeft, (int)$orderItem['id'], (string)$line['sku'], $warehouseId, (int)$allocation['qty'])
                    : (int)$allocation['qty'];
                if ($skip >= $quantity) { $skip -= $quantity; continue; }
                $quantity -= $skip;
                $skip = 0;
                if ($quantity <= 0) continue;
                $allocation['qty'] = $quantity;
                if ($status === 'reserved' && $warehouseId !== null) {
                    Warehouse::restock((string)$line['sku'], [$allocation], 'order', $referenceId);
                } elseif ($status === 'legacy_variant') {
                    self::restoreLegacyVariant($line, $quantity, 'return', $referenceId);
                }
            }
        }
        $unreturned = (int)$orderItem['quantity'] - $rmaReceived;
        if (!$hasAllocationSnapshot && empty($orderItem['variant_id']) && $unreturned > 0) {
            Products::incrementStock((int)$orderItem['product_id'], $unreturned);
        }
    }

    /** Units of an order line already received through RMA (restocked, discarded or repaired). */
    public static function rmaReceivedQuantity(int $orderItemId): int {
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(rc.quantity), 0) FROM return_receipts rc
            JOIN rma_items ri ON ri.id = rc.rma_item_id
            WHERE ri.order_item_id = :order_item AND rc.store_id = :store");
        $stmt->execute([':order_item' => $orderItemId, ':store' => StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /** Restock only the accepted quantity of an order line, preserving allocation order. */
    public static function returnOrderItemQuantity(
        array $orderItem,
        int $quantity,
        string|int $referenceId,
        int $alreadyRestocked = 0
    ): void {
        if ($quantity <= 0) throw new InvalidArgumentException('Return quantity must be positive');
        $hasShipmentHistory = self::hasShipmentHistory((int)$orderItem['id']);
        $lines = self::reservationLines($orderItem);
        $hasAllocationSnapshot = false;
        foreach ($lines as $line) {
            $multiplier = max(1, (int)($line['quantity_per_bundle'] ?? 1));
            $remaining = $quantity * $multiplier;
            $skip = $alreadyRestocked * $multiplier;
            if ($hasShipmentHistory && count($lines) > 1) {
                // R51: a set split between warehouses whose rest was cancelled came back with only its shipped parts;
                // the part that never left was released on cancellation (was: "exceeds shipped allocation", no restock).
                $shippedOfLine = 0;
                $probe = [];
                foreach ($line['allocations'] ?? [] as $allocation) {
                    $shippedOfLine += self::takeShipped($probe, (int)$orderItem['id'], (string)$line['sku'],
                        empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'], (int)$allocation['qty']);
                }
                $remaining = min($remaining, max(0, $shippedOfLine - $skip));
                if ($remaining === 0) continue;
            }
            $shippedLeft = [];
            foreach ($line['allocations'] ?? [] as $allocation) {
                $hasAllocationSnapshot = true;
                $status = (string)($allocation['status'] ?? 'reserved');
                $warehouseId = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                $available = $hasShipmentHistory
                    ? self::takeShipped($shippedLeft, (int)$orderItem['id'], (string)$line['sku'], $warehouseId, (int)$allocation['qty'])
                    : (int)$allocation['qty'];
                if ($skip >= $available) { $skip -= $available; continue; }
                $available -= $skip;
                $skip = 0;
                $take = min($remaining, $available);
                if ($take <= 0) continue;
                $allocation['qty'] = $take;
                if ($status === 'reserved' && $warehouseId !== null) {
                    Warehouse::restock((string)$line['sku'], [$allocation], 'rma', $referenceId);
                } elseif ($status === 'legacy_variant') {
                    self::restoreLegacyVariant($line, $take, 'return', $referenceId);
                }
                $remaining -= $take;
                if ($remaining === 0) break;
            }
            if ($remaining > 0 && !$hasAllocationSnapshot && empty($orderItem['variant_id'])) {
                Products::incrementStock((int)$orderItem['product_id'], $quantity);
                $remaining = 0;
            }
            if ($remaining !== 0) throw new RuntimeException('Return quantity exceeds shipped allocation');
            Warehouse::syncProductStock([(string)$line['sku']]);
        }
        BackorderAllocation::allocate(array_column($lines, 'sku'));
    }

    /**
     * Take back off stock units the order-level return already restocked but an RMA receipt then discarded (or kept
     * for repair): they are not sellable. Taken from the warehouses the line shipped from, never below what other
     * orders have reserved; what cannot be written off is reported for a manual count.
     */
    public static function writeOffReturnedQuantity(array $orderItem, int $quantity, string|int $referenceId): void {
        if ($quantity <= 0) throw new InvalidArgumentException('Write-off quantity must be positive');
        $short = 0;
        foreach (self::reservationLines($orderItem) as $line) {
            $sku = (string)$line['sku'];
            $remaining = $quantity * max(1, (int)($line['quantity_per_bundle'] ?? 1));
            foreach ($line['allocations'] ?? [] as $allocation) {
                if ($remaining === 0) break;
                $status = (string)($allocation['status'] ?? 'reserved');
                $warehouseId = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                if ($status === 'reserved' && $warehouseId !== null) {
                    $available = 0;
                    foreach (Warehouse::stockBySku($sku) as $row) {
                        if ((int)$row['id'] === $warehouseId) $available = max(0, (int)$row['qty'] - (int)$row['reserved']);
                    }
                    $take = min($remaining, (int)$allocation['qty'], $available);
                    if ($take > 0) Warehouse::adjustStock($warehouseId, $sku, -$take, 'rma_write_off', 'rma', $referenceId);
                    $remaining -= $take;
                } elseif ($status === 'legacy_variant' && !empty($line['variant_id'])) {
                    $take = min($remaining, (int)$allocation['qty']);
                    $update = Db::get()->prepare('UPDATE variants SET stock = stock - :quantity WHERE id = :id AND stock >= :quantity2');
                    foreach ([':quantity', ':quantity2'] as $parameter) $update->bindValue($parameter, $take, PDO::PARAM_INT);
                    $update->bindValue(':id', (int)$line['variant_id'], PDO::PARAM_INT);
                    $update->execute();
                    if ($update->rowCount() === 1) {
                        $stock = Db::get()->prepare('SELECT stock FROM variants WHERE id = :id');
                        $stock->execute([':id' => (int)$line['variant_id']]);
                        self::movement(null, $sku, 'rma_write_off', -$take, 0, (int)$stock->fetchColumn(), 0, 'rma', $referenceId, null, ['variant_id' => (int)$line['variant_id']]);
                        $remaining -= $take;
                    }
                }
            }
            $short += $remaining;
        }
        if ($short > 0) {
            IncidentMonitor::report('inventory.rma_write_off_short', 'inventory', 'warning', ['order_item_id' => (int)$orderItem['id'], 'units' => $short]);
        }
    }

    /**
     * Supplier PO creation enforces configured minimum and pack size. Supplier and warehouse must be the active store's
     * (receipts book stock into that warehouse) and every SKU a product or variant of its catalog.
     */
    public static function createPurchaseOrder(
        int $supplierId,
        int $warehouseId,
        string $number,
        array $items,
        string $currency = 'eur',
        ?string $expectedAt = null
    ): int {
        if (!$items) throw new InvalidArgumentException('Purchase order requires items');
        $db = Db::get();
        $store = StoreContext::current();
        $supplier = $db->prepare('SELECT active FROM suppliers WHERE id = :id AND store_id = :store');
        $supplier->execute([':id' => $supplierId, ':store' => $store->id()]);
        $active = $supplier->fetchColumn();
        if ($active === false) throw new InvalidArgumentException("Supplier {$supplierId} does not belong to store {$store->id()}");
        if (!(int)$active) throw new InvalidArgumentException("Supplier {$supplierId} is inactive");
        if (Warehouse::byId($warehouseId) === null) throw new InvalidArgumentException("Warehouse {$warehouseId} does not belong to store {$store->id()}");
        $catalogSku = $db->prepare('SELECT 1 FROM products WHERE sku = :sku AND store_id = :catalog
            UNION SELECT 1 FROM variants v JOIN products p ON p.id = v.product_id WHERE v.sku = :variant_sku AND p.store_id = :variant_catalog');
        $seen = [];
        foreach ($items as $item) {
            $sku = trim((string)($item['sku'] ?? ''));
            if (isset($seen[$sku])) throw new InvalidArgumentException("SKU {$sku} is listed twice");
            $seen[$sku] = true;
            $catalogSku->execute([':sku' => $sku, ':catalog' => $store->catalogId(), ':variant_sku' => $sku, ':variant_catalog' => $store->catalogId()]);
            if ($catalogSku->fetchColumn() === false) throw new InvalidArgumentException("SKU {$sku} is not in the catalog of store {$store->id()}");
            $catalogSku->closeCursor();
            if (isset($item['unit_cost']) && (int)$item['unit_cost'] < 0) throw new InvalidArgumentException("SKU {$sku} has a negative unit cost");
        }
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO purchase_orders
                (store_id, supplier_id, warehouse_id, number, status, currency, expected_at)
                VALUES (:store, :supplier, :warehouse, :number, 'ordered', :currency, :expected)");
            $stmt->execute([
                ':store' => StoreContext::current()->id(), ':supplier' => $supplierId,
                ':warehouse' => $warehouseId, ':number' => $number,
                ':currency' => strtolower($currency), ':expected' => $expectedAt,
            ]);
            $purchaseOrderId = (int)$db->lastInsertId();
            $rules = $db->prepare('SELECT min_order_qty, pack_size, cost_price FROM supplier_products WHERE supplier_id = :supplier AND sku = :sku');
            $insert = $db->prepare('INSERT INTO purchase_order_items (purchase_order_id, sku, quantity, unit_cost) VALUES (:po, :sku, :quantity, :cost)');
            foreach ($items as $item) {
                $sku = trim((string)($item['sku'] ?? ''));
                $quantity = (int)($item['quantity'] ?? 0);
                $rules->execute([':supplier' => $supplierId, ':sku' => $sku]);
                $rule = $rules->fetch(PDO::FETCH_ASSOC);
                if (!$rule) throw new InvalidArgumentException("Supplier does not supply SKU {$sku}");
                $minimum = max(1, (int)$rule['min_order_qty']);
                $pack = max(1, (int)$rule['pack_size']);
                if ($quantity < $minimum || $quantity % $pack !== 0) {
                    throw new InvalidArgumentException("SKU {$sku} violates supplier minimum or pack size");
                }
                $insert->execute([
                    ':po' => $purchaseOrderId, ':sku' => $sku, ':quantity' => $quantity,
                    ':cost' => isset($item['unit_cost']) ? (int)$item['unit_cost'] : (int)$rule['cost_price'],
                ]);
            }
            if ($own) $db->commit();
            return $purchaseOrderId;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** Idempotent partial receipt updates the PO and physical ledger together. */
    public static function receivePurchaseOrder(int $purchaseOrderId, string $sku, int $quantity, string $idempotencyKey): bool {
        if ($quantity <= 0 || trim($idempotencyKey) === '') throw new InvalidArgumentException('Receipt quantity and idempotency key are required');
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT po.warehouse_id, poi.id, poi.quantity, poi.received_qty
                FROM purchase_orders po JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
                WHERE po.id = :po AND poi.sku = :sku AND po.store_id = :store");
            $stmt->execute([':po' => $purchaseOrderId, ':sku' => $sku, ':store' => StoreContext::current()->id()]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$item) throw new RuntimeException('Purchase order item not found');
            if ((int)$item['received_qty'] + $quantity > (int)$item['quantity']) throw new RuntimeException('Receipt exceeds ordered quantity');

            $claim = $db->prepare(Db::insertIgnore() . " INTO inventory_receipts
                (store_id, purchase_order_id, purchase_order_item_id, warehouse_id, sku, quantity, idempotency_key)
                VALUES (:store, :po, :item, :warehouse, :sku, :quantity, :key)");
            $claim->execute([
                ':store' => StoreContext::current()->id(), ':po' => $purchaseOrderId,
                ':item' => (int)$item['id'], ':warehouse' => (int)$item['warehouse_id'],
                ':sku' => $sku, ':quantity' => $quantity, ':key' => $idempotencyKey,
            ]);
            if ($claim->rowCount() === 0) {
                if ($own) $db->rollBack();
                return false;
            }
            // Re-check against the row itself: two concurrent receipts both pass the read above on MySQL.
            $book = $db->prepare('UPDATE purchase_order_items SET received_qty = received_qty + :quantity
                WHERE id = :id AND received_qty + :quantity2 <= quantity');
            $book->execute([':quantity' => $quantity, ':quantity2' => $quantity, ':id' => (int)$item['id']]);
            if ($book->rowCount() !== 1) throw new RuntimeException('Receipt exceeds ordered quantity');
            Warehouse::adjustStock((int)$item['warehouse_id'], $sku, $quantity, 'receipt', 'purchase_order', $purchaseOrderId, 'receipt:' . $idempotencyKey);
            $remaining = (int)$db->query("SELECT COUNT(*) FROM purchase_order_items WHERE purchase_order_id = {$purchaseOrderId} AND received_qty < quantity")->fetchColumn();
            $status = $remaining === 0 ? 'received' : 'partially_received';
            $db->prepare('UPDATE purchase_orders SET status = :status, updated_at = ' . Db::now() . ' WHERE id = :id')
                ->execute([':status' => $status, ':id' => $purchaseOrderId]);
            if ($own) $db->commit();
            return true;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private static function reserveSku(int $productId, ?int $variantId, string $sku, int $quantity): array {
        $db = Db::get();
        $stmt = $db->prepare('SELECT inventory_policy, preorder_at FROM products WHERE id = :id AND store_id = :store');
        $stmt->execute([':id' => $productId, ':store' => StoreContext::current()->catalogId()]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) throw new RuntimeException("Product {$productId} not found");
        $policy = (string)$product['inventory_policy'];
        $preorderAt = $product['preorder_at'] ?: null;
        if ($variantId !== null) {
            $stmt = $db->prepare('SELECT inventory_policy, preorder_at, stock FROM variants WHERE id = :id AND product_id = :product');
            $stmt->execute([':id' => $variantId, ':product' => $productId]);
            $variant = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$variant) throw new RuntimeException("Variant {$variantId} not found");
            if (($variant['inventory_policy'] ?? 'inherit') !== 'inherit') $policy = (string)$variant['inventory_policy'];
            if (!empty($variant['preorder_at'])) $preorderAt = $variant['preorder_at'];
        }
        if (!in_array($policy, [self::DENY, self::BACKORDER, self::PREORDER], true)) throw new RuntimeException('Invalid inventory policy');

        $countStmt = $db->prepare('SELECT COUNT(*) FROM warehouse_stock WHERE sku = :sku AND store_id = :store');
        $countStmt->execute([':sku' => $sku, ':store' => StoreContext::current()->catalogId()]);
        if ((int)$countStmt->fetchColumn() > 0 || $variantId === null) {
            $allocations = Warehouse::reserve($sku, $quantity, $policy);
            $reserved = 0;
            $backordered = 0;
            foreach ($allocations as $allocation) {
                if (($allocation['status'] ?? 'reserved') === 'reserved') $reserved += (int)$allocation['qty'];
                else $backordered += (int)$allocation['qty'];
            }
            Warehouse::syncProductStock([$sku]);
            return [
                'product_id' => $productId, 'variant_id' => $variantId, 'sku' => $sku,
                'allocations' => $allocations,
                'reserved_qty' => $reserved, 'backordered_qty' => $backordered,
                'preorder_at' => $policy === self::PREORDER ? $preorderAt : null,
            ];
        }

        // R65 (review round 25, M3): a locking read, so the stock is today's (lockSkus() holds the row), not the snapshot.
        $stockStmt = $db->prepare('SELECT stock FROM variants WHERE id = :id' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $stockStmt->execute([':id' => $variantId]);
        $available = max(0, (int)$stockStmt->fetchColumn());
        if ($available < $quantity && $policy === self::DENY) throw new RuntimeException("Nedostatok na sklade pre SKU: {$sku}");
        $reserved = min($available, $quantity);
        if ($reserved > 0) {
            $update = $db->prepare('UPDATE variants SET stock = stock - :quantity WHERE id = :id AND stock >= :quantity2');
            foreach ([':quantity', ':quantity2'] as $parameter) $update->bindValue($parameter, $reserved, PDO::PARAM_INT);
            $update->bindValue(':id', $variantId, PDO::PARAM_INT);
            $update->execute();
            if ($update->rowCount() !== 1) throw new RuntimeException("Concurrent stock change for SKU: {$sku}");
            self::movement(null, $sku, 'reserve_legacy_variant', -$reserved, 0, $available - $reserved, 0, 'checkout', null, null, ['variant_id' => $variantId]);
        }
        $allocations = $reserved > 0 ? [['warehouse_id' => null, 'warehouse_code' => null, 'qty' => $reserved, 'status' => 'legacy_variant']] : [];
        $backordered = $quantity - $reserved;
        if ($backordered > 0) $allocations[] = ['warehouse_id' => null, 'warehouse_code' => null, 'qty' => $backordered, 'status' => $policy];
        return [
            'product_id' => $productId, 'variant_id' => $variantId, 'sku' => $sku,
            'allocations' => $allocations, 'reserved_qty' => $reserved,
            'backordered_qty' => $backordered, 'preorder_at' => $policy === self::PREORDER ? $preorderAt : null,
        ];
    }

    private static function bundleComponents(int $productId): array {
        $stmt = Db::get()->prepare("SELECT bc.component_product_id, bc.component_variant_id, bc.quantity,
                COALESCE(v.sku, p.sku) AS sku, COALESCE(v.price_absolute, p.price + COALESCE(v.price_delta, 0)) AS unit_price
            FROM bundle_components bc
            JOIN products p ON p.id = bc.component_product_id AND p.store_id = :store
            LEFT JOIN variants v ON v.id = bc.component_variant_id AND v.product_id = p.id
            WHERE bc.bundle_product_id = :bundle ORDER BY bc.sort_order, bc.component_product_id");
        $stmt->execute([':store' => StoreContext::current()->catalogId(), ':bundle' => $productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function validatePersonalization(int $productId, array $attrs): void {
        $stmt = Db::get()->prepare('SELECT personalization_schema FROM products WHERE id = :id AND store_id = :store');
        $stmt->execute([':id' => $productId, ':store' => StoreContext::current()->catalogId()]);
        $schema = json_decode((string)$stmt->fetchColumn(), true) ?: [];
        $values = is_array($attrs['personalization'] ?? null) ? $attrs['personalization'] : [];
        foreach ((array)($schema['required'] ?? []) as $required) {
            if (!array_key_exists((string)$required, $values) || trim((string)$values[$required]) === '') {
                throw new InvalidArgumentException("Missing personalization field: {$required}");
            }
        }
    }

    private static function restoreLegacyVariant(array $line, int $quantity, string $type, string|int $referenceId): void {
        $variantId = (int)($line['variant_id'] ?? 0);
        if ($variantId <= 0 || $quantity <= 0) return;
        $db = Db::get();
        $db->prepare('UPDATE variants SET stock = stock + :quantity WHERE id = :id')
            ->execute([':quantity' => $quantity, ':id' => $variantId]);
        $stmt = $db->prepare('SELECT stock FROM variants WHERE id = :id');
        $stmt->execute([':id' => $variantId]);
        self::movement(null, (string)$line['sku'], $type, $quantity, 0, (int)$stmt->fetchColumn(), 0, 'order', $referenceId, null, ['variant_id' => $variantId]);
    }

    /**
     * R51: the shipped units of a warehouse are shared by the line's allocations in that warehouse, in allocation order.
     * Each allocation subtracted all of them: two reservations in one warehouse (one allocated after a restock) with one
     * unit shipped released neither, and a unit stayed reserved for good; a return counted the shipped unit twice.
     * @param array<string, int> $left shipped units not yet taken, per SKU and warehouse (filled on first use)
     */
    private static function takeShipped(array &$left, int $orderItemId, string $sku, ?int $warehouseId, int $quantity): int {
        $key = $sku . "\0" . ($warehouseId ?? '');
        $left[$key] ??= self::shippedQuantity($orderItemId, $sku, $warehouseId);
        $take = max(0, min($quantity, $left[$key]));
        $left[$key] -= $take;
        return $take;
    }

    private static function shippedQuantity(int $orderItemId, string $sku, ?int $warehouseId): int {
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(si.quantity), 0)
            FROM shipment_items si JOIN shipments s ON s.id = si.shipment_id
            WHERE si.order_item_id = :item AND si.sku = :sku AND si.status = 'shipped'
              AND ((s.warehouse_id = :warehouse) OR (s.warehouse_id IS NULL AND :warehouse2 IS NULL))");
        $stmt->execute([
            ':item' => $orderItemId, ':sku' => $sku,
            ':warehouse' => $warehouseId, ':warehouse2' => $warehouseId,
        ]);
        return (int)$stmt->fetchColumn();
    }

    private static function hasShipmentHistory(int $orderItemId): bool {
        $stmt = Db::get()->prepare('SELECT COUNT(*) FROM shipment_items WHERE order_item_id = :item');
        $stmt->execute([':item' => $orderItemId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private static function laterDate(?string $left, ?string $right): ?string {
        if ($left === null) return $right;
        if ($right === null) return $left;
        return strtotime($left) >= strtotime($right) ? $left : $right;
    }
}

<?php
/**
 * Backorder and preorder lines of open orders get stock once it arrives: a checkout shortfall is frozen on the order
 * line as an allocation without a warehouse (status backorder/preorder), which no shipment can take. Whenever available
 * stock of a SKU grows (receipt, adjustment, feed, return, released reservation) the waiting lines are reserved from
 * it, oldest order first, and become shippable.
 */
class BackorderAllocation {
    private const WAITING = [Inventory::BACKORDER, Inventory::PREORDER];

    /** R72: the join that reads the waiting lines (idx_oi_backordered) before their orders, on either database. */
    private static function waitingLineJoin(): string {
        return Db::isMysql() ? 'STRAIGHT_JOIN' : 'CROSS JOIN';
    }

    /** Reserve available stock of these SKUs for waiting order lines of the active store. Returns the units allocated. */
    public static function allocate(array $skus): int {
        $skus = array_values(array_unique(array_filter(array_map('strval', $skus), static fn(string $sku): bool => $sku !== '')));
        if (!$skus) return 0;
        $db = Db::get();
        $rows = self::waitingLines($skus);
        if (!$rows) return 0;

        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $allocated = 0;
            $touched = [];
            $dry = [];
            foreach ($rows as $row) {
                $lineSkus = array_values(array_intersect(self::lineSkus($row), $skus));
                if (!$lineSkus) continue;
                // R73: a SKU without stock left reserves nothing more: the lines still waiting for it alone are neither
                // locked nor read (was: 5 units received for 20 000 waiting lines locked and read every one of them).
                foreach ($lineSkus as $sku) if (!isset($dry[$sku]) && Warehouse::totalAvailable($sku) <= 0) $dry[$sku] = true;
                if (!array_diff($lineSkus, array_keys($dry))) {
                    if (count($dry) === count($skus)) break;
                    continue;
                }
                if (!self::lockUnlessHeld((int)$row['order_id'])) continue;
                $item = self::orderItem((int)$row['id']);
                if ($item === null || (int)$item['backordered_qty'] <= 0) continue;
                $units = self::allocateItem($item, $skus);
                if ($units > 0) {
                    $allocated += $units;
                    $touched[(int)$row['order_id']] = true;
                }
            }
            foreach (array_keys($touched) as $orderId) {
                self::syncWaiting($orderId);
                Fulfillment::refreshOrderItemStatuses($orderId);
            }
            if ($allocated > 0) Warehouse::syncProductStock($skus);
            if ($own) $db->commit();
            return $allocated;
        } catch (Throwable $e) {
            if ($own && Db::get()->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * Worker sweep: allocate stock to waiting lines that allocate() skipped because another transaction held their
     * order, or whose stock arrived without passing through allocate(). Returns the units allocated.
     */
    public static function sweep(): int {
        $skus = [];
        $rows = self::waitingLines(null);
        if ($rows && self::tracked()) {
            // R73: a waiting line written around Orders::insertItems() is indexed here, so allocate() finds it from now on.
            $stmt = Db::get()->prepare('SELECT DISTINCT order_item_id FROM order_item_waiting_skus WHERE store_id = :store');
            $stmt->execute([':store' => StoreContext::current()->id()]);
            $known = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            $missing = [];
            foreach ($rows as $row) if (!isset($known[(int)$row['id']])) $missing[(int)$row['order_id']] = true;
            foreach (array_keys($missing) as $orderId) self::syncWaiting($orderId);
        }
        foreach ($rows as $row) {
            foreach (self::lineSkus($row) as $sku) $skus[$sku] = true;
        }
        $skus = array_values(array_filter(array_map('strval', array_keys($skus)), static fn(string $sku): bool => Warehouse::totalAvailable($sku) > 0));
        return $skus ? self::allocate($skus) : 0;
    }

    /** R73: the SKU index of waiting lines (order_item_waiting_skus) is migrated. */
    private static function tracked(): bool {
        return Db::tableExists('order_item_waiting_skus');
    }

    /**
     * Waiting lines of open orders of the active store, oldest order first: of these SKUs (null: all).
     * R73 (review round 31, medium 6): read by store and SKU from order_item_waiting_skus, one row per SKU a line waits for
     * (a bundle line: its waiting components). Was (R72): every waiting line of the store, whatever SKU it waits for —
     * 20 000 open preorders of another SKU made a 199-row CSV import take 11 s on SQLite and 35-49 s on MySQL/MariaDB,
     * holding the stock locks checkout waits for.
     * @return list<array{id: int|string, order_id: int|string, sku: string, attrs: ?string}>
     */
    private static function waitingLines(?array $skus): array {
        $db = Db::get();
        $join = self::waitingLineJoin();
        $open = "oi.backordered_qty > 0 AND o.stock_restored = 0 AND o.status IN ('pending', 'paid', 'processing')";
        if ($skus === null || !self::tracked()) {
            // R72: from the few waiting lines (idx_oi_backordered; CROSS JOIN keeps SQLite on that side, STRAIGHT_JOIN MySQL).
            $stmt = $db->prepare("SELECT oi.id, oi.order_id, oi.sku, oi.attrs FROM order_items oi {$join} orders o ON o.id = oi.order_id
                WHERE o.store_id = :store AND {$open} ORDER BY o.created_at, o.id, oi.id");
            $stmt->execute([':store' => StoreContext::current()->id()]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($skus === null) return $rows;
            $wanted = array_flip($skus);
            return array_values(array_filter($rows, static fn(array $row): bool => (bool)array_intersect_key(array_flip(self::lineSkus($row)), $wanted)));
        }
        $rows = [];
        foreach (array_chunk($skus, 500) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare("SELECT oi.id, oi.order_id, oi.sku, oi.attrs, o.created_at FROM order_item_waiting_skus w
                {$join} order_items oi {$join} orders o
                WHERE w.store_id = ? AND w.sku IN ({$in}) AND oi.id = w.order_item_id AND o.id = oi.order_id AND {$open}");
            $stmt->execute([StoreContext::current()->id(), ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[(int)$row['id']] = $row;
        }
        usort($rows, static fn(array $a, array $b): int => [(string)$a['created_at'], (int)$a['order_id'], (int)$a['id']]
            <=> [(string)$b['created_at'], (int)$b['order_id'], (int)$b['id']]);
        return $rows;
    }

    /**
     * R73: rebuild the order's rows of order_item_waiting_skus from its lines (after checkout, an edit of its items, or an
     * allocation). Inside the caller's transaction.
     */
    public static function syncWaiting(int $orderId): void {
        if (!self::tracked()) return;
        $db = Db::get();
        $db->prepare('DELETE FROM order_item_waiting_skus WHERE order_id = :order')->execute([':order' => $orderId]);
        $stmt = $db->prepare('SELECT oi.id, oi.sku, oi.attrs, o.store_id FROM order_items oi JOIN orders o ON o.id = oi.order_id
            WHERE oi.order_id = :order AND oi.backordered_qty > 0 AND o.stock_restored = 0');
        $stmt->execute([':order' => $orderId]);
        $insert = $db->prepare('INSERT INTO order_item_waiting_skus (order_item_id, sku, order_id, store_id) VALUES (?, ?, ?, ?)');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            foreach (self::waitingSkus($line) as $sku) $insert->execute([(int)$line['id'], $sku, $orderId, (string)$line['store_id']]);
        }
    }

    /**
     * R73 (review round 31, medium 6): the order's stock was released or returned (cancelled, refunded, returned): its lines
     * wait for nothing any more. Was: their backordered_qty stayed, so every stock increase read them again, forever.
     */
    public static function forgetOrder(int $orderId): void {
        Db::get()->prepare('UPDATE order_items SET backordered_qty = 0 WHERE order_id = :order AND backordered_qty > 0')
            ->execute([':order' => $orderId]);
        if (self::tracked()) Db::get()->prepare('DELETE FROM order_item_waiting_skus WHERE order_id = :order')->execute([':order' => $orderId]);
    }

    /**
     * @return list<string> the SKUs a waiting order line waits for: a bundle line its components still waiting (all of
     * them when the snapshot names none), else its own SKU
     */
    public static function waitingSkus(array $item): array {
        $attrs = json_decode((string)($item['attrs'] ?? '{}'), true) ?: [];
        if (empty($attrs['_bundle_components'])) return [(string)$item['sku']];
        $skus = [];
        foreach ($attrs['_bundle_components'] as $line) {
            if ((int)($line['backordered_qty'] ?? 0) > 0 || self::waitingQuantity((array)($line['allocations'] ?? [])) > 0) {
                $skus[] = (string)$line['sku'];
            }
        }
        return array_values(array_unique($skus ?: self::lineSkus($item)));
    }

    /**
     * The caller may already hold warehouse stock rows, while a shipment or status change locks its order first and
     * stock second: waiting on that order could deadlock. An order another transaction holds is skipped; the worker's
     * sweep() allocates it later. NOWAIT, not SKIP LOCKED: MariaDB has SKIP LOCKED only since 10.6, NOWAIT since 10.3.
     * SQLite serializes writers, so there is nothing to skip.
     */
    private static function lockUnlessHeld(int $orderId): bool {
        if (!Db::isMysql()) {
            Orders::lockWithin($orderId);
            return true;
        }
        try {
            $stmt = Db::get()->prepare('SELECT id FROM orders WHERE id = :id AND store_id = :store FOR UPDATE NOWAIT');
            $stmt->execute([':id' => $orderId, ':store' => StoreContext::current()->id()]);
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            // MySQL 3572 (ER_LOCK_NOWAIT), MariaDB 1205 (lock wait timeout): only the statement failed.
            if (in_array((int)($e->errorInfo[1] ?? 0), [3572, 1205], true)) return false;
            throw $e;
        }
    }

    /** @return list<string> the SKUs an order line reserves (bundle components or the line itself) */
    private static function lineSkus(array $item): array {
        $attrs = json_decode((string)($item['attrs'] ?? '{}'), true) ?: [];
        if (empty($attrs['_bundle_components'])) return [(string)$item['sku']];
        return array_map(static fn(array $line): string => (string)$line['sku'], $attrs['_bundle_components']);
    }

    private static function orderItem(int $orderItemId): ?array {
        $stmt = Db::get()->prepare("SELECT oi.* FROM order_items oi JOIN orders o ON o.id = oi.order_id
            WHERE oi.id = :id AND o.store_id = :store AND o.stock_restored = 0 AND o.status IN ('pending', 'paid', 'processing')" . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $orderItemId, ':store' => StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Reserve the waiting quantities of one order line for these SKUs and store the new allocation snapshot. */
    private static function allocateItem(array $item, array $skus): int {
        $attrs = json_decode((string)($item['attrs'] ?? '{}'), true) ?: [];
        $isBundle = !empty($attrs['_bundle_components']);
        $lines = $isBundle ? $attrs['_bundle_components'] : [[
            'sku' => (string)$item['sku'],
            'allocations' => $attrs['_inventory_allocations'] ?? $attrs['_warehouse_allocations'] ?? [],
        ]];
        $units = 0;
        foreach ($lines as $index => $line) {
            if (!in_array((string)$line['sku'], $skus, true)) continue;
            [$lines[$index]['allocations'], $taken] = self::reserveWaiting((string)$line['sku'], (array)($line['allocations'] ?? []));
            $units += $taken;
        }
        if ($units === 0) return 0;

        $quantity = (int)$item['quantity'];
        if ($isBundle) {
            $backordered = 0;
            foreach ($lines as $index => $line) {
                $waiting = self::waitingQuantity($line['allocations']);
                $lines[$index]['backordered_qty'] = $waiting;
                $lines[$index]['reserved_qty'] = max(0, (int)array_sum(array_column($line['allocations'], 'qty')) - $waiting);
                $backordered = max($backordered, (int)ceil($waiting / max(1, (int)($line['quantity_per_bundle'] ?? 1))));
            }
            $attrs['_bundle_components'] = $lines;
        } else {
            $backordered = self::waitingQuantity($lines[0]['allocations']);
            unset($attrs['_warehouse_allocations']);
            $attrs['_inventory_allocations'] = $lines[0]['allocations'];
        }
        Db::get()->prepare('UPDATE order_items SET attrs = :attrs, reserved_qty = :reserved, backordered_qty = :backordered WHERE id = :id')
            ->execute([
                ':attrs' => json_encode($attrs), ':reserved' => max(0, $quantity - $backordered),
                ':backordered' => $backordered, ':id' => (int)$item['id'],
            ]);
        AuditLog::log('order_backorder_allocated', (int)$item['order_id'], null, null, "Order line {$item['id']}: {$units} units reserved after restock");
        return $units;
    }

    /**
     * Reserve what is available now for the waiting allocations of one SKU: they shrink by what was reserved
     * and the warehouse reservations are appended.
     *
     * @return array{0: list<array>, 1: int} the new allocations and the units reserved
     */
    private static function reserveWaiting(string $sku, array $allocations): array {
        $waiting = self::waitingQuantity($allocations);
        $take = min($waiting, Warehouse::totalAvailable($sku));
        if ($take <= 0) return [$allocations, 0];
        try {
            $reserved = Warehouse::reserve($sku, $take, Inventory::DENY);
        } catch (RuntimeException) {
            return [$allocations, 0]; // a concurrent checkout took the stock first
        }
        $left = $take;
        foreach ($allocations as $index => $allocation) {
            if ($left === 0) break;
            if (!empty($allocation['warehouse_id']) || !in_array((string)($allocation['status'] ?? ''), self::WAITING, true)) continue;
            $cut = min($left, (int)$allocation['qty']);
            $allocations[$index]['qty'] = (int)$allocation['qty'] - $cut;
            $left -= $cut;
            if ($allocations[$index]['qty'] === 0) unset($allocations[$index]);
        }
        return [array_merge(array_values($allocations), $reserved), $take];
    }

    private static function waitingQuantity(array $allocations): int {
        $waiting = 0;
        foreach ($allocations as $allocation) {
            if (empty($allocation['warehouse_id']) && in_array((string)($allocation['status'] ?? ''), self::WAITING, true)) {
                $waiting += (int)$allocation['qty'];
            }
        }
        return $waiting;
    }
}

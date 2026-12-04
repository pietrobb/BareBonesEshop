<?php
/**
 * BareBones Shop — Warehouse & Multi-Stock Management
 *
 * Warehouses hold stock per SKU. Total available = SUM(qty - reserved) across all warehouses.
 * Each warehouse has a priority — orders reserve from highest priority first.
 * Feeds are linked to warehouses — a feed updates stock for its warehouse.
 * Stock belongs to the catalog that owns the SKU: warehouses.store_id and warehouse_stock.store_id hold the
 * catalog_scope (StoreContext::catalogId()), so every store sharing a catalog sells from the same warehouses.
 */
class Warehouse {
    /** Highest on-hand quantity of one SKU in one warehouse; qty is a signed 32-bit INTEGER on MySQL. */
    public const MAX_QTY = 2000000000;
    /** SKUs of a feed sync written in one transaction (bulkSetStock()). */
    public const STOCK_BATCH = 500;

    // ─── Warehouse CRUD ──────────────────────────────────────

    public static function all(): array {
        $stmt = Db::get()->prepare("SELECT * FROM warehouses WHERE store_id = :store ORDER BY priority DESC, name");
        $stmt->execute([':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The store a catalog's stock jobs run in: the store whose id is the catalog scope, else the first store sharing it. */
    public static function catalogStoreId(string $catalog): string {
        $stores = (array)(Bootstrap::stores()['stores'] ?? []);
        if (isset($stores[$catalog])) return $catalog;
        foreach ($stores as $id => $config) {
            if ((string)(is_array($config) ? ($config['catalog_scope'] ?? $id) : $id) === $catalog) return (string)$id;
        }
        return $catalog;
    }

    /** R18/R19: the currency (lower case) a new product of $catalog is priced in: that of the store the catalog belongs to. */
    public static function catalogCurrency(string $catalog): string {
        $config = (array)((Bootstrap::stores()['stores'] ?? [])[self::catalogStoreId($catalog)] ?? []);
        return strtolower(trim((string)($config['currency'] ?? '')) ?: StoreContext::current()->currency());
    }

    public static function byId(int $id): ?array {
        $stmt = Db::get()->prepare("SELECT * FROM warehouses WHERE id = :id AND store_id = :store");
        $stmt->execute([':id' => $id, ':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function byCode(string $code): ?array {
        $stmt = Db::get()->prepare("SELECT * FROM warehouses WHERE code = :code AND store_id = :store");
        $stmt->execute([':code' => $code, ':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function defaultWarehouse(): ?array {
        $stmt = Db::get()->prepare("SELECT * FROM warehouses WHERE store_id = :store AND is_default = 1 LIMIT 1");
        $stmt->execute([':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function save(array $data): int {
        $db = Db::get();
        $id = (int)($data['id'] ?? 0);

        if ($id) {
            $db->prepare("UPDATE warehouses SET code = :code, name = :name, priority = :priority,
                is_dropship = :dropship, is_default = :def, contact = :contact, notes = :notes WHERE id = :id AND store_id = :store")
               ->execute([
                   ':code' => $data['code'], ':name' => $data['name'],
                   ':priority' => (int)($data['priority'] ?? 0),
                   ':dropship' => (int)($data['is_dropship'] ?? 0),
                   ':def' => (int)($data['is_default'] ?? 0),
                   ':contact' => $data['contact'] ?? '', ':notes' => $data['notes'] ?? '',
                   ':id' => $id, ':store' => StoreContext::current()->catalogId(),
               ]);
        } else {
            $db->prepare("INSERT INTO warehouses (store_id, code, name, priority, is_dropship, is_default, contact, notes)
                VALUES (:store, :code, :name, :priority, :dropship, :def, :contact, :notes)")
               ->execute([
                   ':code' => $data['code'], ':name' => $data['name'],
                   ':priority' => (int)($data['priority'] ?? 0),
                   ':dropship' => (int)($data['is_dropship'] ?? 0),
                   ':def' => (int)($data['is_default'] ?? 0),
                   ':contact' => $data['contact'] ?? '', ':notes' => $data['notes'] ?? '',
                   ':store' => StoreContext::current()->catalogId(),
               ]);
            $id = (int)$db->lastInsertId();
        }

        // Only one default warehouse
        if (!empty($data['is_default'])) {
            $db->prepare("UPDATE warehouses SET is_default = 0 WHERE store_id = :store AND id != :id")
                ->execute([':store' => StoreContext::current()->catalogId(), ':id' => $id]);
        }

        return $id;
    }

    /** Units open orders still hold in a warehouse. */
    public static function reservedUnits(int $id, bool $lock = false): int {
        $stmt = Db::get()->prepare('SELECT reserved FROM warehouse_stock WHERE warehouse_id = :id' . ($lock && Db::isMysql() ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        return (int)array_sum(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Delete a warehouse that holds no reservations. Open orders' allocations point at its stock rows:
     * dropping them would make every later release of those orders fail (and stall pending-order expiry).
     */
    public static function delete(int $id): void {
        if (!self::byId($id)) throw new RuntimeException('Warehouse not found in active store');
        $db = Db::get();
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) $db->beginTransaction();
        try {
            // Locked on MySQL: a plain read would see the transaction's snapshot and miss a reservation committed
            // since, which the DELETE (reading current rows) would then remove; reserve() waits on the row locks.
            $reserved = self::reservedUnits($id, true);
            if ($reserved > 0) throw new RuntimeException("Warehouse {$id} still holds {$reserved} reserved units");
            $skus = $db->prepare('SELECT sku FROM warehouse_stock WHERE warehouse_id = :id');
            $skus->execute([':id' => $id]);
            $skus = array_map('strval', $skus->fetchAll(PDO::FETCH_COLUMN));
            $db->prepare("DELETE FROM warehouse_stock WHERE warehouse_id = :id AND reserved = 0")->execute([':id' => $id]);
            $left = $db->prepare('SELECT COUNT(*) FROM warehouse_stock WHERE warehouse_id = :id');
            $left->execute([':id' => $id]);
            if ((int)$left->fetchColumn() > 0) throw new RuntimeException("Warehouse {$id} gained a reservation while being deleted");
            $db->prepare("DELETE FROM feeds WHERE warehouse_id = :id")->execute([':id' => $id]);
            $db->prepare("DELETE FROM warehouses WHERE id = :id")->execute([':id' => $id]);
            if ($skus) self::syncProductStock($skus);
            if ($ownTransaction) $db->commit();
        } catch (\Throwable $e) {
            if ($ownTransaction && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    // ─── Stock per warehouse ─────────────────────────────────

    /** Set an absolute count and preserve the delta in the immutable ledger. */
    public static function setStock(
        int $warehouseId,
        string $sku,
        int $qty,
        string $movementType = 'count',
        ?string $referenceType = null,
        string|int|null $referenceId = null,
        ?string $idempotencyKey = null
    ): void {
        if ($qty < 0) throw new InvalidArgumentException('Stock count cannot be negative');
        if (!self::byId($warehouseId)) throw new RuntimeException('Warehouse not found in active store');
        self::transactional(static function () use ($warehouseId, $sku, $qty, $movementType, $referenceType, $referenceId, $idempotencyKey): void {
            Inventory::lockStockSkus([$sku]);
            self::writeStock(Db::get(), $warehouseId, $sku, $qty, $movementType, $referenceType, $referenceId, $idempotencyKey);
        });
    }

    private static function writeStock(PDO $db, int $warehouseId, string $sku, int $qty, string $movementType, ?string $referenceType,
        string|int|null $referenceId, ?string $idempotencyKey): void {
        // R50: a locking read on MySQL. A plain read returns the transaction's snapshot: a goods receipt committed
        // meanwhile (feed sync next to it) was missing from "before", and the ledger booked a wrong delta.
        $beforeStmt = $db->prepare('SELECT qty, reserved FROM warehouse_stock WHERE warehouse_id = :wh AND sku = :sku' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $beforeStmt->execute([':wh' => $warehouseId, ':sku' => $sku]);
        $before = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: ['qty' => 0, 'reserved' => 0];
        $beforeStmt->closeCursor();
        if ($qty < (int)$before['reserved']) {
            throw new RuntimeException("Stock count {$qty} is below the {$before['reserved']} units reserved for SKU: {$sku}");
        }
        $params = [
            ':store' => StoreContext::current()->catalogId(), ':store2' => StoreContext::current()->catalogId(), ':wh' => $warehouseId,
            ':sku' => $sku, ':qty' => $qty, ':qty2' => $qty,
        ];
        // Native MySQL prepares (Db::get) reject a reused named placeholder, hence :store2.
        if (Db::isSqlite()) {
            $db->prepare("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, updated_at)
                VALUES (:store, :wh, :sku, :qty, datetime('now'))
                ON CONFLICT(warehouse_id, sku) DO UPDATE SET store_id = :store2, qty = :qty2, updated_at = datetime('now')")
               ->execute($params);
        } else {
            $db->prepare("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, updated_at)
                VALUES (:store, :wh, :sku, :qty, NOW())
                ON DUPLICATE KEY UPDATE store_id = :store2, qty = :qty2, updated_at = NOW()")
               ->execute($params);
        }
        Inventory::movement(
            $warehouseId, $sku, $movementType, $qty - (int)$before['qty'], 0,
            $qty, (int)$before['reserved'], $referenceType, $referenceId, $idempotencyKey
        );
    }

    /**
     * Bulk set stock for many SKUs in one warehouse (feed/ERP sync). A row with an empty SKU or a count that is not a
     * whole number >= 0 is skipped (its SKU listed in $skipped, reported to operations) and the rest of the feed is
     * applied. A count below the units already reserved for open orders is clamped to the reservations (nothing left
     * to sell) and reported as an oversell.
     * R65 (review round 25, M2): on its own, the sync runs in batches of STOCK_BATCH SKUs (in SKU order), each its own
     * transaction run again after a deadlock (Db::retryDeadlocks()); a database failure rolls back the batch it hit, the
     * batches before it stay applied. Was: one transaction for the whole feed without a retry, which with 18 000 SKUs held
     * the first rows past MySQL's 50 s lock wait and failed the whole sync on one deadlock with a checkout.
     */
    public static function bulkSetStock(int $warehouseId, array $stockMap, ?array &$skipped = null): int {
        $count = 0;
        $oversold = 0;
        $skipped = [];
        // R63 (review round 28, finding 13): all rows locked up front as checkout locks them, then written in SKU order.
        // Was: locked one by one in feed order through the (warehouse_id, sku) key, and checkouts of the same SKUs
        // deadlocked with the feed (up to a third of them failed after three tries against a feed listed in reverse).
        ksort($stockMap, SORT_STRING);
        $batches = Db::transactionOpen() ? [$stockMap] : array_chunk($stockMap, self::STOCK_BATCH, true);
        foreach ($batches as $batch) {
            [$applied, $below, $invalid] = Db::retryDeadlocks(static fn(): array => self::bulkSetBatch($warehouseId, $batch));
            $count += $applied;
            $oversold += $below;
            array_push($skipped, ...$invalid);
            if (count($batches) > 1) Db::yieldWriteLock();
        }
        if ($oversold > 0) IncidentMonitor::report('inventory.feed_below_reserved', 'inventory', 'warning', ['count' => $oversold]);
        if ($skipped !== []) IncidentMonitor::report('inventory.feed_invalid_rows', 'inventory', 'warning', ['count' => count($skipped)]);

        return $count;
    }

    /**
     * One batch of bulkSetStock() in the open transaction.
     * @return array{0:int,1:int,2:list<string>} SKUs written, counts raised to the reservations, SKUs skipped
     */
    private static function bulkSetBatch(int $warehouseId, array $stockMap): array {
        $db = Db::get();
        $count = 0;
        $oversold = 0;
        $skipped = [];
        $applied = [];
        $availableBefore = [];
        // Locked on MySQL so a concurrent reservation cannot slip in between this read and the write.
        $reservedStmt = $db->prepare('SELECT reserved FROM warehouse_stock WHERE warehouse_id = :wh AND sku = :sku' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        Inventory::lockStockSkus(array_map('strval', array_keys($stockMap)));
        foreach ($stockMap as $sku => $qty) {
            $sku = (string)$sku;
            if (trim($sku) === '' || filter_var($qty, FILTER_VALIDATE_INT) === false || (int)$qty < 0) {
                $skipped[] = $sku;
                continue;
            }
            $reservedStmt->execute([':wh' => $warehouseId, ':sku' => $sku]);
            $reserved = (int)$reservedStmt->fetchColumn();
            $reservedStmt->closeCursor();
            $qty = (int)$qty;
            if ($qty < $reserved) { $oversold++; $qty = $reserved; }
            $availableBefore[$sku] ??= self::totalAvailable($sku);
            // setStock() without its own lock per SKU: the batch holds them all already.
            if ($applied === [] && !self::byId($warehouseId)) throw new RuntimeException('Warehouse not found in active store');
            self::writeStock($db, $warehouseId, $sku, $qty, 'feed_sync', 'warehouse_feed', $warehouseId, null);
            $applied[] = $sku;
            $count++;
        }
        if ($applied === []) return [0, 0, $skipped]; // syncProductStock([]) would sync every product
        self::syncProductStock($applied);
        foreach ($availableBefore as $sku => $before) self::recordAdjusted((string)$sku, $before, 'feed_sync', 'warehouse_feed');
        BackorderAllocation::allocate($applied);
        return [$count, $oversold, $skipped];
    }

    /** Get stock breakdown for a SKU across all warehouses */
    public static function stockBySku(string $sku): array {
        $stmt = Db::get()->prepare("
            SELECT w.id, w.code, w.name, w.priority, w.is_dropship,
                   COALESCE(ws.qty, 0) as qty, COALESCE(ws.reserved, 0) as reserved
            FROM warehouses w
            LEFT JOIN warehouse_stock ws ON ws.warehouse_id = w.id AND ws.sku = :sku AND ws.store_id = :stock_store
            WHERE w.store_id = :warehouse_store
            ORDER BY w.priority DESC
        ");
        $stmt->execute([
            ':sku' => $sku,
            ':stock_store' => StoreContext::current()->catalogId(),
            ':warehouse_store' => StoreContext::current()->catalogId(),
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The SKU has stock rows in the active catalog's ledger. */
    public static function ledgered(string $sku): bool {
        $stmt = Db::get()->prepare('SELECT 1 FROM warehouse_stock WHERE sku = :sku AND store_id = :store LIMIT 1');
        $stmt->execute([':sku' => $sku, ':store' => StoreContext::current()->catalogId()]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Total available stock for a SKU (sum of all warehouses, minus reserved). With $lock (MySQL) its rows stay locked
     * until the transaction ends, and the sum is today's committed stock, not the transaction's older snapshot.
     */
    public static function totalAvailable(string $sku, bool $lock = false): int {
        $locking = $lock && Db::isMysql();
        $stmt = Db::get()->prepare("
            SELECT COALESCE(SUM(qty - reserved), 0) FROM warehouse_stock" . ($locking ? Db::forceIndex('warehouse_stock', Inventory::STOCK_LOCK_INDEX) : '') . "
            WHERE sku = :sku AND store_id = :store
        " . ($locking ? ' FOR UPDATE' : ''));
        $stmt->execute([':sku' => $sku, ':store' => StoreContext::current()->catalogId()]);
        return max(0, (int)$stmt->fetchColumn());
    }

    /**
     * Reserve stock for an order — takes from highest priority warehouse first.
     *
     * Concurrency-safe: the reservation itself is a conditional UPDATE guarded
     * by `(qty - reserved) >= :take`, so two parallel checkouts can never both
     * reserve the same last piece (the SELECT below is only a candidate
     * snapshot — the UPDATE re-validates availability atomically).
     *
     * @throws \RuntimeException when the SKU cannot be fully reserved; any
     *                           partial allocations are rolled back first.
     */
    public static function reserve(string $sku, int $qty, string $shortfallPolicy = Inventory::DENY): array {
        if ($qty <= 0) throw new InvalidArgumentException('Reservation quantity must be positive');
        if (!in_array($shortfallPolicy, [Inventory::DENY, Inventory::BACKORDER, Inventory::PREORDER], true)) {
            throw new InvalidArgumentException('Invalid inventory shortfall policy');
        }
        $db = Db::get();
        $allocations = [];
        $remaining = $qty;

        // R65 (review round 25, M3): the stock rows by a locking read on MySQL/MariaDB, so they are today's committed stock
        // (the checkout holds their locks already, lockCartSkus()). Was: a plain read, which a REPEATABLE READ transaction
        // answers from the snapshot its first read fixed, before it waited for the lock: a receipt committed meanwhile was
        // missing and the checkout reported "sold out" with goods in stock. Only warehouse_stock is locked (a JOIN would
        // lock the warehouses rows too); the warehouses' priority and code come from a plain read.
        $rows = $db->prepare("
            SELECT ws.id, ws.warehouse_id, ws.qty, ws.reserved
            FROM warehouse_stock ws" . Db::forceIndex('warehouse_stock', Inventory::STOCK_LOCK_INDEX, $db) . "
            WHERE ws.sku = :sku AND ws.store_id = :store
            ORDER BY ws.id" . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $rows->execute([':sku' => $sku, ':store' => StoreContext::current()->catalogId()]);
        $stockRows = $rows->fetchAll(PDO::FETCH_ASSOC);
        $warehouses = $db->prepare('SELECT id, priority, code FROM warehouses WHERE store_id = :store');
        $warehouses->execute([':store' => StoreContext::current()->catalogId()]);
        $warehouseById = array_column($warehouses->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $candidates = [];
        foreach ($stockRows as $row) {
            $warehouse = $warehouseById[(int)$row['warehouse_id']] ?? null;
            if ($warehouse === null || (int)$row['qty'] - (int)$row['reserved'] <= 0) continue;
            $candidates[] = $row + ['priority' => (int)$warehouse['priority'], 'code' => $warehouse['code']];
        }
        usort($candidates, static fn(array $a, array $b): int => [$b['priority'], (int)$a['id']] <=> [$a['priority'], (int)$b['id']]);

        // NOTE: :take2 MUST be bound as PARAM_INT — execute(array) binds TEXT,
        // and SQLite never coerces a TEXT param when compared against the
        // affinity-less expression (qty - reserved), making the guard always
        // false (integer < text in SQLite type ordering).
        $upd = $db->prepare("
            UPDATE warehouse_stock SET reserved = reserved + :take
            WHERE id = :id AND (qty - reserved) >= :take2
        ");
        $cur = $db->prepare("SELECT qty - reserved FROM warehouse_stock WHERE id = :id" . (Db::isMysql() ? ' FOR UPDATE' : ''));

        foreach ($candidates as $row) {
            if ($remaining <= 0) break;
            $take = min($remaining, max(0, (int)$row['qty'] - (int)$row['reserved']));

            while ($take > 0) {
                $upd->bindValue(':take',  $take, PDO::PARAM_INT);
                $upd->bindValue(':take2', $take, PDO::PARAM_INT);
                $upd->bindValue(':id',    (int)$row['id'], PDO::PARAM_INT);
                $upd->execute();
                if ($upd->rowCount() > 0) {
                    $allocations[] = [
                        'warehouse_id'   => (int)$row['warehouse_id'],
                        'warehouse_code' => $row['code'],
                        'qty'            => $take,
                        'status'         => 'reserved',
                    ];
                    Inventory::movement(
                        (int)$row['warehouse_id'], $sku, 'reserve', 0, $take,
                        (int)$row['qty'], (int)$row['reserved'] + $take, 'checkout'
                    );
                    $remaining -= $take;
                    break;
                }
                // Lost a race — a concurrent reservation shrank availability.
                // Re-read and retry with what is actually left (strictly less
                // than $take when the guard failed, so the loop terminates).
                $cur->execute([':id' => (int)$row['id']]);
                $newTake = min($take, max(0, (int)$cur->fetchColumn()));
                if ($newTake >= $take) break; // defensive: never spin
                $take = $newTake;
            }
        }

        if ($remaining > 0) {
            if ($shortfallPolicy === Inventory::DENY) {
                // Roll back partial allocations so a failed reserve leaves no trace.
                if ($allocations) self::release($sku, $allocations);
                throw new \RuntimeException("Nedostatok na sklade pre SKU: {$sku} (chýba {$remaining} ks)");
            }
            $allocations[] = [
                'warehouse_id' => null,
                'warehouse_code' => null,
                'qty' => $remaining,
                'status' => $shortfallPolicy,
            ];
            Inventory::movement(
                null, $sku, $shortfallPolicy, 0, 0, 0, 0, 'checkout', null, null,
                ['unallocated_quantity' => $remaining]
            );
        }

        return $allocations;
    }

    /** Release an exact reservation; mismatches fail instead of hiding a double release. */
    public static function release(
        string $sku,
        array $allocations,
        ?string $referenceType = null,
        string|int|null $referenceId = null
    ): void {
        $db = Db::get();
        foreach ($allocations as $alloc) {
            if (empty($alloc['warehouse_id']) || ($alloc['status'] ?? 'reserved') !== 'reserved') continue;
            $qty = (int)$alloc['qty'];
            $stmt = $db->prepare("UPDATE warehouse_stock SET reserved = reserved - :qty
                WHERE warehouse_id = :wh AND sku = :sku AND reserved >= :qty2");
            $stmt->bindValue(':qty', $qty, PDO::PARAM_INT);
            $stmt->bindValue(':qty2', $qty, PDO::PARAM_INT);
            $stmt->bindValue(':wh', (int)$alloc['warehouse_id'], PDO::PARAM_INT);
            $stmt->bindValue(':sku', $sku, PDO::PARAM_STR);
            $stmt->execute();
            if ($stmt->rowCount() !== 1) throw new RuntimeException("Reservation release mismatch for SKU: {$sku}");
            $after = self::stockRow((int)$alloc['warehouse_id'], $sku);
            Inventory::movement(
                (int)$alloc['warehouse_id'], $sku, 'release', 0, -$qty,
                (int)$after['qty'], (int)$after['reserved'], $referenceType, $referenceId
            );
        }
    }

    /** Physical return after shipping: goods come back as on-hand qty.
     *  The order's reservation was already consumed at shipping time,
     *  so 'reserved' must NOT be touched here (it belongs to other orders). */
    public static function restock(
        string $sku,
        array $allocations,
        ?string $referenceType = null,
        string|int|null $referenceId = null
    ): void {
        $db = Db::get();
        foreach ($allocations as $alloc) {
            if (empty($alloc['warehouse_id']) || ($alloc['status'] ?? 'reserved') !== 'reserved') continue;
            $qty = (int)$alloc['qty'];
            $stmt = $db->prepare("UPDATE warehouse_stock SET qty = qty + :qty WHERE warehouse_id = :wh AND sku = :sku");
            $stmt->execute([':qty' => $qty, ':wh' => $alloc['warehouse_id'], ':sku' => $sku]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException("Restock target missing for SKU: {$sku}");
            $after = self::stockRow((int)$alloc['warehouse_id'], $sku);
            Inventory::movement(
                (int)$alloc['warehouse_id'], $sku, 'return', $qty, 0,
                (int)$after['qty'], (int)$after['reserved'], $referenceType, $referenceId
            );
        }
    }

    /** Apply a receipt or adjustment while preserving reservation invariants. */
    public static function adjustStock(
        int $warehouseId,
        string $sku,
        int $delta,
        string $movementType = 'adjustment',
        ?string $referenceType = null,
        string|int|null $referenceId = null,
        ?string $idempotencyKey = null
    ): void {
        if ($delta === 0) return;
        // stock.adjusted is recorded with the change: a lone call runs in its own transaction.
        self::transactional(static function () use ($warehouseId, $sku, $delta, $movementType, $referenceType, $referenceId, $idempotencyKey): void {
            // R65 (review round 25, M2): stock rows, product and variants locked in checkout's order first (API, receipts).
            Inventory::lockStockSkus([$sku]);
            $available = self::totalAvailable($sku);
            self::applyAdjustment($warehouseId, $sku, $delta, $movementType, $referenceType, $referenceId, $idempotencyKey);
            self::recordAdjusted($sku, $available, $movementType, $referenceType);
            if ($delta > 0) BackorderAllocation::allocate([$sku]);
        });
    }

    /**
     * R65 (review round 25, medium 9): move $qty free units of $sku from one warehouse of the catalog to another, in one
     * transaction under checkout's lock order: a transfer_out and a transfer_in movement, each naming the other
     * warehouse; what the shop can sell in total does not change. Reserved units stay where they are.
     * R66 (review round 26, low): $requestKey (the transfer form's one-time key) books it once — a resubmitted form or
     * a double click returns false and moves nothing. Was: each submit moved the units again.
     */
    public static function transfer(int $fromId, int $toId, string $sku, int $qty, ?string $requestKey = null): bool {
        if ($qty <= 0) throw new InvalidArgumentException('Transfer quantity must be positive');
        if ($fromId === $toId) throw new InvalidArgumentException('Source and target warehouse must differ');
        if (!self::byId($fromId) || !self::byId($toId)) throw new RuntimeException('Warehouse not found in active store');
        $keys = $requestKey !== null ? ['transfer:' . $requestKey . ':out', 'transfer:' . $requestKey . ':in'] : [null, null];
        return self::transactional(static function () use ($fromId, $toId, $sku, $qty, $keys): bool {
            Inventory::lockStockSkus([$sku]);
            if ($keys[0] !== null) {
                $seen = Db::get()->prepare('SELECT COUNT(*) FROM stock_movements WHERE store_id = ? AND idempotency_key = ?');
                $seen->execute([StoreContext::current()->id(), $keys[0]]);
                if ((int)$seen->fetchColumn() > 0) return false;
            }
            $from = self::stockRow($fromId, $sku, false);
            $free = $from === null ? 0 : (int)$from['qty'] - (int)$from['reserved'];
            if ($free < $qty) throw new RuntimeException("Only {$free} free units of SKU {$sku} in the source warehouse");
            self::applyAdjustment($fromId, $sku, -$qty, 'transfer_out', 'warehouse_transfer', $toId, $keys[0]);
            self::applyAdjustment($toId, $sku, $qty, 'transfer_in', 'warehouse_transfer', $fromId, $keys[1]);
            return true;
        });
    }

    /**
     * One page of a warehouse's stock rows (SKU order) with the product or variant name, optionally by SKU or name.
     * @return array{rows: list<array>, total: int}
     */
    public static function stockPage(int $warehouseId, string $search, int $page, int $perPage = 50): array {
        $catalog = StoreContext::current()->catalogId();
        $where = 'ws.warehouse_id = :wh AND ws.store_id = :store';
        $params = [':wh' => $warehouseId, ':store' => $catalog];
        $name = "COALESCE(p.name, vp.name, '')";
        if ($search !== '') {
            // R73 (review round 31, low 24): the name case-folded for non-ASCII letters too (Db::lower; "č" finds "Č" on SQLite).
            $where .= " AND (ws.sku LIKE :q ESCAPE '!' OR " . Db::lower($name) . " LIKE :q2 ESCAPE '!')";
            $params[':q'] = '%' . Db::likeLiteral($search) . '%';
            $params[':q2'] = '%' . Db::likeLiteral(mb_strtolower($search)) . '%';
        }
        $from = "FROM warehouse_stock ws
            LEFT JOIN products p ON p.sku = ws.sku AND p.store_id = ws.store_id
            LEFT JOIN variants v ON v.sku = ws.sku AND p.id IS NULL
            LEFT JOIN products vp ON vp.id = v.product_id AND vp.store_id = ws.store_id";
        $count = Db::get()->prepare("SELECT COUNT(*) {$from} WHERE {$where}");
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $stmt = Db::get()->prepare("SELECT ws.sku, ws.qty, ws.reserved, {$name} AS name,
                CASE WHEN v.id IS NOT NULL THEN v.name ELSE '' END AS variant
            {$from} WHERE {$where} ORDER BY ws.sku LIMIT " . max(1, $perPage) . ' OFFSET ' . (max(1, $page) - 1) * max(1, $perPage));
        $stmt->execute($params);
        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total];
    }

    /**
     * $fn() in its own transaction. R53 (low): one MySQL picked as the victim of a deadlock (it rolled the transaction
     * back) runs again, up to three times, like the checkout (R51). Was: the admin's stock edit failed with "stock not
     * changed" and an API adjustment with a 500. Inside a caller's transaction it just runs: the caller owns the retry.
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private static function transactional(callable $fn): mixed {
        return Db::retryDeadlocks($fn);
    }

    /**
     * stock.adjusted for a change of available stock outside the order flow (admin, CSV import, feed, receipt, API);
     * reason is the ledger movement type. SKUs outside the active catalog emit nothing.
     */
    private static function recordAdjusted(string $sku, int $before, string $movementType, ?string $referenceType): void {
        $after = self::totalAvailable($sku);
        if ($after === $before) return;
        $catalog = StoreContext::current()->catalogId();
        $stmt = Db::get()->prepare('SELECT id FROM products WHERE sku = :sku AND store_id = :store
            UNION ALL SELECT p.id FROM variants v JOIN products p ON p.id = v.product_id WHERE v.sku = :sku2 AND p.store_id = :store2');
        $stmt->execute([':sku' => $sku, ':store' => $catalog, ':sku2' => $sku, ':store2' => $catalog]);
        $productId = $stmt->fetchColumn();
        if ($productId === false) return;
        Outbox::record(DomainEvents::STOCK_ADJUSTED, 'product', (int)$productId, [
            'product_id' => (int)$productId,
            'sku' => $sku,
            'before' => $before,
            'after' => $after,
            'reason' => $movementType,
            'reference_type' => $referenceType,
        ]);
    }

    private static function applyAdjustment(
        int $warehouseId,
        string $sku,
        int $delta,
        string $movementType,
        ?string $referenceType,
        string|int|null $referenceId,
        ?string $idempotencyKey
    ): void {
        $db = Db::get();
        $before = self::stockRow($warehouseId, $sku, false);
        if ($before === null) {
            if ($delta < 0) throw new RuntimeException("Cannot reduce missing stock row for SKU: {$sku}");
            self::setStock($warehouseId, $sku, $delta, $movementType, $referenceType, $referenceId, $idempotencyKey);
            self::syncProductStock([$sku]);
            return;
        }
        $stmt = $db->prepare("UPDATE warehouse_stock SET qty = qty + :delta, updated_at = " . Db::now() . "
            WHERE warehouse_id = :warehouse AND sku = :sku AND qty + :delta2 >= reserved AND qty + :delta3 <= :max");
        $stmt->bindValue(':delta', $delta, PDO::PARAM_INT);
        $stmt->bindValue(':delta2', $delta, PDO::PARAM_INT);
        $stmt->bindValue(':delta3', $delta, PDO::PARAM_INT);
        $stmt->bindValue(':max', self::MAX_QTY, PDO::PARAM_INT);
        $stmt->bindValue(':warehouse', $warehouseId, PDO::PARAM_INT);
        $stmt->bindValue(':sku', $sku, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException((int)$before['qty'] + $delta > self::MAX_QTY
                ? "Adjustment would exceed the stock limit of " . self::MAX_QTY . " for SKU: {$sku}"
                : "Adjustment would violate reservations for SKU: {$sku}");
        }
        $after = self::stockRow($warehouseId, $sku);
        Inventory::movement(
            $warehouseId, $sku, $movementType, $delta, 0,
            (int)$after['qty'], (int)$after['reserved'], $referenceType, $referenceId, $idempotencyKey
        );
        self::syncProductStock([$sku]);
    }

    /**
     * Manual/import stock edit expressed as "available" (what products.stock shows, summed over all
     * warehouses). An increase is booked on the default warehouse; a decrease takes free stock from the
     * default warehouse first, then from the others by ascending priority, never below reservations.
     * Returns false without a default warehouse.
     * With $basis (the stock the editor showed) only the admin's change ($available - $basis) is applied to today's
     * ledger stock, so units sold or returned while the form was open or being saved are not booked back. A SKU not
     * in the ledger yet is booked at $available: its first booking takes over the legacy stock column the editor showed.
     */
    public static function setAvailable(string $sku, int $available, string $movementType = 'manual_adjustment', ?string $referenceType = null, ?int $basis = null): bool {
        if ($available < 0) throw new InvalidArgumentException('Stock count cannot be negative');
        $warehouse = self::defaultWarehouse();
        if (!$warehouse) return false;
        $defaultId = (int)$warehouse['id'];
        self::transactional(static function () use ($sku, $available, $movementType, $referenceType, $basis, $defaultId): void {
            // Locked: an import or API change committed meanwhile is part of $before, not overwritten by it.
            Inventory::lockStockSkus([$sku]);
            $before = self::totalAvailable($sku, true);
            if ($basis !== null && self::ledgered($sku)) $available = max(0, $before + $available - $basis);
            $delta = $available - $before;
            if ($delta > 0) {
                self::adjustStock($defaultId, $sku, $delta, $movementType, $referenceType);
            } elseif ($delta < 0) {
                $rows = self::stockBySku($sku);
                usort($rows, static fn(array $a, array $b): int =>
                    [(int)$a['id'] !== $defaultId, (int)$a['priority']] <=> [(int)$b['id'] !== $defaultId, (int)$b['priority']]);
                $remaining = -$delta;
                foreach ($rows as $row) {
                    $take = min($remaining, (int)$row['qty'] - (int)$row['reserved']);
                    if ($take <= 0) continue;
                    self::applyAdjustment((int)$row['id'], $sku, -$take, $movementType, $referenceType, null, null);
                    $remaining -= $take;
                    if ($remaining === 0) break;
                }
                if ($remaining > 0) throw new RuntimeException("Adjustment would violate reservations for SKU: {$sku}");
                self::recordAdjusted($sku, $before, $movementType, $referenceType);
            }
        });
        return true;
    }

    /** Consume an exact reservation when shipment leaves a warehouse. */
    public static function ship(
        string $sku,
        array $allocation,
        string|int $shipmentId
    ): void {
        $warehouseId = (int)($allocation['warehouse_id'] ?? 0);
        $qty = (int)($allocation['qty'] ?? 0);
        if ($warehouseId <= 0 || $qty <= 0) throw new InvalidArgumentException('Shipment allocation is invalid');
        $stmt = Db::get()->prepare("UPDATE warehouse_stock
            SET qty = qty - :qty, reserved = reserved - :reserved, updated_at = " . Db::now() . "
            WHERE warehouse_id = :warehouse AND sku = :sku AND qty >= :qty2 AND reserved >= :reserved2");
        $stmt->bindValue(':qty', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':reserved', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':qty2', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':reserved2', $qty, PDO::PARAM_INT);
        $stmt->bindValue(':warehouse', $warehouseId, PDO::PARAM_INT);
        $stmt->bindValue(':sku', $sku, PDO::PARAM_STR);
        $stmt->execute();
        if ($stmt->rowCount() !== 1) throw new RuntimeException("Shipment does not match reservation for SKU: {$sku}");
        $after = self::stockRow($warehouseId, $sku);
        Inventory::movement(
            $warehouseId, $sku, 'shipment', -$qty, -$qty,
            (int)$after['qty'], (int)$after['reserved'], 'shipment', $shipmentId,
            "shipment:{$shipmentId}:{$warehouseId}:{$sku}"
        );
        self::syncProductStock([$sku]);
    }

    /**
     * Sync products.stock column from warehouse_stock totals. The catalog caches go stale when a SKU's
     * product or variant changes availability (in stock <-> out of stock) or on a full sync; a checkout
     * reservation that leaves the goods in stock keeps them.
     */
    public static function syncProductStock(array $skus = []): void {
        $db = Db::get();
        $before = $skus ? self::inStockState($skus) : null;
        // R16: a stock change (a sale, a shipment, an adjustment) is fetched by API v1 updated_after. R17: it moves
        // stock_updated_at, not updated_at, which the feed and sitemap cache fingerprint reads: those are not
        // rebuilt after every sale. stock_updated_at is assigned first: MySQL evaluates SET left to right, so it still
        // compares the old stock.
        $total = static fn(string $sku): string => "COALESCE((SELECT SUM(qty - reserved) FROM warehouse_stock
                WHERE warehouse_stock.sku = {$sku} AND warehouse_stock.store_id = products.store_id), 0)";
        if (empty($skus)) {
            // Sync all
            $db->exec("UPDATE products SET stock_updated_at = CASE WHEN stock = " . $total('products.sku') . " THEN stock_updated_at ELSE " . Db::now() . " END,
                stock = " . $total('products.sku'));
        } else {
            $stmt = $db->prepare("UPDATE products SET stock_updated_at = CASE WHEN stock = " . $total(':sku') . " THEN stock_updated_at ELSE " . Db::now() . " END,
                stock = " . $total(':sku2') . " WHERE sku = :sku3 AND store_id = :store");
            foreach ($skus as $sku) {
                $stmt->execute([':sku' => $sku, ':sku2' => $sku, ':sku3' => $sku, ':store' => StoreContext::current()->catalogId()]);
            }
        }
        self::syncVariantStock($skus);
        if ($before === null || self::inStockState($skus) !== $before) Cache::catalogChanged();
    }

    /** @return list<array{id:string, in_stock:int}> whether each product and variant of these SKUs in the catalog is in stock */
    private static function inStockState(array $skus): array {
        $skus = array_values(array_unique(array_map('strval', $skus)));
        $in = implode(', ', array_map(static fn(int $i): string => ":s{$i}", array_keys($skus)));
        $variantIn = implode(', ', array_map(static fn(int $i): string => ":v{$i}", array_keys($skus)));
        $params = [':store' => StoreContext::current()->catalogId(), ':store2' => StoreContext::current()->catalogId()];
        foreach ($skus as $i => $sku) $params[":s{$i}"] = $params[":v{$i}"] = $sku;
        $stmt = Db::get()->prepare("SELECT 'p' AS kind, id, CASE WHEN stock > 0 THEN 1 ELSE 0 END AS in_stock FROM products WHERE store_id = :store AND sku IN ({$in})
            UNION ALL SELECT 'v', v.id, CASE WHEN v.stock > 0 THEN 1 ELSE 0 END FROM variants v JOIN products p ON p.id = v.product_id
            WHERE p.store_id = :store2 AND v.sku IN ({$variantIn}) ORDER BY 1, 2");
        $stmt->execute($params);
        return array_map(static fn(array $row): array => ['id' => $row['kind'] . $row['id'], 'in_stock' => (int)$row['in_stock']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Mirror ledger availability into variants.stock (read by cart and purchasability checks) for variant SKUs the
     * ledger tracks; variants without warehouse rows keep their legacy stock column.
     */
    private static function syncVariantStock(array $skus): void {
        $sql = "UPDATE variants SET stock = (
                SELECT COALESCE(SUM(ws.qty - ws.reserved), 0) FROM warehouse_stock ws WHERE ws.sku = variants.sku AND ws.store_id = :store
            )
            WHERE EXISTS (SELECT 1 FROM warehouse_stock w2 WHERE w2.sku = variants.sku AND w2.store_id = :store2)
              AND product_id IN (SELECT id FROM products WHERE store_id = :catalog)";
        $params = [':store' => StoreContext::current()->catalogId(), ':store2' => StoreContext::current()->catalogId(), ':catalog' => StoreContext::current()->catalogId()];
        // R16: the product of a variant whose stock changes is fetched by API v1 updated_after (R17: stock_updated_at), before
        // the variant is updated.
        $touch = "UPDATE products SET stock_updated_at = " . Db::now() . " WHERE store_id = :tcatalog AND id IN (SELECT v.product_id FROM variants v
            WHERE v.stock <> (SELECT COALESCE(SUM(ws.qty - ws.reserved), 0) FROM warehouse_stock ws WHERE ws.sku = v.sku AND ws.store_id = :tstore)
              AND EXISTS (SELECT 1 FROM warehouse_stock w2 WHERE w2.sku = v.sku AND w2.store_id = :tstore2)";
        $touchParams = [':tcatalog' => StoreContext::current()->catalogId(), ':tstore' => StoreContext::current()->catalogId(), ':tstore2' => StoreContext::current()->catalogId()];
        if (empty($skus)) {
            Db::get()->prepare($touch . ')')->execute($touchParams);
            Db::get()->prepare($sql)->execute($params);
            return;
        }
        // R58 (review round 23, verification): the variants of a SKU are found by a plain read and updated by id. Was: a
        // filter "product_id IN (SELECT id FROM products WHERE store_id = …)" and "products WHERE store_id = …" in the
        // UPDATEs, which on MySQL/MariaDB lock every product row of the store they scan: two checkouts of different
        // products deadlocked (1213) often enough under load that the order's three attempts ran out and the buyer got
        // a 503. The ledger sums stay locking reads inside the UPDATE, as before.
        $find = Db::get()->prepare('SELECT v.id, v.product_id FROM variants v JOIN products p ON p.id = v.product_id
            WHERE v.sku = :sku AND p.store_id = :catalog ORDER BY v.id');
        $changed = Db::get()->prepare('SELECT v.id, v.product_id FROM variants v WHERE v.sku = :sku
            AND v.stock <> (SELECT COALESCE(SUM(ws.qty - ws.reserved), 0) FROM warehouse_stock ws WHERE ws.sku = v.sku AND ws.store_id = :store)
            AND EXISTS (SELECT 1 FROM warehouse_stock w2 WHERE w2.sku = v.sku AND w2.store_id = :store2)');
        foreach (array_values(array_unique(array_map('strval', $skus))) as $sku) {
            $find->execute([':sku' => $sku, ':catalog' => StoreContext::current()->catalogId()]);
            $variants = $find->fetchAll(PDO::FETCH_ASSOC);
            if ($variants === []) continue;
            $ids = array_map(static fn(array $row): int => (int)$row['id'], $variants);
            $changed->execute([':sku' => $sku, ':store' => StoreContext::current()->catalogId(), ':store2' => StoreContext::current()->catalogId()]);
            $productIds = [];
            foreach ($changed->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (in_array((int)$row['id'], $ids, true)) $productIds[(int)$row['product_id']] = (int)$row['product_id'];
            }
            if ($productIds !== []) {
                sort($productIds);
                Db::get()->exec('UPDATE products SET stock_updated_at = ' . Db::now() . ' WHERE id IN (' . implode(',', $productIds) . ')');
            }
            Db::get()->prepare('UPDATE variants SET stock = (SELECT COALESCE(SUM(ws.qty - ws.reserved), 0) FROM warehouse_stock ws
                    WHERE ws.sku = variants.sku AND ws.store_id = :store)
                WHERE id IN (' . implode(',', $ids) . ')
                  AND EXISTS (SELECT 1 FROM warehouse_stock w2 WHERE w2.sku = variants.sku AND w2.store_id = :store2)')
                ->execute([':store' => StoreContext::current()->catalogId(), ':store2' => StoreContext::current()->catalogId()]);
        }
    }

    private static function stockRow(int $warehouseId, string $sku, bool $required = true): ?array {
        $stmt = Db::get()->prepare('SELECT qty, reserved FROM warehouse_stock WHERE warehouse_id = :warehouse AND sku = :sku AND store_id = :store');
        $stmt->execute([':warehouse' => $warehouseId, ':sku' => $sku, ':store' => StoreContext::current()->catalogId()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row && $required) throw new RuntimeException("Warehouse stock row missing for SKU: {$sku}");
        return $row ?: null;
    }

    // ─── Feed CRUD ───────────────────────────────────────────

    // Feeds carry no store column: a feed belongs to the catalog of its warehouse, so every read and write joins
    // warehouses and is bound to the active store's catalog.

    public static function allFeeds(): array {
        $stmt = Db::get()->prepare("
            SELECT f.*, w.name as warehouse_name, w.code as warehouse_code, w.store_id
            FROM feeds f JOIN warehouses w ON w.id = f.warehouse_id
            WHERE w.store_id = :store
            ORDER BY f.name
        ");
        $stmt->execute([':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Feeds of every catalog with their warehouse's store_id (a catalog scope): only for runners that switch into that catalog per feed (cli/feed-sync.php, FeedImport::syncInStore()). */
    public static function allFeedsAllStores(): array {
        return Db::get()->query("
            SELECT f.*, w.name as warehouse_name, w.code as warehouse_code, w.store_id
            FROM feeds f JOIN warehouses w ON w.id = f.warehouse_id
            ORDER BY w.store_id, f.name
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function feedById(int $id): ?array {
        $stmt = Db::get()->prepare("SELECT f.*, w.store_id FROM feeds f JOIN warehouses w ON w.id = f.warehouse_id WHERE f.id = :id AND w.store_id = :store");
        $stmt->execute([':id' => $id, ':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function feedsByWarehouse(int $warehouseId): array {
        $stmt = Db::get()->prepare("SELECT f.* FROM feeds f JOIN warehouses w ON w.id = f.warehouse_id WHERE f.warehouse_id = :wh AND w.store_id = :store ORDER BY f.name");
        $stmt->execute([':wh' => $warehouseId, ':store' => StoreContext::current()->catalogId()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Create or update a feed of the active store. Refuses (RuntimeException) a warehouse of another store, a feed id of
     * another store and an import mode outside FeedImport::MODES.
     */
    public static function saveFeed(array $data): int {
        $db = Db::get();
        $id = (int)($data['id'] ?? 0);
        if (!self::byId((int)($data['warehouse_id'] ?? 0))) throw new RuntimeException('Warehouse not found in active store');
        if ($id && !self::feedById($id)) throw new RuntimeException('Feed not found in active store');
        $mode = (string)($data['import_mode'] ?? FeedImport::MODE_UPSERT);
        if (!in_array($mode, FeedImport::MODES, true)) throw new InvalidArgumentException("Unknown feed import mode: {$mode}");

        $params = [
            ':code' => $data['code'],
            ':name' => $data['name'],
            ':wh'   => (int)$data['warehouse_id'],
            ':url'  => $data['url'],
            ':fmt'  => $data['format'] ?? 'xml',
            ':map'  => is_string($data['field_map'] ?? '') ? $data['field_map'] : json_encode($data['field_map'] ?? []),
            ':mode' => $mode,
            ':sched' => $data['schedule'] ?? '0 */6 * * *',
            ':on'   => (int)($data['enabled'] ?? 1),
        ];

        if ($id) {
            $params[':id'] = $id;
            $db->prepare("UPDATE feeds SET code=:code, name=:name, warehouse_id=:wh, url=:url, format=:fmt,
                field_map=:map, import_mode=:mode, schedule=:sched, enabled=:on WHERE id=:id")
               ->execute($params);
        } else {
            $db->prepare("INSERT INTO feeds (code, name, warehouse_id, url, format, field_map, import_mode, schedule, enabled)
                VALUES (:code, :name, :wh, :url, :fmt, :map, :mode, :sched, :on)")
               ->execute($params);
            $id = (int)$db->lastInsertId();
        }
        return $id;
    }

    /** Delete a feed of the active store; false when it does not exist there. */
    public static function deleteFeed(int $id): bool {
        if (!self::feedById($id)) return false;
        $stmt = Db::get()->prepare("DELETE FROM feeds WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /** Item errors a feed keeps from its last sync (R21: the admin sees which items were refused, not just how many). */
    public const FEED_ERRORS_KEPT = 100;

    public static function updateFeedStatus(int $feedId, string $status, int $count, array $errors = []): void {
        $now = Db::isSqlite() ? "datetime('now')" : 'NOW()';
        $kept = array_map(static fn($e): string => mb_substr((string)$e, 0, 500), array_slice(array_values($errors), 0, self::FEED_ERRORS_KEPT));
        if (count($errors) > self::FEED_ERRORS_KEPT) $kept[] = '… +' . (count($errors) - self::FEED_ERRORS_KEPT);
        Db::get()->prepare("UPDATE feeds SET last_sync = {$now}, last_status = :status, last_count = :cnt, last_errors = :errors WHERE id = :id")
           ->execute([':status' => $status, ':cnt' => $count, ':errors' => $kept === [] ? null : json_encode($kept, JSON_UNESCAPED_UNICODE), ':id' => $feedId]);
    }

    /** @return list<string> */
    public static function feedLastErrors(array $feed): array {
        $errors = json_decode((string)($feed['last_errors'] ?? ''), true);
        return is_array($errors) ? array_map('strval', $errors) : [];
    }
}

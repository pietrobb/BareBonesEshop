<?php
/** Warehouse-split shipment planning and idempotent partial dispatch. */
class Fulfillment {
    /** Create one planned shipment per warehouse from frozen order allocations. */
    public static function planOrder(int $orderId): array {
        $order = Orders::byId($orderId);
        if (!$order) throw new RuntimeException("Order #{$orderId} not found");
        $groups = [];
        foreach (Orders::items($orderId) as $orderItem) {
            foreach (Inventory::reservationLines($orderItem) as $line) {
                foreach ($line['allocations'] ?? [] as $allocation) {
                    $status = (string)($allocation['status'] ?? 'reserved');
                    if (!in_array($status, ['reserved', 'legacy_variant'], true)) continue;
                    $warehouseId = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                    $warehouseKey = $warehouseId === null ? 'legacy' : (string)$warehouseId;
                    $itemKey = (int)$orderItem['id'] . ':' . (string)$line['sku'];
                    if (!isset($groups[$warehouseKey])) {
                        $groups[$warehouseKey] = ['warehouse_id' => $warehouseId, 'items' => []];
                    }
                    if (!isset($groups[$warehouseKey]['items'][$itemKey])) {
                        $groups[$warehouseKey]['items'][$itemKey] = [
                            'order_item_id' => (int)$orderItem['id'],
                            'sku' => (string)$line['sku'],
                            'quantity' => 0,
                        ];
                    }
                    $groups[$warehouseKey]['items'][$itemKey]['quantity'] += (int)$allocation['qty'];
                }
            }
        }

        $shipmentIds = [];
        foreach ($groups as $warehouseKey => $group) {
            $key = "order:{$orderId}:warehouse:{$warehouseKey}";
            // Plan only what earlier (e.g. partial admin) shipments have not covered yet.
            $items = [];
            foreach ($group['items'] as $item) {
                $item['quantity'] -= self::plannedQuantity($orderId, $item['order_item_id'], $item['sku'], $group['warehouse_id'], $key);
                if ($item['quantity'] > 0) $items[] = $item;
            }
            if ($items) {
                $shipmentIds[] = self::createShipment($orderId, $group['warehouse_id'], $items, $key);
            }
        }
        return $shipmentIds;
    }

    /**
     * Paid or processing orders ship; so does an unpaid cash-on-delivery order (the carrier collects on delivery)
     * or purchase on invoice (paid by the invoice's due date).
     */
    public static function orderShippable(array $order): bool {
        return in_array($order['status'], ['paid', 'processing'], true)
            || ($order['status'] === 'pending' && OrderWorkflow::paidAfterFulfillment($order));
    }

    /**
     * Open quantities per warehouse for new shipments of an order in the active store:
     * [['warehouse_id' => ?int, 'lines' => [['order_item_id', 'sku', 'name', 'allocated', 'planned', 'remaining']]]].
     */
    public static function shippable(int $orderId): array {
        if (!Orders::byId($orderId)) return [];
        $groups = [];
        foreach (Orders::items($orderId) as $orderItem) {
            foreach (Inventory::reservationLines($orderItem) as $line) {
                $sku = (string)$line['sku'];
                $warehouses = [];
                foreach ($line['allocations'] ?? [] as $allocation) {
                    if (!in_array((string)($allocation['status'] ?? 'reserved'), ['reserved', 'legacy_variant'], true)) continue;
                    $warehouses[empty($allocation['warehouse_id']) ? 'legacy' : (string)(int)$allocation['warehouse_id']] = true;
                }
                foreach (array_keys($warehouses) as $warehouseKey) {
                    $warehouseId = $warehouseKey === 'legacy' ? null : (int)$warehouseKey;
                    $allocated = self::allocatedQuantity($orderItem, $sku, $warehouseId);
                    $planned = self::plannedQuantity($orderId, (int)$orderItem['id'], $sku, $warehouseId);
                    $groups[$warehouseKey] ??= ['warehouse_id' => $warehouseId, 'lines' => []];
                    $groups[$warehouseKey]['lines'][] = [
                        'order_item_id' => (int)$orderItem['id'], 'sku' => $sku, 'name' => (string)$orderItem['name'],
                        'allocated' => $allocated, 'planned' => $planned, 'remaining' => max(0, $allocated - $planned),
                    ];
                }
            }
        }
        return array_values($groups);
    }

    /** Explicit partial shipment; quantities cannot exceed the frozen reservation snapshot. */
    public static function createShipment(
        int $orderId,
        ?int $warehouseId,
        array $items,
        string $idempotencyKey
    ): int {
        if (!$items || trim($idempotencyKey) === '') throw new InvalidArgumentException('Shipment items and idempotency key are required');
        if (!Orders::byId($orderId)) throw new InvalidArgumentException("Order #{$orderId} not found");
        // R66 (review round 26, medium 4): on its own it runs again after a deadlock, as ship() does.
        return Db::retryDeadlocks(static fn(): int => self::createShipmentWithin($orderId, $warehouseId, $items, $idempotencyKey));
    }

    private static function createShipmentWithin(int $orderId, ?int $warehouseId, array $items, string $idempotencyKey): int {
        $db = Db::get();
        // Two concurrent partial shipments must not both pass the capacity check below.
        Orders::lockWithin($orderId);
        $insert = $db->prepare(Db::insertIgnore() . " INTO shipments
            (store_id, order_id, warehouse_id, status, idempotency_key)
            VALUES (:store, :order, :warehouse, 'planned', :key)");
        $insert->execute([
            ':store' => StoreContext::current()->id(), ':order' => $orderId,
            ':warehouse' => $warehouseId, ':key' => $idempotencyKey,
        ]);
        $replayStatus = 'planned';
        if ($insert->rowCount() === 1) {
            $shipmentId = (int)$db->lastInsertId();
        } else {
            $existing = $db->prepare('SELECT id, order_id, status FROM shipments WHERE store_id = :store AND idempotency_key = :key');
            $existing->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey]);
            $row = $existing->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($row && (int)$row['order_id'] !== $orderId) throw new RuntimeException('Shipment idempotency key belongs to another order');
            $shipmentId = (int)($row['id'] ?? 0);
            $replayStatus = (string)($row['status'] ?? '');
        }
        if ($shipmentId <= 0) throw new RuntimeException('Shipment could not be resolved');

        // MySQL REPEATABLE READ: a caller may have read in this transaction before the lock, so plain SELECTs
        // would see that stale snapshot. Locking reads see the latest committed rows (allocations, shipments).
        // R66 (review round 26, medium 4): by primary key. "WHERE order_id = ? FOR UPDATE" locked the order_id index
        // range up to the next order (the supremum for the newest one), so every checkout inserting its lines waited on
        // it and deadlocked. An order's lines never change after checkout; the order row lock serialises the rest.
        $orderItems = [];
        $idsStmt = $db->prepare('SELECT id FROM order_items WHERE order_id = :order ORDER BY id');
        $idsStmt->execute([':order' => $orderId]);
        $itemIds = array_map('intval', $idsStmt->fetchAll(PDO::FETCH_COLUMN));
        if ($itemIds !== []) {
            $itemsStmt = $db->prepare('SELECT * FROM order_items WHERE id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ') ORDER BY id'
                . (Db::isMysql() ? ' FOR UPDATE' : ''));
            $itemsStmt->execute($itemIds);
            foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $orderItem) $orderItems[(int)$orderItem['id']] = $orderItem;
        }
        $itemInsert = $db->prepare(Db::insertIgnore() . " INTO shipment_items
            (shipment_id, order_item_id, sku, quantity) VALUES (:shipment, :item, :sku, :quantity)");
        foreach ($items as $item) {
            $orderItemId = (int)($item['order_item_id'] ?? 0);
            $sku = trim((string)($item['sku'] ?? ''));
            $quantity = (int)($item['quantity'] ?? 0);
            if (!isset($orderItems[$orderItemId]) || $quantity <= 0 || $sku === '') {
                throw new InvalidArgumentException('Invalid shipment item');
            }
            $capacity = self::allocatedQuantity($orderItems[$orderItemId], $sku, $warehouseId);
            $currentStmt = $db->prepare('SELECT quantity FROM shipment_items WHERE shipment_id = :shipment AND order_item_id = :item AND sku = :sku');
            $currentStmt->execute([':shipment' => $shipmentId, ':item' => $orderItemId, ':sku' => $sku]);
            $current = (int)($currentStmt->fetchColumn() ?: 0);
            if (($current > 0 && $current !== $quantity) || ($current === 0 && $replayStatus !== 'planned')) {
                throw new RuntimeException('Shipment idempotency key was reused with different quantities');
            }
            if (!Db::isMysql()) {
                // SQLite has one writer: a plain read sees every committed parcel.
                $alreadyPlanned = self::plannedQuantity($orderId, $orderItemId, $sku, $warehouseId);
                if ($alreadyPlanned - $current + $quantity > $capacity) throw new RuntimeException("Shipment exceeds reserved allocation for SKU: {$sku}");
                $itemInsert->execute([':shipment' => $shipmentId, ':item' => $orderItemId, ':sku' => $sku, ':quantity' => $quantity]);
                continue;
            }
            // R68 (review round 27, verification): on MySQL the line is inserted first and the total then read with a
            // locking read, which sees every parcel committed meanwhile (a caller may have read in this transaction
            // before the order lock: a plain read would see that stale snapshot and plan the same goods twice). Read
            // after the insert, the range lock up to the next key never meets another parcel's insert still to come,
            // so two parcels of different orders only wait one for the other (R66: the read before the insert locked the
            // gap up to the supremum in both and each insert then waited for the other: a deadlock).
            $itemInsert->execute([':shipment' => $shipmentId, ':item' => $orderItemId, ':sku' => $sku, ':quantity' => $quantity]);
            if (self::plannedQuantity($orderId, $orderItemId, $sku, $warehouseId, null, true) > $capacity) {
                throw new RuntimeException("Shipment exceeds reserved allocation for SKU: {$sku}");
            }
        }
        return $shipmentId;
    }

    /** Ship one planned fulfillment exactly once. */
    public static function ship(int $shipmentId, ?string $carrier = null, ?string $trackingNumber = null, ?string $trackingUrl = null): bool {
        [$carrier, $trackingNumber, $trackingUrl] = self::tracking($carrier, $trackingNumber, $trackingUrl);
        // R65 (review round 25, M2): on its own it runs again after a deadlock, as checkout does.
        return Db::retryDeadlocks(static fn(): bool => self::shipWithin($shipmentId, $carrier, $trackingNumber, $trackingUrl));
    }

    /** ship() in the open transaction; false (nothing changed) when the shipment is no longer planned. */
    private static function shipWithin(int $shipmentId, ?string $carrier, ?string $trackingNumber, ?string $trackingUrl): bool {
        $db = Db::get();
        // Ship and cancel of the same order are serialised on the order row (Orders::lockWithin()).
        $orderStmt = $db->prepare('SELECT order_id FROM shipments WHERE id = :id AND store_id = :store');
        $orderStmt->execute([':id' => $shipmentId, ':store' => StoreContext::current()->id()]);
        $lockOrder = (int)$orderStmt->fetchColumn();
        if ($lockOrder > 0) Orders::lockWithin($lockOrder);
        $shipmentStmt = $db->prepare('SELECT * FROM shipments WHERE id = :id AND store_id = :store');
        $shipmentStmt->execute([':id' => $shipmentId, ':store' => StoreContext::current()->id()]);
        $shipment = $shipmentStmt->fetch(PDO::FETCH_ASSOC);
        if (!$shipment) throw new RuntimeException("Shipment #{$shipmentId} not found");
        $claim = $db->prepare("UPDATE shipments SET status = 'shipping', updated_at = " . Db::now() . "
            WHERE id = :id AND status = 'planned'");
        $claim->execute([':id' => $shipmentId]);
        if ($claim->rowCount() === 0) return false;

        $items = $db->prepare('SELECT * FROM shipment_items WHERE shipment_id = :shipment AND status = :status ORDER BY id');
        $items->execute([':shipment' => $shipmentId, ':status' => 'planned']);
        $bySku = [];
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $sku = (string)$item['sku'];
            $bySku[$sku] = ($bySku[$sku] ?? 0) + (int)$item['quantity'];
        }
        if (!$bySku) throw new RuntimeException('Shipment has no planned items');
        // R65 (review round 25, M2): every SKU of the parcel locked up front in checkout's order (stock rows, products,
        // variants: Inventory::lockStockSkus()). Was: one by one in the parcel's line order, so two parcels (or a
        // parcel and a checkout) of the same goods in another order deadlocked: 14 of 16 parcels failed under load.
        ksort($bySku, SORT_STRING);
        if ($shipment['warehouse_id'] !== null) {
            Inventory::lockStockSkus(array_map('strval', array_keys($bySku)));
            foreach ($bySku as $sku => $quantity) {
                Warehouse::ship($sku, [
                    'warehouse_id' => (int)$shipment['warehouse_id'],
                    'qty' => $quantity,
                ], $shipmentId);
            }
        }
        $db->prepare("UPDATE shipment_items SET status = 'shipped' WHERE shipment_id = :shipment AND status = 'planned'")
            ->execute([':shipment' => $shipmentId]);
        // The cash on delivery the parcel leaves with is recorded, so another parcel never collects it again (R11 H9).
        $order = Db::hasColumn('shipments', 'cod_amount') ? Orders::byId((int)$shipment['order_id']) : null;
        $cod = $order !== null ? ShippingService::parcelCodAmount($order, $shipmentId) : null;
        // A parcel shipped without a number keeps the one its carrier label already wrote (aeon.sk order 33: "shipped"
        // in the admin blanked the Packeta number). A number given now replaces carrier, number and link together.
        if ($trackingNumber === null && $trackingUrl === null && ($carrier === null || $carrier === $shipment['carrier'])) {
            [$carrier, $trackingNumber, $trackingUrl] = [$shipment['carrier'] ?? null, $shipment['tracking_number'] ?? null, $shipment['tracking_url'] ?? null];
        }
        $db->prepare("UPDATE shipments SET status = 'shipped', carrier = :carrier,
                tracking_number = :tracking, tracking_url = :url, shipped_at = " . Db::now() . ", updated_at = " . Db::now()
                . ($cod !== null ? ', cod_amount = COALESCE(cod_amount, :cod)' : '') . "
            WHERE id = :id")
            ->execute([':carrier' => $carrier, ':tracking' => $trackingNumber, ':url' => $trackingUrl, ':id' => $shipmentId]
                + ($cod !== null ? [':cod' => $cod] : []));
        self::refreshOrderItemStatuses((int)$shipment['order_id']);
        return true;
    }

    /** Compatibility path for an all-items order transition. */
    public static function shipOrder(int $orderId): array {
        $stmt = Db::get()->prepare('SELECT COALESCE(SUM(backordered_qty), 0) FROM order_items WHERE order_id = :order');
        $stmt->execute([':order' => $orderId]);
        if ((int)$stmt->fetchColumn() > 0) throw new RuntimeException('Backordered items require allocation before final shipment');
        self::planOrder($orderId);
        // Ship everything still planned, including partial shipments created earlier in the admin.
        $ids = [];
        foreach (self::shipments($orderId) as $shipment) {
            if ($shipment['status'] !== 'planned') continue;
            $ids[] = (int)$shipment['id'];
            self::ship((int)$shipment['id']);
        }
        return $ids;
    }

    /**
     * R15 high 5: after a shipment of the order left (inside the caller's transaction): once all its goods shipped and
     * none wait on a backorder the order becomes 'shipped' through the workflow (status, "on its way" e-mail, the
     * invoice of cash on delivery, ERP); a partial shipment e-mails the customer that parcel's tracking (R17: the job
     * names the parcel, so the e-mail never shows an earlier parcel's number). Deferred jobs.
     * @return list<array{0:string,1:array,2:int}>
     */
    public static function shippedJobsWithin(int $orderId, ?int $shipmentId = null): array {
        $order = Orders::byId($orderId);
        if (!$order) return [];
        if (self::allShipped($orderId) && in_array('shipped', OrderWorkflow::allowedFor($order), true)) {
            return OrderWorkflow::transitionWithin($orderId, 'shipped', 'All goods shipped');
        }
        return [['email_send', ['template' => 'order_shipped', 'to' => $order['customer_email'], 'locale' => $order['locale'] ?? '', 'order_id' => $orderId]
            + ($shipmentId !== null ? ['shipment_id' => $shipmentId] : []), 5]];
    }

    /** No planned shipment, no backordered unit and nothing left to put in a shipment. */
    private static function allShipped(int $orderId): bool {
        foreach (self::shipments($orderId) as $shipment) if ($shipment['status'] === 'planned' || $shipment['status'] === 'shipping') return false;
        $stmt = Db::get()->prepare('SELECT COALESCE(SUM(backordered_qty), 0) FROM order_items WHERE order_id = :order');
        $stmt->execute([':order' => $orderId]);
        if ((int)$stmt->fetchColumn() > 0) return false;
        foreach (self::shippable($orderId) as $group) {
            if (array_sum(array_column($group['lines'], 'remaining')) > 0) return false;
        }
        return true;
    }

    /** Correct carrier/tracking of a shipped shipment of the active store; false when nothing changed. */
    public static function updateTracking(int $shipmentId, ?string $carrier, ?string $trackingNumber, ?string $trackingUrl): bool {
        [$carrier, $trackingNumber, $trackingUrl] = self::tracking($carrier, $trackingNumber, $trackingUrl);
        $stmt = Db::get()->prepare("UPDATE shipments SET carrier = :carrier, tracking_number = :tracking, tracking_url = :url,
                updated_at = " . Db::now() . "
            WHERE id = :id AND store_id = :store AND status = 'shipped'");
        $stmt->execute([':carrier' => $carrier, ':tracking' => $trackingNumber, ':url' => $trackingUrl,
            ':id' => $shipmentId, ':store' => StoreContext::current()->id()]);
        return $stmt->rowCount() === 1;
    }

    /** Cancel a planned (not yet shipped) shipment; its quantities become shippable again. */
    public static function cancel(int $shipmentId): bool {
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            // R23 G7: under the order lock, like ShippingService::generateLabel records a label. Without it on MySQL a
            // label committed just after this cancel (its check had still seen the parcel planned) stayed active on a
            // cancelled parcel: cancelParcelLabels had not seen it yet. This read only finds the order; the parcel is
            // changed by the locking UPDATE below.
            $owner = $db->prepare("SELECT order_id FROM shipments WHERE id = :id AND store_id = :store");
            $owner->execute([':id' => $shipmentId, ':store' => StoreContext::current()->id()]);
            $orderId = $owner->fetchColumn();
            if ($orderId !== false) Orders::lockWithin((int)$orderId);
            $stmt = $db->prepare("UPDATE shipments SET status = 'cancelled', updated_at = " . Db::now() . "
                WHERE id = :id AND store_id = :store AND status = 'planned'");
            $stmt->execute([':id' => $shipmentId, ':store' => StoreContext::current()->id()]);
            $cancelled = $stmt->rowCount() === 1;
            if ($cancelled) {
                $db->prepare("UPDATE shipment_items SET status = 'cancelled' WHERE shipment_id = :shipment AND status = 'planned'")
                    ->execute([':shipment' => $shipmentId]);
            }
            if ($own) $db->commit();
            return $cancelled;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * R14 T4: cancel a planned parcel, then (committed, no transaction open: it calls the carrier) its labels at the
     * carrier. Null when the parcel was not planned; otherwise the AWBs the carrier left active.
     *
     * @return list<string>|null
     */
    public static function cancelWithLabels(int $orderId, int $shipmentId): ?array {
        if (!self::cancel($shipmentId)) return null;
        return ShippingService::cancelParcelLabels($orderId, $shipmentId);
    }

    /** @return array{0:?string,1:?string,2:?string} trimmed carrier, tracking number and http(s) tracking URL */
    private static function tracking(?string $carrier, ?string $trackingNumber, ?string $trackingUrl): array {
        $values = [];
        foreach ([$carrier, $trackingNumber, $trackingUrl] as $index => $value) {
            $value = trim((string)$value);
            if (preg_match('/[\x00-\x1F\x7F]/', $value) || mb_strlen($value) > ($index === 2 ? 500 : 100)) {
                throw new InvalidArgumentException('Invalid carrier or tracking value');
            }
            $values[] = $value === '' ? null : $value;
        }
        if ($values[2] !== null && (!filter_var($values[2], FILTER_VALIDATE_URL)
            || !in_array(strtolower((string)parse_url($values[2], PHP_URL_SCHEME)), ['http', 'https'], true))) {
            throw new InvalidArgumentException('Tracking URL must be an http(s) address');
        }
        return $values;
    }

    /**
     * Quantity of an order line already in non-cancelled shipments of one warehouse (optionally ignoring one idempotency key).
     * R68 (review round 27, medium 6): $locking is a locking read ("… FOR UPDATE", MySQL), so rows committed after this
     * transaction's snapshot count too. It locks the idx_shipment_items_order_item range up to the next order line (the
     * supremum for the newest order); createShipment() therefore inserts its own line first and reads after, so two
     * parcels of different orders no longer wait for each other's insert in a cycle (4 of 24 failed under load before).
     * R69 (review round 28, low): a deadlock that is still possible there (1–3 on empty tables under load, all of them run
     * again by Db::retryDeadlocks() and planned) is accepted: reading by primary key instead missed parcels committed
     * after the snapshot and planned the same goods twice (R8 on MariaDB). Was: this comment claimed reads by primary key.
     */
    private static function plannedQuantity(int $orderId, int $orderItemId, string $sku, ?int $warehouseId, ?string $exceptKey = null, bool $locking = false): int {
        $db = Db::get();
        $params = [
            ':order' => $orderId, ':item' => $orderItemId, ':sku' => $sku,
            ':warehouse' => $warehouseId, ':warehouse2' => $warehouseId, ':except' => $exceptKey ?? '',
        ];
        $scope = "FROM shipment_items si JOIN shipments s ON s.id = si.shipment_id
            WHERE s.order_id = :order AND si.order_item_id = :item AND si.sku = :sku
              AND ((s.warehouse_id = :warehouse) OR (s.warehouse_id IS NULL AND :warehouse2 IS NULL))
              AND s.idempotency_key <> :except";
        // $locking (MySQL): a locking read, so rows committed after this transaction's snapshot count too. createShipment()
        // reads it only after inserting its own line (see there: no deadlock between parcels of different orders).
        $stmt = $db->prepare("SELECT COALESCE(SUM(si.quantity), 0) {$scope} AND si.status <> 'cancelled'" . ($locking && Db::isMysql() ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Carrier, tracking number and tracking URL of the order's most recently shipped shipment, preferring one
     * that has tracking details (order e-mails); with $shipmentId, of that shipped parcel only.
     * By order id alone: the worker sends mail outside any store context.
     * @return array{carrier: ?string, tracking_number: ?string, tracking_url: ?string}|null
     */
    public static function latestTracking(int $orderId, ?int $shipmentId = null): ?array {
        $stmt = Db::get()->prepare("SELECT carrier, tracking_number, tracking_url FROM shipments
            WHERE order_id = :order AND status = 'shipped'" . ($shipmentId !== null ? ' AND id = :shipment' : '') . "
            ORDER BY CASE WHEN tracking_number IS NULL AND carrier IS NULL THEN 1 ELSE 0 END, shipped_at DESC, id DESC LIMIT 1");
        $stmt->execute([':order' => $orderId] + ($shipmentId !== null ? [':shipment' => $shipmentId] : []));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * R50 (low): what the customer is told about the parcels of $order — carrier and tracking number of every shipped
     * parcel with a number (a link only to an https tracking page), else the order's own number. The order-status page
     * showed only orders.tracking_number, which a parcel shipped from Admin → Shipments never sets.
     * @return list<array{label: string, url: string}>
     */
    /** R65: public tracking pages of the bundled carriers ({number} URL-encoded, {lang} a language the page offers). */
    private const TRACKING_PAGES = [
        'packeta' => 'https://tracking.packeta.com/{lang}/{number}',
        'packeta_home' => 'https://tracking.packeta.com/{lang}/{number}',
        'gls' => 'https://gls-group.eu/EU/en/parcel-tracking?match={number}',
    ];

    /**
     * R65 (review round 25, low UX): the link to a parcel's tracking page. The stored https URL, else, for a parcel of a
     * bundled carrier with a number, that carrier's public tracking page: the shipped e-mail had no link when only the
     * number was saved (Packeta and GLS labels save no URL). '' when there is nothing to link to.
     */
    public static function trackingUrl(?string $carrier, ?string $number, ?string $url, string $locale = 'en'): string {
        $url = trim((string)$url);
        if (str_starts_with(strtolower($url), 'https://')) return $url;
        $number = trim((string)$number);
        $page = self::TRACKING_PAGES[strtolower(trim((string)$carrier))] ?? null;
        if ($page === null || $number === '') return '';
        $lang = in_array($locale, ['cs', 'sk', 'hu', 'pl', 'de', 'ro', 'uk'], true) ? $locale : 'en';
        return strtr($page, ['{lang}' => $lang, '{number}' => rawurlencode($number)]);
    }

    public static function customerTracking(array $order): array {
        $stmt = Db::get()->prepare("SELECT carrier, tracking_number, tracking_url FROM shipments
            WHERE store_id = :store AND order_id = :order AND status = 'shipped' AND COALESCE(tracking_number, '') <> '' ORDER BY shipped_at, id");
        $stmt->execute([':store' => (string)($order['store_id'] ?? 'default'), ':order' => (int)$order['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === [] && trim((string)($order['tracking_number'] ?? '')) !== '') {
            $rows = [['carrier' => $order['carrier'] ?? '', 'tracking_number' => $order['tracking_number'], 'tracking_url' => '']];
        }
        $parcels = [];
        foreach ($rows as $row) {
            $parcels[] = ['label' => trim(MethodLabels::carrier((string)($row['carrier'] ?? '')) . ' ' . trim((string)$row['tracking_number'])),
                'url' => self::trackingUrl((string)($row['carrier'] ?? ''), (string)$row['tracking_number'], (string)($row['tracking_url'] ?? ''), I18n::locale())];
        }
        return $parcels;
    }

    public static function shipments(int $orderId): array {
        $stmt = Db::get()->prepare('SELECT * FROM shipments WHERE order_id = :order AND store_id = :store ORDER BY id');
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Items of the given shipments (from shipments() of the active store), grouped by shipment id. */
    public static function shipmentItems(array $shipmentIds): array {
        $shipmentIds = array_values(array_unique(array_map('intval', $shipmentIds)));
        if (!$shipmentIds) return [];
        $stmt = Db::get()->prepare('SELECT shipment_id, order_item_id, sku, quantity, status FROM shipment_items
            WHERE shipment_id IN (' . implode(',', array_fill(0, count($shipmentIds), '?')) . ') ORDER BY id');
        $stmt->execute($shipmentIds);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $grouped[(int)$row['shipment_id']][] = $row;
        return $grouped;
    }

    private static function allocatedQuantity(array $orderItem, string $sku, ?int $warehouseId): int {
        $quantity = 0;
        foreach (Inventory::reservationLines($orderItem) as $line) {
            if ((string)$line['sku'] !== $sku) continue;
            foreach ($line['allocations'] ?? [] as $allocation) {
                $allocationWarehouse = empty($allocation['warehouse_id']) ? null : (int)$allocation['warehouse_id'];
                if ($allocationWarehouse === $warehouseId
                    && in_array(($allocation['status'] ?? 'reserved'), ['reserved', 'legacy_variant'], true)) {
                    $quantity += (int)$allocation['qty'];
                }
            }
        }
        return $quantity;
    }

    /**
     * Units of an order line that left a warehouse: a bundle unit once any component of it shipped. R50: a set split
     * between warehouses whose first parcel left is with the customer (returnable, not refunded when the rest is
     * cancelled); counting it only once every part shipped refunded the whole order and shipping on cancellation.
     */
    public static function shippedUnits(array $orderItem): int {
        $stmt = Db::get()->prepare("SELECT si.sku, COALESCE(SUM(si.quantity), 0) AS quantity FROM shipment_items si
            WHERE si.order_item_id = :item AND si.status = 'shipped' GROUP BY si.sku");
        $stmt->execute([':item' => (int)$orderItem['id']]);
        $shipped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $shipped[(string)$row['sku']] = (int)$row['quantity'];
        if (!$shipped) return 0;
        $units = 0;
        foreach (Inventory::reservationLines($orderItem) as $line) {
            $perUnit = max(1, (int)($line['quantity_per_bundle'] ?? 1));
            $units = max($units, intdiv(($shipped[(string)$line['sku']] ?? 0) + $perUnit - 1, $perUnit));
        }
        return min((int)$orderItem['quantity'], $units);
    }

    /**
     * R51: the shipped part of an order line as [shipped, whole] in component units (a simple line counts its units). A
     * set split between warehouses whose first parcel left is half shipped: cancelling the rest refunds that half. R50
     * counted the whole set as shipped and refunded nothing of it. R53 (low): each component unit weighs its catalog
     * price frozen at checkout (a 29 € lamp shipped with ten 0,10 € bulbs cancelled refunds about 1 €, not 10/11 of the
     * set); a set ordered before that, or whose parts are all free, weighs each unit the same. Reduced by the common
     * divisor, so two equal parts are [1, 2].
     * @return array{0: int, 1: int}
     */
    public static function shippedShare(array $orderItem): array {
        $ordered = max(1, (int)$orderItem['quantity']);
        $stmt = Db::get()->prepare("SELECT si.sku, COALESCE(SUM(si.quantity), 0) AS quantity FROM shipment_items si
            WHERE si.order_item_id = :item AND si.status = 'shipped' GROUP BY si.sku");
        $stmt->execute([':item' => (int)$orderItem['id']]);
        $shipped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $shipped[(string)$row['sku']] = (int)$row['quantity'];
        if (!$shipped) return [0, $ordered];
        $lines = Inventory::reservationLines($orderItem);
        if ($lines === []) return [0, $ordered];
        $priced = array_filter($lines, static fn(array $line): bool => isset($line['unit_price']));
        $weighted = count($priced) === count($lines) && array_sum(array_map(static fn(array $line): int => (int)$line['unit_price'], $lines)) > 0;
        $part = 0;
        $whole = 0;
        foreach ($lines as $line) {
            $units = $ordered * max(1, (int)($line['quantity_per_bundle'] ?? 1));
            $weight = $weighted ? max(0, (int)$line['unit_price']) : 1;
            $whole += $units * $weight;
            $part += min($units, $shipped[(string)$line['sku']] ?? 0) * $weight;
        }
        if ($whole <= 0) return [0, 1];
        $divisor = self::gcd($part, $whole);
        [$part, $whole] = [intdiv($part, $divisor), intdiv($whole, $divisor)];
        // Callers multiply a line's gross by the part: keep it a share per million when prices made it large.
        return $whole > 1000000 ? [(int)round($part / $whole * 1000000), 1000000] : [$part, $whole];
    }

    private static function gcd(int $a, int $b): int {
        while ($b !== 0) [$a, $b] = [$b, $a % $b];
        return max(1, $a);
    }

    /**
     * R72 (review round 31, medium 4/5, low 12): SQL condition that order `$alias` sent goods out (a parcel left a
     * warehouse). A cancelled order with it is "part shipped, rest cancelled": the shipped part stays sold and owed.
     */
    public static function shippedPartSql(string $alias): string {
        if (!Db::tableExists('shipments')) return '0 = 1';
        return "EXISTS (SELECT 1 FROM shipments sp WHERE sp.order_id = {$alias}.id AND sp.shipped_at IS NOT NULL)";
    }

    /**
     * R73 (review round 31, medium 5, low 16): the shipped part of a cancelled order ("part shipped, rest cancelled"): its
     * goods are with the customer, invoiced, returnable and withdrawable like a delivered order's.
     */
    public static function isShippedPartOfCancelled(array $order): bool {
        return (string)($order['status'] ?? '') === 'cancelled' && self::hasShippedPart((int)($order['id'] ?? 0));
    }

    /** R72: whether the order sent goods out (shippedPartSql()). */
    public static function hasShippedPart(int $orderId): bool {
        if (!Db::tableExists('shipments')) return false;
        $stmt = Db::get()->prepare('SELECT 1 FROM shipments sp WHERE sp.order_id = ? AND sp.shipped_at IS NOT NULL LIMIT 1');
        $stmt->execute([$orderId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Gross of the order's goods that never shipped, or null when nothing shipped. Each line's discounted gross (the
     * financial snapshot, as credit notes slice it) is split like InvoiceService::credit(): the shipped units are the
     * first slice, which a later RMA credit note refunds, so both refunds together never exceed the line.
     */
    public static function unshippedGross(int $orderId): ?int {
        $order = Orders::byId($orderId);
        if (!$order) return null;
        $items = Orders::items($orderId);
        $lines = self::lineGrosses($order, $items);
        $anyShipped = false;
        $gross = 0;
        foreach ($items as $item) {
            [$shipped, $whole] = self::shippedShare($item);
            $anyShipped = $anyShipped || $shipped > 0;
            $line = $lines[(int)$item['id']];
            $gross += $line - intdiv($line * $shipped, $whole);
        }
        // R73 (review round 31, low 17): in units the currency shows (whole forints, korunas). Was: the slices of discounted
        // lines left fractions, so the debt of the shipped part (8 498,44 Ft) could be neither typed nor paid.
        return $anyShipped ? Money::round($gross, (string)($order['currency'] ?? '')) : null;
    }

    /**
     * R74 (review round 32, low 12): the rounding unshippedGross() gave the cancelled rest (whole forints, korunas), as
     * [order item id, cents]: the line with the largest shipped slice gives it back out of that slice, so the credit of the
     * shipped goods complements the rest refunded (InvoiceService::credit()). Was: 644 Kč refunded for the rest plus
     * 848,44 Kč credited for the shipped part of 1 492 Kč of goods. [0, 0] when nothing shipped or nothing was rounded.
     * R75 (review round 33, low 6): the credit note of the rest takes the rounding at this line's rate too
     * (InvoiceService::restRounding()), so a rounding down goes to a line whose unshipped rest covers it.
     * @return array{0: int, 1: int}
     */
    public static function shippedRounding(array $order): array {
        $items = Orders::items((int)$order['id']);
        $lines = self::lineGrosses($order, $items);
        $raw = 0;
        $shippedLines = [];
        foreach ($items as $item) {
            [$shipped, $whole] = self::shippedShare($item);
            $slice = intdiv($lines[(int)$item['id']] * $shipped, $whole);
            $raw += $lines[(int)$item['id']] - $slice;
            if ($shipped > 0) $shippedLines[(int)$item['id']] = [$slice, $lines[(int)$item['id']] - $slice];
        }
        if ($shippedLines === []) return [0, 0];
        $rounding = Money::round($raw, (string)($order['currency'] ?? '')) - $raw;
        if ($rounding === 0) return [0, 0];
        [$line, $largest, $fits] = [0, 0, false];
        foreach ($shippedLines as $id => [$slice, $rest]) {
            $covered = $rounding > 0 || $rest >= -$rounding;
            if ($line === 0 || ($covered && !$fits) || ($covered === $fits && $slice > $largest)) [$line, $largest, $fits] = [$id, $slice, $covered];
        }
        return $rounding <= $largest ? [$line, $rounding] : [0, 0];
    }

    /**
     * R21: gross of the goods one parcel carries, each order line's discounted gross sliced by its units in the parcel
     * (a bundle unit once each of its components is in it). The cash on delivery a parcel collects (ShippingService).
     * R75 (review round 33, low 14): a line's slice of the parcel is its slice of this and the earlier parcels (by id) less
     * that of the earlier ones, so the parcels of a line together collect its shipped slice exactly, the slice
     * unshippedGross() and the credit notes leave to the shipped units. Was: each parcel's units sliced alone, rounded
     * down: A 29,90 € x2 at 15 % off (50,83 €) in two parcels collected 50,82 €, the rest cancelled was charged 1 cent
     * more than its closing credit note credited, and the documents' exact payment was booked as a 1-cent refund.
     */
    public static function parcelGoodsGross(array $order, int $shipmentId): int {
        $stmt = Db::get()->prepare("SELECT id FROM shipments WHERE order_id = ? AND store_id = ? AND id <= ? AND status <> 'cancelled' ORDER BY id");
        $stmt->execute([(int)$order['id'], StoreContext::current()->id(), $shipmentId]);
        $earlier = array_values(array_diff(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), [$shipmentId]));
        $units = static function (array $shipmentIds): array {
            $bySku = [];
            foreach (self::shipmentItems($shipmentIds) as $rows) {
                foreach ($rows as $row) $bySku[(int)$row['order_item_id']][(string)$row['sku']] = ($bySku[(int)$row['order_item_id']][(string)$row['sku']] ?? 0) + (int)$row['quantity'];
            }
            return $bySku;
        };
        [$before, $upTo] = [$units($earlier), $units([...$earlier, $shipmentId])];
        $items = Orders::items((int)$order['id']);
        $lines = self::lineGrosses($order, $items);
        $slice = static function (array $item, array $quantities) use ($lines): int {
            if ($quantities === []) return 0;
            $ordered = max(1, (int)$item['quantity']);
            $whole = $ordered;
            foreach (Inventory::reservationLines($item) as $line) {
                $whole = min($whole, intdiv($quantities[(string)$line['sku']] ?? 0, max(1, (int)($line['quantity_per_bundle'] ?? 1))));
            }
            return intdiv($lines[(int)$item['id']] * $whole, $ordered);
        };
        $gross = 0;
        foreach ($items as $item) $gross += $slice($item, $upTo[(int)$item['id']] ?? []) - $slice($item, $before[(int)$item['id']] ?? []);
        return $gross;
    }

    /** R21: every allocated unit of the order is in an active parcel (planned or shipped) and nothing waits for stock. */
    public static function fullyInParcels(int $orderId): bool {
        foreach (self::shippable($orderId) as $group) {
            foreach ($group['lines'] as $line) if ($line['remaining'] > 0) return false;
        }
        $stmt = Db::get()->prepare('SELECT COALESCE(SUM(backordered_qty), 0) FROM order_items WHERE order_id = :order');
        $stmt->execute([':order' => $orderId]);
        return (int)$stmt->fetchColumn() === 0;
    }

    /**
     * R73 (review round 31, low 15): per order item id, [units shipped, gross of the shipped slice] (the slice unshippedGross()
     * leaves out). The best sellers count a cancelled order's shipped part only.
     * @return array<int, array{0: int, 1: int}>
     */
    public static function shippedSlices(array $order): array {
        $items = Orders::items((int)$order['id']);
        $lines = self::lineGrosses($order, $items);
        $slices = [];
        foreach ($items as $item) {
            [$shipped, $whole] = self::shippedShare($item);
            $slices[(int)$item['id']] = [self::shippedUnits($item), intdiv($lines[(int)$item['id']] * $shipped, $whole)];
        }
        return $slices;
    }

    /** Each order line's discounted gross by order item id: the financial snapshot (as credit notes slice it), else its total. */
    private static function lineGrosses(array $order, array $items): array {
        $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $components = is_array($snapshot) ? array_values(array_filter((array)($snapshot['components'] ?? []),
            static fn($component): bool => is_array($component) && ($component['type'] ?? '') === 'product')) : [];
        if (count($components) !== count($items)) $components = [];
        $lines = [];
        foreach (array_values($items) as $position => $item) $lines[(int)$item['id']] = (int)($components[$position]['gross'] ?? $item['total']);
        return $lines;
    }

    /** Cancel the order's planned (not yet shipped) shipments: an order cancellation releases their stock. */
    public static function cancelPlanned(int $orderId): void {
        foreach (self::shipments($orderId) as $shipment) {
            if ($shipment['status'] === 'planned') self::cancel((int)$shipment['id']);
        }
    }

    public static function refreshOrderItemStatuses(int $orderId): void {
        $db = Db::get();
        foreach (Orders::items($orderId) as $item) {
            $stmt = $db->prepare("SELECT COALESCE(SUM(si.quantity), 0)
                FROM shipment_items si JOIN shipments s ON s.id = si.shipment_id
                WHERE s.order_id = :order AND si.order_item_id = :item AND si.status = 'shipped'");
            $stmt->execute([':order' => $orderId, ':item' => (int)$item['id']]);
            $shipped = (int)$stmt->fetchColumn();
            $expected = 0;
            foreach (Inventory::reservationLines($item) as $line) {
                foreach ($line['allocations'] ?? [] as $allocation) {
                    if (in_array(($allocation['status'] ?? 'reserved'), ['reserved', 'legacy_variant'], true)) {
                        $expected += (int)$allocation['qty'];
                    }
                }
            }
            $backordered = (int)($item['backordered_qty'] ?? 0);
            $status = $shipped >= $expected && $backordered === 0
                ? 'fulfilled'
                : ($shipped > 0 ? 'partially_fulfilled' : ($backordered > 0 ? 'backordered' : 'unfulfilled'));
            $db->prepare('UPDATE order_items SET fulfillment_status = :status WHERE id = :id')
                ->execute([':status' => $status, ':id' => (int)$item['id']]);
        }
    }
}

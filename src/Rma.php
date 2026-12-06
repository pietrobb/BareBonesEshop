<?php
/**
 * BareBones Shop — RMA / Returns
 *
 * A return request (RMA) is opened by a customer against a *delivered* order and
 * then moved through a lifecycle by an admin:
 *
 *   requested → approved → received → refunded
 *             ↘ rejected            (terminal)
 *
 * create() enforces that the order is delivered and (when a customer id is given)
 * owned by that customer, and that only one open RMA exists per order at a time.
 * setStatus() guards every transition against the ALLOWED map.
 */
class Rma {

    public const STATUSES = ['requested', 'approved', 'received', 'rejected', 'refunded'];

    public const DEFAULT_RETURN_WINDOW_DAYS = 14;

    /** Non-terminal statuses — an order with one of these has an "open" return. */
    private const OPEN_STATUSES = ['requested', 'approved', 'received'];

    /** Permitted status transitions (current => [allowed next, ...]). */
    private const ALLOWED = [
        'requested' => ['approved', 'rejected'],
        'approved'  => ['received', 'rejected'],
        'received'  => ['refunded'],
        'rejected'  => [],
        'refunded'  => [],
    ];

    /**
     * SQL condition on an item refund aliased `r`: its credit note counts for the units it lists (they cannot be credited,
     * refunded or exchanged again). A pending or succeeded refund, and R35 (medium 1) a released one (failed, credit note
     * reversed) the provider paid out after all (coverReleasedRefund() noted its refund id; the money is booked under it).
     */
    public const LIVE_REFUND_SQL = "(r.status IN ('pending','succeeded') OR (r.status='failed' AND r.payment_reference IS NOT NULL AND r.payment_reference<>''
        AND EXISTS (SELECT 1 FROM payment_transactions lt WHERE lt.order_id=r.order_id AND lt.store_id=r.store_id AND lt.provider_ref=r.payment_reference
            AND lt.status IN ('partially_refunded','refunded','refund_succeeded') AND lt.amount>0
            AND lt.provider_ref<>COALESCE((SELECT lo.payment_id FROM orders lo WHERE lo.id=r.order_id),''))))";

    /**
     * Open a return request for an order.
     *
     * @param int      $orderId    Order the return is for.
     * @param int|null $customerId When > 0, the order must belong to this customer.
     * @param string   $reason     Free-text reason (required).
     * @param array    $items      [order_item_id => qty, ...] map of lines to return.
     * @return array [success, rma_id|null, error|null]. Errors are stable strings:
     *               invalid_order, order_not_returnable, not_owner, return_window_closed,
     *               reason_required, no_items, rma_exists, iban_required, iban_invalid.
     * @param ?string  $refundIban R65 (review round 25, medium 8): the customer's IBAN for the payout of an order paid
     *               back by hand (ManualRefundPayout); null when the form did not ask for it (a shop's older theme copy).
     *               R68: no longer the IBAN of a withdrawal statement of the order (each statement opens its own return).
     * @param ?int     $ownerId    R66: the account the return opened for it belongs to (a withdrawal statement opens it): stored
     *               without the customer's checks and acknowledgement, which the statement had.
     * @param ?string  $ibanSource R68: where the IBAN came from (ManualRefundPayout::SOURCE_*); by default the customer's
     *               account for a customer's return, else the admin.
     * @param int      $refusedParcel R76: the refused parcel whose goods came back (openRefusedParcel()); 0 for any other.
     */
    public static function create(int $orderId, ?int $customerId, string $reason, array $items, ?string $refundIban = null, ?int $ownerId = null, ?string $ibanSource = null, int $refusedParcel = 0): array {
        if ($orderId <= 0) {
            return [false, null, 'invalid_order'];
        }
        $order = Orders::byId($orderId);
        if (!$order) {
            return [false, null, 'invalid_order'];
        }
        // A cancelled order may have shipped part of its goods first: those units come back through RMA.
        $cancelled = ($order['status'] ?? '') === 'cancelled';
        // R66 (capability review of M9): a parcel refused after a withdrawal came back ("returned"); the shop (not the
        // customer: the goods are back already) opens the withdrawn lines' return carrying the refund IBAN.
        $refusedBack = ($order['status'] ?? '') === 'returned' && ($customerId === null || $customerId <= 0);
        // R76 (review round 34): a refused parcel's goods came back whatever the order's status (openRefusedParcel()).
        if (($order['status'] ?? '') !== 'delivered' && !$cancelled && !$refusedBack && $refusedParcel <= 0) {
            return [false, null, 'order_not_returnable'];
        }
        if ($customerId !== null && $customerId > 0
            && (int)($order['customer_id'] ?? 0) !== $customerId) {
            return [false, null, 'not_owner'];
        }
        // A customer returns within the window; the merchant may still open a return later (warranty, goodwill).
        if ($customerId !== null && $customerId > 0 && !self::withinReturnWindow($order)) {
            return [false, null, 'return_window_closed'];
        }
        // R54 (review round 19, low): without bidi controls (Security::plainText()).
        $reason = Security::typedText($reason);
        if ($reason === '') {
            return [false, null, 'reason_required'];
        }
        // R69 (review round 28, low): a Czech or Slovak account in its domestic form too (ManualRefundPayout::ibanFromInput()).
        $iban = ManualRefundPayout::ibanFromInput((string)$refundIban);
        if ($iban !== '' && !BankTransferInstructions::validIban($iban)) return [false, null, 'iban_invalid'];
        // R68 (review round 27, low L1): a return no longer takes over the IBAN of the order's withdrawal statements: each
        // statement opens the return of its own lines carrying its IBAN (Withdrawal::openWithdrawnReturn()). Was: the
        // customer's own return opened between delivery and that job took it, and the withdrawn lines got no return.
        if ($iban === '' && $refundIban !== null && ManualRefundPayout::paysOutMoney($order)) return [false, null, 'iban_required'];
        // R68 (review round 27, low L6): where the IBAN came from; one typed on the public withdrawal form is used for a
        // payout only once the customer confirmed it through the e-mailed link (ManualRefundPayout::ibanUsable()).
        // R76 (review round 34, medium 2): the customer's return (account, or a withdrawal statement's) holds goods received.
        $customersGoods = ($customerId ?? 0) > 0 || ($ownerId ?? 0) > 0
            || in_array($ibanSource, [ManualRefundPayout::SOURCE_WITHDRAWAL_FORM, ManualRefundPayout::SOURCE_LINK], true);
        $ibanSource = $iban === '' ? null : ($ibanSource ?? ($customerId !== null && $customerId > 0 ? ManualRefundPayout::SOURCE_ACCOUNT : ManualRefundPayout::SOURCE_ADMIN));
        $sourced = Db::hasColumn('rma_requests', 'iban_source');
        // Multiple partial RMAs may be open at once. Quantity is reserved by all
        // non-rejected requests so concurrent requests cannot over-claim a line:
        // the claimed quantities are read and the new claim written in one transaction,
        // serialised per order by the order row lock (SQLite serialises writers itself).
        $db = Db::get();
        $rmaNumber = self::generateNumber($orderId);

        $db->beginTransaction();
        try {
            if (Db::isMysql()) {
                $db->prepare('SELECT id FROM orders WHERE id = ? FOR UPDATE')->execute([$orderId]);
            }
            // Resolve which order_items are being returned and clamp quantities.
            $orderItems = [];
            $waived = $customerId !== null && $customerId > 0 ? Withdrawal::waivedItemIds($orderId) : [];
            foreach (Orders::items($orderId) as $oi) {
                if (!isset($waived[(int)$oi['id']])) $orderItems[(int)$oi['id']] = $oi;
            }
            $selected = self::normalizeItems($orderId, $items, $orderItems, $cancelled || $refusedParcel > 0,
                $customersGoods ? self::customerCap($order, $orderItems) : null);
            if (!$selected) {
                $db->rollBack();
                return [false, null, 'no_items'];
            }

            $ins = $db->prepare(
                "INSERT INTO rma_requests
                    (store_id, rma_number, order_id, customer_id, status, reason, refund_iban" . ($sourced ? ', iban_source, iban_confirmed_at' : '') . ")
                 VALUES (?, ?, ?, ?, 'requested', ?, ?" . ($sourced ? ', ?, ?' : '') . ")"
            );
            $ins->execute(array_merge([StoreContext::current()->id(), $rmaNumber, $orderId, $customerId ?: ($ownerId ?: null), $reason, $iban !== '' ? $iban : null],
                $sourced ? [$ibanSource, $ibanSource !== null && $ibanSource !== ManualRefundPayout::SOURCE_WITHDRAWAL_FORM ? gmdate('Y-m-d H:i:s') : null] : []));
            $rmaId = (int)$db->lastInsertId();
            if ($refusedParcel > 0) $db->prepare('UPDATE rma_requests SET shipment_id = ? WHERE id = ?')->execute([$refusedParcel, $rmaId]);

            // R76 (review round 34, medium 1-2): cash on delivery is paid by parcel. Which returned units came in a delivered
            // parcel (paid at the door, paid out) is recorded now, as the parcels stand when the goods come back
            // (ManualRefundPayout::paidPlaces()); the rest lowers what the order owes. Was: decided when credited, by the
            // parcels delivered by then. Capability review 810: the units of a parcel still on its way are bound to it
            // (rma_item_parcels) and decided when credited by how it ended. Was: recorded unpaid for good.
            $paid = null;
            $onTheWay = [];
            if (Db::hasColumn('rma_items', 'paid_quantity') && OrderWorkflow::isCashOnDelivery($order) && ManualRefundPayout::paidBackByHand($order)) {
                $byLine = [];
                foreach ($selected as $sel) $byLine[(int)$sel['order_item']['id']] = ($byLine[(int)$sel['order_item']['id']] ?? 0) + (int)$sel['qty'];
                ['paid' => $paid, 'parcels' => $onTheWay] = ManualRefundPayout::paidPlaces($orderId, $byLine, $customersGoods, $refusedParcel > 0);
                if (!Db::tableExists('rma_item_parcels')) $onTheWay = [];
            }
            $boundIns = $onTheWay === [] ? null : $db->prepare('INSERT INTO rma_item_parcels (rma_item_id, shipment_id, quantity) VALUES (?, ?, ?)');
            $itemIns = $db->prepare(
                "INSERT INTO rma_items
                    (rma_id, order_item_id, product_id, sku, name, quantity" . ($paid !== null ? ', paid_quantity' : '') . ")
                 VALUES (?, ?, ?, ?, ?, ?" . ($paid !== null ? ', ?' : '') . ")"
            );
            foreach ($selected as $sel) {
                $oi = $sel['order_item'];
                $take = $paid === null ? [] : [min((int)$sel['qty'], $paid[(int)$oi['id']] ?? 0)];
                if ($paid !== null) $paid[(int)$oi['id']] = ($paid[(int)$oi['id']] ?? 0) - $take[0];
                $itemIns->execute(array_merge([
                    $rmaId,
                    (int)$oi['id'],
                    isset($oi['product_id']) ? (int)$oi['product_id'] : null,
                    (string)($oi['sku'] ?? ''),
                    (string)($oi['name'] ?? ''),
                    $sel['qty'],
                ], $take));
                if ($boundIns !== null) {
                    $rmaItemId = (int)$db->lastInsertId();
                    foreach ($onTheWay[(int)$oi['id']] ?? [] as $shipment => $units) $boundIns->execute([$rmaItemId, $shipment, $units]);
                    unset($onTheWay[(int)$oi['id']]);
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        // R50 (review round 20, medium): a customer's return request is confirmed to them on a durable medium and the
        // merchant is told (neither got an e-mail; the request waited unseen in the admin queue).
        if ($customerId !== null && $customerId > 0) {
            // R74 (capability review 803, low 19's sibling): refused, rate-limited or only logged, the acknowledgement is sent
            // again by its job (was: sent once inline, never again).
            $acknowledged = self::acknowledge($rmaId);
            if ($acknowledged !== null) WorkerJobs::retryCustomerMail('rma_received_mail', ['order_id' => $orderId, 'rma_id' => $rmaId], $acknowledged);
            JobQueue::push('merchant_notify', ['order_id' => $orderId, 'event' => 'return:' . $rmaId], 6);
        }
        return [true, $rmaId, null];
    }

    /**
     * R76 (review round 34, medium 2, note): the admin's "refused parcel came back": the return of exactly the units of
     * shipped parcel $shipmentId whose delivery failed (tracking 'failed'), opened approved (the goods are back, the
     * customer is not asked to send anything) and bound to the parcel (rma_requests.shipment_id). None of its units was
     * paid (rma_items.paid_quantity 0): credited, they lower what the order owes; nothing is paid out. Was: no way for the
     * admin to open one, so a guest's refused parcel never lowered the debt and a customer's own return of it was guessed.
     * @return array{0: bool, 1: ?int, 2: ?string} [opened, rma id, error: not_found, not_refused, rma_exists, no_items]
     */
    public static function openRefusedParcel(int $orderId, int $shipmentId, string $reason): array {
        $db = Db::get();
        $parcel = $db->prepare("SELECT status, tracking_status FROM shipments WHERE id = ? AND order_id = ? AND store_id = ?");
        $parcel->execute([$shipmentId, $orderId, StoreContext::current()->id()]);
        $row = $parcel->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [false, null, 'not_found'];
        if ($row['status'] !== 'shipped' || $row['tracking_status'] !== 'failed') return [false, null, 'not_refused'];
        if (self::refusedParcelReturn($shipmentId) !== null) return [false, null, 'rma_exists'];
        [$ok, $rmaId, $error] = self::create($orderId, null, $reason, self::parcelUnits($orderId, [$shipmentId]), null, null, null, $shipmentId);
        if (!$ok) return [false, null, $error];
        $db->prepare("UPDATE rma_requests SET status = 'approved', updated_at = " . Db::now() . " WHERE id = ? AND store_id = ? AND status = 'requested'")
            ->execute([(int)$rmaId, StoreContext::current()->id()]);
        AuditLog::log('rma_status', (int)$rmaId, null, 'approved', 'Refused parcel #' . $shipmentId . ' came back');
        return [true, (int)$rmaId, null];
    }

    /**
     * R76: units of each order line the given parcels carried ([order item id => units]); a bundle ships its components,
     * counted as Fulfillment::shippedUnits() does.
     * @param list<int> $shipmentIds
     * @return array<int, int>
     */
    private static function parcelUnits(int $orderId, array $shipmentIds): array {
        $skus = [];
        foreach (Fulfillment::shipmentItems($shipmentIds) as $parcelItems) {
            foreach ($parcelItems as $item) {
                $skus[(int)$item['order_item_id']][(string)$item['sku']] = ($skus[(int)$item['order_item_id']][(string)$item['sku']] ?? 0) + (int)$item['quantity'];
            }
        }
        $items = [];
        foreach ($skus === [] ? [] : Orders::items($orderId) as $orderItem) {
            $shipped = $skus[(int)$orderItem['id']] ?? [];
            if ($shipped === []) continue;
            $units = 0;
            foreach (Inventory::reservationLines($orderItem) as $line) {
                $perUnit = max(1, (int)($line['quantity_per_bundle'] ?? 1));
                $units = max($units, intdiv(($shipped[(string)$line['sku']] ?? 0) + $perUnit - 1, $perUnit));
            }
            $items[(int)$orderItem['id']] = min((int)$orderItem['quantity'], $units);
        }
        return $items;
    }

    /**
     * R76 (review round 34, medium 2): how many more units of each line the customer may return ([order item id => units]):
     * the goods received, less those the customer's returns hold already. Never a refused parcel's units (they come back
     * to the shop, "refused parcel came back"). A parcel still on its way (tracking lags, or the carrier reports none) is
     * the customer's to return: its units are bound to it (ManualRefundPayout::paidPlaces()), paid out once it is
     * delivered (capability review 810: was only the delivered parcels' units of a cash-on-delivery order cancelled after
     * parts shipped). Was: the customer could return a refused parcel's unit, taken for one received and paid out.
     * @return array<int, int>
     */
    private static function customerCap(array $order, array $orderItems): array {
        $orderId = (int)($order['id'] ?? 0);
        $cancelled = ($order['status'] ?? '') === 'cancelled';
        $db = Db::get();
        $parcels = $db->prepare("SELECT id FROM shipments WHERE order_id = ? AND store_id = ? AND status = 'shipped' AND tracking_status = 'failed'");
        $parcels->execute([$orderId, StoreContext::current()->id()]);
        $parcelUnits = self::parcelUnits($orderId, array_map('intval', $parcels->fetchAll(PDO::FETCH_COLUMN)));
        $held = $db->prepare("SELECT ri.order_item_id, SUM(ri.quantity) FROM rma_items ri JOIN rma_requests rr ON rr.id = ri.rma_id
            WHERE rr.order_id = ? AND rr.store_id = ? AND rr.status <> 'rejected' AND COALESCE(rr.customer_id, 0) > 0 GROUP BY ri.order_item_id");
        $held->execute([$orderId, StoreContext::current()->id()]);
        $customers = array_map('intval', $held->fetchAll(PDO::FETCH_KEY_PAIR));
        $cap = [];
        foreach ($orderItems as $id => $orderItem) {
            $received = ($cancelled ? Fulfillment::shippedUnits($orderItem) : (int)$orderItem['quantity']) - ($parcelUnits[(int)$id] ?? 0);
            $cap[(int)$id] = max(0, $received - ($customers[(int)$id] ?? 0));
        }
        return $cap;
    }

    /** R76: the live (not rejected) return opened for refused parcel $shipmentId, or null. */
    public static function refusedParcelReturn(int $shipmentId): ?int {
        if (!Db::hasColumn('rma_requests', 'shipment_id')) return null;
        $stmt = Db::get()->prepare("SELECT id FROM rma_requests WHERE shipment_id = ? AND store_id = ? AND status <> 'rejected' ORDER BY id LIMIT 1");
        $stmt->execute([$shipmentId, StoreContext::current()->id()]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    /**
     * The return request as received and when, e-mailed to the customer on a durable medium. R74 (capability review 803):
     * built from the return's row, so its job (rma_received_mail) sends it again (WorkerJobs::retryCustomerMail()).
     * Null: nothing to send (unknown return). R75 (review round 33, low 12): nor an erased one (was: a job queued before the
     * erasure mailed the retained address the receipt, the erasure marker as its reason).
     */
    public static function acknowledge(int $rmaId): ?array {
        $rma = self::byId($rmaId);
        $order = $rma !== null ? Orders::byId((int)$rma['order_id']) : null;
        if ($rma === null || $order === null || trim((string)($rma['erased_at'] ?? '')) !== '') return null;
        $seller = InvoiceService::sellerIdentity($order);
        $locale = (string)($order['locale'] ?? '');
        $receivedAt = (string)$rma['created_at'];
        // R51 (low): a return within the withdrawal period (or after a timely withdrawal statement) needs no approval —
        // the e-mail no longer says "we will let you know whether the return is approved" there. As of the request.
        $withdrawal = self::withinWithdrawal($order, strtotime($receivedAt . ' UTC') ?: null);
        $provider = MailService::providerCode($order, $fellBack);
        $result = MailService::send('rma_received', (string)$order['customer_email'], $locale, [
            'within_withdrawal' => $withdrawal,
            'needs_approval' => !$withdrawal,
            'customer_name' => (string)$order['customer_name'],
            'order_number' => (string)$order['order_number'],
            'rma_number' => (string)$rma['rma_number'],
            'received_at' => ShopTime::stamp($receivedAt, $locale, (string)($order['store_id'] ?? '') ?: null),
            'items' => array_map(static fn(array $item): array => ['name' => (string)$item['name'], 'sku' => (string)$item['sku'],
                'quantity' => (int)$item['quantity']], self::items($rmaId)),
            'reason' => (string)$rma['reason'],
            'seller_name' => (string)($seller['name'] ?? ''),
            'seller_email' => (string)($seller['email'] ?? ''),
        ], (int)$order['id'], [], $provider);
        return ['fell_back' => $fellBack] + $result;
    }

    /** A return of $order within the withdrawal period (or after a timely withdrawal statement): it needs no approval. */
    public static function withinWithdrawal(array $order, ?int $now = null): bool {
        return Withdrawal::withinPeriod($order, $now) || Withdrawal::forOrder((int)$order['id']) !== [];
    }

    /**
     * Whether a customer may still return goods of $order: rma_return_window_days (default 14, the EU withdrawal
     * period; 0 = no limit) after its delivery. A cancelled order is never delivered: its shipped units count from
     * their latest carrier-reported delivery, else from their latest shipment. Any other order without a delivery date
     * (also none from the carrier) stays returnable only up to the withdrawal law's outer limit after the order.
     */
    public static function withinReturnWindow(array $order, ?int $now = null): bool {
        $days = (int)(Security::config()['rma_return_window_days'] ?? self::DEFAULT_RETURN_WINDOW_DAYS);
        if ($days <= 0) return true;
        $now ??= ShopTime::now();
        // A timely withdrawal statement leaves the consumer 14 more days to send the goods back (2011/83/EU art. 14(1)).
        foreach (Withdrawal::forOrder((int)($order['id'] ?? 0)) as $statement) {
            $at = strtotime((string)$statement['received_at'] . ' UTC');
            if ($at !== false && $now <= Withdrawal::periodEnd($at, Withdrawal::PERIOD_DAYS, $order)) return true;
        }
        $delivered = Withdrawal::receivedAt($order);
        if ($delivered === false && ($order['status'] ?? '') === 'cancelled') {
            $stmt = Db::get()->prepare('SELECT MAX(shipped_at) FROM shipments WHERE order_id = ? AND shipped_at IS NOT NULL');
            $stmt->execute([(int)($order['id'] ?? 0)]);
            $shippedAt = (string)($stmt->fetchColumn() ?: '');
            $delivered = $shippedAt === '' ? false : strtotime($shippedAt . ' UTC');
        }
        if ($delivered === false) return Withdrawal::withinUndatedLimit($order, $days, $now);
        return $now <= Withdrawal::periodEnd($delivered, $days, $order);
    }

    /**
     * Move an RMA to a new status. Returns false if the id is unknown or the
     * transition is not permitted by the ALLOWED map.
     */
    public static function setStatus(int $rmaId, string $newStatus, string $adminNote = ''): bool {
        if ($rmaId <= 0 || !in_array($newStatus, self::STATUSES, true)) {
            return false;
        }
        $current = self::byId($rmaId);
        if (!$current) {
            return false;
        }
        $from = (string)$current['status'];
        if (!in_array($newStatus, self::ALLOWED[$from] ?? [], true)) {
            return false;
        }
        $now = Db::isSqlite() ? "datetime('now')" : 'NOW()';
        $sql = "UPDATE rma_requests SET status = ?, updated_at = {$now}";
        $params = [$newStatus];
        if ($adminNote !== '') {
            $sql .= ", admin_note = ?";
            $params[] = $adminNote;
        }
        // R68 (review round 27, low L5): compare-and-set on the status read above. Was: approve and reject sent at once both
        // passed the check, both wrote, and the customer got "approved" and "rejected".
        $sql .= " WHERE id = ? AND store_id = ? AND status = ?";
        $params[] = $rmaId;
        $params[] = StoreContext::current()->id();
        $params[] = $from;
        $stmt = Db::get()->prepare($sql);
        if (!$stmt->execute($params) || $stmt->rowCount() === 0) return false;
        if (in_array($newStatus, ['approved', 'rejected'], true)) self::notifyDecision($current, $newStatus, $adminNote);
        if ($newStatus === 'rejected') ManualRefundPayout::forgetErasedIban($rmaId);
        return true;
    }

    /**
     * R66 (review 26, low): the customer is e-mailed the decision on a return request — approved (send the goods to the
     * seller's address) or rejected (with the admin's note). Was: rma_received promised "we will let you know", then
     * nothing came; the customer saw the decision only in the account, a guest never.
     */
    private static function notifyDecision(array $rma, string $status, string $adminNote): void {
        $order = Orders::byId((int)$rma['order_id']);
        if ($order === null || trim((string)($order['customer_email'] ?? '')) === '') return;
        $seller = ConsumerNotice::mailVars($order);
        JobQueue::push('email_send', ['template' => 'rma_' . $status, 'to' => (string)$order['customer_email'], 'locale' => (string)($order['locale'] ?? ''),
            'order_id' => (int)$order['id'], 'vars' => [
                'rma_number' => (string)$rma['rma_number'],
                // R68 (review round 27, low L5): the goods of a refused parcel are back already: nothing to send.
                'goods_back' => ($order['status'] ?? '') === 'returned',
                'admin_note' => $adminNote !== '' ? $adminNote : (string)($rma['admin_note'] ?? ''),
                'seller_name' => $seller['seller_name'], 'seller_address' => $seller['seller_address'], 'seller_email' => $seller['seller_email'],
            ]], 4);
    }

    public static function byId(int $id): ?array {
        $stmt = Db::get()->prepare("SELECT * FROM rma_requests WHERE id = ? AND store_id = ?");
        $stmt->execute([$id, StoreContext::current()->id()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Line items attached to an RMA. */
    public static function items(int $rmaId): array {
        $stmt = Db::get()->prepare(
            "SELECT ri.* FROM rma_items ri JOIN rma_requests rr ON rr.id = ri.rma_id
             WHERE ri.rma_id = ? AND rr.store_id = ? ORDER BY ri.id"
        );
        $stmt->execute([$rmaId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** All RMAs for a customer, newest first. */
    public static function forCustomer(int $customerId): array {
        $stmt = Db::get()->prepare(
            "SELECT * FROM rma_requests WHERE customer_id = ? AND store_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$customerId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** All RMAs for an order, newest first. */
    public static function forOrder(int $orderId): array {
        $stmt = Db::get()->prepare(
            "SELECT * FROM rma_requests WHERE order_id = ? AND store_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Order lines with the quantity not already claimed by a non-rejected RMA. */
    public static function returnableItems(int $orderId): array {
        $items = Orders::items($orderId);
        $stmt = Db::get()->prepare("SELECT ri.order_item_id, COALESCE(SUM(ri.quantity),0) AS claimed
            FROM rma_items ri JOIN rma_requests rr ON rr.id=ri.rma_id
            WHERE rr.order_id=:order AND rr.store_id=:store AND rr.status!='rejected'
            GROUP BY ri.order_item_id");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id()]);
        $claimed = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $claimed[(int)$row['order_item_id']] = (int)$row['claimed'];
        $waived = Withdrawal::waivedItemIds($orderId);
        // R74 (review round 32, low 13): of a cancelled order only the units that shipped, as create() takes them (was: the
        // account offered every unit ordered, also the cancelled ones that never left).
        $shippedOnly = (string)(Orders::byId($orderId)['status'] ?? '') === 'cancelled';
        // R76 (review round 34, medium 2): the customer's return holds goods received (customerCap()), as create() takes it.
        $cap = self::customerCap((array)Orders::byId($orderId), array_column($items, null, 'id'));
        $result = [];
        foreach ($items as $item) {
            if (isset($waived[(int)$item['id']])) continue;
            $ordered = $shippedOnly ? Fulfillment::shippedUnits($item) : (int)$item['quantity'];
            $item['returnable_quantity'] = min(max(0, $ordered - ($claimed[(int)$item['id']] ?? 0)), $cap[(int)$item['id']] ?? 0);
            if ($item['returnable_quantity'] > 0) $result[] = $item;
        }
        return $result;
    }

    /**
     * R68 (review round 27, M7a): per order line, the units its returns brought back and refunded (credited by a live item
     * credit note or counted as refunded, whichever is more).
     * @return array<int, int>
     */
    public static function unitsBack(int $orderId): array {
        $stmt = Db::get()->prepare("SELECT ri.order_item_id, ri.refunded_quantity,
                COALESCE((SELECT SUM(cni.quantity) FROM credit_note_items cni JOIN order_refunds r ON r.id = cni.refund_id
                    WHERE cni.rma_item_id = ri.id AND " . self::LIVE_REFUND_SQL . "), 0) AS credited
            FROM rma_items ri JOIN rma_requests q ON q.id = ri.rma_id WHERE q.order_id = :order AND q.store_id = :store");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id()]);
        $units = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $units[(int)$row['order_item_id']] = ($units[(int)$row['order_item_id']] ?? 0) + max((int)$row['refunded_quantity'], (int)$row['credited']);
        }
        return $units;
    }

    /** The newest open (non-terminal) RMA for an order, or null. */
    public static function openForOrder(int $orderId): ?array {
        $ph = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        $stmt = Db::get()->prepare(
            "SELECT * FROM rma_requests
             WHERE order_id = ? AND store_id = ? AND status IN ({$ph})
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute(array_merge([$orderId, StoreContext::current()->id()], self::OPEN_STATUSES));
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Admin moderation queue: all RMAs (optionally a single status), newest first. */
    public static function all(int $limit = 200, ?string $status = null): array {
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $stmt = Db::get()->prepare(
                "SELECT * FROM rma_requests WHERE status = ? AND store_id = ? ORDER BY id DESC LIMIT ?"
            );
            $stmt->execute([$status, StoreContext::current()->id(), $limit]);
        } else {
            $stmt = Db::get()->prepare(
                "SELECT * FROM rma_requests WHERE store_id = ? ORDER BY id DESC LIMIT ?"
            );
            $stmt->execute([StoreContext::current()->id(), $limit]);
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Record a provider-created return label without exposing provider secrets. */
    public static function recordLabel(
        int $rmaId,
        string $provider,
        string $labelReference,
        string $idempotencyKey,
        ?string $trackingNumber = null,
        ?string $labelUrl = null
    ): array {
        if (!self::byId($rmaId)) throw new RuntimeException('RMA not found');
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $provider)
            || trim($labelReference) === '' || trim($idempotencyKey) === '') {
            throw new InvalidArgumentException('Return label identity is invalid');
        }
        if ($labelUrl !== null && $labelUrl !== ''
            && (!filter_var($labelUrl, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($labelUrl), 'https://'))) {
            throw new InvalidArgumentException('Return label URL must use HTTPS');
        }
        $stmt = Db::get()->prepare(Db::insertIgnore() . " INTO return_labels
            (store_id, rma_id, provider, label_reference, tracking_number, label_url, idempotency_key)
            VALUES (:store, :rma, :provider, :reference, :tracking, :url, :key)");
        $stmt->execute([
            ':store' => StoreContext::current()->id(), ':rma' => $rmaId, ':provider' => $provider,
            ':reference' => $labelReference, ':tracking' => $trackingNumber, ':url' => $labelUrl,
            ':key' => $idempotencyKey,
        ]);
        $lookup = Db::get()->prepare('SELECT * FROM return_labels WHERE store_id = :store AND idempotency_key = :key');
        $lookup->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey]);
        $label = $lookup->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($label['rma_id'] ?? 0) !== $rmaId || (string)($label['provider'] ?? '') !== $provider
            || (string)($label['label_reference'] ?? '') !== $labelReference) {
            throw new LogicException('Return label idempotency key was reused with different input');
        }
        return $label;
    }

    /** Receive partial quantities and apply an explicit stock disposition once. */
    public static function receive(int $rmaId, array $decisions, string $idempotencyKey, string $note = ''): bool {
        $rma = self::byId($rmaId);
        if (!$rma || !in_array((string)$rma['status'], ['approved', 'received'], true)) {
            throw new LogicException('RMA is not ready to receive');
        }
        if ($idempotencyKey === '' || !$decisions) throw new InvalidArgumentException('Receipt decisions and idempotency key are required');
        // R65 (review round 25, M2): on its own it runs again after a deadlock, as checkout does.
        return Db::retryDeadlocks(static fn(): bool => self::receiveWithin($rmaId, $decisions, $idempotencyKey, $note));
    }

    /** receive() in the open transaction. */
    private static function receiveWithin(int $rmaId, array $decisions, string $idempotencyKey, string $note): bool {
        $db = Db::get();
        // Status and received quantities are re-read inside the transaction (row-locked on MySQL),
        // so two concurrent receipts cannot both pass the "exceeds requested quantity" check.
        $rma = self::lockedRma($rmaId);
        if (!$rma || !in_array((string)$rma['status'], ['approved', 'received'], true)) {
            throw new LogicException('RMA is not ready to receive');
        }
        $items = [];
        $lines = $db->prepare('SELECT * FROM rma_items WHERE rma_id = ? ORDER BY id' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $lines->execute([$rmaId]);
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $item) $items[(int)$item['id']] = $item;
        // R65 (review round 25, M2): the stock rows of every line received locked up front in checkout's order
        // (Inventory::lockOrderSkus()). Was: restocked one by one in decision order, deadlocking with checkouts.
        $receivedLines = [];
        foreach (array_keys($decisions) as $rmaItemId) {
            if (isset($items[(int)$rmaItemId])) $receivedLines[(int)$items[(int)$rmaItemId]['order_item_id']] = true;
        }
        Inventory::lockOrderSkus(array_values(array_filter(Orders::items((int)$rma['order_id']),
            static fn(array $orderItem): bool => isset($receivedLines[(int)$orderItem['id']]))));
        $changed = false;
        foreach ($decisions as $rmaItemId => $decision) {
            $rmaItemId = (int)$rmaItemId;
            if (!isset($items[$rmaItemId])) throw new InvalidArgumentException('RMA item does not belong to request');
            $quantity = (int)($decision['quantity'] ?? 0);
            $disposition = (string)($decision['disposition'] ?? '');
            if ($quantity <= 0 || !in_array($disposition, ['restock', 'discard', 'repair'], true)) {
                throw new InvalidArgumentException('Invalid return receipt decision');
            }
            $item = $items[$rmaItemId];
            $claim = $db->prepare(Db::insertIgnore() . " INTO return_receipts
                (store_id, rma_id, rma_item_id, quantity, disposition, note, idempotency_key)
                VALUES (:store, :rma, :item, :quantity, :disposition, :note, :key)");
            $claim->execute([
                ':store' => StoreContext::current()->id(), ':rma' => $rmaId, ':item' => $rmaItemId,
                ':quantity' => $quantity, ':disposition' => $disposition, ':note' => $note, ':key' => $idempotencyKey,
            ]);
            if ($claim->rowCount() === 0) {
                $replay = $db->prepare('SELECT rma_id, quantity, disposition FROM return_receipts WHERE store_id=:store AND idempotency_key=:key AND rma_item_id=:item');
                $replay->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey, ':item' => $rmaItemId]);
                $prior = $replay->fetch(PDO::FETCH_ASSOC);
                if (!$prior || (int)$prior['rma_id'] !== $rmaId || (int)$prior['quantity'] !== $quantity || (string)$prior['disposition'] !== $disposition) {
                    throw new LogicException('Receipt idempotency key was reused with different input');
                }
                continue;
            }
            if ((int)$item['received_quantity'] + $quantity > (int)$item['quantity']) {
                throw new LogicException('Receipt exceeds requested quantity');
            }
            $restockedByOrder = self::orderRestockedShippedGoods((int)$rma['order_id']);
            if ($disposition !== 'restock' && $restockedByOrder) {
                // The order-level return put these units back on stock before they were inspected.
                Inventory::writeOffReturnedQuantity(self::orderItem((int)$rma['order_id'], (int)$item['order_item_id']), $quantity, "{$rmaId}:{$rmaItemId}:{$idempotencyKey}");
            }
            if ($disposition === 'restock') {
                $previous = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM return_receipts
                    WHERE store_id = :store AND rma_item_id IN (
                        SELECT ri.id FROM rma_items ri JOIN rma_requests rr ON rr.id = ri.rma_id
                        WHERE ri.order_item_id = :order_item AND rr.store_id = :store2
                    ) AND disposition = 'restock' AND NOT (rma_item_id = :item AND idempotency_key = :key)");
                $previous->execute([
                    ':store' => StoreContext::current()->id(), ':order_item' => (int)$item['order_item_id'],
                    ':store2' => StoreContext::current()->id(), ':item' => $rmaItemId, ':key' => $idempotencyKey,
                ]);
                $orderItem = self::orderItem((int)$rma['order_id'], (int)$item['order_item_id']);
                // The order-level return (status 'returned') already put its goods back on stock.
                if (!$restockedByOrder) Inventory::returnOrderItemQuantity($orderItem, $quantity, "{$rmaId}:{$rmaItemId}:{$idempotencyKey}", (int)$previous->fetchColumn());
            }
            $db->prepare("UPDATE rma_items SET received_quantity = received_quantity + :quantity,
                    disposition = CASE WHEN disposition IN ('pending', :same) THEN :same2 ELSE 'mixed' END
                WHERE id = :id")
                ->execute([':quantity' => $quantity, ':same' => $disposition, ':same2' => $disposition, ':id' => $rmaItemId]);
            $changed = true;
        }
        if ($changed) {
            $remaining = $db->prepare('SELECT COUNT(*) FROM rma_items WHERE rma_id = :rma AND received_quantity < quantity');
            $remaining->execute([':rma' => $rmaId]);
            if ((int)$remaining->fetchColumn() === 0) {
                $db->prepare("UPDATE rma_requests SET status = 'received', updated_at = " . Db::now() . " WHERE id = :id AND store_id = :store")
                    ->execute([':id' => $rmaId, ':store' => StoreContext::current()->id()]);
            }
            AuditLog::log('rma_receipt', $rmaId, null, ['idempotency_key' => $idempotencyKey], $note);
            Outbox::record(DomainEvents::STOCK_CHANGED, 'rma', $rmaId, ['rma_id' => $rmaId, 'order_id' => (int)$rma['order_id'], 'reason' => 'return.received']);
        }
        return $changed;
    }

    /** Reserve a received quantity for an auditable replacement workflow. */
    public static function createExchange(
        int $rmaId,
        int $rmaItemId,
        int $quantity,
        int $replacementProductId,
        ?int $replacementVariantId,
        string $idempotencyKey
    ): int {
        $rma = self::byId($rmaId);
        if (!$rma || !in_array((string)$rma['status'], ['received', 'refunded'], true)) throw new LogicException('RMA is not received');
        if ($quantity <= 0 || $idempotencyKey === '' || !Products::byId($replacementProductId)) throw new InvalidArgumentException('Exchange request is invalid');
        // The available quantity is checked and the exchange inserted in one transaction, with the
        // RMA locked on MySQL (receipts and credit notes take the same lock), so concurrent exchanges or
        // credit notes cannot both reserve the same units.
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $exchangeId = self::insertExchange($rmaId, $rmaItemId, $quantity, $replacementProductId, $replacementVariantId, $idempotencyKey);
            if ($own) $db->commit();
            return $exchangeId;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** RMA row for update inside a transaction: locked on MySQL; SQLite serialises writers itself. */
    private static function lockedRma(int $rmaId): ?array {
        $stmt = Db::get()->prepare('SELECT * FROM rma_requests WHERE id = ? AND store_id = ?' . (Db::isMysql() ? ' FOR UPDATE' : ''));
        $stmt->execute([$rmaId, StoreContext::current()->id()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function insertExchange(int $rmaId, int $rmaItemId, int $quantity, int $replacementProductId, ?int $replacementVariantId, string $idempotencyKey): int {
        $rma = self::lockedRma($rmaId);
        if (!$rma || !in_array((string)$rma['status'], ['received', 'refunded'], true)) throw new LogicException('RMA is not received');
        $stmt = Db::get()->prepare("SELECT ri.*,
                COALESCE((SELECT SUM(cni.quantity) FROM credit_note_items cni JOIN order_refunds r ON r.id=cni.refund_id WHERE cni.rma_item_id=ri.id AND " . self::LIVE_REFUND_SQL . "),0) AS credited,
                COALESCE((SELECT SUM(quantity) FROM return_exchanges re WHERE re.rma_item_id=ri.id AND re.store_id=:store2 AND re.status!='cancelled'),0) AS exchanged
            FROM rma_items ri JOIN rma_requests rr ON rr.id=ri.rma_id
            WHERE ri.id=:item AND ri.rma_id=:rma AND rr.store_id=:store");
        $stmt->execute([':item' => $rmaItemId, ':rma' => $rmaId, ':store' => StoreContext::current()->id(), ':store2' => StoreContext::current()->id()]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item || $quantity > (int)$item['received_quantity'] - max((int)$item['credited'], (int)$item['refunded_quantity']) - (int)$item['exchanged']) throw new LogicException('Exchange exceeds available received quantity');
        $insert = Db::get()->prepare(Db::insertIgnore() . " INTO return_exchanges
            (store_id, rma_id, rma_item_id, quantity, replacement_product_id, replacement_variant_id, idempotency_key)
            VALUES (:store, :rma, :item, :quantity, :product, :variant, :key)");
        $insert->execute([
            ':store' => StoreContext::current()->id(), ':rma' => $rmaId, ':item' => $rmaItemId,
            ':quantity' => $quantity, ':product' => $replacementProductId, ':variant' => $replacementVariantId, ':key' => $idempotencyKey,
        ]);
        $lookup = Db::get()->prepare('SELECT * FROM return_exchanges WHERE store_id=:store AND idempotency_key=:key');
        $lookup->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey]);
        $exchange = $lookup->fetch(PDO::FETCH_ASSOC);
        if (!$exchange || (int)$exchange['rma_id'] !== $rmaId || (int)$exchange['rma_item_id'] !== $rmaItemId
            || (int)$exchange['quantity'] !== $quantity || (int)$exchange['replacement_product_id'] !== $replacementProductId
            || ($exchange['replacement_variant_id'] === null ? null : (int)$exchange['replacement_variant_id']) !== $replacementVariantId) {
            throw new LogicException('Exchange idempotency key was reused with different input');
        }
        return (int)$exchange['id'];
    }

    /** Close a received return covered by a fully booked, fully credited order refund, without moving money again. */
    public static function settleAlreadyRefunded(int $rmaId): bool {
        $rma = self::byId($rmaId);
        if (!$rma) return false;
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            Orders::lockWithin((int)$rma['order_id']);
            $rma = self::lockedRma($rmaId);
            $order = $rma ? Orders::byId((int)$rma['order_id']) : null;
            $source = $order ? InvoiceService::byOrderId((int)$order['id']) : null;
            $covered = $rma && $rma['status'] === 'received' && $order && $source && $source['type'] === 'invoice' && $source['status'] === 'issued'
                && (int)$order['total'] > 0 && PaymentService::refundedAmount((int)$order['id']) >= PaymentService::chargedTotal($order);
            if ($covered) {
                $credits = $db->prepare("SELECT COALESCE(SUM(-total_gross),0) FROM invoices WHERE refers_to_invoice_id = ? AND type = 'credit_note' AND status = 'issued' AND store_id = ?");
                $credits->execute([(int)$source['id'], StoreContext::current()->id()]);
                $credited = (int)$credits->fetchColumn(); $credits->closeCursor();
                $pending = $db->prepare("SELECT COUNT(*) FROM order_refunds WHERE order_id = ? AND store_id = ? AND status = 'pending'");
                $pending->execute([(int)$order['id'], StoreContext::current()->id()]);
                $count = (int)$pending->fetchColumn(); $pending->closeCursor();
                $exchanges = $db->prepare("SELECT COUNT(*) FROM return_exchanges WHERE rma_id = ? AND store_id = ? AND status <> 'cancelled'");
                $exchanges->execute([$rmaId, StoreContext::current()->id()]);
                $exchanged = (int)$exchanges->fetchColumn(); $exchanges->closeCursor();
                $covered = $credited >= (int)$source['total_gross'] && $count === 0 && $exchanged === 0;
            }
            if ($covered) {
                $db->prepare('UPDATE rma_items SET refunded_quantity = received_quantity WHERE rma_id = ?')->execute([$rmaId]);
                $db->prepare("UPDATE rma_requests SET status = 'refunded', updated_at = " . Db::now() . ' WHERE id = ? AND store_id = ?')->execute([$rmaId, StoreContext::current()->id()]);
                AuditLog::log('rma_status', $rmaId, 'received', 'refunded', 'Settled by an already booked and credited full order refund');
                ManualRefundPayout::forgetErasedIban($rmaId); // R68 (M7c): closed, nothing more to pay out
            }
            if ($own) $db->commit();
            return (bool)$covered;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * R49 (review round 19, finding 3): money of the order returned outside its returns — a partial or whole refund from
     * the order page or the provider's dashboard: booked refunds no item refund accounts for (by key or provider refund
     * id), plus a requested refund still in flight. "Refunded" on a return then would pay the same goods a second time.
     * A balance: less what returns of the order already counted — closed without payout (rma_requests.outside_refund_applied)
     * or credited less it (credit_snapshot outside_applied of a live item refund).
     *
     * R51 (R49 open): a refund still in flight is not money returned (it may fail): a return waits for it instead
     * (refundInFlight()). The refund of a cancellation after a partial shipment paid for the goods that never shipped
     * (Fulfillment::unshippedGross()), not for the shipped goods a return brings back: it no longer lowers that return.
     * R55 (low): an item refund a GoPay/ThePay REFUNDED settled (no refund id) is referenced by the key of its booking.
     */
    public static function refundedOutsideReturns(int $orderId): int {
        if (!Orders::byId($orderId)) return 0;
        return max(0, array_sum(array_column(self::outsideRefunds($orderId), 1)) - self::outsideCounted($orderId)['total']);
    }

    /**
     * R56 (M3): what returns of the order counted of the money refunded outside them, in all and per VAT breakdown key
     * where they recorded it (since R56; '' is money without a credit note): closed without payout
     * (rma_requests.outside_refund_applied / outside_refund_keys) or credited less it (credit_snapshot outside_applied /
     * outside_applied_keys of a live item refund).
     * @return array{total: int, keys: array<string, int>}
     */
    public static function outsideCounted(int $orderId): array {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $counted = ['total' => 0, 'keys' => []];
        $add = static function (int $amount, mixed $keys) use (&$counted): void {
            $counted['total'] += $amount;
            foreach (is_array($keys) ? $keys : [] as $key => $value) $counted['keys'][(string)$key] = ($counted['keys'][(string)$key] ?? 0) + (int)$value;
        };
        $applied = $db->prepare('SELECT outside_refund_applied, outside_refund_keys FROM rma_requests WHERE order_id=:order AND store_id=:store AND outside_refund_applied > 0');
        $applied->execute([':order' => $orderId, ':store' => $store]);
        foreach ($applied->fetchAll(PDO::FETCH_ASSOC) as $row) $add((int)$row['outside_refund_applied'], json_decode((string)($row['outside_refund_keys'] ?? ''), true));
        $credits = $db->prepare("SELECT i.credit_snapshot FROM order_refunds r JOIN invoices i ON i.id=r.credit_note_id
            WHERE r.order_id=:order AND r.store_id=:store AND r.rma_id IS NOT NULL AND " . self::LIVE_REFUND_SQL);
        $credits->execute([':order' => $orderId, ':store' => $store]);
        foreach ($credits->fetchAll(PDO::FETCH_COLUMN) as $snapshot) {
            $data = json_decode((string)$snapshot, true) ?: [];
            $add((int)($data['outside_applied'] ?? 0), $data['outside_applied_keys'] ?? null);
        }
        return $counted;
    }

    /**
     * R56 (M3): the booked refunds of the order refundedOutsideReturns() counts, each [ledger key, amount].
     * @return list<array{0: string, 1: int}>
     */
    public static function outsideRefunds(int $orderId): array {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $cancelledAfterShipping = self::cancellationRefunded($orderId) && Fulfillment::unshippedGross($orderId) !== null;
        $stmt = $db->prepare("SELECT t.idempotency_key, t.amount FROM payment_transactions t
            WHERE t.order_id=:order AND t.store_id=:store AND t.status IN ('partially_refunded','refunded','refund_succeeded') AND t.amount>0
              AND " . PaymentService::goodsRefundSql('t.') . " AND t.idempotency_key <> :cancellation
              AND NOT EXISTS (SELECT 1 FROM order_refunds r WHERE r.order_id=t.order_id AND r.store_id=t.store_id
                  AND (r.idempotency_key=t.idempotency_key OR (r.payment_reference IS NOT NULL AND r.payment_reference<>''
                      AND (r.payment_reference=t.provider_ref OR r.payment_reference=t.idempotency_key))))");
        $stmt->execute([':order' => $orderId, ':store' => $store, ':cancellation' => $cancelledAfterShipping ? 'order_refund_' . $orderId : '']);
        return array_map(static fn(array $row): array => [(string)($row['idempotency_key'] ?? ''), (int)$row['amount']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** R51: a refund of the order requested and not booked yet; a return is settled once it is (refundedOutsideReturns()). */
    public static function refundInFlight(int $orderId): bool {
        $order = Orders::byId($orderId);
        return $order !== null && PaymentService::requestedRefundInFlight($order) > 0;
    }

    /** Whether the order-level refund (order_refund_<id>) was requested by the order's cancellation, not by its return. */
    private static function cancellationRefunded(int $orderId): bool {
        $stmt = Db::get()->prepare("SELECT 1 FROM payment_transactions WHERE order_id = :order AND store_id = :store AND idempotency_key = :key
            AND raw_response LIKE :reason LIMIT 1");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':key' => 'order_refund_request_' . $orderId,
            ':reason' => '%"reason":"order.cancelled"%']);
        $found = (bool)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $found;
    }

    /**
     * R49 (capability review of finding 3): [money refunded outside the order's returns that no return counted yet, what
     * "Refunded" on this received return then still pays], for the admin list.
     * @return array{0: int, 1: int}
     */
    public static function owedAfterOutside(int $rmaId, int $orderId): array {
        $outside = self::refundedOutsideReturns($orderId);
        $source = $outside > 0 ? InvoiceService::byOrderId($orderId) : null;
        return [$outside, $source ? InvoiceService::rmaCreditOwed((int)$source['id'], $rmaId, InvoiceService::creditableQuantities($rmaId), $outside)[1] : 0];
    }

    /** R61 (review round 26, low 13): what "Refunded in full" pays on this received return (the outside money stays with the customer). */
    public static function owedKeepingOutside(int $rmaId, int $orderId): int {
        $source = InvoiceService::byOrderId($orderId);
        return $source ? InvoiceService::rmaCreditKeepingOutside((int)$source['id'], $rmaId, InvoiceService::creditableQuantities($rmaId)) : 0;
    }

    /**
     * R49 (finding 3): close a received return whose money went back outside it without a credit note or payout; the
     * admin decides so after "Refunded" named that money. Its units count as refunded. Only when that money (what no other
     * return counted, refundedOutsideReturns()) covers the return's credit; the return then uses that much of it up.
     */
    public static function closeWithoutPayout(int $rmaId): bool {
        $db = Db::get();
        // R59 (review round 24, finding 1): the return's order is looked up before the transaction opens. Read inside it,
        // that plain read fixed MySQL/MariaDB's snapshot before the order lock, so after waiting for a return of the same
        // order closed meanwhile, this one still saw the outside money that return used up and used it again (three
        // returns closed at once credited 33.89 € of 50.66 € of goods).
        $rma = self::byId($rmaId);
        $balance = null;
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            if ($rma) Orders::lockWithin((int)$rma['order_id']);
            $rma = $rma ? self::lockedRma($rmaId) : null;
            $outside = $rma ? self::refundedOutsideReturns((int)$rma['order_id']) : 0;
            $source = $rma && $rma['status'] === 'received' && $outside > 0 && !self::refundInFlight((int)$rma['order_id'])
                ? InvoiceService::byOrderId((int)$rma['order_id']) : null;
            // R51: the outside money this return uses up is the goods' value it covers (at most all of that money).
            // R56 (M3): per VAT breakdown key (InvoiceService::outsideDeduction()), recorded so the next return takes the rest.
            [, $owed, $keys] = $source ? InvoiceService::rmaCreditOwed((int)$source['id'], $rmaId, InvoiceService::creditableQuantities($rmaId), $outside) : [0, 1, []];
            $value = array_sum($keys);
            $pending = $db->prepare("SELECT COUNT(*) FROM order_refunds WHERE rma_id = ? AND store_id = ? AND status = 'pending'");
            $pending->execute([$rmaId, StoreContext::current()->id()]);
            $closable = $source && $owed === 0 && $value > 0 && (int)$pending->fetchColumn() === 0;
            $pending->closeCursor();
            if ($closable) {
                // R58 (review round 23, medium S1): the goods credited at their own rates, the money's credit at the
                // other rates reversed (a credit note of nothing in all), before the units count as refunded.
                $balance = InvoiceService::balanceClosedReturn((int)$source['id'], $rmaId, InvoiceService::creditableQuantities($rmaId), $keys);
                $db->prepare('UPDATE rma_items SET refunded_quantity = received_quantity WHERE rma_id = ?')->execute([$rmaId]);
                $db->prepare("UPDATE rma_requests SET status = 'refunded', outside_refund_applied = outside_refund_applied + ?, outside_refund_keys = ?, updated_at = " . Db::now() . ' WHERE id = ? AND store_id = ?')
                    ->execute([$value, json_encode($keys, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT), $rmaId, StoreContext::current()->id()]);
                $currency = (string)(Orders::byId((int)$rma['order_id'])['currency'] ?? 'eur');
                AuditLog::log('rma_status', $rmaId, 'received', 'refunded', 'Closed without payout: ' . I18n::price($value, $currency) . ' of ' . I18n::price($outside, $currency) . ' refunded outside the return counted');
                ManualRefundPayout::forgetErasedIban($rmaId); // R68 (M7c): closed, nothing more to pay out
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            // Db::get(), not $db: PHPStan keeps $db->inTransaction() false from $own across the calls above.
            if ($own && Db::get()->inTransaction()) Db::get()->rollBack();
            throw $e;
        }
        // R59 (review round 24, low): the credit note's PDF once it is committed; in a caller's transaction, on first download.
        if ($own && isset($balance['id'])) InvoiceService::writeBalancePdf((int)$balance['id']);
        return $closable;
    }

    /** Complete a pending item refund; true when this call completed it (false: it was done already). */
    public static function completeRefund(int $refundId, string $paymentReference): bool {
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM order_refunds WHERE id=:id AND store_id=:store" . (Db::isMysql() ? ' FOR UPDATE' : ''));
            $stmt->execute([':id' => $refundId, ':store' => StoreContext::current()->id()]);
            $refund = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (!$refund || $refund['status'] === 'succeeded') { if ($own) $db->commit(); return false; }
            if ($refund['status'] !== 'pending') throw new LogicException('Refund is not pending');
            $db->prepare("UPDATE order_refunds SET status='succeeded', payment_reference=:reference, updated_at=" . Db::now() . " WHERE id=:id")
                ->execute([':reference' => $paymentReference, ':id' => $refundId]);
            SalesDaily::touchOrders([(int)$refund['order_id']], $db);
            self::refundUnits($db, $refund);
            if ($own) $db->commit();
            return true;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * R35 (medium 1): the provider paid out a released item refund after all (its money is booked under $providerRefundId,
     * a credit note for it follows). Its returned units are refunded: the return no longer offers "Refunded", whose click
     * issued another credit note and sent the money a second time. The item refund stays failed (its credit note is
     * reversed); the refund id noted on it makes it count again (LIVE_REFUND_SQL). Called once, by the booking of that money.
     */
    public static function coverReleasedRefund(int $refundId, string $providerRefundId): bool {
        if ($providerRefundId === '') return false;
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM order_refunds WHERE id=:id AND store_id=:store" . (Db::isMysql() ? ' FOR UPDATE' : ''));
            $stmt->execute([':id' => $refundId, ':store' => StoreContext::current()->id()]);
            $refund = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $covered = false;
            if ($refund && $refund['status'] === 'failed') {
                $db->prepare("UPDATE order_refunds SET payment_reference=:reference, updated_at=" . Db::now() . " WHERE id=:id AND status='failed'")
                    ->execute([':reference' => $providerRefundId, ':id' => $refundId]);
                self::refundUnits($db, $refund);
                $covered = true;
            }
            if ($own) $db->commit();
            return $covered;
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * R36 (medium 4): a released item refund the provider paid out after all (coverReleasedRefund()) refunded units the
     * admin may have refunded again meanwhile. A pending item refund of the order that now credits more units than came
     * back is stopped, newest first: one not sent to the provider yet fails (its credit note reversed, its queued job pays
     * nothing, WorkerJobs), one the provider already holds cannot be stopped and is returned as sent. Was: the second
     * refund stayed queued and the worker paid the same items out again. In the caller's transaction (order locked).
     * @return array{stopped: list<int>, sent: list<int>}
     */
    public static function stopDuplicateRefunds(int $orderId, int $releasedRefundId, string $note): array {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $pending = $db->prepare("SELECT id, payment_reference, idempotency_key FROM order_refunds WHERE order_id=:order AND store_id=:store AND status='pending' AND id<>:released ORDER BY id DESC");
        $pending->execute([':order' => $orderId, ':store' => $store, ':released' => $releasedRefundId]);
        $over = $db->prepare("SELECT COUNT(*) FROM rma_items ri WHERE ri.id IN (SELECT rma_item_id FROM credit_note_items WHERE refund_id=:refund)
            AND ri.refunded_quantity + COALESCE((SELECT SUM(c.quantity) FROM credit_note_items c JOIN order_refunds p ON p.id=c.refund_id
                WHERE c.rma_item_id=ri.id AND p.status='pending'),0) > ri.received_quantity");
        $result = ['stopped' => [], 'sent' => []];
        foreach ($pending->fetchAll(PDO::FETCH_ASSOC) as $refund) {
            $over->execute([':refund' => (int)$refund['id']]);
            if ((int)$over->fetchColumn() === 0) continue;
            $dispatch = $db->prepare("SELECT 1 FROM payment_transactions WHERE order_id = ? AND store_id = ? AND idempotency_key = ? AND status = 'refund_attempted'");
            $dispatch->execute([$orderId, $store, 'refund_dispatch_' . $refund['idempotency_key']]);
            $started = $dispatch->fetchColumn() !== false; $dispatch->closeCursor();
            if ($started || trim((string)($refund['payment_reference'] ?? '')) !== '') { $result['sent'][] = (int)$refund['id']; continue; }
            if (self::failRefund((int)$refund['id'], str_replace('{refund}', (string)$refund['id'], $note))) $result['stopped'][] = (int)$refund['id'];
        }
        return $result;
    }

    /** The units of an item refund's credit note are refunded; the return is refunded once nothing of it is left. */
    private static function refundUnits(PDO $db, array $refund): void {
        $lines = $db->prepare('SELECT rma_item_id, quantity FROM credit_note_items WHERE refund_id=:refund');
        $lines->execute([':refund' => (int)$refund['id']]);
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $item = $db->prepare('SELECT received_quantity, refunded_quantity FROM rma_items WHERE id = ?' . (Db::isMysql() ? ' FOR UPDATE' : ''));
            $item->execute([(int)$line['rma_item_id']]);
            $row = $item->fetch(PDO::FETCH_ASSOC); $item->closeCursor();
            if (!$row) continue;
            $quantity = (int)$row['refunded_quantity'] + (int)$line['quantity'];
            if ($quantity > (int)$row['received_quantity']) IncidentMonitor::report('payment.duplicate_refund_sent', 'payment', 'critical', ['order_id' => (int)$refund['order_id'], 'item_refund_id' => (int)$refund['id'], 'rma_item_id' => (int)$line['rma_item_id'], 'excess_units' => $quantity - (int)$row['received_quantity']]);
            $db->prepare('UPDATE rma_items SET refunded_quantity = :quantity WHERE id=:id')
                ->execute([':quantity' => min($quantity, (int)$row['received_quantity']), ':id' => (int)$line['rma_item_id']]);
        }
        $remaining = $db->prepare("SELECT COUNT(*) FROM rma_items ri WHERE ri.rma_id=:rma AND ri.refunded_quantity +
            COALESCE((SELECT SUM(quantity) FROM return_exchanges re WHERE re.rma_item_id=ri.id AND re.status IN ('requested','fulfilled')),0) < ri.received_quantity");
        $remaining->execute([':rma' => (int)$refund['rma_id']]);
        if ((int)$remaining->fetchColumn() === 0) {
            $db->prepare("UPDATE rma_requests SET status='refunded', credit_note_id=:credit, updated_at=" . Db::now() . " WHERE id=:rma AND store_id=:store")
                ->execute([':credit' => (int)$refund['credit_note_id'], ':rma' => (int)$refund['rma_id'], ':store' => StoreContext::current()->id()]);
        }
    }

    /**
     * R14 T18: the provider declined an item refund (or its pending refund failed later). The refund is marked failed and
     * its credit note reversed (R23), so the returned units and the money count as not refunded again and the merchant can
     * refund them anew. Was: the refund stayed pending forever and blocked both. False when it is no longer pending.
     */
    public static function failRefund(int $refundId, string $note): bool {
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT * FROM order_refunds WHERE id=:id AND store_id=:store" . (Db::isMysql() ? ' FOR UPDATE' : ''));
            $stmt->execute([':id' => $refundId, ':store' => StoreContext::current()->id()]);
            $refund = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $claim = $db->prepare("UPDATE order_refunds SET status='failed', updated_at=" . Db::now() . " WHERE id=:id AND store_id=:store AND status='pending'");
            $claim->execute([':id' => $refundId, ':store' => StoreContext::current()->id()]);
            $released = $refund !== false && $claim->rowCount() === 1;
            if ($released) {
                SalesDaily::touchOrders([(int)$refund['order_id']], $db);
                // R23: the numbered credit note is reversed by a new document (it may be in a filed VAT/OSS period), and the
                // payment leaves refund_pending (it stayed there and refused the next refund from the admin).
                // A credit note without its source invoice (none in practice) is still cancelled as before.
                if (InvoiceService::reverseCredit((int)$refund['credit_note_id'], $note) === null) InvoiceService::cancel((int)$refund['credit_note_id'], $note);
                AuditLog::log('order_refund', (int)$refund['order_id'], 'pending', 'failed', $note);
                PaymentService::releaseFailedItemRefund((int)$refund['order_id'], $refundId);
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        // R55: a payment the release left refunded (the rest went back another way) closes its order.
        if ($released && $own) PaymentService::closeRefundedOrder((int)$refund['order_id'], 'Item refund failed, the money was refunded already');
        return $released;
    }

    /** The provider accepted an item refund asynchronously: its refund id lets the refund webhook complete it. */
    public static function noteProviderRefund(int $refundId, string $providerRefundId): void {
        Db::get()->prepare("UPDATE order_refunds SET payment_reference=:reference, updated_at=" . Db::now() . " WHERE id=:id AND store_id=:store AND status='pending'")
            ->execute([':reference' => $providerRefundId, ':id' => $refundId, ':store' => StoreContext::current()->id()]);
    }

    public static function refundById(int $refundId): ?array {
        $stmt = Db::get()->prepare('SELECT * FROM order_refunds WHERE id=:id AND store_id=:store');
        $stmt->execute([':id' => $refundId, ':store' => StoreContext::current()->id()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Reduce a raw [order_item_id => qty] map to validated [order_item, qty]
     * rows: only ids belonging to the order are kept, qty must be > 0 and is
     * clamped to the ordered quantity (of a cancelled order: to the shipped units).
     */
    private static function normalizeItems(int $orderId, array $items, array $orderItems, bool $shippedOnly = false, ?array $cap = null): array {
        $claimedStmt = Db::get()->prepare("SELECT ri.order_item_id, COALESCE(SUM(ri.quantity), 0) AS claimed
            FROM rma_items ri JOIN rma_requests rr ON rr.id = ri.rma_id
            WHERE rr.order_id = :order AND rr.store_id = :store AND rr.status != 'rejected'
            GROUP BY ri.order_item_id");
        $claimedStmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id()]);
        $claimed = [];
        foreach ($claimedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $claimed[(int)$row['order_item_id']] = (int)$row['claimed'];
        }

        $out = [];
        foreach ($items as $oiId => $qty) {
            $oiId = (int)$oiId;
            if (!isset($orderItems[$oiId])) continue;
            $qty = (int)$qty;
            if ($qty <= 0) continue;
            $ordered = $shippedOnly ? Fulfillment::shippedUnits($orderItems[$oiId]) : max(1, (int)($orderItems[$oiId]['quantity'] ?? 1));
            $available = max(0, $ordered - ($claimed[$oiId] ?? 0));
            if ($cap !== null) $available = min($available, $cap[$oiId] ?? 0);
            if ($available === 0) continue;
            $out[$oiId] = ['order_item' => $orderItems[$oiId], 'qty' => min($qty, $available)];
        }
        return array_values($out);
    }

    private static function orderItem(int $orderId, int $orderItemId): array {
        foreach (Orders::items($orderId) as $candidate) {
            if ((int)$candidate['id'] === $orderItemId) return $candidate;
        }
        throw new RuntimeException('Order item not found');
    }

    /**
     * Whether the order-level return (status 'returned') already put the shipped goods back on stock. A cancellation
     * or refund before any return also sets stock_restored, but it releases only what never shipped: the shipped
     * units come back through RMA.
     */
    private static function orderRestockedShippedGoods(int $orderId): bool {
        $order = Orders::byId($orderId);
        if (!$order || (int)($order['stock_restored'] ?? 0) === 0) return false;
        if ((string)$order['status'] === 'returned') return true;
        $stmt = Db::get()->prepare("SELECT 1 FROM stock_movements WHERE store_id = :store AND reference_type = 'order'
            AND reference_id = :order AND movement_type = 'return' LIMIT 1");
        $stmt->execute([':store' => StoreContext::current()->id(), ':order' => (string)$orderId]);
        return (bool)$stmt->fetchColumn();
    }

    private static function generateNumber(int $orderId): string {
        return 'RMA-' . $orderId . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    }
}

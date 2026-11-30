<?php
/**
 * Round 8: electronic withdrawal function (Directive 2011/83/EU art. 11a, added by 2023/2673).
 *
 * Any consumer (guest or customer, no login) identifies the contract by order number + the order's e-mail,
 * withdraws without giving a reason, also before the goods are delivered, and confirms the statement in a
 * separate step. The shop records it with the time it was received and acknowledges it on a durable medium
 * (e-mail with the statement and that time). Withdrawing is not a return: the merchant then cancels or takes the
 * goods back through RMA as usual; a merchant_notify job tells the merchant. R66: on an order paid back by hand the
 * statement carries the IBAN of the refund and opens the return of delivered goods itself (submit()).
 *
 * Withdrawal period: 14 days after delivery, or after the order for digital content only (withinPeriod();
 * rma_return_window_days may only extend it).
 * Wording is a technical baseline for a lawyer to review.
 */
class Withdrawal {
    /** R66: the job the order's delivery queues to open the return of goods withdrawn on their way (openWithdrawnReturn()). */
    public const RETURN_JOB = 'withdrawal_return';

    public const PERIOD_DAYS = 14;

    /** Orders a consumer can no longer withdraw from: nothing left to withdraw from. */
    private const CLOSED_STATUSES = ['cancelled', 'refunded', 'returned'];

    /** The order of the active store with this number whose e-mail matches (case-insensitive), or null. */
    public static function findOrder(string $orderNumber, string $email): ?array {
        $orderNumber = trim($orderNumber);
        $email = Str::normalizeEmail($email);
        if ($orderNumber === '' || $email === '') return null;
        $stmt = Db::get()->prepare('SELECT * FROM orders WHERE order_number = ? AND store_id = ? LIMIT 1');
        $stmt->execute([$orderNumber, StoreContext::current()->id()]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($order === null || !hash_equals(Str::normalizeEmail((string)$order['customer_email']), $email)) return null;
        return $order;
    }

    /** null when the consumer may still withdraw, else 'not_applicable' or 'period_over'. */
    public static function refusal(array $order, ?int $now = null): ?string {
        if (in_array((string)($order['status'] ?? ''), self::CLOSED_STATUSES, true)) return 'not_applicable';
        if (!self::withinPeriod($order, $now)) return 'period_over';
        return self::openItems($order) === [] ? 'already' : null;
    }

    /**
     * The period runs from delivery of the goods, or from the contract (the order) for an order of digital content
     * only (art. 9(2)). Goods not (yet) marked delivered stay withdrawable, but never past the longest period the
     * directive allows at all: 12 months after the original one (art. 10). rma_return_window_days may only extend it.
     */
    public static function withinPeriod(array $order, ?int $now = null): bool {
        $days = self::periodDays();
        $now ??= ShopTime::now();
        $start = self::receivedAt($order);
        if ($start === false && self::digitalOnly($order)) $start = self::orderedAt($order);
        if ($start !== false) return $now <= self::periodEnd($start, $days, $order);
        return self::withinUndatedLimit($order, $days, $now);
    }

    /** Length of the withdrawal period in days: 14, or a longer rma_return_window_days. */
    public static function periodDays(): int {
        return max(self::PERIOD_DAYS, (int)(Security::config()['rma_return_window_days'] ?? self::PERIOD_DAYS));
    }

    /**
     * Last second of a period of $days days that starts with the event at $start (delivery, order, statement): the
     * period begins the day after the event and ends at 23:59:59 of its last day on the shop's calendar (Regulation
     * 1182/71 art. 3(1), 3(2)(b)) — delivered on 1 March at 15:00, withdrawable until 15 March 23:59:59 local time.
     * A last day on a Saturday, Sunday or public holiday moves to the next working day (art. 3(4)); the shop does not
     * keep a holiday calendar and leaves that to the merchant. Wording and reach: for a lawyer to review.
     */
    public static function periodEnd(int $start, int $days, ?array $order = null): int {
        return ShopTime::endOfDay($start, $days, isset($order['store_id']) ? (string)$order['store_id'] : null);
    }

    /** Art. 10(1): a period not properly disclosed ends 12 months after the original one at the latest. */
    public const MAX_EXTENSION_DAYS = 365;

    /** Without a delivery date: open until $days + 12 months after the order (art. 10), never indefinitely. */
    public static function withinUndatedLimit(array $order, int $days, int $now): bool {
        $ordered = self::orderedAt($order);
        return $ordered === false || $now <= self::periodEnd($ordered, $days + self::MAX_EXTENSION_DAYS, $order);
    }

    /**
     * Unix time the goods reached the consumer: the order's delivered_at, else the carrier-reported delivery of its
     * last parcel; false when unknown. Goods of one order delivered in several parcels count from the last one
     * (2011/83/EU art. 9(2)(b)(i)): while a parcel is still on the way, or a physical line is not in any parcel yet,
     * the goods have not all arrived.
     */
    public static function receivedAt(array $order): int|false {
        $deliveredAt = (string)($order['delivered_at'] ?? '');
        $orderId = (int)($order['id'] ?? 0);
        if ($deliveredAt === '' && $orderId > 0) {
            $stmt = Db::get()->prepare("SELECT MAX(delivered_at) AS last_delivered,
                    SUM(CASE WHEN delivered_at IS NULL THEN 1 ELSE 0 END) AS on_the_way
                FROM shipments WHERE order_id = ? AND status <> 'cancelled'");
            $stmt->execute([$orderId]);
            $parcels = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            // A cancelled or refunded order ships nothing more: its goods in no parcel never come.
            $closed = in_array((string)($order['status'] ?? ''), ['cancelled', 'refunded'], true);
            $deliveredAt = (int)($parcels['on_the_way'] ?? 0) > 0 || (!$closed && self::goodsNotInParcels($orderId))
                ? '' : (string)($parcels['last_delivered'] ?? '');
        }
        return $deliveredAt === '' ? false : strtotime($deliveredAt . ' UTC');
    }

    /**
     * Whether a physical line of the order has units in no (non-cancelled) parcel. A bundle ships as its components:
     * each component SKU must be in parcels line quantity × its quantity per bundle times (R14 F3: the component units
     * were summed against the bundle quantity, so half of a bundle's parts counted as all of it).
     */
    private static function goodsNotInParcels(int $orderId): bool {
        $db = Db::get();
        $parcels = $db->prepare("SELECT si.sku, COALESCE(SUM(si.quantity), 0) AS quantity FROM shipment_items si
            JOIN shipments s ON s.id = si.shipment_id WHERE si.order_item_id = ? AND s.status <> 'cancelled' GROUP BY si.sku");
        $items = $db->prepare("SELECT * FROM order_items WHERE order_id = ?");
        $items->execute([$orderId]);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $lines = Inventory::reservationLines($item);
            if ($lines === []) continue;
            $parcels->execute([(int)$item['id']]);
            $inParcels = array_map('intval', array_column($parcels->fetchAll(PDO::FETCH_ASSOC), 'quantity', 'sku'));
            foreach ($lines as $line) {
                $required = (int)$item['quantity'] * max(1, (int)($line['quantity_per_bundle'] ?? 1));
                if (($inParcels[(string)$line['sku']] ?? 0) < $required) return true;
            }
        }
        return false;
    }

    /** Unix time the order (the distance contract) was placed, or false when unknown. */
    public static function orderedAt(array $order): int|false {
        $created = (string)($order['created_at'] ?? '');
        return $created === '' ? false : strtotime($created . ' UTC');
    }

    /** Whether every line of the order is digital content (nothing is shipped, so nothing is ever "delivered"). */
    public static function digitalOnly(array $order): bool {
        // As frozen on each line when the order was placed (Inventory::isDigitalLine), not as the catalog says today.
        $stmt = Db::get()->prepare('SELECT * FROM order_items WHERE order_id = ?');
        $stmt->execute([(int)($order['id'] ?? 0)]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $items !== [] && array_filter($items, static fn(array $item): bool => !Inventory::isDigitalLine($item)) === [];
    }

    /**
     * Order lines not yet covered by an earlier withdrawal statement, with their full quantity. Digital content whose
     * supply began with the consumer's consent to lose the right (ConsentService::DIGITAL_KEY) cannot be withdrawn
     * from (art. 16(m)); without that consent it stays withdrawable.
     */
    public static function openItems(array $order): array {
        $withdrawn = [];
        foreach (self::forOrder((int)$order['id']) as $statement) {
            foreach ((array)(json_decode((string)$statement['items'], true) ?: []) as $itemId => $qty) $withdrawn[(int)$itemId] = true;
        }
        $withdrawn += self::waivedItemIds((int)$order['id']);
        return array_values(array_filter(Orders::items((int)$order['id']), static fn(array $item): bool => !isset($withdrawn[(int)$item['id']])));
    }

    /**
     * Order lines (order_item id => true) of digital content supplied with the consumer's consent to lose the right of
     * withdrawal (ConsentService::DIGITAL_KEY): neither withdrawn from nor returned (R50: the return form offered them).
     * @return array<int, true>
     */
    public static function waivedItemIds(int $orderId): array {
        if (!in_array(ConsentService::DIGITAL_KEY, array_column(ConsentService::forOrder($orderId), 'consent_key'), true)) return [];
        $waived = [];
        foreach (DigitalDelivery::forOrder($orderId) as $entitlement) $waived[(int)$entitlement['order_item_id']] = true;
        return $waived;
    }

    public static function forOrder(int $orderId): array {
        // Migration window: the order and shipment pages render before 20261022090000_withdrawal_requests has run.
        if (!Db::tableExists('withdrawal_requests')) return [];
        $stmt = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE order_id = ? AND store_id = ? ORDER BY id');
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * R66 (review round 26, medium 9): whether the form asks for the IBAN of the refund — an order paid back by hand
     * (bank transfer, cash on delivery: ManualRefundPayout) whose money the shop has. Was: never, so a withdrawal from
     * such an order had no way to its payout (no account to pay to, no return carrying one).
     */
    public static function asksIban(array $order): bool {
        return ManualRefundPayout::paidBackByHand($order) && in_array((string)($order['payment_status'] ?? ''), ['paid', 'partially_refunded'], true);
    }

    /**
     * The IBAN a withdrawal statement of the order gave and no return took over yet ('' when none), newest first. A
     * return opened later for the order (the goods were still on their way) pays to it (Rma::create()).
     */
    public static function pendingRefundIban(int $orderId): string {
        if (!Db::tableExists('withdrawal_requests') || !Db::hasColumn('withdrawal_requests', 'refund_iban')) return '';
        $stmt = Db::get()->prepare("SELECT refund_iban FROM withdrawal_requests WHERE order_id = ? AND store_id = ? AND refund_iban IS NOT NULL AND refund_iban <> '' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $iban = (string)($stmt->fetchColumn() ?: '');
        return BankTransferInstructions::validIban($iban) ? $iban : '';
    }

    /**
     * R66 (capability review of M9): the withdrawal of goods still on their way left the IBAN on the statement, and for a
     * guest (no account to open a return from) nothing ever opened the return that pays to it. The order's delivery
     * (OrderWorkflow, job RETURN_JOB) now opens the return of the withdrawn lines carrying it. Run again it opens nothing:
     * the return took the IBAN over. Returns the return id, 0 when none was opened.
     */
    public static function openWithdrawnReturn(array $payload): int {
        $orderId = (int)($payload['order_id'] ?? 0);
        $order = $orderId > 0 ? Orders::byId($orderId) : null;
        if (!$order || !ManualRefundPayout::paidBackByHand($order)) return 0;
        $iban = self::pendingRefundIban($orderId);
        if ($iban === '') return 0;
        $stmt = Db::get()->prepare("SELECT items, reason, received_at FROM withdrawal_requests
            WHERE order_id = ? AND store_id = ? AND refund_iban IS NOT NULL AND refund_iban <> '' ORDER BY id");
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $items = [];
        $reason = '';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $reason = $reason !== '' ? $reason : (trim((string)$row['reason']) !== '' ? (string)$row['reason']
                : 'Withdrawal from the contract, ' . ShopTime::stamp((string)$row['received_at'], 'en'));
            foreach ((array)json_decode((string)$row['items'], true) as $itemId => $qty) $items[(int)$itemId] = ($items[(int)$itemId] ?? 0) + (int)$qty;
        }
        if ($items === []) return 0;
        [$created, $rmaId, $error] = Rma::create($orderId, null, $reason, $items, $iban, (int)($order['customer_id'] ?? 0) ?: null);
        if (!$created) {
            Logger::warning('withdrawal.return_not_opened', ['order_id' => $orderId, 'error' => $error]);
            return 0;
        }
        return (int)$rmaId;
    }

    /** A return took the withdrawals' IBAN over: it is kept there (and erased with the return), no longer here. */
    public static function handOverRefundIban(int $orderId): void {
        if (!Db::tableExists('withdrawal_requests') || !Db::hasColumn('withdrawal_requests', 'refund_iban')) return;
        Db::get()->prepare('UPDATE withdrawal_requests SET refund_iban = NULL WHERE order_id = ? AND store_id = ? AND refund_iban IS NOT NULL')
            ->execute([$orderId, StoreContext::current()->id()]);
    }

    /**
     * Record the statement for the selected open lines (order_item ids) and acknowledge it. On an order paid back by
     * hand whose money the shop has (asksIban()) the form asks for the IBAN and a mistyped one is refused (iban_invalid);
     * it stays optional, as the withdrawal itself may not depend on more than the statement. Once the goods were delivered the statement
     * opens a return of the withdrawn lines carrying it, so receiving them leads to the refund and its payout
     * (ManualRefundPayout). Goods still on their way: the IBAN waits on the statement until the order is delivered or
     * the refused parcel comes back as returned (openWithdrawnReturn()), or a return is opened before that.
     * @return array{ok: bool, error: ?string, id: int, received_at: string, confirmation: string, rma_id: int}
     */
    public static function submit(array $order, string $name, array $itemIds, string $reason = '', ?string $refundIban = null): array {
        $name = mb_substr(trim($name), 0, 191);
        $reason = mb_substr(trim($reason), 0, 2000);
        $iban = '';
        if (self::asksIban($order)) {
            $iban = ManualRefundPayout::normalizeIban((string)$refundIban);
            if ($iban !== '' && !BankTransferInstructions::validIban($iban)) return ['ok' => false, 'error' => 'iban_invalid', 'id' => 0, 'received_at' => '', 'confirmation' => '', 'rma_id' => 0];
        }
        $db = Db::get();
        $db->beginTransaction();
        try {
            if (Db::isMysql()) $db->prepare('SELECT id FROM orders WHERE id = ? FOR UPDATE')->execute([(int)$order['id']]);
            $refusal = self::refusal($order);
            if ($refusal !== null) {
                $db->rollBack();
                return ['ok' => false, 'error' => $refusal, 'id' => 0, 'received_at' => '', 'confirmation' => '', 'rma_id' => 0];
            }
            $wanted = array_flip(array_map('intval', $itemIds));
            $lines = [];
            foreach (self::openItems($order) as $item) {
                if (isset($wanted[(int)$item['id']])) $lines[(int)$item['id']] = $item;
            }
            if ($lines === []) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'no_items', 'id' => 0, 'received_at' => '', 'confirmation' => '', 'rma_id' => 0];
            }
            $receivedAt = gmdate('Y-m-d H:i:s');
            $withIban = $iban !== '' && Db::hasColumn('withdrawal_requests', 'refund_iban');
            $db->prepare('INSERT INTO withdrawal_requests (store_id, order_id, order_number, customer_name, customer_email, items, reason, received_at' . ($withIban ? ', refund_iban' : '') . ')
                VALUES (?, ?, ?, ?, ?, ?, ?, ?' . ($withIban ? ', ?' : '') . ')')->execute(array_merge([
                StoreContext::current()->id(), (int)$order['id'], (string)$order['order_number'], $name !== '' ? $name : (string)$order['customer_name'],
                (string)$order['customer_email'], json_encode(array_map(static fn(array $l): int => (int)$l['quantity'], $lines)), $reason, $receivedAt,
            ], $withIban ? [$iban] : []));
            $id = (int)$db->lastInsertId();
            AuditLog::log('withdrawal', $id, null, ['order_id' => (int)$order['id'], 'items' => array_keys($lines), 'received_at' => $receivedAt]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $confirmation = self::acknowledge($id, $order, $name, $lines, $reason, $receivedAt);
        JobQueue::push('merchant_notify', ['order_id' => (int)$order['id'], 'event' => 'withdrawal:' . $id], 6);
        // Delivered goods come back through a return carrying the IBAN (it takes the IBAN over from the statement). The
        // merchant is told of the withdrawal already, the customer got its acknowledgement: the return sends neither.
        $rmaId = 0;
        if ($iban !== '' && ($order['status'] ?? '') === 'delivered') {
            [$created, $newRma] = Rma::create((int)$order['id'], null, $reason !== '' ? $reason : 'Withdrawal from the contract, ' . ShopTime::stamp($receivedAt, 'en'),
                array_map(static fn(array $l): int => (int)$l['quantity'], $lines), $iban, (int)($order['customer_id'] ?? 0) ?: null);
            if ($created) $rmaId = (int)$newRma;
        }
        return ['ok' => true, 'error' => null, 'id' => $id, 'received_at' => $receivedAt, 'confirmation' => $confirmation, 'rma_id' => $rmaId];
    }

    /** Acknowledgement of receipt on a durable medium: the statement as received and when. */
    private static function acknowledge(int $id, array $order, string $name, array $lines, string $reason, string $receivedAt): string {
        $seller = InvoiceService::sellerIdentity($order);
        $result = MailService::send('withdrawal_received', (string)$order['customer_email'], (string)($order['locale'] ?? ''), [
            'customer_name' => $name !== '' ? $name : (string)$order['customer_name'],
            'order_number' => (string)$order['order_number'],
            'received_at' => ShopTime::stamp($receivedAt, (string)($order['locale'] ?? ''), (string)($order['store_id'] ?? '') ?: null),
            'items' => array_map(static fn(array $l): array => ['name' => (string)$l['name'], 'sku' => (string)$l['sku'], 'quantity' => (int)$l['quantity']], array_values($lines)),
            'reason' => $reason,
            'seller_name' => (string)($seller['name'] ?? ''),
            'seller_email' => (string)($seller['email'] ?? ''),
        ], (int)$order['id']);
        // R25: 'logged' when the log provider only wrote it down: the page and the admin do not say it was sent.
        $status = MailService::shownStatus($result);
        Db::get()->prepare('UPDATE withdrawal_requests SET confirmation_status = ? WHERE id = ?')->execute([$status, $id]);
        return $status;
    }
}

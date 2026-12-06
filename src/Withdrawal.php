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

    /** R71 (review round 30, low 13): withdrawal statements one order takes in 24 hours (submit()). */
    public const STATEMENTS_PER_DAY = 5;

    /** Orders a consumer can no longer withdraw from: nothing left to withdraw from. */
    private const CLOSED_STATUSES = ['cancelled', 'refunded', 'returned'];

    /** The order of the active store with this number whose e-mail matches (case-insensitive), or null. */
    public static function findOrder(string $orderNumber, string $email): ?array {
        $orderNumber = trim($orderNumber);
        $email = Str::normalizeEmail($email);
        if ($orderNumber === '' || $email === '') return null;
        // R72 (review round 31, low 14): MySQL's collation ignores case, SQLite's '=' does not; order numbers are issued in
        // upper case (Orders::generateOrderNumber), so "ord-…" typed by the customer is also looked up as "ORD-…" (exact first).
        $stmt = Db::get()->prepare('SELECT * FROM orders WHERE order_number IN (?, ?) AND store_id = ? ORDER BY order_number = ? DESC LIMIT 1');
        $stmt->execute([$orderNumber, strtoupper($orderNumber), StoreContext::current()->id(), $orderNumber]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($order === null || !hash_equals(Str::normalizeEmail((string)$order['customer_email']), $email)) return null;
        return $order;
    }

    /** null when the consumer may still withdraw, else 'not_applicable', 'business' or 'period_over'. */
    public static function refusal(array $order, ?int $now = null): ?string {
        // R72 (review round 31, low 12): a cancelled order whose first parcel shipped keeps the right for the shipped goods.
        $status = (string)($order['status'] ?? '');
        if (in_array($status, self::CLOSED_STATUSES, true) && !($status === 'cancelled' && Fulfillment::hasShippedPart((int)$order['id']))) return 'not_applicable';
        // R70 (review round 29, medium 6): a business purchase has no consumer right of withdrawal. Was: the statement was
        // taken and its confirmation promised the delivery refund.
        if (self::businessPurchase($order)) return 'business';
        if (!self::withinPeriod($order, $now)) return 'period_over';
        if (self::openItems($order) !== []) return null;
        // R68 (review round 27, medium M7d): nothing left to withdraw from because the rest is digital content supplied with
        // the consumer's consent to lose the right (art. 16(m)), not because a statement was received. Was: "we have already
        // accepted your withdrawal" for an order nobody had withdrawn from.
        return self::forOrder((int)$order['id']) === [] ? 'waived' : 'already';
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
        // R70 (review round 29, low): a statement may withdraw part of a line; the rest of it stays open ('quantity': the
        // units not withdrawn from yet).
        $withdrawn = self::withdrawnUnits((int)$order['id']);
        $waived = self::waivedItemIds((int)$order['id']);
        $cancelled = ($order['status'] ?? '') === 'cancelled';
        $open = [];
        foreach (Orders::items((int)$order['id']) as $item) {
            // R72: of a cancelled order only the shipped units were supplied (the rest was never sold).
            $left = ($cancelled ? Fulfillment::shippedUnits($item) : (int)$item['quantity']) - ($withdrawn[(int)$item['id']] ?? 0);
            if (isset($waived[(int)$item['id']]) || $left <= 0) continue;
            $item['quantity'] = $left;
            $open[] = $item;
        }
        return $open;
    }

    /** Units of each order line (order_item id => units) the order's withdrawal statements withdrew from. @return array<int, int> */
    private static function withdrawnUnits(int $orderId): array {
        $units = [];
        foreach (self::forOrder($orderId) as $statement) {
            foreach ((array)(json_decode((string)$statement['items'], true) ?: []) as $itemId => $qty) $units[(int)$itemId] = ($units[(int)$itemId] ?? 0) + max(0, (int)$qty);
        }
        return $units;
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

    /**
     * R73 (R71 #18 remainder): the state of $withdrawal's return (null without one) and whether the withdrawal is
     * settled — its return refunded, or, without a return, its order refunded or cancelled before anything left.
     * @return array{return_status: ?string, settled: bool}
     */
    public static function settlement(array $withdrawal, array $order): array {
        $rmaId = (int)($withdrawal['rma_id'] ?? 0);
        if ($rmaId > 0) {
            $status = (string)(Rma::byId($rmaId)['status'] ?? '');
            return ['return_status' => $status, 'settled' => $status === 'refunded'];
        }
        $status = (string)($order['status'] ?? '');
        // R74 (review round 32, medium 5): cancelled is settled only once nothing of its money is left at the shop (was:
        // "settled" in green while the paid money still awaited its refund).
        $settled = (string)($order['payment_status'] ?? '') === 'refunded' || $status === 'refunded'
            || ($status === 'cancelled' && !Fulfillment::hasShippedPart((int)$order['id']) && !self::moneyHeld($order));
        return ['return_status' => null, 'settled' => $settled];
    }

    public static function forOrder(int $orderId): array {
        // Migration window: the order and shipment pages render before 20261022090000_withdrawal_requests has run.
        if (!Db::tableExists('withdrawal_requests')) return [];
        $stmt = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE order_id = ? AND store_id = ? ORDER BY id');
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * R68 (review round 27, medium M7a): whether the consumer withdrew from all of the order's goods ($physical: its
     * physical lines): a withdrawal statement of the order exists, and each of those lines is in one, or all of its units
     * came back through returns opened within the withdrawal period (a return there is how the consumer withdraws too).
     * A partial withdrawal is not: its delivery is not refunded (InvoiceService::withdrawnDeliveryLine()).
     * R69 (review round 28, low): returns opened within the period alone count too — the consumer who sent all goods back
     * through the account withdrew without a separate statement (was: no statement, no delivery refund).
     */
    public static function withdrewAllGoods(array $order, array $physical): bool {
        // R70 (review round 29, low): all units of a line, not any of them (a statement may withdraw part of it).
        $covered = self::withdrawnUnits((int)$order['id']);
        $timely = [];
        foreach (Rma::forOrder((int)$order['id']) as $rma) {
            if ((string)$rma['status'] === 'rejected') continue;
            $opened = strtotime((string)$rma['created_at'] . ' UTC');
            if ($opened === false || !self::withinPeriod($order, $opened)) continue;
            foreach (Rma::items((int)$rma['id']) as $item) $timely[(int)$item['order_item_id']] = ($timely[(int)$item['order_item_id']] ?? 0) + (int)$item['quantity'];
        }
        foreach ($physical as $item) {
            if (max($covered[(int)$item['id']] ?? 0, $timely[(int)$item['id']] ?? 0) < (int)$item['quantity']) return false;
        }
        return true;
    }

    /**
     * R68 (review round 27, medium M7a): the price of the cheapest standard delivery to the order's destination for its
     * weight, without cash on delivery (minor units of the order's currency); in-store pickup is no delivery and does not
     * count. Null when none can be priced (the refund then takes what the order paid for delivery).
     * R69 (review round 28, medium 3/4): as offered with the order — checkout records it in the shipping snapshot
     * (standard_delivery), so a later price change or free-shipping promotion does not lower the refund. An order placed
     * before carries none: today's offer then, with the free-shipping threshold met by what the buyer paid for the goods
     * after discounts (was: the subtotal before them, so a coupon that took the order under the threshold refunded nothing).
     */
    public static function cheapestStandardDelivery(array $order): ?int {
        $snapshot = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true);
        if (is_array($snapshot) && is_int($snapshot['standard_delivery'] ?? null)) return max(0, $snapshot['standard_delivery']);
        $country = strtoupper((string)(OrderAddress::delivery($order)['country'] ?? ''));
        if ($country === '') return null;
        $paidForGoods = max(0, (int)($order['subtotal'] ?? 0) - abs((int)($order['discount_amount'] ?? 0)));
        try {
            $rates = ShippingService::calculateRates($country, (int)($order['shipping_weight_g'] ?? 0), $paidForGoods, false, 0, 0,
                strtoupper((string)($order['currency'] ?? '')) ?: null);
        } catch (Throwable $e) {
            Logger::warning('withdrawal.delivery_rates_failed', ['order_id' => (int)($order['id'] ?? 0), 'exception_type' => get_class($e)]);
            return null;
        }
        return ShippingService::cheapestStandardPrice($rates);
    }

    /**
     * R69 (review round 28, low): a purchase for a business (a company, company or VAT ID in the billing details) — the
     * consumer's right of withdrawal and its delivery refund (InvoiceService::withdrawnDeliveryLine()) do not apply to it.
     * A company name in the delivery address alone (goods sent to a workplace) does not make the buyer a business.
     */
    public static function businessPurchase(array $order): bool {
        // R71 (review round 30, medium 11): a purchase on invoice is one — it is offered only to an approved company account
        // (was: such an order with the company fields left empty was withdrawn from, unpaid, and its payout awaited).
        if (OrderWorkflow::isInvoicePurchase($order)) return true;
        // R71 (review round 30, low 14): a company or VAT ID, not a company name alone (a consumer who typed one was refused).
        $billing = OrderAddress::billing($order);
        foreach (array_diff(OrderAddress::COMPANY_KEYS, ['company']) as $key) {
            if (trim((string)($billing[$key] ?? '')) !== '') return true;
        }
        return false;
    }

    /**
     * R66 (review round 26, medium 9): whether the form asks for the IBAN of the refund — an order paid back by hand
     * (bank transfer, cash on delivery: ManualRefundPayout) whose money the shop has. Was: never, so a withdrawal from
     * such an order had no way to its payout (no account to pay to, no return carrying one).
     */
    public static function asksIban(array $order): bool {
        // R68 (review round 27, medium M7b): whatever the payment's state now. Cash on delivery withdrawn from on its way is
        // still unpaid (the carrier collects it at the door) and owed back afterwards. Was: asked only while paid, so that
        // withdrawal gave no IBAN and its return never opened.
        // R73 (review round 31, low 16): so the shipped part of a cancelled order (was: closed, the IBAN dropped).
        // R74 (review round 32, medium 5): nor an order closed while the shop still holds its money (withdrawn from, paid,
        // then cancelled as the panel advises: its refund flagged for a payout by hand). Was: the e-mailed IBAN link dead,
        // the IBAN "unconfirmed, do not pay to it" and the withdrawal shown settled with the money still at the shop.
        return ManualRefundPayout::paysOutMoney($order) && (string)($order['payment_status'] ?? '') !== 'refunded'
            && (!in_array((string)($order['status'] ?? ''), self::CLOSED_STATUSES, true) || Fulfillment::isShippedPartOfCancelled($order)
                || self::moneyHeld($order));
    }

    /** R74 (review round 32, medium 5): whether the order's payment is money the shop received and has not all paid back. */
    private static function moneyHeld(array $order): bool {
        return in_array((string)($order['payment_status'] ?? ''), ['paid', 'partially_refunded', 'refund_pending', 'disputed'], true);
    }

    /**
     * R68 (review round 27, medium M7b): whether the shop holds money of the order to pay back (paid by transfer, or
     * collected on delivery); none where nothing was paid yet (a cash-on-delivery parcel on its way: a refused parcel owes
     * nothing back). R69 (review round 28, medium 5): the form's hint only — the IBAN is never required (art. 11a of
     * Directive 2023/2673 lets the form ask for the name, the contract and the e-mail); a missing one is asked for by e-mail
     * once the return opens (openStatementReturn()).
     */
    public static function holdsPayment(array $order): bool {
        return self::asksIban($order) && in_array((string)($order['payment_status'] ?? ''), ['paid', 'partially_refunded'], true);
    }

    /**
     * The IBAN a withdrawal statement of the order gave and no return took over yet ('' when none), newest first.
     * R68: only for the migration window (before withdrawal_requests.rma_id: awaitsReturn()); a return no longer takes it.
     */
    public static function pendingRefundIban(int $orderId): string {
        if (!Db::tableExists('withdrawal_requests') || !Db::hasColumn('withdrawal_requests', 'refund_iban')) return '';
        $stmt = Db::get()->prepare("SELECT refund_iban FROM withdrawal_requests WHERE order_id = ? AND store_id = ? AND refund_iban IS NOT NULL AND refund_iban <> '' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $iban = (string)($stmt->fetchColumn() ?: '');
        return BankTransferInstructions::validIban($iban) ? $iban : '';
    }

    /**
     * R68 (review round 27, M7b/L1): whether a statement of the order paid back by hand still waits for its return (the
     * goods were on their way); before the migration of withdrawal_requests.rma_id: one with an IBAN no return took over.
     */
    public static function awaitsReturn(int $orderId): bool {
        if (!Db::tableExists('withdrawal_requests')) return false;
        if (!Db::hasColumn('withdrawal_requests', 'rma_id')) return self::pendingRefundIban($orderId) !== '';
        $stmt = Db::get()->prepare('SELECT 1 FROM withdrawal_requests WHERE order_id = ? AND store_id = ? AND rma_id IS NULL LIMIT 1');
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * R66 (capability review of M9): the withdrawal of goods still on their way left the IBAN on the statement, and for a
     * guest (no account to open a return from) nothing ever opened the return that pays to it. The order's delivery
     * (OrderWorkflow, job RETURN_JOB) now opens the return of the withdrawn lines carrying it. Run again it opens nothing.
     * R68 (review round 27, M7b + L1): one return per statement, of exactly its lines, with or without an IBAN (a missing
     * one, or one typed on the public form, the customer gives or confirms through an e-mailed link). Was: only the lines of
     * statements with an IBAN, merged; without one no return opened at all and a guest had no way to the refund.
     * Returns the id of the last return opened, 0 when none was.
     */
    public static function openWithdrawnReturn(array $payload): int {
        $orderId = (int)($payload['order_id'] ?? 0);
        $order = $orderId > 0 ? Orders::byId($orderId) : null;
        if (!$order || !ManualRefundPayout::paidBackByHand($order) || !Db::tableExists('withdrawal_requests')) return 0;
        // Migration window (no withdrawal_requests.rma_id yet): the statements whose IBAN no return took over, as before.
        $waiting = Db::hasColumn('withdrawal_requests', 'rma_id') ? 'rma_id IS NULL'
            : (Db::hasColumn('withdrawal_requests', 'refund_iban') ? "refund_iban IS NOT NULL AND refund_iban <> ''" : '1 = 0');
        $stmt = Db::get()->prepare("SELECT * FROM withdrawal_requests WHERE order_id = ? AND store_id = ? AND {$waiting} ORDER BY id");
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $opened = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $statement) $opened = self::openStatementReturn($order, $statement) ?: $opened;
        return $opened;
    }

    /**
     * R68 (review round 27, M7b + L1 + L6): the return of one statement's lines (delivered or refused goods of an order paid
     * back by hand), carrying the statement's IBAN as given on the public form, unconfirmed. The statement is claimed first
     * (rma_id 0), so two runs open one return; its IBAN moves to the return. The customer is e-mailed the link to give or
     * confirm the refund's IBAN (refundAccountMail()). Lines another return took already: no return, the statement is done.
     */
    private static function openStatementReturn(array $order, array $statement): int {
        $db = Db::get();
        $linked = Db::hasColumn('withdrawal_requests', 'rma_id'); // false in the migration window: no claim, the IBAN moves
        if ($linked) {
            $claim = $db->prepare('UPDATE withdrawal_requests SET rma_id = 0 WHERE id = ? AND store_id = ? AND rma_id IS NULL');
            $claim->execute([(int)$statement['id'], StoreContext::current()->id()]);
            if ($claim->rowCount() !== 1) return 0;
        }
        $items = [];
        foreach ((array)(json_decode((string)$statement['items'], true) ?: []) as $itemId => $qty) $items[(int)$itemId] = (int)$qty;
        $iban = (string)($statement['refund_iban'] ?? '');
        $iban = BankTransferInstructions::validIban($iban) ? $iban : '';
        // R71 (review round 30, medium 3): an IBAN the customer confirmed through the statement's link stays confirmed.
        $source = $iban !== '' && ManualRefundPayout::statementIbanConfirmed($statement) ? ManualRefundPayout::SOURCE_LINK : ManualRefundPayout::SOURCE_WITHDRAWAL_FORM;
        // R70 (review round 29, low): in the order's language (was: English whatever the order's).
        $locale = (string)($order['locale'] ?? '') ?: StoreContext::current()->defaultLocale();
        $reason = trim((string)$statement['reason']) !== '' ? (string)$statement['reason']
            : I18n::tIn('withdrawal.title', $locale) . ', ' . ShopTime::stamp((string)$statement['received_at'], $locale, (string)($order['store_id'] ?? '') ?: null);
        try {
            [$created, $rmaId, $error] = $items === [] ? [false, null, 'no_items']
                : Rma::create((int)$order['id'], null, $reason, $items, $iban !== '' ? $iban : null, (int)($order['customer_id'] ?? 0) ?: null, $source);
        } catch (Throwable $e) {
            // R70 (review round 29, low open from round 28): a failing Rma::create released no claim, so no later run
            // opened the statement's return. Released, the next run (the delivery job's retry) tries again.
            if ($linked) $db->prepare('UPDATE withdrawal_requests SET rma_id = NULL WHERE id = ? AND store_id = ? AND rma_id = 0')->execute([(int)$statement['id'], StoreContext::current()->id()]);
            throw $e;
        }
        if (!$created) {
            Logger::warning('withdrawal.return_not_opened', ['order_id' => (int)$order['id'], 'statement_id' => (int)$statement['id'], 'error' => $error]);
            // Another return claimed these lines (the statement is done); else the next run tries again.
            if ($linked && $error !== 'no_items') $db->prepare('UPDATE withdrawal_requests SET rma_id = NULL WHERE id = ? AND store_id = ?')->execute([(int)$statement['id'], StoreContext::current()->id()]);
            return 0;
        }
        $rmaId = (int)$rmaId;
        $hasIban = Db::hasColumn('withdrawal_requests', 'refund_iban');
        if ($linked || $hasIban) {
            $db->prepare('UPDATE withdrawal_requests SET ' . implode(', ', array_filter([$linked ? 'rma_id = ?' : '', $hasIban ? 'refund_iban = NULL' : ''])) . ' WHERE id = ? AND store_id = ?')
                ->execute(array_merge($linked ? [$rmaId] : [], [(int)$statement['id'], StoreContext::current()->id()]));
        }
        if (trim((string)($statement['erased_at'] ?? '')) !== '' && Db::hasColumn('rma_requests', 'erased_at')) {
            $db->prepare('UPDATE rma_requests SET erased_at = ? WHERE id = ? AND store_id = ?')->execute([(string)$statement['erased_at'], $rmaId, StoreContext::current()->id()]);
        }
        // R75 (review round 33, medium 2): refused, rate-limited or only logged, the link is sent again by its job (was: the
        // result was dropped, the IBAN never asked for and the refund stalled).
        self::refundAccountMail($order, $rmaId, $result);
        WorkerJobs::retryCustomerMail('rma_account_mail', ['order_id' => (int)$order['id'], 'rma_id' => $rmaId], $result);
        return $rmaId;
    }

    /**
     * R68 (review round 27, M7b + L6): e-mails the order's address the link to give the IBAN of this return's refund, or to
     * confirm the one typed on the public withdrawal form (only then is it paid to: ManualRefundPayout::ibanUsable()).
     * Nothing for a return whose IBAN may be paid to already. R75 (review round 33, medium 2): $result is the mail's for
     * WorkerJobs::retryCustomerMail() (job rma_account_mail); nothing for a closed or erased return (a job queued before
     * would mail a dead link, or the erased customer).
     */
    public static function refundAccountMail(array $order, int $rmaId, ?array &$result = null): string {
        $result = ['status' => 'skipped'];
        $rma = Rma::byId($rmaId);
        // R71 (review round 30, medium 11): nothing is paid out for an unpaid purchase on invoice, so no IBAN is asked for.
        if ($rma === null || ManualRefundPayout::ibanUsable($rma) || !ManualRefundPayout::paysOutMoney($order)
            || !in_array((string)$rma['status'], ['requested', 'approved', 'received'], true) || trim((string)($rma['erased_at'] ?? '')) !== '') return 'skipped';
        $previous = (string)($rma['iban_token'] ?? '');
        $token = ManualRefundPayout::issueIbanToken($rmaId);
        if ($token === '') return 'skipped';
        // R70 (review round 29, low): the new link replaces the old one only once its e-mail went out (was: the old one
        // stopped working even when the new one was never sent).
        $sent = false;
        try {
            $result = self::sendRefundAccountMail($order, (string)$rma['rma_number'], $token, (string)($rma['refund_iban'] ?? ''));
            // R76 (review round 34, low 14): a mail the server may have delivered keeps its link (was: put back, the copy dead).
            $sent = self::ibanLinkMailed($result) || !empty($result['unconfirmed']);
            return MailService::shownStatus($result);
        } finally {
            if (!$sent) ManualRefundPayout::restoreIbanToken($rmaId, $token, $previous);
        }
    }

    /**
     * R76 (review round 34, low 12): whether an IBAN link's mail ($result of sendRefundAccountMail()) reached the customer —
     * sent, or logged by the log adapter; one only written to the log for a misconfigured provider (fell_back) reached
     * nobody, so the old link stays (was: replaced by one nobody got).
     */
    public static function ibanLinkMailed(array $result): bool {
        return in_array(MailService::shownStatus($result), ['sent', 'logged'], true) && empty($result['fell_back']);
    }

    /**
     * R71 (review round 30, medium 3): the statement of goods not delivered yet on an order whose money the shop holds
     * e-mails the link to give or confirm the refund's IBAN at once (refundAccountMail() of a return only follows a
     * delivery; a cancelled order never had one, so the IBAN typed on the public form was never confirmed, and a customer
     * who gave none was never asked). Nothing once the IBAN is confirmed or a return took the statement over. R74 (review
     * round 32, low 19): $result is the mail's (fell_back: only logged for a misconfigured provider) for
     * WorkerJobs::retryCustomerMail() (was: logged counted as sent, never mailed again).
     */
    public static function statementAccountMail(array $order, int $statementId, ?array &$result = null): string {
        $result = ['status' => 'skipped'];
        $stmt = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE id = ? AND store_id = ?');
        $stmt->execute([$statementId, StoreContext::current()->id()]);
        $statement = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        // R74 (review round 32, low 10): nothing to an erased statement (was: its job, queued before, mailed the erased address).
        if ($statement === null || trim((string)($statement['erased_at'] ?? '')) !== '' || ManualRefundPayout::statementIbanConfirmed($statement)
            || !self::holdsPayment($order)) return 'skipped';
        $previous = (string)($statement['iban_token'] ?? '');
        $token = ManualRefundPayout::issueStatementToken($statementId);
        if ($token === '') return 'skipped';
        $sent = false;
        try {
            $iban = (string)($statement['refund_iban'] ?? '');
            $result = self::sendRefundAccountMail($order, '', $token, BankTransferInstructions::validIban($iban) ? $iban : '');
            $sent = self::ibanLinkMailed($result) || !empty($result['unconfirmed']);
            return MailService::shownStatus($result);
        } finally {
            if (!$sent) ManualRefundPayout::restoreIbanToken($statementId, $token, $previous, 'withdrawal_requests');
        }
    }

    private static function sendRefundAccountMail(array $order, string $rmaNumber, string $token, string $iban): array {
        $seller = InvoiceService::sellerIdentity($order);
        $provider = MailService::providerCode($order, $fellBack);
        return ['fell_back' => $fellBack] + MailService::send('refund_account', (string)$order['customer_email'], (string)($order['locale'] ?? ''), [
            'customer_name' => (string)$order['customer_name'],
            'order_number' => (string)$order['order_number'],
            'rma_number' => $rmaNumber,
            'has_iban' => $iban !== '',
            'iban_masked' => ManualRefundPayout::maskIban($iban),
            'iban_url' => self::absoluteUrl('/?page=refund-account&t=' . rawurlencode($token)),
            'seller_name' => (string)($seller['name'] ?? ''),
            'seller_email' => (string)($seller['email'] ?? ''),
        ], (int)$order['id'], [], $provider);
    }

    /** $path of the active store as an absolute URL (the configured app_url, else the store-relative path). */
    private static function absoluteUrl(string $path): string {
        $link = Template::storeUrl($path);
        $appUrl = Security::configuredAppUrl();
        return $appUrl === null ? $link : Security::storeAppUrl($appUrl, StoreContext::current()->config()) . Template::seoPath($link);
    }

    /**
     * Record the statement for the selected open lines (order_item ids) and acknowledge it. On an order paid back by
     * hand (asksIban()) the form asks for the IBAN and a mistyped one is refused (iban_invalid); R69: a missing one is
     * asked for by e-mail when the return opens (refundAccountMail(), which also has the customer confirm one typed here). Once the goods were delivered the statement
     * opens a return of the withdrawn lines carrying it, so receiving them leads to the refund and its payout
     * (ManualRefundPayout). Goods still on their way: the IBAN waits on the statement until the order is delivered or
     * the refused parcel comes back as returned (openWithdrawnReturn()), or a return is opened before that.
     * @return array{ok: bool, error: ?string, id: int, received_at: string, confirmation: string, rma_id: int}
     */
    public static function submit(array $order, string $name, array $itemIds, string $reason = '', ?string $refundIban = null, array $quantities = []): array {
        $name = mb_substr(trim($name), 0, 191);
        $reason = mb_substr(trim($reason), 0, 2000);
        $iban = '';
        if (self::asksIban($order)) {
            // R69 (review round 28, low): a Czech or Slovak account in its domestic form too (ManualRefundPayout::ibanFromInput()).
            $iban = ManualRefundPayout::ibanFromInput((string)$refundIban);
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
            // R71 (review round 30, low 13): each statement mails its acknowledgement (with the sender's name and reason) and
            // may open a return and mail its link; one unit per statement flooded the order's address. A few a day per order.
            $recent = $db->prepare('SELECT COUNT(*) FROM withdrawal_requests WHERE order_id = ? AND store_id = ? AND received_at >= ?');
            $recent->execute([(int)$order['id'], StoreContext::current()->id(), gmdate('Y-m-d H:i:s', time() - 86400)]);
            if ((int)$recent->fetchColumn() >= self::STATEMENTS_PER_DAY) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'throttled', 'id' => 0, 'received_at' => '', 'confirmation' => '', 'rma_id' => 0];
            }
            $wanted = array_flip(array_map('intval', $itemIds));
            $lines = [];
            // R70 (review round 29, low): $quantities (order_item id => units) withdraws part of a line, at most what is
            // still open of it; a line without one withdraws all of that.
            foreach (self::openItems($order) as $item) {
                if (!isset($wanted[(int)$item['id']])) continue;
                $asked = (int)($quantities[(int)$item['id']] ?? 0);
                // R71 (review round 30, low 13): a quantity given but not positive withdraws nothing (was: the whole line).
                if (array_key_exists((int)$item['id'], $quantities) && $asked <= 0) continue;
                if ($asked > 0) $item['quantity'] = min($asked, (int)$item['quantity']);
                $lines[(int)$item['id']] = $item;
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
        // R74 (review round 32, low 19): refused, rate-limited or only logged, the acknowledgement is sent again by its job.
        $acknowledged = self::acknowledgeStatement($id) ?? ['status' => 'failed'];
        WorkerJobs::retryCustomerMail('withdrawal_received_mail', ['order_id' => (int)$order['id'], 'statement_id' => $id], $acknowledged);
        $confirmation = MailService::shownStatus($acknowledged);
        JobQueue::push('merchant_notify', ['order_id' => (int)$order['id'], 'event' => 'withdrawal:' . $id], 6);
        // Delivered goods come back through a return carrying the IBAN (it takes the IBAN over from the statement). The
        // merchant is told of the withdrawal already, the customer got its acknowledgement: the return sends neither.
        // R68 (review round 27, M7b + L1): the statement's own return, also without an IBAN (asked for by e-mail).
        $rmaId = 0;
        // R73 (review round 31, low 16): and the shipped part of a cancelled order (was: no return, awaitsReturn for good).
        if ((($order['status'] ?? '') === 'delivered' || Fulfillment::isShippedPartOfCancelled($order)) && ManualRefundPayout::paidBackByHand($order)) {
            $statement = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE id = ?');
            $statement->execute([$id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            // R70 (review round 29, low): the statement is recorded and acknowledged; a return that failed to open (its
            // claim released) does not turn that into an error page.
            try {
                if ($row) $rmaId = self::openStatementReturn($order, $row);
            } catch (Throwable $e) {
                Logger::warning('withdrawal.return_not_opened', ['order_id' => (int)$order['id'], 'statement_id' => $id, 'exception_type' => get_class($e)]);
            }
        } else {
            // R71 (review round 30, medium 3): goods not delivered yet, money held: the IBAN link goes out now.
            try {
                // R73 (review round 31, medium 7): a link the mail server refused is sent again by the worker (was: never).
                // R75 (review round 33, low 11): and one rate-limited or only logged (was: failed only).
                self::statementAccountMail($order, $id, $accountMail);
                WorkerJobs::retryCustomerMail('withdrawal_account_mail', ['order_id' => (int)$order['id'], 'statement_id' => $id], $accountMail);
            } catch (Throwable $e) {
                Logger::warning('withdrawal.account_mail_failed', ['order_id' => (int)$order['id'], 'statement_id' => $id, 'exception_type' => get_class($e)]);
            }
        }
        return ['ok' => true, 'error' => null, 'id' => $id, 'received_at' => $receivedAt, 'confirmation' => $confirmation, 'rma_id' => $rmaId];
    }

    /** Whether the order's physical goods are not all withdrawn from yet (digital-only orders have no delivery: false). */
    private static function partialWithdrawal(array $order): bool {
        $physical = array_values(array_filter(Orders::items((int)$order['id']), static fn(array $item): bool => !Inventory::isDigitalLine($item)));
        return $physical !== [] && !self::withdrewAllGoods($order, $physical);
    }

    /**
     * Acknowledgement of receipt on a durable medium: the statement as received and when. R74 (review round 32, low 19):
     * built from the statement row, so its job (withdrawal_received_mail) sends it again when the mail server refused it,
     * rate-limited it or it was only written to the log for a misconfigured provider (WorkerJobs::retryCustomerMail(); was:
     * sent once inline, never again). Null: nothing to send (unknown, erased or already sent).
     */
    public static function acknowledgeStatement(int $id): ?array {
        $stmt = Db::get()->prepare('SELECT * FROM withdrawal_requests WHERE id = ? AND store_id = ?');
        $stmt->execute([$id, StoreContext::current()->id()]);
        $statement = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $order = $statement ? Orders::byId((int)$statement['order_id']) : null;
        if ($statement === null || $order === null || trim((string)($statement['erased_at'] ?? '')) !== ''
            || (string)($statement['confirmation_status'] ?? '') === 'sent') return null;
        $items = array_column(Orders::items((int)$order['id']), null, 'id');
        $lines = [];
        foreach ((array)(json_decode((string)$statement['items'], true) ?: []) as $itemId => $quantity) {
            if (isset($items[(int)$itemId])) $lines[] = ['quantity' => (int)$quantity] + $items[(int)$itemId];
        }
        $seller = InvoiceService::sellerIdentity($order);
        $provider = MailService::providerCode($order, $fellBack);
        $result = MailService::send('withdrawal_received', (string)$order['customer_email'], (string)($order['locale'] ?? ''), [
            'customer_name' => (string)$statement['customer_name'],
            'order_number' => (string)$order['order_number'],
            'received_at' => ShopTime::stamp((string)$statement['received_at'], (string)($order['locale'] ?? ''), (string)($order['store_id'] ?? '') ?: null),
            'items' => array_map(static fn(array $l): array => ['name' => (string)$l['name'], 'sku' => (string)$l['sku'], 'quantity' => (int)$l['quantity']], $lines),
            'reason' => (string)($statement['reason'] ?? ''),
            // R69 (review round 28, low): cash on delivery is refunded by bank transfer, not "the same way you paid".
            'cash_on_delivery' => OrderWorkflow::isCashOnDelivery($order),
            // R70 (review round 29, low): the delivery is refunded only when all goods are withdrawn from
            // (InvoiceService::withdrawnDeliveryLine()); a partial withdrawal is not promised it.
            'partial_withdrawal' => self::partialWithdrawal($order),
            'seller_name' => (string)($seller['name'] ?? ''),
            'seller_email' => (string)($seller['email'] ?? ''),
        ], (int)$order['id'], [], $provider);
        // R25: 'logged' when the log provider only wrote it down: the page and the admin do not say it was sent.
        Db::get()->prepare('UPDATE withdrawal_requests SET confirmation_status = ? WHERE id = ?')->execute([MailService::shownStatus($result), $id]);
        return ['fell_back' => $fellBack] + $result;
    }
}

<?php
/**
 * Orders paid outside the shop (bank transfer) that still wait for money,
 * and the single operator action that confirms them.
 *
 * Confirming records the payment idempotently and moves the order to "paid",
 * which runs the normal paid fulfillment (digital delivery, paid e-mails).
 */
class OfflinePaymentQueue {
    private const CLOSED_ORDER_STATUSES = ['cancelled', 'refunded', 'returned'];

    /** @return array<int,array> oldest first, with age_hours and payment_label */
    public static function awaiting(int $limit = 200): array {
        $closed = implode(',', array_map(static fn(string $s): string => "'{$s}'", self::CLOSED_ORDER_STATUSES));
        // R73 (review round 31, low 14): and the shipped part of an order cancelled before payment (owedAfterCancel()).
        $stmt = Db::get()->prepare("SELECT * FROM orders
            WHERE store_id = :store AND ((payment_status = 'pending' AND status NOT IN ({$closed}))
                OR (status = 'cancelled' AND payment_status = 'cancelled' AND EXISTS (SELECT 1 FROM payment_transactions t
                    WHERE t.order_id = orders.id AND t.store_id = orders.store_id AND t.status = 'cancelled_unpaid')))
            ORDER BY created_at ASC, id ASC LIMIT :limit");
        $stmt->bindValue(':store', StoreContext::current()->id());
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $now = time();
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
            $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true) ?: [];
            if (!self::awaitsTransfer($order, $snapshot)) continue;
            // R74 (review round 32, medium 4): what it owes on every order (PaymentService::debt()), not its total.
            $order['amount_due'] = (string)$order['status'] === 'cancelled' ? PaymentService::owedAfterCancel($order) : PaymentService::debt($order);
            // R75 (review round 33, low 8): nor an order owing nothing (every unit returned and credited on its unpaid
            // invoice). Was: listed with 0,00 € and "Transfer received" booked 0 € and started its fulfilment.
            if ($order['amount_due'] <= 0) continue;
            $created = strtotime((string)$order['created_at'] . ' UTC') ?: $now;
            $order['age_hours'] = max(0, intdiv($now - $created, 3600));
            $order['payment_label'] = (string)($snapshot['label'] ?? $snapshot['name'] ?? $order['payment_method'] ?? '');
            $rows[] = $order;
        }
        return $rows;
    }

    /**
     * Record the received transfer and release paid fulfillment. Returns false when already confirmed.
     * Money that arrives for an order already cancelled or expired is still recorded (it was received),
     * but settleCapture() keeps the order cancelled and flags the refund; check the order status after.
     */
    public static function confirm(int $orderId, string $actor, string $note = ''): bool {
        $order = Orders::byId($orderId);
        if (!$order) throw new RuntimeException("Order #{$orderId} not found");
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true) ?: [];
        if (!self::awaitsTransfer($order, $snapshot)) {
            throw new LogicException("Order #{$orderId} is not paid by offline transfer");
        }

        // R73 (review round 31, low 14): the transfer for the shipped part of an order cancelled before payment pays what it
        // owes (PaymentService::owedAfterCancel()), like the admin's payment record. Was: the order total recorded, the owed
        // money flagged for a manual refund with two critical incidents.
        if (PaymentService::chargedTotal($order) < (int)$order['total']) {
            if (!self::paysShippedPart($order)) return false;
            // R74 (review round 32, medium 2): no amount: what it owes, read under the order lock.
            PaymentService::recordAdminPayment($order, 'paid', 0, 'Bank transfer received' . ($note !== '' ? ': ' . $note : ''), $actor);
            return true;
        }
        // R75 (review round 33, low 8): an order owing nothing (its returns credited on the unpaid invoice) takes no transfer.
        if (self::owesNothing($order)) throw new DomainException("Order #{$orderId} owes nothing");
        $recorded = PaymentService::recordDebtPaid($orderId, 'admin.offline_payment_received', 'offline_paid_' . $orderId, ['actor' => $actor, 'note' => $note]);
        // Not recorded and not paid: it came to owe nothing meanwhile (recordDebtPaid() refuses under the lock); nothing settles.
        if (!$recorded && (string)(Orders::byId($orderId)['payment_status'] ?? '') !== 'paid') return false;
        PaymentService::settleCapture($orderId, 'Bank transfer received' . ($note !== '' ? ': ' . $note : ''));
        return $recorded;
    }

    /**
     * What "Payment received" on the order detail books for an open order still waiting for its transfer, or 0 (paid,
     * closed, not paid by transfer, owing nothing). The shipped part of a cancelled order is confirmed from awaiting().
     */
    public static function confirmableAmount(array $order): int {
        if ((string)($order['payment_status'] ?? '') !== 'pending' || in_array((string)($order['status'] ?? ''), self::CLOSED_ORDER_STATUSES, true)) return 0;
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true) ?: [];
        return self::awaitsTransfer($order, $snapshot) ? max(0, PaymentService::debt($order)) : 0;
    }

    /** R75 (review round 33, low 8): a pending order whose returns credited on its unpaid invoice left it owing nothing. */
    public static function owesNothing(array $order): bool {
        return in_array((string)($order['payment_status'] ?? ''), ['pending', ''], true) && PaymentService::debt($order) <= 0;
    }

    /** R73 (review round 31, low 14): whether a transfer pays the shipped part of an order cancelled before payment. */
    public static function paysShippedPart(array $order): bool {
        return PaymentService::owedAfterCancel($order) > 0;
    }

    /**
     * Paid by a transfer the shop books by hand: a bank transfer order, or a purchase on invoice (also once it was
     * accepted and shipped: the payment is then recorded without changing the order's fulfilment status).
     */
    public static function awaitsTransfer(array $order, array $snapshot): bool {
        return self::isOfflineTransfer($order, $snapshot) || (string)($snapshot['service_type'] ?? '') === 'invoice';
    }

    public static function isOfflineTransfer(array $order, array $snapshot): bool {
        $type = (string)($snapshot['service_type'] ?? '');
        if ($type !== '') return $type === 'bank_transfer';
        return (string)($order['payment_method'] ?? '') === 'bank_transfer';
    }
}

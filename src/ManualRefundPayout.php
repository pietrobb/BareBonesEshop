<?php
/**
 * R65 (review round 25, medium 8): the item refund of a return on an order paid back by hand (bank transfer, cash on
 * delivery: no payment id, no provider refund) waits for the merchant's payout. "Refunded" on the return issues its
 * credit note and leaves the item refund pending, "awaiting payout" to the IBAN the customer gave on the return form.
 * The admin confirms the transfer on the order page: the refund completes, the payment moves to partially refunded
 * (refunded and the order closed once all of it went back), the sales totals take the money off, and only then is the
 * customer told the money was sent. Was: completed at once, "we sent back 17.91 €" e-mailed before anything was sent,
 * the payment stayed "Paid" and the sales totals kept the money.
 */
final class ManualRefundPayout {

    /** Whether the order's item refunds are paid back by hand (no payment id: no provider refund job pays them). */
    public static function paidBackByHand(array $order): bool {
        return trim((string)($order['payment_id'] ?? '')) === '';
    }

    /** An IBAN as typed (spaces, hyphens, lower case) in its compact upper-case form. */
    public static function normalizeIban(string $iban): string {
        return strtoupper((string)preg_replace('/[\s-]+/u', '', $iban));
    }

    /** Country, check digits and the last four characters only ("SK31 **** 1234"), for lists and the customer's account. */
    public static function maskIban(string $iban): string {
        $iban = self::normalizeIban($iban);
        if ($iban === '') return '';
        return strlen($iban) < 8 ? '****' : substr($iban, 0, 4) . ' **** ' . substr($iban, -4);
    }

    /** The IBAN in groups of four, as a bank's payment form reads it. */
    public static function formatIban(string $iban): string {
        return trim(chunk_split(self::normalizeIban($iban), 4, ' '));
    }

    /** $text with every valid IBAN in it masked (an admin's note that names the account goes to the audit log). */
    public static function maskIbansIn(string $text): string {
        return (string)preg_replace_callback('/\b[A-Za-z]{2}\d{2}(?:[ -]?[A-Za-z0-9]){11,30}\b/', static function (array $m): string {
            // The run may go on past the IBAN ("SK31 … 7541 ref 42"): the longest valid start is the IBAN.
            for ($end = strlen($m[0]); $end >= 15; $end--) {
                if (ctype_alnum($m[0][$end - 1]) && BankTransferInstructions::validIban(self::normalizeIban(substr($m[0], 0, $end)))) return self::maskIban(substr($m[0], 0, $end)) . substr($m[0], $end);
            }
            return $m[0];
        }, $text);
    }

    /**
     * The order's item refunds awaiting their payout, oldest first.
     * @return list<array{refund_id:int, amount:int, credit_note_id:int, rma_number:string, iban:string, created_at:string}>
     */
    public static function awaiting(array $order): array {
        if (!self::paidBackByHand($order)) return [];
        $stmt = Db::get()->prepare("SELECT r.id, r.amount, r.credit_note_id, r.created_at, q.rma_number, q.refund_iban
            FROM order_refunds r LEFT JOIN rma_requests q ON q.id = r.rma_id AND q.store_id = r.store_id
            WHERE r.order_id = :order AND r.store_id = :store AND r.status = 'pending' ORDER BY r.id");
        $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
        return array_map(static fn(array $row): array => ['refund_id' => (int)$row['id'], 'amount' => (int)$row['amount'],
            'credit_note_id' => (int)$row['credit_note_id'], 'rma_number' => (string)($row['rma_number'] ?? ''),
            'iban' => (string)($row['refund_iban'] ?? ''), 'created_at' => (string)($row['created_at'] ?? '')], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** What the return's item refunds awaiting their payout pay (0: none awaits). */
    public static function awaitingForRma(int $rmaId): int {
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(r.amount), 0) FROM order_refunds r JOIN orders o ON o.id = r.order_id
            WHERE r.rma_id = :rma AND r.store_id = :store AND r.status = 'pending' AND (o.payment_id IS NULL OR o.payment_id = '')");
        $stmt->execute([':rma' => $rmaId, ':store' => StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * The admin sent the item refund's money ($note: how, e.g. the bank reference): completed, the payment settled, the
     * customer told. False when it is not a pending refund of this order paid back by hand (a double click: done already).
     */
    public static function confirm(int $orderId, int $refundId, string $actor, string $note): bool {
        $note = trim($note);
        $order = Orders::byId($orderId);
        $refund = Rma::refundById($refundId);
        if ($note === '' || !$order || !self::paidBackByHand($order) || !$refund || (int)$refund['order_id'] !== $orderId
            || $refund['status'] !== 'pending' || !Rma::completeRefund($refundId, 'manual-admin')) {
            return false;
        }
        $amount = (int)$refund['amount'];
        AuditLog::log('order_refund', $orderId, 'pending', 'succeeded', 'Item refund of ' . AuditLogLabels::amount($amount, (string)($order['currency'] ?? 'eur'))
            . " paid out by hand by {$actor}: " . self::maskIbansIn($note));
        PaymentService::mailManualItemRefund($orderId, $amount, (int)$refund['credit_note_id']);
        PaymentService::settleManualItemRefund($orderId, $actor);
        return true;
    }
}

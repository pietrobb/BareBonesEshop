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

    /** An IBAN as typed (spaces, hyphens, dots, lower case) in its compact upper-case form. */
    public static function normalizeIban(string $iban): string {
        return strtoupper((string)preg_replace('/[\s.\-]+/u', '', $iban));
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

    /**
     * $text with every valid IBAN in it masked (an admin's note that names the account goes to the audit log). R66
     * (review round 26, low): also one written with double spaces, non-breaking spaces or dots between its groups, and
     * one glued to "IBAN" ("IBANSK31…"); before, those stayed in the log in full.
     */
    public static function maskIbansIn(string $text): string {
        return (string)preg_replace_callback('/(?:(?<=iban)|(?<![a-z0-9]))[a-z]{2}\d{2}(?:[\s.\-]{0,3}[a-z0-9]){11,30}(?![a-z0-9])/iu', static function (array $m): string {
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
        if ($note === '') return false;
        // R66 (review round 26, low): the refund, its audit entry, the payment's settlement and the erased IBAN in one
        // transaction. Was: the refund committed first, so a failure after it (a deadlock settling the payment) left it
        // paid out with the payment still "Paid" and nothing to click again; the customer's e-mail went before both.
        $done = self::pendingRefundWithin($orderId, $refundId, static function (array $order, array $refund) use ($orderId, $refundId, $actor, $note): ?bool {
            if (!Rma::completeRefund($refundId, 'manual-admin')) return null;
            AuditLog::log('order_refund', $orderId, 'pending', 'succeeded', 'Item refund of ' . AuditLogLabels::amount((int)$refund['amount'], (string)($order['currency'] ?? 'eur'))
                . " paid out by hand by {$actor}: " . self::maskIbansIn($note));
            $closed = PaymentService::settleManualItemRefundWithin($orderId, $actor);
            self::forgetErasedIban((int)$refund['rma_id']);
            return $closed;
        });
        if ($done === null) return false;
        [$closed, $refund] = $done;
        if ($closed) PaymentService::closeRefundedOrder($orderId, 'Returns refunded by hand');
        PaymentService::mailManualItemRefund($orderId, (int)$refund['amount'], (int)$refund['credit_note_id']);
        return true;
    }

    /**
     * Runs $work(order, refund) in a transaction holding the order's lock, when $refundId is a pending item refund of
     * this order paid back by hand (read again under the lock: a double click finds it done). A deadlock is retried.
     * @param callable(array, array): ?bool $work null: nothing done (rolled back)
     * @return array{0: bool, 1: array}|null [$work's result, the refund] or null
     */
    private static function pendingRefundWithin(int $orderId, int $refundId, callable $work): ?array {
        $db = Db::get();
        if ($db->inTransaction()) throw new LogicException('ManualRefundPayout runs in its own transaction');
        for ($attempt = 1; ; $attempt++) {
            $db->beginTransaction();
            try {
                Orders::lockWithin($orderId);
                $order = Orders::byId($orderId);
                $refund = Rma::refundById($refundId);
                $result = $order && self::paidBackByHand($order) && $refund && (int)$refund['order_id'] === $orderId && $refund['status'] === 'pending'
                    ? $work($order, $refund) : null;
                if ($result === null) {
                    $db->rollBack();
                    return null;
                }
                $db->commit();
                return [$result, $refund];
            } catch (Throwable $e) {
                if (Db::transactionOpen($db)) $db->rollBack();
                if ($attempt >= 3 || !Db::deadlocked($e)) throw $e;
                usleep(random_int(5_000, 40_000) * $attempt);
            }
        }
    }

    /**
     * R66 (review round 26, medium 9): the admin will not send this payout (the transfer came back, "Refunded" was a
     * wrong click; $note says why). The item refund fails as a declined provider refund does (Rma::failRefund()): its
     * credit note is reversed and the returned units count as not refunded, so the return offers "Refunded" again. The
     * customer is not e-mailed. Was: no way out but a false "Payout sent", which e-mailed the customer that money was sent.
     * False when it is not a pending refund of this order paid back by hand, or the note is missing.
     */
    public static function cancel(int $orderId, int $refundId, string $actor, string $note): bool {
        $note = trim($note);
        if ($note === '') return false;
        return self::pendingRefundWithin($orderId, $refundId, static function (array $order, array $refund) use ($refundId, $actor, $note): ?bool {
            if (!Rma::failRefund($refundId, "Payout of item refund #{$refundId} cancelled by {$actor}: " . self::maskIbansIn($note))) return null;
            self::forgetErasedIban((int)$refund['rma_id']);
            return true;
        }) !== null;
    }

    /**
     * R66: the IBAN an erasure kept for a payout still owed (GdprService) goes once nothing of the return awaits one.
     * Others stay for the retention period of closed returns (data-retention.json rma_requests_text).
     */
    private static function forgetErasedIban(int $rmaId): void {
        if ($rmaId <= 0) return;
        Db::get()->prepare("UPDATE rma_requests SET refund_iban = NULL WHERE id = :rma AND store_id = :store AND refund_iban IS NOT NULL
            AND reason LIKE :erased AND NOT EXISTS (SELECT 1 FROM order_refunds r WHERE r.rma_id = rma_requests.id AND r.status = 'pending')")
            ->execute([':rma' => $rmaId, ':store' => StoreContext::current()->id(), ':erased' => GdprService::ERASURE_MARKER_PREFIX . '%']);
    }
}

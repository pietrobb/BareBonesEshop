<?php
/**
 * Synthetic (post-deploy smoke) checkout orders.
 *
 * cli/smoke-checkout.php walks the real HTML checkout up to the payment gateway
 * redirect. Its request carries X-BareBones-Synthetic: <monitoring.synthetic_token>.
 * Such an order is flagged is_synthetic, sends no customer/merchant mail, emits no
 * integration events, and is closed (stock released) as soon as the gateway session
 * exists, so it never reaches statistics, ERP or the payment funnel alarm.
 */
final class SyntheticCheckout
{
    public const HEADER = 'X-BareBones-Synthetic';
    private const MIN_TOKEN_LENGTH = 32;
    /** R64: jobs that reach a customer, the merchant or an integration; a synthetic order's are dropped by the worker. */
    private const SIDE_EFFECT_JOBS = ['email_send', 'merchant_notify', 'invoice_issue', 'digital_fulfill', 'erp_order_push',
        'erp_order_update', 'payment_link_send', 'refund_credit_note', 'closure_credit_note', 'withdrawal_account_mail',
        'withdrawal_received_mail', 'rma_received_mail', 'rma_account_mail', 'complaint_mail'];
    /** Rows of the order itself, deleted with it (foreign keys cascade on some engines only, so explicitly). */
    private const ORDER_ROWS = ['digital_entitlements', 'order_items', 'order_item_waiting_skus', 'payment_transactions', 'checkout_sessions', 'order_consents',
        'merchant_notifications', 'shipping_labels', 'coupon_uses', 'email_log'];
    /** Anything in these means the order became business: it is never deleted automatically. */
    private const BLOCKERS = ['invoices', 'order_refunds', 'shipments', 'rma_requests', 'withdrawal_requests', 'complaints'];
    /** Payment ledger states of a payment that never took money. */
    private const NO_MONEY = ['initiated', 'failed', 'cancelled', 'expired'];

    public static function isRequest(array $config): bool
    {
        $expected = (string)($config['monitoring']['synthetic_token'] ?? '');
        if (strlen($expected) < self::MIN_TOKEN_LENGTH) return false;
        $submitted = $_SERVER['HTTP_X_BAREBONES_SYNTHETIC'] ?? '';
        return is_string($submitted) && $submitted !== '' && hash_equals($expected, $submitted);
    }

    public static function isOrder(int $orderId): bool
    {
        if ($orderId <= 0 || !Db::hasColumn('orders', 'is_synthetic')) return false;
        $stmt = Db::get()->prepare('SELECT is_synthetic FROM orders WHERE id = ?');
        $stmt->execute([$orderId]);
        return (int)$stmt->fetchColumn() === 1;
    }

    /**
     * R64: whether the worker drops this job because it belongs to a synthetic order (no mail, merchant notice,
     * invoice, download, ERP push or payment link — whichever path queued it, e.g. a webhook after the order closed).
     */
    public static function holdsJob(string $type, array $payload): bool
    {
        if (!in_array($type, self::SIDE_EFFECT_JOBS, true) || !self::isOrder((int)($payload['order_id'] ?? 0))) return false;
        Logger::info('synthetic.job_dropped', ['type' => $type, 'order_id' => (int)$payload['order_id']]);
        return true;
    }

    /**
     * R64: delete the synthetic orders created more than $minAgeSeconds ago, in every store. One still pending (the
     * smoke run died before closing it) is closed first, releasing its stock. Only an order flagged is_synthetic,
     * cancelled, that took no money and has nothing a real order would have (invoice, refund, shipment, return,
     * withdrawal, complaint) is deleted; any other is reported and left for a human. Stock movements (a reservation
     * and its release, netting to zero) and the audit trail are kept, plus an audit entry for the deletion.
     *
     * @return array{deleted: list<string>, closed: list<string>, kept: array<string,string>} order numbers; kept => why
     */
    public static function purge(int $minAgeSeconds, bool $dryRun, ?int $now = null): array
    {
        $report = ['deleted' => [], 'closed' => [], 'kept' => []];
        $db = Db::get();
        if (!Db::hasColumn('orders', 'is_synthetic', $db)) return $report;
        $stmt = $db->prepare('SELECT id, store_id, order_number, status FROM orders WHERE is_synthetic = 1 AND created_at < ? ORDER BY id LIMIT 1000');
        $stmt->execute([gmdate('Y-m-d H:i:s', ($now ?? time()) - max(0, $minAgeSeconds))]);
        $previous = StoreContext::current();
        try {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $order) {
                $number = (string)$order['order_number'];
                try {
                    $reason = self::purgeOne($db, $order, $dryRun, $report);
                } catch (\Throwable $e) {
                    // One order that fails (a busy database) does not stop the others; the next run retries it.
                    Logger::exception('synthetic.purge_failed', $e, ['order_id' => (int)$order['id']]);
                    $reason = 'failed, see the log';
                }
                if ($reason !== null) $report['kept'][$number] = $reason;
                else $report['deleted'][] = $number;
            }
        } finally {
            StoreContext::activate($previous);
        }
        return $report;
    }

    /** Closes (when pending) and deletes one synthetic order; null when deleted (or deletable in a dry run), else why kept. */
    private static function purgeOne(PDO $db, array $order, bool $dryRun, array &$report): ?string
    {
        $id = (int)$order['id'];
        $store = (string)$order['store_id'];
        if (StoreContext::current()->id() !== $store) Bootstrap::initStoreContext('/', '', $store);
        if (StoreContext::current()->id() !== $store) return 'store ' . $store . ' is not configured';
        if ($order['status'] === 'pending') {
            if (!$dryRun && !self::close($id)) return 'could not be closed';
            $report['closed'][] = (string)$order['order_number'];
        } elseif ($order['status'] !== 'cancelled') {
            return 'status ' . $order['status'];
        }
        // A dry run judges a pending order as its close would leave it.
        $reason = self::keepReason($db, $id, $dryRun && $order['status'] === 'pending');
        return $reason === null && !$dryRun ? self::delete($db, $id) : $reason;
    }

    /** Why this synthetic order must not be deleted, or null. */
    private static function keepReason(PDO $db, int $orderId, bool $closing = false): ?string
    {
        $stmt = $db->prepare('SELECT payment_status FROM orders WHERE id = ? AND is_synthetic = 1');
        $stmt->execute([$orderId]);
        $payment = $stmt->fetchColumn();
        if ($payment === false) return 'not a synthetic order';
        if (!in_array($payment, $closing ? ['cancelled', 'failed', 'pending'] : ['cancelled', 'failed'], true)) return 'payment ' . $payment;
        $money = $db->prepare('SELECT 1 FROM payment_transactions WHERE order_id = ? AND status NOT IN (' . implode(', ', array_fill(0, count(self::NO_MONEY), '?')) . ') LIMIT 1');
        $money->execute([$orderId, ...self::NO_MONEY]);
        if ($money->fetchColumn() !== false) return 'a payment transaction took money';
        foreach (self::BLOCKERS as $table) {
            if (!Db::tableExists($table, $db)) continue;
            $row = $db->prepare("SELECT 1 FROM {$table} WHERE order_id = ? LIMIT 1");
            $row->execute([$orderId]);
            if ($row->fetchColumn() !== false) return 'has ' . $table;
        }
        return null;
    }

    /** Deletes the order and its own rows in one transaction; null when deleted, else why not. */
    private static function delete(PDO $db, int $orderId): ?string
    {
        $db->beginTransaction();
        try {
            // Checked again under the transaction: a webhook may have changed the order since keepReason().
            $reason = self::keepReason($db, $orderId);
            if ($reason !== null) {
                $db->rollBack();
                return $reason;
            }
            foreach (self::ORDER_ROWS as $table) {
                if (Db::tableExists($table, $db)) $db->prepare("DELETE FROM {$table} WHERE order_id = ?")->execute([$orderId]);
            }
            if (Db::hasColumn('abandoned_carts', 'order_id', $db)) $db->prepare('UPDATE abandoned_carts SET order_id = NULL WHERE order_id = ?')->execute([$orderId]);
            $order = $db->prepare("DELETE FROM orders WHERE id = ? AND is_synthetic = 1 AND status = 'cancelled' AND payment_status IN ('cancelled', 'failed')");
            $order->execute([$orderId]);
            if ($order->rowCount() !== 1) {
                $db->rollBack();
                return 'changed meanwhile';
            }
            AuditLog::log('order_status', $orderId, 'cancelled', 'deleted', 'Synthetic smoke order deleted');
            $db->commit();
            return null;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** Release a synthetic order the moment the smoke test has its gateway redirect. */
    public static function close(int $orderId): bool
    {
        // R66 (review round 26, low): a deadlock with a checkout of the same goods (stock rows) runs it again, as checkout does.
        return Db::retryDeadlocks(static function () use ($orderId): bool {
            $db = Db::get();
            $claim = $db->prepare("UPDATE orders
                SET status = 'cancelled', payment_status = 'cancelled', updated_at = " . Db::now() . "
                WHERE id = :id AND store_id = :store AND is_synthetic = 1 AND status = 'pending'");
            $claim->execute([':id' => $orderId, ':store' => StoreContext::current()->id()]);
            if ($claim->rowCount() !== 1) return false;
            Orders::restoreStock($orderId, 'release');
            $db->prepare("UPDATE checkout_sessions SET status = 'expired', updated_at = " . Db::now() . " WHERE order_id = :id AND status = 'pending'")
               ->execute([':id' => $orderId]);
            AuditLog::log('order_status', $orderId, 'pending', 'cancelled', 'Synthetic smoke checkout closed');
            return true;
        });
    }
}

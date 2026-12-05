<?php

// R75 (review round 33, low 4): before R74 the cash a delivered cash-on-delivery parcel collected at the door was not part of
// what the order had paid while its payment stayed pending (or closed unpaid when the rest was cancelled), so a return of
// those goods was credited against the "debt" (order_refunds 'unpaid-invoice', succeeded, nothing paid out). Since R74
// PaymentService::debt() takes that door cash off as well: the credit counted twice, the carrier's remittance booked the
// whole door cash and the customer was never paid back. Such an item refund becomes the payout it is now
// (ManualRefundPayout::unpaidQuantities()): pending, awaiting the admin's transfer, its units not refunded yet. Only an
// item refund whose units all came in a delivered parcel (a refused parcel's units are taken first, as the new code does),
// and only up to the door cash. Run again it changes nothing (no such refund is left 'unpaid-invoice').
return new class {
    private const RECEIVABLE = 'unpaid-invoice';

    public function up(PDO $db, bool $isSqlite): void {
        foreach (['shipments' => ['cod_amount', 'tracking_status'], 'order_refunds' => ['payment_reference', 'rma_id'], 'credit_note_items' => ['refund_id']] as $table => $needed) {
            $columns = $isSqlite
                ? array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name')
                : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'")->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff($needed, $columns) !== []) return;
        }
        $orders = $db->query("SELECT DISTINCT o.id, o.store_id, o.created_at FROM orders o
            JOIN order_refunds r ON r.order_id = o.id AND r.store_id = o.store_id AND r.status = 'succeeded' AND r.payment_reference = '" . self::RECEIVABLE . "'
            WHERE COALESCE(o.payment_status, '') IN ('pending', 'authorized', '', 'cancelled')
              AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.store_id = o.store_id AND s.status = 'shipped'
                  AND s.tracking_status = 'delivered' AND s.cod_amount > 0)")->fetchAll(PDO::FETCH_ASSOC);
        if ($orders === []) return;
        $parcels = $db->prepare("SELECT si.order_item_id, s.tracking_status, SUM(si.quantity) FROM shipment_items si JOIN shipments s ON s.id = si.shipment_id
            WHERE s.order_id = ? AND s.store_id = ? AND s.status = 'shipped' AND s.tracking_status IN ('failed', 'delivered') GROUP BY si.order_item_id, s.tracking_status");
        $doorCash = $db->prepare("SELECT COALESCE(SUM(cod_amount), 0) FROM shipments WHERE order_id = ? AND store_id = ? AND status = 'shipped' AND tracking_status = 'delivered'");
        $refunds = $db->prepare("SELECT id, rma_id, credit_note_id, amount, status, COALESCE(payment_reference, '') AS reference FROM order_refunds
            WHERE order_id = ? AND store_id = ? AND status IN ('pending', 'succeeded') ORDER BY id");
        $lines = $db->prepare('SELECT order_item_id, rma_item_id, quantity FROM credit_note_items WHERE refund_id = ? AND rma_item_id > 0');
        $reopen = $db->prepare("UPDATE order_refunds SET status = 'pending', payment_reference = NULL WHERE id = ? AND status = 'succeeded' AND payment_reference = '" . self::RECEIVABLE . "'");
        $unrefund = $db->prepare('UPDATE rma_items SET refunded_quantity = CASE WHEN refunded_quantity > ? THEN refunded_quantity - ? ELSE 0 END WHERE id = ?');
        $rmaOpen = $db->prepare("UPDATE rma_requests SET status = 'received' WHERE id = ? AND status = 'refunded'");
        // Capability review 807: the customer's return (account, or a withdrawal statement's) holds goods received only.
        $withdrawalLinked = $this->tableExists($db, $isSqlite, 'withdrawal_requests') && in_array('rma_id', $isSqlite
            ? array_column($db->query('PRAGMA table_info(withdrawal_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_requests'")->fetchAll(PDO::FETCH_COLUMN), true);
        $customerReturn = $db->prepare('SELECT COUNT(*) FROM rma_requests r WHERE r.id = ? AND (COALESCE(r.customer_id, 0) > 0'
            . ($withdrawalLinked ? ' OR EXISTS (SELECT 1 FROM withdrawal_requests w WHERE w.rma_id = r.id)' : '') . ')');
        // The order's sales day is built again (SalesDaily::touchOrders()).
        $changed = $this->tableExists($db, $isSqlite, 'sales_daily_changes') ? $db->prepare('INSERT INTO sales_daily_changes (store_id, created_at) VALUES (?, ?)') : null;

        // SQLite: in the Migrator's transaction; MySQL: one of its own.
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            foreach ($orders as $order) {
                $key = [(int)$order['id'], (string)$order['store_id']];
                $parcels->execute($key);
                $refused = $delivered = [];
                foreach ($parcels->fetchAll(PDO::FETCH_NUM) as [$item, $tracking, $units]) {
                    if ($tracking === 'failed') $refused[(int)$item] = ($refused[(int)$item] ?? 0) + (int)$units;
                    else $delivered[(int)$item] = ($delivered[(int)$item] ?? 0) + (int)$units;
                }
                $doorCash->execute($key);
                $cash = (int)$doorCash->fetchColumn();
                $refunds->execute($key);
                $touched = false;
                foreach ($refunds->fetchAll(PDO::FETCH_ASSOC) as $refund) {
                    $lines->execute([(int)$refund['id']]);
                    $units = $lines->fetchAll(PDO::FETCH_ASSOC);
                    $receivable = $refund['status'] === 'succeeded' && $refund['reference'] === self::RECEIVABLE;
                    // The places its units take, as ManualRefundPayout::unpaidQuantities() counts them: the customer's
                    // return the delivered first, the shop's the refused first.
                    $customerReturn->execute([(int)$refund['rma_id']]);
                    $byCustomer = (int)$customerReturn->fetchColumn() > 0;
                    $customerReturn->closeCursor();
                    $allPaid = $units !== [];
                    foreach ($units as $line) {
                        $item = (int)$line['order_item_id'];
                        $quantity = (int)$line['quantity'];
                        $fromDelivered = $byCustomer ? min($quantity, $delivered[$item] ?? 0) : 0;
                        $delivered[$item] = ($delivered[$item] ?? 0) - $fromDelivered;
                        $fromRefused = $receivable ? min($quantity - $fromDelivered, $refused[$item] ?? 0) : 0;
                        $refused[$item] = ($refused[$item] ?? 0) - $fromRefused;
                        $more = min($quantity - $fromDelivered - $fromRefused, $delivered[$item]);
                        $delivered[$item] -= $more;
                        $fromDelivered += $more;
                        if ($fromDelivered < $quantity) $allPaid = false;
                    }
                    if (!$receivable) {
                        $cash -= (int)$refund['amount'];
                        continue;
                    }
                    if (!$allPaid || (int)$refund['amount'] > $cash) continue;
                    $reopen->execute([(int)$refund['id']]);
                    if ($reopen->rowCount() !== 1) continue;
                    $cash -= (int)$refund['amount'];
                    foreach ($units as $line) $unrefund->execute([(int)$line['quantity'], (int)$line['quantity'], (int)$line['rma_item_id']]);
                    $rmaOpen->execute([(int)$refund['rma_id']]);
                    $touched = true;
                }
                if ($touched && $changed !== null) $changed->execute([(string)$order['store_id'], (string)$order['created_at']]);
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    private function tableExists(PDO $db, bool $isSqlite, string $table): bool {
        $stmt = $db->prepare($isSqlite ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }
};

<?php

// R75 (review round 33, low 4): before R74 the cash a delivered cash-on-delivery parcel collected at the door was not part of
// what the order had paid while its payment stayed pending (or closed unpaid when the rest was cancelled), so a return of
// those goods was credited against the "debt" (order_refunds 'unpaid-invoice', succeeded, nothing paid out). Since R74
// PaymentService::debt() takes that door cash off as well: the credit counted twice, the carrier's remittance booked the
// whole door cash and the customer was never paid back. Such an item refund becomes the payout it is now
// (ManualRefundPayout::unpaidQuantities()): pending, awaiting the admin's transfer, its units not refunded yet. Only up to
// the door cash. Run again it changes nothing.
// R76 (review round 34, medium 4, low 7): a unit counts as paid only when its parcel was delivered (its cash collected) by
// the time the return was credited (shipments.delivered_at <= order_refunds.created_at); the customer's return takes the
// delivered units first, the shop's the refused ones, in the order the refunds were made. Was: by today's parcels, so the
// refused unit credited against the debt before the other parcel arrived became a payout. A credit against the debt of
// paid and unpaid lines together (one credit note) moves its paid lines to a payout of their own; a line of both is left
// so and its paid part flagged for a manual refund (was: skipped, the customer's door cash never paid back); a payout
// still pending of units none of which was paid (R74's code once a parcel's cash was
// collected) is set against the debt instead (was: left awaiting a payout of money never received); one of paid and unpaid
// lines keeps the paid lines, the unpaid ones move to a refund set against the debt (was: all paid out).
return new class {
    private const RECEIVABLE = 'unpaid-invoice';
    private const OVERPAYMENT_FLAG = 'order_overpayment_';

    public function up(PDO $db, bool $isSqlite): void {
        foreach (['shipments' => ['cod_amount', 'tracking_status', 'delivered_at'], 'order_refunds' => ['payment_reference', 'rma_id'], 'credit_note_items' => ['refund_id']] as $table => $needed) {
            if (array_diff($needed, $this->columns($db, $isSqlite, $table)) !== []) return;
        }
        $orders = $db->query("SELECT DISTINCT o.id, o.store_id, o.created_at, o.currency, o.payment_method FROM orders o
            JOIN order_refunds r ON r.order_id = o.id AND r.store_id = o.store_id AND ((r.status = 'succeeded' AND r.payment_reference = '" . self::RECEIVABLE . "')
                OR (r.status = 'pending' AND COALESCE(r.payment_reference, '') = ''))
            WHERE COALESCE(o.payment_status, '') IN ('pending', 'authorized', '', 'cancelled')
              AND EXISTS (SELECT 1 FROM shipments s WHERE s.order_id = o.id AND s.store_id = o.store_id AND s.status = 'shipped'
                  AND s.tracking_status = 'delivered' AND s.cod_amount > 0)")->fetchAll(PDO::FETCH_ASSOC);
        if ($orders === []) return;
        $parcels = $db->prepare("SELECT si.order_item_id, s.tracking_status, s.delivered_at, SUM(si.quantity) FROM shipment_items si JOIN shipments s ON s.id = si.shipment_id
            WHERE s.order_id = ? AND s.store_id = ? AND s.status = 'shipped' AND s.tracking_status IN ('failed', 'delivered') GROUP BY si.order_item_id, s.tracking_status, s.delivered_at");
        $doorCash = $db->prepare("SELECT COALESCE(SUM(cod_amount), 0) FROM shipments WHERE order_id = ? AND store_id = ? AND status = 'shipped' AND tracking_status = 'delivered'");
        $refunds = $db->prepare("SELECT id, rma_id, credit_note_id, amount, status, COALESCE(payment_reference, '') AS reference, idempotency_key, created_at FROM order_refunds
            WHERE order_id = ? AND store_id = ? AND status IN ('pending', 'succeeded') ORDER BY id");
        $lines = $db->prepare('SELECT order_item_id, rma_item_id, quantity, gross FROM credit_note_items WHERE refund_id = ? AND rma_item_id > 0');
        $reopen = $db->prepare("UPDATE order_refunds SET status = 'pending', payment_reference = NULL WHERE id = ? AND status = 'succeeded' AND payment_reference = '" . self::RECEIVABLE . "'");
        $unrefund = $db->prepare('UPDATE rma_items SET refunded_quantity = CASE WHEN refunded_quantity > ? THEN refunded_quantity - ? ELSE 0 END WHERE id = ?');
        $rmaOpen = $db->prepare("UPDATE rma_requests SET status = 'received' WHERE id = ? AND status = 'refunded'");
        $settle = $db->prepare("UPDATE order_refunds SET status = 'succeeded', payment_reference = '" . self::RECEIVABLE . "' WHERE id = ? AND status = 'pending' AND COALESCE(payment_reference, '') = ''");
        $refund = $db->prepare('UPDATE rma_items SET refunded_quantity = CASE WHEN refunded_quantity + ? < received_quantity THEN refunded_quantity + ? ELSE received_quantity END WHERE id = ?');
        $shrink = $db->prepare("UPDATE order_refunds SET amount = ? WHERE id = ? AND status = 'pending' AND COALESCE(payment_reference, '') = ''");
        $shrinkReceivable = $db->prepare("UPDATE order_refunds SET amount = ? WHERE id = ? AND status = 'succeeded' AND payment_reference = '" . self::RECEIVABLE . "'");
        $split = $db->prepare("INSERT INTO order_refunds (store_id, order_id, rma_id, credit_note_id, amount, currency, status, payment_reference, idempotency_key, created_at, updated_at)
            SELECT store_id, order_id, rma_id, credit_note_id, ?, currency, ?, ?, ?, created_at, ? FROM order_refunds WHERE id = ?");
        $relink = $db->prepare('UPDATE credit_note_items SET refund_id = ? WHERE refund_id = ? AND rma_item_id = ?');
        $left = $db->prepare('SELECT COUNT(*) FROM rma_items WHERE rma_id = ? AND refunded_quantity < received_quantity');
        $rmaClose = $db->prepare("UPDATE rma_requests SET status = 'refunded', credit_note_id = ? WHERE id = ? AND status IN ('approved', 'received')");
        $flag = $db->prepare("INSERT INTO payment_transactions (order_id, store_id, provider, provider_ref, status, amount, currency, idempotency_key, raw_response, created_at, updated_at)
            SELECT ?, ?, ?, '', 'refund_manual_required', ?, ?, ?, ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM payment_transactions WHERE store_id = ? AND idempotency_key = ?)");
        // Capability review 807: the customer's return (account, or a withdrawal statement's) holds goods received only.
        $withdrawalLinked = $this->tableExists($db, $isSqlite, 'withdrawal_requests') && in_array('rma_id', $this->columns($db, $isSqlite, 'withdrawal_requests'), true);
        $customerReturn = $db->prepare('SELECT COUNT(*) FROM rma_requests r WHERE r.id = ? AND (COALESCE(r.customer_id, 0) > 0'
            . ($withdrawalLinked ? ' OR EXISTS (SELECT 1 FROM withdrawal_requests w WHERE w.rma_id = r.id)' : '') . ')');
        // The order's sales day is built again (SalesDaily::touchOrders()).
        $changed = $this->tableExists($db, $isSqlite, 'sales_daily_changes') ? $db->prepare('INSERT INTO sales_daily_changes (store_id, created_at) VALUES (?, ?)') : null;
        $now = gmdate('Y-m-d H:i:s');

        // SQLite: in the Migrator's transaction; MySQL: one of its own.
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            foreach ($orders as $order) {
                $key = [(int)$order['id'], (string)$order['store_id']];
                $parcels->execute($key);
                $refused = $delivered = [];
                foreach ($parcels->fetchAll(PDO::FETCH_NUM) as [$item, $tracking, $deliveredAt, $units]) {
                    if ($tracking === 'failed') $refused[(int)$item] = ($refused[(int)$item] ?? 0) + (int)$units;
                    else $delivered[(int)$item][] = [(string)$deliveredAt, (int)$units];
                }
                $doorCash->execute($key);
                $cash = (int)$doorCash->fetchColumn();
                $refunds->execute($key);
                $paidTaken = $unpaidTaken = [];
                $touched = false;
                foreach ($refunds->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lines->execute([(int)$row['id']]);
                    $units = $lines->fetchAll(PDO::FETCH_ASSOC);
                    $customerReturn->execute([(int)$row['rma_id']]);
                    $byCustomer = (int)$customerReturn->fetchColumn() > 0;
                    $customerReturn->closeCursor();
                    $paidUnits = $unpaidUnits = $paidGross = 0;
                    $unpaidLines = $paidLines = [];
                    $mixedLine = false;
                    foreach ($units as $line) {
                        $item = (int)$line['order_item_id'];
                        $quantity = (int)$line['quantity'];
                        // Units of the line delivered (cash collected) by the time of this refund, less those taken before.
                        $deliveredThen = 0;
                        foreach ($delivered[$item] ?? [] as [$at, $count]) if ($at === '' || $at <= (string)$row['created_at']) $deliveredThen += $count;
                        $paidFree = max(0, $deliveredThen - ($paidTaken[$item] ?? 0));
                        $refusedFree = max(0, ($refused[$item] ?? 0) - ($unpaidTaken[$item] ?? 0));
                        $fromRefused = $byCustomer ? 0 : min($quantity, $refusedFree);
                        $fromPaid = min($quantity - $fromRefused, $paidFree);
                        $paidTaken[$item] = ($paidTaken[$item] ?? 0) + $fromPaid;
                        $unpaidTaken[$item] = ($unpaidTaken[$item] ?? 0) + $quantity - $fromPaid;
                        $paidUnits += $fromPaid;
                        $unpaidUnits += $quantity - $fromPaid;
                        $paidGross += $quantity > 0 ? intdiv(abs((int)$line['gross']) * $fromPaid, $quantity) : 0;
                        if ($fromPaid === 0) $unpaidLines[] = $line;
                        elseif ($fromPaid < $quantity) $mixedLine = true;
                        else $paidLines[] = $line;
                    }
                    $receivable = $row['status'] === 'succeeded' && $row['reference'] === self::RECEIVABLE;
                    $payoutPending = $row['status'] === 'pending' && $row['reference'] === '';
                    if ($payoutPending && $units !== [] && $paidUnits === 0) {
                        // Low 7b: a payout of units none of which was paid lowers what the order owes instead.
                        $settle->execute([(int)$row['id']]);
                        if ($settle->rowCount() !== 1) continue;
                        foreach ($units as $line) $refund->execute([(int)$line['quantity'], (int)$line['quantity'], (int)$line['rma_item_id']]);
                        $left->execute([(int)$row['rma_id']]);
                        $open = (int)$left->fetchColumn();
                        $left->closeCursor();
                        if ($open === 0) $rmaClose->execute([(int)$row['credit_note_id'], (int)$row['rma_id']]);
                        $touched = true;
                        continue;
                    }
                    if ($payoutPending && $paidUnits > 0 && $unpaidLines !== [] && !$mixedLine) {
                        // A payout (R74's code) of paid and unpaid lines in one credit note: the unpaid lines move to a
                        // refund of their own set against the debt; the payout keeps the paid ones (was: all paid out).
                        $unpaidGross = array_sum(array_map(static fn(array $line): int => abs((int)$line['gross']), $unpaidLines));
                        $shrink->execute([(int)$row['amount'] - $unpaidGross, (int)$row['id']]);
                        if ($shrink->rowCount() !== 1) continue;
                        $split->execute([$unpaidGross, 'succeeded', self::RECEIVABLE, $row['idempotency_key'] . '-unpaid-r76', $now, (int)$row['id']]);
                        $splitId = (int)$db->lastInsertId();
                        foreach ($unpaidLines as $line) {
                            $relink->execute([$splitId, (int)$row['id'], (int)$line['rma_item_id']]);
                            $refund->execute([(int)$line['quantity'], (int)$line['quantity'], (int)$line['rma_item_id']]);
                        }
                        $cash -= (int)$row['amount'] - $unpaidGross;
                        $touched = true;
                        continue;
                    }
                    if (!$receivable) {
                        $cash -= (int)$row['amount'];
                        continue;
                    }
                    if ($paidUnits === 0) continue;
                    if ($unpaidUnits === 0 && (int)$row['amount'] <= $cash) {
                        $reopen->execute([(int)$row['id']]);
                        if ($reopen->rowCount() !== 1) continue;
                        $cash -= (int)$row['amount'];
                        foreach ($units as $line) $unrefund->execute([(int)$line['quantity'], (int)$line['quantity'], (int)$line['rma_item_id']]);
                        $rmaOpen->execute([(int)$row['rma_id']]);
                        $touched = true;
                    } elseif ($unpaidUnits > 0 && $paidLines !== [] && !$mixedLine && ($paidSum = array_sum(array_map(static fn(array $line): int => abs((int)$line['gross']), $paidLines))) <= $cash) {
                        // Low 7a: one credit note of paid and unpaid lines set against the debt: the paid lines move to a
                        // payout of their own, awaiting the admin's transfer; the unpaid ones stay set against the debt.
                        $shrinkReceivable->execute([(int)$row['amount'] - $paidSum, (int)$row['id']]);
                        if ($shrinkReceivable->rowCount() !== 1) continue;
                        $split->execute([$paidSum, 'pending', null, $row['idempotency_key'] . '-paid-r76', $now, (int)$row['id']]);
                        $splitId = (int)$db->lastInsertId();
                        foreach ($paidLines as $line) {
                            $relink->execute([$splitId, (int)$row['id'], (int)$line['rma_item_id']]);
                            $unrefund->execute([(int)$line['quantity'], (int)$line['quantity'], (int)$line['rma_item_id']]);
                        }
                        $rmaOpen->execute([(int)$row['rma_id']]);
                        $cash -= $paidSum;
                        $touched = true;
                    } elseif ($unpaidUnits > 0 && $paidGross > 0 && $paidGross <= $cash) {
                        // Low 7a: a line of paid and unpaid units in one credit note set against the debt: it stays so; its
                        // paid part, money the customer paid at the door, is flagged to be paid back by hand
                        // (PaymentService::excessReceived()).
                        $flagKey = self::OVERPAYMENT_FLAG . 'r76_migration_' . (int)$row['id'];
                        $flag->execute([(int)$order['id'], (string)$order['store_id'], (string)$order['payment_method'], $paidGross, strtolower((string)($order['currency'] ?? 'eur')), $flagKey,
                            json_encode(['event_type' => 'refund.manual_required', 'reason' => 'overpayment: door cash of goods credited against the debt (upgrade)', 'refund_id' => (int)$row['id']]),
                            $now, $now, (string)$order['store_id'], $flagKey]);
                        $cash -= $paidGross;
                        $touched = $touched || $flag->rowCount() === 1;
                    }
                }
                if ($touched && $changed !== null) $changed->execute([(string)$order['store_id'], (string)$order['created_at']]);
            }
            if ($own) $db->commit();
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /** @return list<string> */
    private function columns(PDO $db, bool $isSqlite, string $table): array {
        return $isSqlite
            ? array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'")->fetchAll(PDO::FETCH_COLUMN);
    }

    private function tableExists(PDO $db, bool $isSqlite, string $table): bool {
        $stmt = $db->prepare($isSqlite ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }
};

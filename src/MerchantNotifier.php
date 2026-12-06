<?php
/** Deduplicated merchant order-event notifications. */
class MerchantNotifier {
    public static function send(int $orderId, string $event): int {
        $order = Orders::byId($orderId);
        if (!$order) throw new RuntimeException("Order #{$orderId} not found");
        $cfg = require AppConfig::path(dirname(__DIR__));
        $notificationCfg = (array)($cfg['merchant_notifications'] ?? []);
        if (array_key_exists('enabled', $notificationCfg) && !$notificationCfg['enabled']) return 0;
        // Per-event switch, e.g. ['created' => true, 'paid' => false]; unlisted events stay on.
        if (array_key_exists($event, (array)($notificationCfg['events'] ?? [])) && !$notificationCfg['events'][$event]) return 0;
        $recipients = self::recipients($cfg);
        if (!$recipients) return 0;

        // 'withdrawal:<id>' is one event per withdrawal statement (an order may get several partial ones).
        $kind = explode(':', $event, 2)[0];
        if (array_key_exists($kind, (array)($notificationCfg['events'] ?? [])) && !$notificationCfg['events'][$kind]) return 0;
        $template = (string)($notificationCfg['templates'][$kind] ?? match ($kind) {
            'created' => 'merchant_order_created',
            'withdrawal' => 'merchant_withdrawal_received',
            'complaint' => 'merchant_complaint_received',
            'return' => 'merchant_rma_received',
            default => 'merchant_order_paid',
        });
        // R50: 'return:<rma id>' names that return request, its lines and the customer's reason.
        $rma = $kind === 'return' ? Rma::byId((int)(explode(':', $event, 2)[1] ?? 0)) : null;
        if ($kind === 'return' && ($rma === null || (int)$rma['order_id'] !== $orderId)) throw new RuntimeException("Return for order #{$orderId} not found");
        $rmaWithdrawal = $rma !== null && Rma::withinWithdrawal($order);
        // R29: written for the merchant: merchant_notifications.locale, else the store's language (the admin's default), not
        // the language the customer ordered in (a German order told a Slovak shop about it in German).
        $locale = trim((string)($notificationCfg['locale'] ?? ''));
        if ($locale === '') $locale = StoreContext::hasCurrent() ? StoreContext::current()->defaultLocale() : '';
        $paymentLabel = ($locale !== '' ? PaymentService::merchantLabel($order, $locale) : PaymentService::orderLabel($order, null))
            ?: (string)($order['payment_method'] ?? '');
        // R23 UX: the payment state in the e-mail's language ("Zaplatená"), not the code ("paid", "— pending").
        $paymentStatus = OrderStatusLabels::paymentOf($order, $locale);
        $sent = 0;
        foreach ($recipients as $recipient) {
            if (!self::claim($orderId, $event, $recipient)) continue;
            try {
                $items = Orders::items($orderId);
                // A withdrawal notice names only the lines of that statement and their sum, not the whole order.
                if ($kind === 'withdrawal') $items = self::withdrawnItems($orderId, (int)(explode(':', $event, 2)[1] ?? 0), $items);
                if ($rma !== null) $items = self::returnedItems((int)$rma['id'], $items);
                $result = MailService::send($template, $recipient, $locale, OrderAddress::mailVars($order, $locale) + ($rma === null ? [] : [
                    'rma_number' => (string)$rma['rma_number'],
                    'reason' => (string)$rma['reason'],
                    // R54 (review round 19, UX): as the customer was told (was: always "approve or reject").
                    'within_withdrawal' => $rmaWithdrawal,
                    'needs_approval' => !$rmaWithdrawal,
                    'admin_url' => self::adminUrl($cfg, '/admin.php?p=rma&status=requested'),
                ]) + [
                    'event' => $event,
                    'order_number' => (string)$order['order_number'],
                    'order_total' => I18n::price((int)$order['total'], $order['currency'] ?? null),
                    'customer_name' => (string)$order['customer_name'],
                    'customer_email' => (string)$order['customer_email'],
                    'payment_id' => (string)($order['payment_id'] ?? ''),
                    'payment_status' => $paymentStatus,
                    'payment_method' => $paymentLabel,
                    'awaiting_payment' => ($order['payment_status'] ?? '') !== 'paid',
                    'admin_url' => self::adminOrderUrl($cfg, $orderId),
                    'withdrawal_total' => I18n::price(array_sum(array_map(static fn(array $item): int => (int)$item['total'], $items)), $order['currency'] ?? null),
                    'items' => array_map(static fn(array $item): array => [
                        'name' => $item['name'],
                        'sku' => $item['sku'],
                        'quantity' => $item['quantity'],
                        'total' => I18n::price((int)$item['total'], $order['currency'] ?? null),
                    ], $items),
                ], $orderId);
                if (($result['status'] ?? '') === 'rate_limited') throw new MailRateLimited($result);
                if (($result['status'] ?? '') !== 'sent') {
                    throw new MailDeliveryFailed((string)($result['error'] ?? 'Mail send failed'));
                }
                // R25: the log provider only wrote it down; the merchant was not told, so it is not recorded as sent.
                self::finish($orderId, $event, $recipient, MailService::shownStatus($result), '');
                $sent++;
            } catch (Throwable $e) {
                self::finish($orderId, $event, $recipient, 'failed', $e->getMessage());
                // R76 (review round 34, medium 6): rate-limited, the job waits for the window (WorkerJobs::handleMerchantNotify()).
                if ($e instanceof MailRateLimited) throw new MailRateLimited($e->result, "Merchant notification rate limited for {$recipient}", $e);
                // R73: a refused mail is queued again (WorkerJobs::handleMerchantNotify()); any other error fails as before.
                $class = $e instanceof MailDeliveryFailed ? MailDeliveryFailed::class : RuntimeException::class;
                throw new $class("Merchant notification failed for {$recipient}", 0, $e);
            }
        }
        return $sent;
    }

    /**
     * Valid merchant inbox addresses: explicit override list, else the ones saved in Admin → Alerts & integrations (R66:
     * a merchant without a command line could not set any), else merchant_notifications.recipients, else admin_email.
     */
    public static function recipients(array $cfg, array $override = []): array {
        $recipients = $override ?: (OperationsSettings::recipients() ?: (array)($cfg['merchant_notifications']['recipients'] ?? []));
        if (!$recipients && !empty($cfg['admin_email'])) $recipients = [(string)$cfg['admin_email']];
        return array_values(array_unique(array_filter(
            array_map(static fn($email): string => trim((string)$email), $recipients),
            static fn(string $email): bool => (bool)filter_var($email, FILTER_VALIDATE_EMAIL)
        )));
    }

    /** The order lines a withdrawal statement covers (withdrawal_requests.items maps order_item id => quantity). */
    private static function withdrawnItems(int $orderId, int $statementId, array $items): array {
        $stmt = Db::get()->prepare('SELECT items FROM withdrawal_requests WHERE id = ? AND order_id = ?');
        $stmt->execute([$statementId, $orderId]);
        $withdrawn = (array)(json_decode((string)$stmt->fetchColumn(), true) ?: []);
        $out = [];
        foreach ($items as $item) {
            if (!array_key_exists((string)$item['id'], $withdrawn)) continue;
            // R70 (review round 29, low): a statement may withdraw part of a line — its units, not the line's.
            $units = max(1, min((int)$withdrawn[(string)$item['id']], (int)$item['quantity']));
            $item['total'] = intdiv((int)$item['total'] * $units, max(1, (int)$item['quantity']));
            $item['quantity'] = $units;
            $out[] = $item;
        }
        return $out;
    }

    /** The order lines of a return request with the quantity asked to be returned. */
    private static function returnedItems(int $rmaId, array $items): array {
        $quantities = array_column(Rma::items($rmaId), 'quantity', 'order_item_id');
        $out = [];
        foreach ($items as $item) {
            if (!isset($quantities[$item['id']])) continue;
            $returned = (int)$quantities[$item['id']];
            $item['total'] = intdiv((int)$item['total'] * $returned, max(1, (int)$item['quantity']));
            $item['quantity'] = $returned;
            $out[] = $item;
        }
        return $out;
    }

    private static function adminOrderUrl(array $cfg, int $orderId): string {
        return self::adminUrl($cfg, '/admin.php?p=order&id=' . $orderId);
    }

    private static function adminUrl(array $cfg, string $path): string {
        try {
            return Security::appUrl($cfg) . $path;
        } catch (RuntimeException $e) {
            return '';
        }
    }

    private static function claim(int $orderId, string $event, string $recipient): bool {
        $db = Db::get();
        $insert = $db->prepare(Db::insertIgnore() . " INTO merchant_notifications
            (order_id, event_key, recipient, status) VALUES (:order_id, :event, :recipient, 'processing')");
        $insert->execute([':order_id' => $orderId, ':event' => $event, ':recipient' => $recipient]);
        if ($insert->rowCount() === 1) return true;
        $staleBefore = Db::dateAddSeconds('updated_at', '900') . ' <= ' . Db::now();
        $retry = $db->prepare("UPDATE merchant_notifications SET status = 'processing', error = '', updated_at = " . Db::now() . "
            WHERE order_id = :order_id AND event_key = :event AND recipient = :recipient
              AND (status = 'failed' OR (status = 'processing' AND {$staleBefore}))");
        $retry->execute([':order_id' => $orderId, ':event' => $event, ':recipient' => $recipient]);
        return $retry->rowCount() === 1;
    }

    private static function finish(int $orderId, string $event, string $recipient, string $status, string $error): void {
        $sentAt = $status === 'sent' ? Db::now() : 'NULL';
        $stmt = Db::get()->prepare("UPDATE merchant_notifications SET status = :status, error = :error,
            sent_at = {$sentAt}, updated_at = " . Db::now() . "
            WHERE order_id = :order_id AND event_key = :event AND recipient = :recipient");
        $stmt->execute([
            ':status' => $status,
            ':error' => substr($error, 0, 1000),
            ':order_id' => $orderId,
            ':event' => $event,
            ':recipient' => $recipient,
        ]);
    }
}

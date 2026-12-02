<?php
/**
 * R20: an audit-log value as the admin reads it — the status codes of orders, payments and invoices and the
 * {"status": …} of products, customers, reviews, shipments and purchase orders by their labels; anything else as stored.
 */
final class AuditLogLabels {
    private const ORDER = ['order_status', 'order_dispute'];
    private const PAYMENT = ['payment_status', 'order_refund', 'payment_link', 'payment_webhook_ignored', 'payment_duplicate_capture'];
    private const STATUS_PREFIX = ['shipment' => 'admin.shipment.status.', 'product' => 'admin.product.status.', 'customer' => 'admin.customer.status.',
        'review' => 'admin.reviews.status.', 'purchase_order' => 'admin.po.status.', 'invoice_cancelled' => 'admin.invoice.status.', 'rma_status' => 'admin.rma.status.'];
    /** JSON keys of audit values that hold an amount in cents. */
    private const MONEY_KEYS = ['total', 'cod_amount', 'gross', 'price', 'compare_price', 'amount'];
    /** The currency of the record an audit entry is about. */
    private const CURRENCY_SQL = [
        'order' => 'SELECT currency FROM orders WHERE id = :id',
        'shipment' => 'SELECT o.currency FROM shipments s JOIN orders o ON o.id = s.order_id WHERE s.id = :id',
        'credit_note' => 'SELECT currency FROM invoices WHERE id = :id',
        'product' => 'SELECT currency FROM products WHERE id = :id',
        'price_list' => 'SELECT currency FROM price_lists WHERE id = :id',
    ];
    /**
     * R48 (review round 18, finding 2): the audit log needs only reports.view, but entries about orders, payments,
     * customers and admin accounts carry personal data (a customer's e-mail, refund and cancellation notes, order ids).
     * Their id, values and note are shown only with the permission of the page they belong to.
     */
    private const PERMISSION = [
        'order' => 'orders.view', 'order_status' => 'orders.view', 'order_refund' => 'orders.view', 'order_dispute' => 'orders.view',
        'order_backorder_allocated' => 'orders.view', 'payment_status' => 'orders.view', 'payment_link' => 'orders.view',
        'payment_link_sent' => 'orders.view', 'payment_webhook_ignored' => 'orders.view', 'payment_duplicate_capture' => 'orders.view',
        'payment_reference' => 'orders.view', 'shipment' => 'orders.view', 'invoice' => 'orders.view', 'invoice_cancelled' => 'orders.view',
        'credit_note' => 'orders.view', 'withdrawal' => 'orders.view', 'digital_delivery' => 'orders.view', 'orders_export' => 'orders.export',
        'complaint' => 'rma.manage', 'rma_receipt' => 'rma.manage', 'rma_status' => 'rma.manage', 'rma_refund_iban' => 'orders.view', // R68: the refund IBAN given/confirmed
        'customer' => 'customers.view', 'company' => 'customers.view', 'customer_group' => 'customers.view',
        'admin_account' => 'admins.manage',
        // R49 (low): every other entity follows its page too — the SMTP host and login of the mail settings, suppliers'
        // contacts, purchase orders, store settings, payment and shipping setup were readable with reports.view alone.
        'mail_settings' => 'mail.manage', 'operations_settings' => 'mail.manage', 'store_settings' => 'stores.manage', 'legal_text' => 'stores.manage', 'email_template' => 'emails.manage',
        'supplier' => 'import', 'purchase_order' => 'import', 'warehouse' => 'import', 'feed' => 'import', 'import' => 'import',
        'promotion' => 'pricing.manage', 'price_list' => 'pricing.manage', 'review' => 'products.edit', 'digital_asset' => 'products.edit',
        'shipping_methods' => 'shipping.manage', 'shipping_zones' => 'shipping.manage', 'shipping_zone_countries' => 'shipping.manage', 'shipping_rates' => 'shipping.manage',
        'shipping_file_method' => 'shipping.manage', // R58: Standard/Express settings of Admin → Shipping
        'packeta_settings' => 'shipping.manage', 'shipping_label' => 'orders.view', // Packeta settings, polled label statuses
        'payment_methods' => 'payments.manage', 'payment_method_countries' => 'payments.manage', 'payment_method_shipping' => 'payments.manage',
    ];
    /** R49: catalog entries anyone who sees the log may read (what the storefront shows anyway). */
    private const PUBLIC = ['product', 'inventory', 'category', 'brand', 'attribute', 'page', 'cache',
        'content_menu', 'content_banner', 'content_redirect', 'content_landing_page'];
    /** R49: field names the code writes into old/new values, shown by admin.audit.field.<name>. */
    private const FIELDS = ['idempotency_key', 'refund_id'];
    /** @var array<int, string> */
    private static array $currencies = [];

    /**
     * The permission an entry's details need beyond reports.view, or null when anyone who sees the log may read them.
     * R49: an entity neither listed nor public (a new one) is shown only to the owner until it is mapped.
     */
    public static function permission(string $entity): ?string {
        return self::PERMISSION[$entity] ?? (in_array($entity, self::PUBLIC, true) ? null : 'admins.manage');
    }

    /** R48: an e-mail address as the audit log keeps it: the first character and the domain ("j***@example.com"). */
    public static function maskEmail(string $email): string {
        $at = strrpos($email, '@');
        return $at === false || $at === 0 ? '***' : mb_substr($email, 0, 1) . '***' . substr($email, $at);
    }
    /** @var array<string, string> */
    private static array $recordCurrencies = [];

    public static function value(string $entity, ?string $value, ?int $entityId = null): string {
        $value = (string)$value;
        if ($value === '') return '';
        // R21: the amount a Stripe refund webhook records is in cents: shown in the order's currency.
        if ($entity === 'order_refund' && $entityId !== null && ctype_digit($value)) return self::amount((int)$value, self::orderCurrency($entityId));
        $code = preg_match('/^[a-z_]+$/', $value) === 1;
        // R49 (review round 19, low): a field the code names ("refund_id" read "Refund id") in words.
        if ($code && in_array($value, self::FIELDS, true)) return I18n::t('admin.audit.field.' . $value);
        if ($entity === 'order_refund' && in_array($value, ['pending', 'failed', 'succeeded'], true)) return $value === 'pending' ? OrderStatusLabels::payment('refund_pending') : OrderStatusLabels::transaction('refund_' . $value);
        if ($code && in_array($entity, self::ORDER, true)) return OrderStatusLabels::order($value);
        if ($code && in_array($entity, self::PAYMENT, true)) return OrderStatusLabels::payment($value);
        $prefix = self::STATUS_PREFIX[$entity] ?? null;
        if ($prefix !== null && $code) return self::label($prefix, $value);
        $fields = json_decode($value, true);
        $status = $prefix !== null && is_array($fields) && is_string($fields['status'] ?? null);
        $money = isset(self::CURRENCY_SQL[$entity]) && is_array($fields) && !array_is_list($fields) && self::hasAmount($fields);
        $named = is_array($fields) && !array_is_list($fields) && array_intersect(array_keys($fields), self::FIELDS) !== [];
        if (!$status && !$money && !$named) return $value;
        // R22: amounts in the JSON ("total": 1647000, "cod_amount", "gross", "price") are cents: shown in the record's currency.
        if ($money) $fields = self::amounts($fields, (string)($fields['currency'] ?? self::recordCurrency($entity, (int)$entityId)));
        $parts = [];
        foreach ($fields as $field => $fieldValue) {
            $parts[] = $field === 'status' && $status ? I18n::t('admin.th.status') . ': ' . self::label((string)$prefix, $fieldValue)
                : (in_array($field, self::FIELDS, true) ? I18n::t('admin.audit.field.' . $field) : $field) . ': ' . (is_scalar($fieldValue) ? (string)$fieldValue : (string)json_encode($fieldValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return implode('; ', $parts);
    }

    /** @param array<array-key, mixed> $fields */
    private static function amounts(array $fields, string $currency): array {
        foreach ($fields as $key => $value) {
            if (is_array($value)) $fields[$key] = self::amounts($value, $currency);
            elseif (is_int($value) && in_array($key, self::MONEY_KEYS, true)) $fields[$key] = self::amount($value, $currency);
        }
        return $fields;
    }

    /** @param array<array-key, mixed> $fields */
    private static function hasAmount(array $fields): bool {
        foreach ($fields as $key => $value) {
            if (is_array($value) ? self::hasAmount($value) : is_int($value) && in_array($key, self::MONEY_KEYS, true)) return true;
        }
        return false;
    }

    private static function recordCurrency(string $entity, int $id): string {
        $key = $entity . ':' . $id;
        if (!isset(self::$recordCurrencies[$key])) {
            $stmt = Db::get()->prepare(self::CURRENCY_SQL[$entity]);
            $stmt->execute([':id' => $id]);
            self::$recordCurrencies[$key] = (string)($stmt->fetchColumn() ?: '');
            if (self::$recordCurrencies[$key] === '' && StoreContext::hasCurrent()) self::$recordCurrencies[$key] = StoreContext::current()->currency();
        }
        return self::$recordCurrencies[$key];
    }

    /** R21: a refund amount written into an audit note, in the order's currency ("16 470 Ft"), not in cents. */
    public static function amount(int $cents, mixed $currency): string {
        return I18n::price($cents, strtolower((string)($currency ?: 'eur')));
    }

    /**
     * R21: a note as the admin reads it. Notes written before 2.1.3 carried refund amounts in cents
     * ("Manual refund of 1647000 completed by …", "Stripe full refund: 1647000 cents"): shown in the order's currency.
     * @param (callable(int): ?string)|null $orderCurrency the order's currency, by default read once per order
     */
    public static function note(string $entity, int $entityId, ?string $note, ?callable $orderCurrency = null): string {
        $note = (string)$note;
        // R22: a payment status change is noted with its event code ("admin.paid", "refund.requested"): in words.
        if ($entity === 'payment_status' && preg_match('/^[a-z_]+(?:\.[a-z_]+)+$/', $note) === 1) return self::event($note);
        // R23 UX: the notes the code writes (in English) in the admin's language; the log keeps what was written.
        if (isset(self::NOTES[$note])) return I18n::t('admin.audit.note.' . self::NOTES[$note]);
        foreach (self::NOTE_PREFIXES as $prefix => $key) {
            if (!str_starts_with($note, $prefix) || strlen($note) <= strlen($prefix)) continue;
            $detail = substr($note, strlen($prefix));
            // R36: a reversal names why its credit note's refund failed ("Item refund released by admin: …"), a refund note.
            if ($key === 'credit_reversed') $detail = self::note('order_refund', $entityId, $detail, static fn(int $id): string => self::recordCurrency('credit_note', $id));
            return I18n::format('admin.audit.note.' . $key, ['detail' => $detail]);
        }
        if (preg_match('/^Admin [a-z][a-z -]* delete$/', $note) === 1) return I18n::t('admin.audit.note.deleted');
        if (preg_match('/^Admin (?:' . self::SAVED_ENTITIES . ')$/', $note) === 1) return I18n::t('admin.audit.note.saved');
        if (preg_match('/^Admin [a-z][a-z -]* (edit|create)$/', $note, $m) === 1) return I18n::t('admin.audit.note.' . ($m[1] === 'edit' ? 'saved' : 'created'));
        if (preg_match('/^Order line (\d+): (\d+) units reserved after restock$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.backorder_reserved', ['line' => $m[1], 'units' => $m[2]]);
        }
        if (preg_match('/^Admin [a-z_]+: (.+)$/s', $note, $m) === 1) return I18n::format('admin.audit.note.saved_detail', ['detail' => $m[1]]);
        if (preg_match('/^(\S+) capture of an earlier payment attempt$/', $note, $m) === 1) return I18n::format('admin.audit.note.earlier_attempt', ['provider' => $m[1]]);
        if (!in_array($entity, ['order_refund', 'order_status'], true)) return $note;
        $orderCurrency ??= static fn(int $orderId): string => self::orderCurrency($orderId);
        // An amount written in cents before 2.1.3 (R22) or already formatted: in the order's currency either way.
        $money = static fn(string $amount): string => ctype_digit($amount) ? self::amount((int)$amount, $orderCurrency($entityId)) : $amount;
        if (preg_match('/^Refund of (.+?) re-queued by (.*)$/s', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_requeued', ['amount' => $money($m[1]), 'actor' => $m[2]]);
        }
        if (preg_match('/^Refund of (.+?) declined by the provider: (.*)$/s', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_declined', ['amount' => $money($m[1]), 'reason' => $m[2]]);
        }
        if (preg_match('/^Item refund (?:(\S+) )?of (.+?) booked while the refund of (.+) is in flight$/', $note, $m) === 1) {
            return (string)preg_replace('/ {2,}/', ' ', I18n::format('admin.audit.note.item_refund_in_flight',
                ['id' => $m[1], 'amount' => $money($m[2]), 'pending' => $money($m[3])]));
        }
        // R30: the provider's refund booked while the admin's is in flight (applyRefundEvent()) stayed in English.
        if (preg_match('/^(\S+) refund (\S+) of (.+?) booked while the refund of (.+) is in flight$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_in_flight', ['provider' => $m[1], 'id' => $m[2], 'amount' => $money($m[3]), 'pending' => $money($m[4])]);
        }
        if (preg_match('/^(\S+) refund (\S+) of (.+) was booked before refunds were booked by their id; not booked again$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_legacy_identified', ['provider' => $m[1], 'id' => $m[2], 'amount' => $money($m[3])]);
        }
        if (preg_match('/^(\S+) refund (\S+) of (.+) failed$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_failed', ['provider' => $m[1], 'id' => $m[2], 'amount' => $money($m[3])]);
        }
        if (preg_match('/^(Provider|Manual) refund of (.+?) (?:confirmed|completed) by (.*)$/s', $note, $m) === 1) {
            return I18n::format('admin.audit.note.refund_' . strtolower($m[1]), ['amount' => $money($m[2]), 'detail' => $m[3]]);
        }
        if (preg_match('/^Stripe refund (\S+) succeeded$/', $note, $m) === 1) return I18n::format('admin.audit.note.stripe_refund_succeeded', ['id' => $m[1]]);
        // R35 (low): the notes of a release that found the refund at the provider (R34) stayed in English.
        if (preg_match('/^Item refund release by (.*?): (\S+) refund (\S+) (was executed, booked instead|is still processed)$/s', $note, $m) === 1) {
            return I18n::format('admin.audit.note.item_refund_release_' . ($m[4] === 'is still processed' ? 'pending' : 'booked'), ['actor' => $m[1], 'provider' => $m[2], 'id' => $m[3]]);
        }
        if (preg_match('/^(\S+) refund (\S+) of a released item refund was executed$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.released_refund_executed', ['provider' => $m[1], 'id' => $m[2]]);
        }
        if (preg_match('/^Item refund (\d+) stopped: (\S+) refund (\S+) of the released item refund (\d+) paid it$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.duplicate_refund_stopped', ['refund' => $m[1], 'provider' => $m[2], 'id' => $m[3], 'released' => $m[4]]);
        }
        if (preg_match('/^Item refund (\d+) was already sent to (\S+): the released item refund (\d+) paid the same items \(\S+ refund (\S+)\)$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.duplicate_refund_sent', ['refund' => $m[1], 'provider' => $m[2], 'released' => $m[3], 'id' => $m[4]]);
        }
        if (preg_match('/^Item refund released by (.*?): (.*)$/s', $note, $m) === 1) {
            return I18n::format('admin.audit.note.item_refund_released', ['actor' => $m[1], 'detail' => $m[2]]);
        }
        if (preg_match('/^Stripe full refund: (.+?)(?: cents)?$/', $note, $m) === 1) {
            return I18n::format('admin.audit.note.stripe_full_refund', ['amount' => $money($m[1])]);
        }
        if (preg_match('~^Stripe refund: (\d+)/(\d+) cents$~', $note, $m) === 1 || preg_match('~^Stripe refund: (.+) of (.+)$~', $note, $m) === 1) {
            return I18n::format('admin.audit.note.stripe_refund', ['amount' => $money($m[1]), 'total' => $money($m[2])]);
        }
        return $note;
    }

    /** R23 UX: fixed audit notes => admin.audit.note.<key>. */
    private const NOTES = [
        'Admin create' => 'created', 'Content deleted' => 'deleted', 'Admin bulk delete' => 'deleted', 'Admin duplicate' => 'duplicated',
        'Order created' => 'order_created', 'Synthetic smoke order created' => 'smoke_order', 'Synthetic smoke checkout closed' => 'smoke_closed', 'Synthetic smoke order deleted' => 'smoke_deleted',
        'Manual order entered in the admin' => 'manual_order', 'Order items edited by admin' => 'items_edited', 'Item credit issued' => 'item_credit',
        'Invoice issued' => 'invoice_issued', 'CSV import' => 'csv_import', 'Cache flushed' => 'cache_flushed',
        'Re-authentication locked after repeated wrong passwords; session ended' => 'reauth_locked',
        'Admin price list prices' => 'prices', 'Admin supplier products' => 'supplier_products', 'Admin purchase order receipt' => 'receipt',
        'Admin variants' => 'variants', 'Admin digital asset toggle' => 'toggled', 'Admin review moderation' => 'moderated',
        'Admin customer status' => 'status', 'Admin shipment label' => 'label', 'Admin shipment shipped' => 'shipped',
        'Admin shipment tracking' => 'tracking', 'Admin shipment cancelled' => 'shipment_cancelled', 'Admin feed sync' => 'feed_sync',
        'Admin e-mail template override' => 'template_saved', 'Admin e-mail template reset' => 'template_reset', 'Admin B2B assignment' => 'b2b_assignment',
        'Admin status change' => 'status_change',
        // R29: notes the R23 list missed (pages, warehouses, feeds, store config, credit notes, mail settings, admin accounts).
        'Content updated' => 'saved', 'Content created' => 'created', 'Cancellation credit issued' => 'cancellation_credit',
        'Refund credit issued' => 'refund_credit', 'E-mail delivery settings changed' => 'mail_settings',
        'Packeta settings changed' => 'packeta_settings', 'Packeta tracking' => 'packeta_tracking',
        'Alerts and integrations changed' => 'operations_settings', 'Staging copy requested' => 'staging_requested', 'Admin stock transfer' => 'stock_transfer', 'Admin orders export' => 'orders_export', // R66
        'Admin account created' => 'created', 'Admin lifecycle changed' => 'status', 'Admin login succeeded' => 'login',
        'Admin password rotated and sessions revoked' => 'password_rotated', 'Admin device revoked' => 'device_revoked',
        // R30: two-factor sign-in and store permissions of admin accounts.
        'TOTP enrolled and recovery codes rotated' => 'mfa_enrolled', 'Store permissions changed' => 'permissions',
        // R32: payment recorded by hand in the admin (PaymentService::markPaidByAdmin()) stayed in English.
        'Admin payment' => 'admin_payment',
        // R34: the order history still showed these in English, and two (written before 2.3.11) in Slovak.
        'All goods shipped' => 'all_shipped', 'Payment confirmed via webhook' => 'webhook_paid', 'Manual order without charge' => 'manual_free',
        'Free digital order' => 'free_digital', 'Bezplatná digitálna objednávka' => 'free_digital',
        'Bank transfer received' => 'transfer_received', 'Platba prevodom prijatá' => 'transfer_received',
        'Provider refund confirmed' => 'provider_refund_confirmed', 'Settled by an already booked and credited full order refund' => 'provider_refund_confirmed', 'Refund confirmed via webhook' => 'webhook_refund',
        'Manual refund completed' => 'manual_refund_completed', 'Expired unpaid online checkout' => 'expired_online',
        'Expired unpaid offline order' => 'expired_offline', 'The payment provider declined the item refund' => 'item_refund_declined',
        // R36: the receipt of a return entered in the admin stayed in English.
        'Admin receipt' => 'return_receipt',
        // R58: the credit note of a return closed without payout (InvoiceService::balanceClosedReturn()).
        'Return closed without payout: credit moved to the returned goods\' rates' => 'outside_balance_credit',
    ];
    /** "Admin <entity>" notes of a plain admin save. */
    private const SAVED_ENTITIES = 'category|brand|promotion|price list|supplier|purchase order|shipment|digital asset save';
    /** R23 UX: notes "<prefix><detail>" => admin.audit.note.<key> with {detail}. Longer prefixes first. */
    private const NOTE_PREFIXES = [
        'Admin payment: ' => 'admin_payment_detail', 'Admin edit: ' => 'edited', 'Admin bulk price ' => 'bulk_price', 'Admin bulk ' => 'bulk', 'Refund: ' => 'refund',
        'Credit note reversed: ' => 'credit_reversed', 'Capture under another provider reference: ' => 'other_reference',
        'Payment captured on a cancelled order: ' => 'captured_cancelled', 'API v1 client ' => 'api_client',
        'New payment session ' => 'payment_session', 'Payment link e-mailed by ' => 'payment_link_sent', 'Stripe dispute: ' => 'dispute',
        'E-book delivery started by hand by ' => 'digital_delivery_manual', // R65
        // R70: Admin → Backups (BackupAdmin)
        'Backup made in the admin by ' => 'backup_made', 'Backup downloaded in the admin by ' => 'backup_downloaded',
        'Backup restored in the admin by ' => 'backup_restored', 'Backup restore failed in the admin, by ' => 'backup_restore_failed',
        'Backup uploaded in the admin by ' => 'backup_uploaded',
        // R34
        'Stripe webhook: ' => 'stripe_webhook', 'Bank transfer received: ' => 'transfer_received_detail', 'Platba prevodom prijatá: ' => 'transfer_received_detail',
        'Payment refund completed: ' => 'payment_refund_completed', 'Refund declined by the provider: ' => 'item_refund_declined_detail',
    ];

    /** "admin.paid" → "Set in the admin: Paid"; a known event by its label; a provider's own event code as it is. */
    private static function event(string $code): string {
        $status = str_starts_with($code, 'admin.') ? substr($code, 6) : '';
        $text = self::label('admin.audit.event.', $code);
        if ($text !== $code || $status === '' || str_contains($status, '.')) return $text;
        return strtr(I18n::t('admin.audit.event.admin'), ['{status}' => OrderStatusLabels::payment($status)]);
    }

    private static function orderCurrency(int $orderId): string {
        return self::$currencies[$orderId] ??= (string)(Orders::byId($orderId)['currency'] ?? '');
    }

    private static function label(string $prefix, string $code): string {
        $text = I18n::t($prefix . $code);
        return $text === $prefix . $code ? $code : $text;
    }
}

<?php
/**
 * What a customer needs to pay an order by bank transfer: the store's account
 * (stores.json legal.iban / legal.bic / legal.name), the exact amount and currency,
 * the variable symbol the merchant matches the transfer by (the order ID) and a
 * payment QR code with the same data in the payer's standard (PaymentQr).
 *
 * Shown only while a bank-transfer order still waits for money and the store has a
 * valid IBAN; paid, cancelled or expired orders get no payment instructions.
 */
final class BankTransferInstructions {
    private const CLOSED_STATUSES = ['cancelled', 'refunded', 'returned'];

    public static function forOrder(array $order, ?array $legal = null): ?array {
        if (!self::isBankTransfer($order) || (string)($order['payment_status'] ?? '') !== 'pending'
            || in_array((string)($order['status'] ?? ''), self::CLOSED_STATUSES, true)) {
            return null;
        }
        // R58 (review round 23, high V1): the seller's account (legal.seller): a store added in Admin → Stores has none of its own.
        $legal ??= StoreContext::current()->sellerLegal();
        $iban = self::storeIban($legal);
        if ($iban === '') return null;
        $bic = strtoupper(trim((string)($legal['bic'] ?? '')));
        if (!self::validBic($bic)) $bic = '';

        $amount = (int)$order['total'];
        $currency = strtolower((string)($order['currency'] ?? '') ?: 'eur');
        $variableSymbol = self::variableSymbol($order);
        $due = self::dueAt($order);
        $storeId = self::storeOf($order);
        $beneficiary = (string)($legal['name'] ?? '');
        // R23: the QR the payer's bank reads (PaymentQr): SPAYD for CZK, PAY by square for EUR from Slovakia, the SEPA
        // EPC code for EUR from elsewhere; other currencies get text instructions only.
        $qr = PaymentQr::for([
            'iban' => $iban, 'bic' => $bic, 'amount' => $amount, 'currency' => $currency,
            'variable_symbol' => $variableSymbol, 'due_date' => ShopTime::date('Ymd', $due, $storeId),
            'note' => (string)$order['order_number'], 'beneficiary' => $beneficiary,
        ], self::payerCountry($order, $legal));
        $suffix = PaymentQr::labelSuffix($qr['format']);
        return [
            'beneficiary' => $beneficiary,
            'bank' => (string)($legal['bank'] ?? ''),
            'iban' => $iban,
            'iban_display' => trim(chunk_split($iban, 4, ' ')),
            'account_number' => self::czechAccountNumber($iban),
            'bic' => $bic,
            'amount' => $amount,
            'amount_display' => I18n::price($amount, $currency),
            'currency' => strtoupper($currency),
            'variable_symbol' => $variableSymbol,
            'message' => (string)$order['order_number'],
            'due_date' => ShopTime::date('Y-m-d', $due, $storeId),
            'due_date_display' => I18n::date(ShopTime::date('Y-m-d', $due, $storeId)),
            'pay_by_square' => $qr['format'] === PaymentQr::PAY_BY_SQUARE ? $qr['payload'] : '',
            'qr_format' => $qr['format'],
            'qr_payload' => $qr['payload'],
            'qr_hint' => $qr['format'] === '' ? '' : I18n::t('bank_transfer.qr_hint' . $suffix),
            'qr_svg' => $qr['payload'] === '' ? '' : QrCode::svg($qr['payload'], I18n::t('bank_transfer.qr_label' . $suffix)),
        ];
    }

    /** The payer's country: the order's billing address (R31; else its delivery address), else the store's own country. */
    private static function payerCountry(array $order, array $legal): string {
        $country = strtoupper(trim((string)(OrderAddress::billing($order)['country'] ?? '')));
        return $country !== '' ? $country : strtoupper(trim((string)($legal['country'] ?? '')));
    }

    /** R23: the QR as a PNG attachment for the e-mails (no inline SVG there), null when the order has none. */
    public static function qrAttachment(array $order, ?array $legal = null): ?array {
        $bank = self::forApi($order, $legal);
        $payload = (string)($bank['qr_payload'] ?? '');
        $png = $payload === '' ? '' : QrCode::png($payload);
        return $png === '' ? null : ['filename' => 'payment-qr-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)$order['order_number']) . '.png',
            'content_type' => 'image/png', 'data' => $png];
    }

    /** Rendered instructions block for storefront pages, '' when there is nothing to pay by transfer. */
    public static function html(array $order): string {
        $instructions = self::forOrder($order);
        if ($instructions === null) return '';
        $labels = [];
        foreach (['title', 'intro', 'beneficiary', 'iban', 'account_number', 'bic', 'amount', 'variable_symbol', 'message', 'due_date', 'qr_hint'] as $key) {
            $labels[$key] = I18n::t('bank_transfer.' . $key);
        }
        if ($instructions['qr_hint'] !== '') $labels['qr_hint'] = $instructions['qr_hint'];
        return Template::render('storefront/bank-transfer', ['bt' => $instructions, 't' => $labels]);
    }

    /** Same instructions without the rendered QR image, for JSON and e-mail. */
    public static function forApi(array $order, ?array $legal = null): ?array {
        $instructions = self::forOrder($order, $legal);
        if ($instructions === null) return null;
        unset($instructions['qr_svg']);
        return $instructions;
    }

    /** Flat variables for mail templates: {{#if bank_transfer}} … {{bank_iban}} {{bank_amount}} {{bank_vs}}. */
    public static function mailVars(array $order): array {
        $bank = self::forApi($order);
        $vars = ['bank_transfer' => $bank !== null];
        $fields = ['beneficiary' => 'beneficiary', 'iban' => 'iban_display', 'account' => 'account_number', 'bic' => 'bic', 'amount' => 'amount_display',
            'vs' => 'variable_symbol', 'message' => 'message', 'due_date' => 'due_date'];
        foreach ($fields as $name => $field) $vars['bank_' . $name] = (string)($bank[$field] ?? '');
        // The e-mail is written in the order's language, whichever locale renders the job.
        $locale = (string)($order['locale'] ?? '');
        if ($bank !== null) $vars['bank_due_date'] = I18n::date((string)$bank['due_date'], $locale ?: null);
        // R29: the QR goes out as a PNG attachment (qrAttachment()); the e-mail now says so and how to use it.
        $tr = static fn(string $key): string => $locale !== '' ? I18n::tIn($key, $locale) : I18n::t($key);
        $vars['bank_qr_note'] = $bank !== null && (string)$bank['qr_payload'] !== '' && function_exists('gzcompress')
            ? $tr('bank_transfer.qr_attached') . ' ' . $tr('bank_transfer.qr_hint' . PaymentQr::labelSuffix((string)$bank['qr_format']))
            : '';
        return $vars;
    }

    /**
     * R65 (review round 25, low UX): a Czech IBAN's domestic account number, "prefix-number/bank code" without leading
     * zeros ("19-2000145399/0800", "2000145399/0800" without a prefix), which Czech payers type into their bank;
     * '' for any other IBAN.
     */
    public static function czechAccountNumber(string $iban): string {
        if (preg_match('/^CZ[0-9]{2}([0-9]{4})([0-9]{6})([0-9]{10})$/', $iban, $m) !== 1) return '';
        $prefix = ltrim($m[2], '0');
        return ($prefix !== '' ? $prefix . '-' : '') . (ltrim($m[3], '0') ?: '0') . '/' . $m[1];
    }

    /** Up to 10 digits the merchant finds the transfer by; the order ID is unique across stores. */
    public static function variableSymbol(array $order): string {
        return (string)(int)$order['id'];
    }

    private static function isBankTransfer(array $order): bool {
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
        return OfflinePaymentQueue::isOfflineTransfer($order, is_array($snapshot) ? $snapshot : []);
    }

    /** Days after the due date a transfer may still be on its way (bank processing) before the order is cancelled. */
    public const DEFAULT_GRACE_DAYS = 3;
    /** Days before the due date an unpaid transfer order is reminded (once). */
    public const DEFAULT_REMINDER_DAYS = 2;

    /** End (23:59:59 on the shop's calendar) of the day the transfer is due: $ttl (default: the configured term) after the order. */
    public static function dueAt(array $order, ?int $ttl = null): int {
        $created = strtotime((string)($order['created_at'] ?? '') . ' UTC') ?: ShopTime::now();
        $ttl ??= self::payWithinSeconds();
        // A term of whole days counts calendar days: 14 × 24 h across a daylight-saving change lands an hour short, on
        // the day before for an order placed in the first local hour after midnight.
        return $ttl % 86400 === 0
            ? ShopTime::endOfDay($created, intdiv($ttl, 86400), self::storeOf($order))
            : ShopTime::endOfDay($created + $ttl, 0, self::storeOf($order));
    }

    /**
     * When an unpaid transfer order may be cancelled: after the whole due day and bank_transfer_grace_days more
     * (default 3) on the shop's calendar, so money sent on the due day is credited before the order is released.
     */
    public static function cancelAfter(array $order, ?int $ttl = null): int {
        $grace = max(0, (int)(Security::config()['bank_transfer_grace_days'] ?? self::DEFAULT_GRACE_DAYS));
        return ShopTime::endOfDay(self::dueAt($order, $ttl), $grace, self::storeOf($order));
    }

    /** Start (00:00 local) of the day bank_transfer_reminder_days (default 2) before the due date. */
    public static function remindFrom(array $order, ?int $ttl = null): int {
        $lead = max(0, (int)(Security::config()['bank_transfer_reminder_days'] ?? self::DEFAULT_REMINDER_DAYS));
        return ShopTime::endOfDay(self::dueAt($order, $ttl), -$lead - 1, self::storeOf($order)) + 1;
    }

    /**
     * Queue one bank_transfer_reminder e-mail for each unpaid transfer order of the active store whose reminder day has
     * come and which is not yet due to be cancelled. The order row is claimed first, so a reminder is sent at most once.
     * Pending cash-on-delivery orders and transfers past their due date never get a reminder and keep matching the
     * query, so only orders still inside the payment term are read, page by page: they cannot crowd out the transfers.
     */
    public static function remindDue(?int $ttl = null, int $limit = 50): int {
        $db = Db::get();
        // Migration window: the code is deployed before 20261101120000_order_payment_reminder has run.
        if (!Db::hasColumn('orders', 'payment_reminder_sent_at', $db)) return 0;
        $ttl ??= self::payWithinSeconds();
        $now = ShopTime::now();
        $page = 200;
        // Due at the end of the day the term ends on the shop's calendar: two days of slack cover that and the time zone.
        $stmt = $db->prepare("SELECT * FROM orders WHERE store_id = :store AND status = 'pending' AND payment_status = 'pending'
            AND payment_reminder_sent_at IS NULL AND (payment_id IS NULL OR payment_id = '') AND created_at >= :oldest AND id > :after
            ORDER BY id ASC LIMIT {$page}");
        $claim = $db->prepare("UPDATE orders SET payment_reminder_sent_at = :now WHERE id = :id AND payment_reminder_sent_at IS NULL
            AND status = 'pending' AND payment_status = 'pending'");
        $params = [':store' => StoreContext::current()->id(), ':oldest' => gmdate('Y-m-d H:i:s', $now - $ttl - 2 * 86400)];
        $after = 0;
        $sent = 0;
        do {
            $stmt->execute($params + [':after' => $after]);
            $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($orders as $order) {
                if ($sent >= $limit) return $sent;
                $after = (int)$order['id'];
                if (!self::isBankTransfer($order) || trim((string)($order['customer_email'] ?? '')) === '') continue;
                if ($now < self::remindFrom($order, $ttl) || $now > self::dueAt($order, $ttl)) continue;
                $claim->execute([':now' => gmdate('Y-m-d H:i:s', $now), ':id' => (int)$order['id']]);
                if ($claim->rowCount() !== 1) continue;
                JobQueue::push('email_send', ['template' => 'bank_transfer_reminder', 'to' => (string)$order['customer_email'],
                    'locale' => (string)($order['locale'] ?? ''), 'order_id' => (int)$order['id']], 5);
                $sent++;
            }
        } while (count($orders) === $page);
        return $sent;
    }

    private static function storeOf(array $order): ?string {
        return isset($order['store_id']) ? (string)$order['store_id'] : null;
    }

    /** Unpaid transfers are released by PendingOrderExpiry; the payment is due before that. */
    private static function payWithinSeconds(): int {
        $cfg = require AppConfig::path(dirname(__DIR__));
        return PendingOrderExpiry::offlineTtls(is_array($cfg) ? $cfg : [])['bank_transfer'] ?? 14 * 86400;
    }

    /** The store's IBAN normalised (no spaces, upper case), '' when missing or invalid: the store cannot be paid by transfer. */
    public static function storeIban(?array $legal = null): string {
        $legal ??= StoreContext::current()->sellerLegal();
        $iban = strtoupper(preg_replace('/\s+/', '', (string)($legal['iban'] ?? '')) ?? '');
        return self::validIban($iban) ? $iban : '';
    }

    /** ISO 9362 shape of a BIC (SWIFT code), upper case: bank, country, location and an optional branch. */
    public static function validBic(string $bic): bool {
        return preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic) === 1;
    }

    /** ISO 13616 check digits of an IBAN without spaces, upper case. */
    public static function validIban(string $iban): bool {
        if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban)) return false;
        $rearranged = substr($iban, 4) . substr($iban, 0, 4);
        $remainder = 0;
        foreach (str_split($rearranged) as $char) {
            $digits = ctype_digit($char) ? $char : (string)(ord($char) - 55);
            foreach (str_split($digits) as $digit) $remainder = ($remainder * 10 + (int)$digit) % 97;
        }
        return $remainder === 1;
    }
}

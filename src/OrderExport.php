<?php
/**
 * Admin order list filters and the orders CSV export of the current store.
 * Every cell goes through Security::csvCell(), so customer-entered text such as
 * "=HYPERLINK(...)" opens in a spreadsheet as text, never as a formula.
 */
final class OrderExport {
    public const PERIODS = ['today', '7', '30', 'all'];
    public const COLUMNS = ['order_number', 'created_at', 'status', 'payment_status', 'payment_method', 'shipping_method',
        'customer_name', 'customer_email', 'customer_phone', 'company', 'street', 'zip', 'city', 'country',
        'currency', 'subtotal', 'shipping_cost', 'payment_fee', 'tax_amount', 'total', 'items', 'notes',
        // R31: who the order is invoiced to; the delivery address (and its company) when no other billing address was given.
        'billing_name', 'billing_company', 'billing_ico', 'billing_dic', 'billing_ic_dph', 'billing_street', 'billing_zip', 'billing_city', 'billing_country',
        // R65 (review round 25, medium 9): the order's invoice and its VAT by rate (the order's own breakdown until invoiced).
        'invoice_number', 'vat_breakdown'];

    /**
     * Normalized list filters (unknown values fall back to defaults) and the matching WHERE on alias o.
     *
     * @return array{q: string, period: string, status: string, payment_status: string, where: string, params: array<string,string>, index: string}
     */
    public static function filters(array $input, string $defaultPeriod = '30'): array {
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $filters = ['q' => $text('q'), 'period' => $text('period'), 'status' => $text('status'), 'payment_status' => $text('payment_status')];
        if (!in_array($filters['period'], self::PERIODS, true)) $filters['period'] = $defaultPeriod;
        if (!in_array($filters['status'], OrderWorkflow::statuses(), true)) $filters['status'] = '';
        if (!in_array($filters['payment_status'], PaymentService::paymentStatuses(), true)) $filters['payment_status'] = '';

        $where = ['o.store_id = :store'];
        $params = [':store' => StoreContext::current()->id()];
        if ($filters['q'] !== '') {
            $like = '%' . Db::likeLiteral(mb_strtolower($filters['q'])) . '%';
            $where[] = '(' . Db::lower('o.order_number') . " LIKE :q_number ESCAPE '!' OR " . Db::lower('o.customer_name') . " LIKE :q_name ESCAPE '!' OR "
                . Db::lower('o.customer_email') . " LIKE :q_email ESCAPE '!')";
            $params += [':q_number' => $like, ':q_name' => $like, ':q_email' => $like];
        }
        if ($filters['period'] !== 'all') {
            $where[] = 'o.created_at >= :since';
            $params[':since'] = SalesReport::sinceUtc($filters['period'] === 'today' ? 1 : (int)$filters['period']);
        }
        if ($filters['status'] !== '') {
            $where[] = 'o.status = :status';
            $params[':status'] = $filters['status'];
        }
        if ($filters['payment_status'] !== '') {
            $where[] = 'o.payment_status = :payment_status';
            $params[':payment_status'] = $filters['payment_status'];
        }
        return $filters + ['where' => implode(' AND ', $where), 'params' => $params, 'index' => self::listIndex($filters['status'], $filters['payment_status'])];
    }

    /**
     * R50 (review round 20, low): MySQL hint for a store's orders ordered by created_at (Db::forceIndex()): the index whose
     * equality columns are the filters, so the newest page is read in order instead of sorting every order of the store.
     */
    public static function listIndex(string $status, string $paymentStatus): string {
        $index = $status !== '' ? 'idx_orders_store_status_created'
            : ($paymentStatus !== '' ? 'idx_orders_store_payment_cover' : 'idx_orders_store_created');
        return Db::forceIndex('orders', $index);
    }

    /**
     * Write the filtered orders of the current store as CSV; returns the number of order rows. R65 (review round 25,
     * medium 9): a UTF-8 BOM first (Excel read the file as Windows-1250), created_at in the store's time zone (was UTC).
     */
    public static function writeCsv($out, array $input): int {
        $filters = self::filters($input, 'all');
        $invoice = static fn(string $column): string => "(SELECT i.{$column} FROM invoices i WHERE i.order_id = o.id AND i.type = 'invoice' AND i.status <> 'cancelled' ORDER BY i.id DESC LIMIT 1)";
        // Unbuffered on MySQL: orders stream to the CSV, so memory stays flat however many orders match.
        $stmt = Db::executeUnbuffered("SELECT o.*, (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS item_quantity,
                {$invoice('number')} AS invoice_number, {$invoice('vat_breakdown')} AS invoice_vat_breakdown
            FROM orders o{$filters['index']} WHERE {$filters['where']} AND o.is_synthetic = 0 ORDER BY o.created_at DESC, o.id DESC", $filters['params']);
        $zone = new DateTimeZone(StoreContext::current()->timezone());
        fwrite($out, "\xEF\xBB\xBF");
        // R64: a synthetic (post-deploy smoke) order is not exported. A failure mid-stream is logged, raised as an incident and thrown (CsvExportTruncated).
        return CsvExport::stream($out, $stmt, self::COLUMNS, static function (array $order) use ($zone): array {
            $address = json_decode((string)($order['shipping_addr'] ?? ''), true);
            $address = is_array($address) ? $address : [];
            // R68 (review round 27, low): a decimal comma, and the ZIP codes and phone numbers kept as text for Excel.
            $money = static fn(string $key): string => CsvExport::money((int)($order[$key] ?? 0));
            $utc = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr((string)$order['created_at'], 0, 19), new DateTimeZone('UTC'));
            $created = $utc ? $utc->setTimezone($zone)->format('Y-m-d H:i:s') : (string)$order['created_at'];
            $row = [
                $order['order_number'], $created, $order['status'], $order['payment_status'] ?? '', $order['payment_method'] ?? '', $order['shipping_method'] ?? '',
                $order['customer_name'], $order['customer_email'], $order['customer_phone'] ?? '', $address['company'] ?? '', $address['street'] ?? '', $address['zip'] ?? '', $address['city'] ?? '', $address['country'] ?? '',
                strtoupper((string)$order['currency']), $money('subtotal'), $money('shipping_cost'), $money('payment_fee'), $money('tax_amount'), $money('total'),
                (int)$order['item_quantity'], $order['notes'] ?? '',
            ];
            $billing = OrderAddress::billing($order);
            foreach (['name', 'company', 'ico', 'dic', 'ic_dph', 'street', 'zip', 'city', 'country'] as $key) $row[] = $billing[$key] ?? '';
            $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
            $breakdown = $order['invoice_vat_breakdown'] !== null ? json_decode((string)$order['invoice_vat_breakdown'], true) : ($snapshot['breakdown'] ?? null);
            $row[] = (string)($order['invoice_number'] ?? '');
            $row[] = self::vatBreakdownCell(is_array($breakdown) ? $breakdown : []);
            return array_map([CsvExport::class, 'cell'], $row);
        }, 'orders');
    }

    /** "23%: net 8,13 / VAT 1,87; 10% AT: net …" — a breakdown group supplied in another country (OSS) names it. */
    private static function vatBreakdownCell(array $rates): string {
        $parts = [];
        foreach ($rates as $key => $info) {
            if (!is_array($info)) continue;
            $country = strtoupper(trim((string)($info['country'] ?? '')));
            $parts[] = explode(' ', (string)$key)[0] . '%' . ($country !== '' ? ' ' . $country : '') . ': net ' . CsvExport::money((int)($info['net'] ?? 0))
                . ' / VAT ' . CsvExport::money((int)($info['vat'] ?? 0));
        }
        return implode('; ', $parts);
    }
}

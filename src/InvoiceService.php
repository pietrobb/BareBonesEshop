<?php
declare(strict_types=1);
/**
 * InvoiceService — issue, render, persist invoices.
 *
 * Once an invoice is issued for an order it is IMMUTABLE. Operator changes
 * to seller details (stores.json.legal) only affect FUTURE invoices —
 * past invoices keep the snapshot frozen at issuance time.
 *
 * To correct an invoice, issue a separate "credit note" (P1; not in v1).
 *
 * PDF generation: uses MinimalPdf (built-in). For full Unicode quality
 * (proper sk/cs/pl/hu diakritika), drop mPDF into vendor/mpdf/ — this
 * service will detect mpdf/autoload.php and route through Mpdf. See
 * vendor/mpdf/README.md.
 *
 * Numbering: gapless per (seller store, document type, year, prefix) via the invoice_number_counters table;
 * two series may never share a prefix (numberingConflicts(), allocateNumber()).
 * Format: {prefix}{YYYY}{NNNN}, e.g. "20260001", "DE-20260001".
 *
 * Storage: configured private invoice_storage_dir, outside the webroot.
 * Customer access: the signed-in owner through the account, a guest through a bearer link sent by e-mail. The link's
 * token is minted per mail (downloadLink()) and only its SHA-256 is stored (invoices.download_token), valid for
 * DOWNLOAD_LINK_TTL_DAYS; a new mail replaces the previous link.
 */
final class InvoiceService
{
    private static ?string $storageDir = null;
    private static ?array $storesOverride = null;
    /** Lowest baseline (mm from the top of A4) for invoice body text; the register note sits at 285 mm. */
    private const PDF_CONTENT_BOTTOM_MM = 278.0;
    /** Items table columns of the PDF: label key => [x, width] in mm, shared by the header and the rows. */
    private const PDF_ITEM_COLUMNS = ['col_item' => [20, 46], 'col_qty' => [68, 12], 'col_unit_net' => [82, 32], 'col_vat' => [116, 12],
        'col_net_total' => [130, 28], 'col_total' => [160, 30]];

    /** Days an e-mailed invoice link stays valid. */
    public const DOWNLOAD_LINK_TTL_DAYS = 30;

    public const STATUS_ISSUED    = 'issued';
    public const STATUS_CANCELLED = 'cancelled';

    /** R75 (review round 33, medium 1): idempotency key suffix of the unpaid units' credit note of a mixed return (credit()). */
    public const UNPAID_PART = '-unpaid';
    /** Delay before creditBookedRefund() checks an in-flight item refund again for the ($deferral + 1)-th time: 1, 2, 4 … 32 minutes, then hourly. */
    private static function bookedRefundDelay(int $deferral): int
    {
        return min(3600, 60 * 2 ** min($deferral, 6));
    }

    /**
     * R38 (low): the credit note waited 30 minutes for an in-flight item refund, whose refund job retries for about 9 hours
     * (WorkerJobs::refundRetryWindow()): it failed while the item refund could still settle. It now waits until that job
     * stopped retrying, plus an hour, then fails with a critical incident naming the order.
     */
    private static function bookedRefundWaitedOut(int $deferrals): bool
    {
        $waited = 0;
        for ($i = 0; $i < $deferrals; $i++) $waited += self::bookedRefundDelay($i);
        return $waited >= WorkerJobs::refundRetryWindow() + 3600;
    }

    /** EU member states for reverse-charge detection. */
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
        'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'GR',
    ];

    /** Order statuses after payment: only these orders get an invoice (admin button, worker, backfill alike). */
    public const INVOICEABLE_STATUSES = ['paid', 'processing', 'shipped', 'delivered'];

    /** True when the order may be invoiced: it reached a paid status and its payment did not fail or get cancelled. */
    public static function canIssue(array $order): bool
    {
        if (ManagedPayments::isManaged($order)) return false; // Stripe is the seller and sends the tax document
        // R73 (review round 31, medium 5): and the shipped part of a cancelled order (its rest is credited on issue).
        if ((string)($order['status'] ?? '') === 'cancelled') {
            return (string)($order['payment_status'] ?? '') !== 'failed' && Fulfillment::isShippedPartOfCancelled($order);
        }
        return in_array((string)($order['status'] ?? ''), self::INVOICEABLE_STATUSES, true)
            && !in_array((string)($order['payment_status'] ?? ''), ['cancelled', 'failed'], true);
    }

    /**
     * Days until the invoice is due: a purchase on invoice keeps the company's payment terms frozen on the order at
     * checkout; every other order the seller's default terms.
     */
    public static function paymentTermsDays(array $order, array $legal): int
    {
        $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? ''), true);
        $orderTerms = is_array($snapshot) && ($snapshot['service_type'] ?? '') === 'invoice' ? (int)($snapshot['payment_terms_days'] ?? 0) : 0;
        return $orderTerms > 0 ? $orderTerms : (int)($legal['payment_terms_days'] ?? 14);
    }

    /**
     * Issue an invoice for a paid order (see canIssue()). Idempotent: re-calling for the
     * same order_id returns the existing invoice. A cancelled invoice is replaced: it keeps its number and status for
     * the audit trail and is re-typed 'replaced', which frees the one-invoice-per-order slot for the new invoice.
     *
     * @return array Invoice row.
     */
    public static function issue(int $orderId, ?string $storeCode = null): array
    {
        return self::issueAttempt($orderId, $storeCode, 1);
    }

    /** MySQL/MariaDB picked this transaction as a deadlock victim (its work was rolled back and may simply be retried). */
    private static function deadlocked(\PDOException $e): bool
    {
        return Db::isMysql() && ((string)$e->getCode() === '40001' || (int)($e->errorInfo[1] ?? 0) === 1213);
    }

    private static function issueAttempt(int $orderId, ?string $storeCode, int $attempt): array
    {
        $existing = self::byOrderId($orderId);
        $replaces = null;
        if ($existing !== null) {
            if ((string)($existing['type'] ?? 'invoice') !== 'invoice' || (string)($existing['status'] ?? '') !== self::STATUS_CANCELLED) {
                // R44 (low 5): the issue that committed this invoice may have failed queueing its booked refunds' credit
                // notes (JobQueue::push after the commit); its retry ended here and they were lost. Those still missing
                // and not queued already are queued now.
                if ((string)($existing['type'] ?? 'invoice') === 'invoice') self::queueCreditsOfBookedRefunds($orderId);
                return $existing;
            }
            $replaces = (int)$existing['id'];
        }

        $order = Orders::byId($orderId);
        if (!$order) {
            throw new \RuntimeException("Order #{$orderId} not found");
        }
        if (ManagedPayments::isManaged($order)) {
            throw new \RuntimeException("Order #{$orderId} is sold by Stripe (Managed Payments), which sends the tax document; no invoice is issued");
        }
        if (!self::canIssue($order)) {
            throw new \RuntimeException("Order #{$orderId} is not paid (status {$order['status']}); no invoice is issued");
        }

        $items  = Orders::items($orderId);
        [$sellerCode, $store] = self::resolveStore($order, $storeCode);
        $legal  = $store['legal'] ?? [];

        $sellerSnapshot   = self::sellerSnapshot($legal);
        $customerSnapshot = self::customerSnapshot($order);
        $financialSnapshot = self::financialSnapshot($order);
        $vatBreakdown     = self::computeVatBreakdown($order, $items, $financialSnapshot);
        $locale           = self::resolveLocale($order, $store);
        // The seller's calendar, not the server's: a payment at 00:30 on 1 January is invoiced on 1 January in the new
        // year's number series even on a UTC container.
        $sellerZone       = StoreContext::timezoneFor($store);
        $issuedAt         = ShopTime::dateIn('Y-m-d', $sellerZone);
        $deliveryDate     = self::supplyDate($order, $issuedAt, $sellerZone);
        $paymentTermsDays = self::paymentTermsDays($order, $legal);
        $dueDate          = ShopTime::addDays($issuedAt, $paymentTermsDays);

        $db = Db::get();
        $db->beginTransaction();
        try {
            if ($replaces !== null) {
                $db->prepare("UPDATE invoices SET type = 'replaced' WHERE id = :id AND type = 'invoice' AND status = :cancelled")
                    ->execute([':id' => $replaces, ':cancelled' => self::STATUS_CANCELLED]);
            }
            // Allocate next number atomically.
            $year   = (int)substr($issuedAt, 0, 4);
            $prefix = self::numberPrefix($legal, 'invoice');
            $number = self::allocateNumber($db, $sellerCode, 'invoice', $year, $prefix);

            // Placeholder secret: the column is unique and required, but no link exists until a mail mints one.
            $token  = self::tokenHash(bin2hex(random_bytes(32)));

            $relPath = sprintf('%d/%02d/%s.pdf',
                $year, (int)substr($issuedAt, 5, 2), rawurlencode($number));
            $absPath = self::resolvePdfPath($relPath);

            $stmt = $db->prepare("
                INSERT INTO invoices (
                    order_id, store_id, number, issued_at, delivery_date, due_date, pdf_path,
                    total_net, total_vat, total_gross, currency,
                    vat_breakdown, customer_snapshot, seller_snapshot,
                    payment_method, locale, status, download_token,
                    vat_scenario, reverse_charge_note_key, financial_snapshot
                ) VALUES (
                    :order_id, :store, :number, :issued_at, :delivery_date, :due_date, :pdf_path,
                    :total_net, :total_vat, :total_gross, :currency,
                    :vat_breakdown, :customer_snapshot, :seller_snapshot,
                    :payment_method, :locale, :status, :download_token,
                    :vat_scenario, :note_key, :financial_snapshot
                )
            ");
            $stmt->execute([
                ':order_id'          => $orderId,
                ':store'             => StoreContext::current()->id(),
                ':number'            => $number,
                ':issued_at'         => $issuedAt,
                ':delivery_date'     => $deliveryDate,
                ':due_date'          => $dueDate,
                ':pdf_path'          => $relPath,
                // Invariant: net + VAT = gross, where gross is what the customer
                // actually paid (order.total). net is the reconciled remainder so
                // the three totals always tie out on the invoice.
                ':total_net'         => (int)$order['total'] - (int)$vatBreakdown['vat_total'],
                ':total_vat'         => (int)$vatBreakdown['vat_total'],
                ':total_gross'       => (int)$order['total'],
                ':currency'          => (string)($order['currency'] ?? 'eur'),
                ':vat_breakdown'     => json_encode($vatBreakdown['rates'], JSON_UNESCAPED_UNICODE),
                ':customer_snapshot' => json_encode($customerSnapshot, JSON_UNESCAPED_UNICODE),
                ':seller_snapshot'   => json_encode($sellerSnapshot, JSON_UNESCAPED_UNICODE),
                ':payment_method'    => (string)($order['payment_method'] ?? ''),
                ':locale'            => $locale,
                ':status'            => self::STATUS_ISSUED,
                ':download_token'    => $token,
                ':vat_scenario'      => $vatBreakdown['scenario'] ?? null,
                ':note_key'          => $vatBreakdown['note_key'] ?? null,
                ':financial_snapshot'=> $financialSnapshot === null ? null : json_encode($financialSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $invoiceId = (int)$db->lastInsertId();
            self::recordSeller($db, $invoiceId, $sellerCode);
            OssThreshold::record($db, $invoiceId);
            AuditLog::log('invoice', $invoiceId, null, ['number' => $number, 'order_id' => $orderId, 'type' => 'invoice', 'seller' => $sellerCode,
                'total_gross' => (int)$order['total'], 'currency' => (string)($order['currency'] ?? 'eur')] + ($replaces !== null ? ['replaces_invoice_id' => $replaces] : []),
                'Invoice issued');

            $db->commit();
        } catch (\PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            // Race lost: a concurrent issue() inserted the invoice between our
            // byOrderId() check and the INSERT — the uq_invoices_order_invoice
            // unique index fired (SQLSTATE 23000). Return the winner's invoice
            // (idempotent semantics). Counter increment rolled back with the tx.
            if ((string)$e->getCode() === '23000') {
                $existing = self::byOrderId($orderId);
                if ($existing !== null) {
                    return $existing;
                }
            }
            // The first number of a new series: two issuers can still deadlock creating its counter row. The victim
            // was rolled back whole, so it starts over (and finds the other's invoice if it was the same order).
            if (self::deadlocked($e) && $attempt < 3) return self::issueAttempt($orderId, $storeCode, $attempt + 1);
            throw $e;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        // R41 (low 4, capability review 533): refunds booked before the invoice existed get their credit notes now, however
        // it is issued (invoice_issue job, the admin's button, cli/invoices-backfill.php). Only a newly issued invoice.
        // R42 (low 3): queued right after the commit, before the PDF: a failed PDF write left the invoice committed and its
        // credit notes never queued (a retry finds the invoice and returns before this line); the PDF is rebuilt on demand.
        self::queueCreditsOfBookedRefunds($orderId);
        // R73 (review round 31, medium 5): the shipped part of a cancelled order invoiced after its cancellation: the
        // cancellation credit note of its rest (creditClosure(); the job queued at the cancellation found no invoice).
        if ((string)$order['status'] === 'cancelled') JobQueue::push('closure_credit_note', ['order_id' => $orderId], 3);

        // Render PDF AFTER successful commit (filesystem is non-transactional).
        $invoice = self::byId($invoiceId);
        $vatBreakdown['services_only'] = self::servicesOnly($order);
        $pdfBin  = self::renderPdf($invoice, self::invoiceRows($invoice, $order, $items, $financialSnapshot), $sellerSnapshot, $customerSnapshot, $vatBreakdown);
        self::writePdf($absPath, $pdfBin);

        return $invoice;
    }

    /**
     * Date of supply (dátum dodania) of an order: the earlier of the payment being received and the goods being
     * shipped, else the order date — never the day a late or backfilled invoice happens to be issued.
     */
    private static function supplyDate(array $order, string $issuedAt, string $sellerZone): string
    {
        $localDate = static function (string $timestamp) use ($sellerZone): ?string {
            $time = trim($timestamp) === '' ? false : strtotime($timestamp . ' UTC');
            return $time === false ? null : ShopTime::dateIn('Y-m-d', $sellerZone, $time);
        };
        $events = [];
        foreach ([
            'payment_transactions' => "SELECT MIN(created_at) FROM payment_transactions WHERE order_id = :order AND status = 'paid'",
            'shipments' => 'SELECT MIN(shipped_at) FROM shipments WHERE order_id = :order AND shipped_at IS NOT NULL',
        ] as $table => $sql) {
            if (!Db::tableExists($table)) continue;
            $stmt = Db::get()->prepare($sql);
            $stmt->execute([':order' => (int)$order['id']]);
            $date = $localDate((string)$stmt->fetchColumn());
            if ($date !== null) $events[] = $date;
        }
        $supply = $events !== [] ? min($events) : ($localDate((string)($order['created_at'] ?? '')) ?? $issuedAt);
        return min($supply, $issuedAt);
    }

    /**
     * R33 (low): the invoice_issued e-mail of this invoice already reached the buyer (sent, not only written to the log).
     * Each step of a purchase on invoice (accepted, shipped, paid) and a cash on delivery order (shipped, paid) queues an
     * invoice_issue job; issuing is idempotent, but every job mailed the same invoice again. The admin's "resend" still does.
     */
    public static function mailed(array $invoice): bool
    {
        $number = substr((string)json_encode(['invoice_number' => (string)$invoice['number']], JSON_UNESCAPED_UNICODE), 1, -1);
        $stmt = Db::get()->prepare("SELECT 1 FROM email_log WHERE order_id = :order AND store_id = :store AND template = 'invoice_issued'
            AND status = 'sent' AND adapter <> 'log' AND payload LIKE :number ESCAPE '!' LIMIT 1");
        $stmt->execute([':order' => (int)$invoice['order_id'], ':store' => StoreContext::current()->id(), ':number' => '%' . Db::likeLiteral($number) . '%']);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Variables of the invoice_issued e-mail: what the templates of every language print (amount, dates, the online
     * link and the seller), whichever path sends it — the worker after payment or the admin's issue / resend.
     * @return array<string, string|bool>
     */
    public static function mailVars(array $invoice, array $order): array
    {
        $seller = json_decode((string)($invoice['seller_snapshot'] ?? ''), true) ?: [];
        $total = I18n::price((int)$invoice['total_gross'], (string)($invoice['currency'] ?? 'eur'));
        // The token is store-scoped and a store on its own domain is resolved by host: the link must use that host.
        $link = self::downloadLink((int)($invoice['id'] ?? 0));
        $appUrl = Security::configuredAppUrl();
        $link = $appUrl === null ? $link : Security::storeAppUrl($appUrl, StoreContext::current()->config()) . Template::seoPath($link);
        $documentLocale = (string)($order['locale'] ?? '') ?: (string)($invoice['locale'] ?? '');
        // The customer's language, not the one of the admin resending it (storeUrl() adds the active ?lang=).
        $link = $documentLocale === '' ? Bootstrap::withoutLang($link) : Template::withOrderLang($link, ['locale' => $documentLocale]);
        $mailLocale = $documentLocale ?: I18n::locale();
        // R23 UX: an invoice of a paid order is a receipt, as on its PDF ("Uhradené"): no amount due and no due date.
        $paid = self::orderSettled((int)($invoice['order_id'] ?? ($order['id'] ?? 0)));
        return [
            'invoice_paid' => $paid,
            'invoice_due' => !$paid,
            'order_number' => (string)($order['order_number'] ?? ''),
            'invoice_number' => (string)$invoice['number'],
            'customer_name' => (string)($order['customer_name'] ?? ''),
            'issued_at' => I18n::date((string)$invoice['issued_at'], $mailLocale),
            'due_date' => I18n::date((string)$invoice['due_date'], $mailLocale),
            'total_gross_formatted' => $total,
            'invoice_total' => $total,
            'invoice_download_url' => $link,
            'seller_name' => (string)($seller['name'] ?? ''),
        ];
    }

    /** Whether the order supplied nothing but digital (electronically supplied) goods. */
    private static function servicesOnly(array $order): bool
    {
        return ($order['shipping_method'] ?? '') === 'digital';
    }

    /** Received quantity of one RMA item not yet committed to a credit note or an exchange. */
    private static function uncommittedQuantity(array $rmaItem): int {
        $stmt = Db::get()->prepare("SELECT
                COALESCE((SELECT SUM(cni.quantity) FROM credit_note_items cni JOIN order_refunds r ON r.id=cni.refund_id WHERE cni.rma_item_id=:item AND " . Rma::LIVE_REFUND_SQL . "),0) AS credited,
                COALESCE((SELECT SUM(re.quantity) FROM return_exchanges re WHERE re.rma_item_id=:item2 AND re.store_id=:store AND re.status!='cancelled'),0) AS exchanged");
        $stmt->execute([':item' => (int)$rmaItem['id'], ':item2' => (int)$rmaItem['id'], ':store' => StoreContext::current()->id()]);
        $reserved = $stmt->fetch(PDO::FETCH_ASSOC);
        return (int)$rmaItem['received_quantity'] - max((int)$reserved['credited'], (int)$rmaItem['refunded_quantity']) - (int)$reserved['exchanged'];
    }

    /**
     * What of $source the credit notes issued on it so far (item and refund credit notes) have not credited yet: per
     * VAT breakdown key the gross, net and supply, and the whole remaining gross. R14 #2: a refund credit note took its
     * VAT split from the whole invoice, so after an item credit note at 23 % more 23 % VAT was credited than invoiced.
     * @return array{rates: array<string, array{gross: int, net: int, supply: array}>, gross: int}
     */
    private static function uncredited(PDO $db, array $source): array {
        $rates = [];
        foreach (json_decode((string)$source['vat_breakdown'], true) ?: [] as $key => $info) {
            if (!is_array($info)) continue;
            $gross = (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0);
            if ($gross > 0) $rates[(string)$key] = ['gross' => $gross, 'net' => (int)($info['net'] ?? 0), 'supply' => self::supplyOf($info)];
        }
        if (!$rates) $rates['0'] = ['gross' => (int)$source['total_gross'], 'net' => (int)$source['total_gross'], 'supply' => []];
        $left = (int)$source['total_gross'];
        $stmt = $db->prepare("SELECT total_gross, vat_breakdown FROM invoices WHERE refers_to_invoice_id = :source AND type = 'credit_note' AND store_id = :store AND status <> :cancelled");
        $stmt->execute([':source' => (int)$source['id'], ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $credit) {
            $left += (int)$credit['total_gross']; // negative
            foreach (json_decode((string)$credit['vat_breakdown'], true) ?: [] as $key => $info) {
                if (!is_array($info) || !isset($rates[(string)$key])) continue;
                $rates[(string)$key]['gross'] += (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0);
                $rates[(string)$key]['net'] += (int)($info['net'] ?? 0);
            }
        }
        $rates = array_filter($rates, static fn(array $rate): bool => $rate['gross'] > 0);
        foreach ($rates as &$rate) $rate['net'] = max(0, min($rate['net'], $rate['gross']));
        unset($rate);
        return ['rates' => $rates, 'gross' => max(0, min($left, array_sum(array_column($rates, 'gross'))))];
    }

    /**
     * R15 high 3: item credit lines capped, per VAT breakdown key, at what $source still has uncredited at that key
     * (uncredited()['rates']). A refund credit note took a share of every rate, so the full price of a returned item
     * could credit more at its rate than the invoice has left there: negative VAT at that rate. The lines of a capped
     * key are scaled down together (gross in proportion, the last line takes the remainder; net in proportion, capped
     * at the uncredited base). Keys the invoice never had are left as they are.
     * R58 (review round 23, medium S1): R57 credited what the caps took at the invoice's other rates with room left
     * ($spill), even a rate with nothing returned; money refunded outside the returns now reverses its own credit at
     * those rates on the return that counts it (outsideLines()), so a later return finds its goods' rate uncredited.
     * Lines with negative gross (such a reversal) are never capped.
     * @return array{0: list<array>, 1: array{gross: int, net: int, vat: int}, 2: array<string, array>}
     */
    private static function capToUncredited(array $lines, array $rates, array $source): array {
        $sourceKeys = array_map('strval', array_keys(json_decode((string)$source['vat_breakdown'], true) ?: []));
        $byKey = [];
        foreach ($lines as $index => $line) {
            $byKey[VatService::breakdownKey((int)$line['rate_basis_points'], (string)($line['country'] ?? ''), (string)($line['supply'] ?? ''))][] = $index;
        }
        foreach ($byKey as $key => $indexes) {
            $key = (string)$key;
            if (!isset($rates[$key]) && !in_array($key, $sourceKeys, true)) continue;
            $allowedGross = (int)($rates[$key]['gross'] ?? 0);
            $allowedNet = (int)($rates[$key]['net'] ?? 0);
            $gross = array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['gross'], $indexes));
            if ($gross > $allowedGross) {
                // R66 (review round 26, low): the cents the proportional shares round off go to the lines from the last
                // one, each up to its own value. Was: all to the last line, so with three lines cut by 1 cent it was
                // credited 1001 of its 1000 (and the cut cent was spilled to another line): "Refunded in full" over value.
                $left = $allowedGross;
                $shares = [];
                foreach ($indexes as $i) {
                    $shares[$i] = intdiv((int)$lines[$i]['gross'] * $allowedGross, max(1, $gross));
                    $left -= $shares[$i];
                }
                for ($p = count($indexes) - 1; $left > 0 && $p >= 0; $p--) {
                    $i = $indexes[$p];
                    $add = min($left, max(0, (int)$lines[$i]['gross'] - $shares[$i]));
                    $shares[$i] += $add;
                    $left -= $add;
                }
                foreach ($indexes as $i) {
                    $lineGross = (int)$lines[$i]['gross'];
                    $lines[$i]['net'] = $lineGross > 0 ? (int)round((int)$lines[$i]['net'] * $shares[$i] / $lineGross) : 0;
                    $lines[$i]['gross'] = $shares[$i];
                }
            }
            $net = array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['net'], $indexes));
            for ($p = count($indexes) - 1; $net > $allowedNet && $p >= 0; $p--) {
                $cut = min($net - $allowedNet, (int)$lines[$indexes[$p]]['net']);
                $lines[$indexes[$p]]['net'] -= $cut;
                $net -= $cut;
            }
            // R59 (review round 24, low): the credit that leaves a rate nothing uncredited takes its net rest too. Was:
            // each credit note rounded its net alone, so a rate fully credited kept ±1 cent of net (gross 0) in 2.8 %.
            $last = $indexes[count($indexes) - 1];
            if ($allowedGross > 0 && array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['gross'], $indexes)) === $allowedGross
                && $net !== $allowedNet && ($fixed = (int)$lines[$last]['net'] + $allowedNet - $net) >= 0 && $fixed <= (int)$lines[$last]['gross']) {
                $lines[$last]['net'] = $fixed;
                $net = $allowedNet;
            }
            // R61 (review round 26, low 2): nor more VAT than the rate has uncredited. Only the net was bounded, so a credit
            // capped below the rate's rest (money refunded outside the return) rounded its net down and credited 1 cent of
            // VAT more than the invoice had left (2381 against 2380 at 23 %); its net takes that cent.
            $over = array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['gross'], $indexes)) - $net - ($allowedGross - $allowedNet);
            for ($p = count($indexes) - 1; $allowedGross > 0 && $over > 0 && $p >= 0; $p--) {
                $raise = min($over, (int)$lines[$indexes[$p]]['gross'] - (int)$lines[$indexes[$p]]['net']);
                if ($raise <= 0) continue;
                $lines[$indexes[$p]]['net'] += $raise;
                $over -= $raise;
            }
            foreach ($indexes as $i) $lines[$i]['vat'] = (int)$lines[$i]['gross'] - (int)$lines[$i]['net'];
        }
        return self::creditTotals($lines);
    }

    /**
     * capToUncredited() at what $source has uncredited now, plus legacySpill().
     * @return array{0: list<array>, 1: array{gross: int, net: int, vat: int}, 2: array<string, array>}
     */
    private static function capCredit(PDO $db, array $lines, array $source, array $order, bool $keepOutside = false): array {
        $rates = self::uncredited($db, $source)['rates'];
        $capped = self::capToUncredited($lines, $rates, $source);
        $spill = self::legacySpill($db, $source, $order, $lines, $capped[0], $rates, $keepOutside);
        return $spill === [] ? $capped : self::creditTotals([...$capped[0], ...$spill]);
    }

    /**
     * R59 (review round 24, finding 2): returns that counted money refunded outside the returns before R58 (closed without
     * payout, or credited less that money) never reversed that money's credit at the rates of the goods kept, so the
     * later return of those goods finds their rate short and capToUncredited() cuts it (A 20 € at 23 % closed under R57
     * after 20 € refunded in the dashboard, then B 10 € at 5 %: 3.33 € instead of 10 €). What the caps take is credited
     * at the rates that have more uncredited than the goods not returned yet are worth there (invoiced less the full
     * value of the goods returned so far, returnedValue()), the largest excess first. After R58 no rate has such an
     * excess, so nothing moves; unlike R57's spill, a rate whose goods the customer keeps is never credited for them.
     * R60 (review round 25, low): with $keepOutside (the merchant keeps money refunded outside the returns, e.g. a
     * discount for a late delivery, off this return) it is: that money becomes a reduction of the goods kept, so what it
     * credited at the returned goods' rates moves to the rates with room. Was: such money always came off the return.
     * @return list<array>
     */
    private static function legacySpill(PDO $db, array $source, array $order, array $draft, array $capped, array $rates, bool $keepOutside = false): array {
        $positive = static fn(array $lines): int => array_sum(array_map(static fn(array $line): int => max(0, (int)$line['gross']), $lines));
        $short = $positive($draft) - $positive($capped);
        if ($short <= 0 || $capped === []) return [];
        $returned = $keepOutside ? [] : self::returnedValue($db, $source, $order);
        if ($returned === [] && !$keepOutside) return [];
        $breakdown = json_decode((string)$source['vat_breakdown'], true) ?: [];
        $used = [];
        foreach ($capped as $line) {
            $key = self::lineKey($line);
            $used[$key]['gross'] = ($used[$key]['gross'] ?? 0) + (int)$line['gross'];
            $used[$key]['net'] = ($used[$key]['net'] ?? 0) + (int)$line['net'];
        }
        $room = [];
        foreach ($rates as $key => $rate) {
            $key = (string)$key;
            $info = $breakdown[$key] ?? null;
            if (!is_array($info)) continue;
            $kept = $keepOutside ? 0 : (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0) - (int)($returned[$key] ?? 0);
            $left = min((int)$rate['gross'] - $kept, (int)$rate['gross'] - (int)($used[$key]['gross'] ?? 0));
            if ($left > 0) $room[$key] = $left;
        }
        arsort($room);
        // R65 (review round 25, low): each line the caps cut takes back what it lost, at the other rates. Was: all of it on
        // the first line, so that item was credited beyond its value and reports booked the refund on the wrong product.
        $lineShort = $number = [];
        foreach ($draft as $i => $line) {
            if ((int)$line['rma_item_id'] <= 0 || !isset($capped[$i])) continue;
            $cut = (int)$line['gross'] - (int)$capped[$i]['gross'];
            if ($cut > 0) $lineShort[$i] = $cut;
            $number[$i] = 0;
            foreach ($capped as $other) {
                if ((int)$other['rma_item_id'] < 0 && (int)$other['order_item_id'] === (int)$line['order_item_id']) {
                    $number[$i] = max($number[$i], -(int)$other['rma_item_id'] - (int)$line['rma_item_id'] * 16);
                }
            }
        }
        if ($lineShort === []) $lineShort = [array_key_first($capped) => $short];
        $spilled = [];
        foreach ($room as $key => $left) {
            $key = (string)$key;
            if ($short <= 0) break;
            $gross = min($left, $short);
            $netLeft = max(0, (int)$rates[$key]['net'] - (int)($used[$key]['net'] ?? 0));
            $net = min($netLeft, (int)round((int)$rates[$key]['net'] * $gross / max(1, (int)$rates[$key]['gross'])), $gross);
            // R62 (review round 27, low 3): nor more VAT than the rate has left beside the capped lines (capToUncredited()
            // bounds those, not these). Was: the net in the rate's proportion next to lines that took a cent more VAT than
            // theirs, so "Refunded in full" credited 6.85 € of VAT at 23 % on an invoice with 6.84 €.
            $vatLeft = (int)$rates[$key]['gross'] - (int)$rates[$key]['net'] - (int)($used[$key]['gross'] ?? 0) + (int)($used[$key]['net'] ?? 0);
            if ($gross - $net > max(0, $vatLeft)) $net = min($gross, $netLeft, $gross - max(0, $vatLeft));
            $supply = $rates[$key]['supply'] ?? [];
            [$grossLeft, $netLeft] = [$gross, $net];
            foreach ($lineShort as $i => $cut) {
                if ($grossLeft <= 0) break;
                $take = min($cut, $grossLeft);
                if ($take <= 0 || ($number[$i] ?? 0) >= 15) continue;
                $takeNet = $take === $grossLeft ? $netLeft : min($netLeft, (int)round($net * $take / max(1, $gross)));
                $base = $capped[$i];
                $number[$i] = ($number[$i] ?? 0) + 1;
                $spilled[] = [
                    'order_item_id' => (int)$base['order_item_id'], 'rma_item_id' => -((int)$base['rma_item_id'] * 16 + $number[$i]),
                    'sku' => (string)$base['sku'], 'name' => (string)$base['name'], 'quantity' => 0, 'unit_gross' => 0,
                    'gross' => $take, 'net' => $takeNet, 'vat' => $take - $takeNet,
                    'rate_basis_points' => (int)round((float)explode(' ', $key)[0] * 100),
                ] + (isset($supply['country']) ? ['country' => (string)$supply['country'], 'supply' => (string)($supply['supply'] ?? 'oss')] : []);
                $lineShort[$i] -= $take;
                $grossLeft -= $take;
                $netLeft -= $takeNet;
                $short -= $take;
            }
        }
        return $spilled;
    }

    /**
     * R59: per VAT breakdown key, the full value of the order's goods its returns took back so far (units credited by a
     * live item credit note or counted as refunded, whichever is more), at the source invoice's snapshot prices.
     * @return array<string, int>
     */
    private static function returnedValue(PDO $db, array $source, array $order): array {
        $snapshot = json_decode((string)($source['financial_snapshot'] ?? ''), true);
        if (!is_array($snapshot)) return [];
        $components = array_values(array_filter((array)($snapshot['components'] ?? []), static fn($c): bool => is_array($c) && ($c['type'] ?? '') === 'product'));
        $orderItems = Orders::items((int)$order['id']);
        if (count($components) !== count($orderItems)) return [];
        $stmt = $db->prepare("SELECT ri.order_item_id, ri.refunded_quantity,
                COALESCE((SELECT SUM(cni.quantity) FROM credit_note_items cni JOIN order_refunds r ON r.id = cni.refund_id
                    WHERE cni.rma_item_id = ri.id AND " . Rma::LIVE_REFUND_SQL . "), 0) AS credited
            FROM rma_items ri JOIN rma_requests q ON q.id = ri.rma_id WHERE q.order_id = :order AND q.store_id = :store");
        $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
        $units = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $units[(int)$row['order_item_id']] = ($units[(int)$row['order_item_id']] ?? 0) + max((int)$row['refunded_quantity'], (int)$row['credited']);
        }
        $value = [];
        foreach ($orderItems as $position => $item) {
            $ordered = (int)$item['quantity'];
            $qty = min($ordered, (int)($units[(int)$item['id']] ?? 0));
            if ($qty <= 0) continue;
            $component = $components[$position];
            $key = (string)VatService::breakdownKey((int)$component['rate_basis_points'],
                isset($component['rate_country']) ? strtoupper((string)$component['rate_country']) : '',
                isset($component['rate_country']) ? (string)($component['supply'] ?? 'oss') : '');
            $value[$key] = ($value[$key] ?? 0) + self::proportionalSegment((int)$component['gross'], 0, $qty, $ordered);
        }
        return $value;
    }

    /**
     * Totals and VAT breakdown (negative) of credit lines.
     * @return array{0: list<array>, 1: array{gross: int, net: int, vat: int}, 2: array<string, array>}
     */
    private static function creditTotals(array $lines): array {
        $totals = ['gross' => 0, 'net' => 0, 'vat' => 0];
        $breakdown = [];
        foreach ($lines as $line) {
            foreach (['gross', 'net', 'vat'] as $part) $totals[$part] += (int)$line[$part];
            $supply = self::supplyOf($line);
            $key = VatService::breakdownKey((int)$line['rate_basis_points'], $supply['country'] ?? '', $supply['supply'] ?? '');
            $breakdown[$key] ??= ['net' => 0, 'vat' => 0] + $supply;
            $breakdown[$key]['net'] -= (int)$line['net'];
            $breakdown[$key]['vat'] -= (int)$line['vat'];
        }
        return [$lines, $totals, $breakdown];
    }

    /** Gross the order's cancellation credit notes (creditClosure()) credited, positive. */
    private static function cancellationCredited(int $orderId): int {
        $stmt = Db::get()->prepare("SELECT COALESCE(SUM(-total_gross), 0) FROM invoices WHERE store_id = :store AND order_id = :order AND type = 'credit_note'
            AND status <> :cancelled AND credit_snapshot LIKE :kind");
        $stmt->execute([':store' => StoreContext::current()->id(), ':order' => $orderId, ':cancelled' => self::STATUS_CANCELLED, ':kind' => '%"kind":"cancellation"%']);
        return max(0, (int)$stmt->fetchColumn());
    }

    /**
     * The refund credit note issued under $refundKey, if any. Compared exactly on the decoded snapshot: in a LIKE
     * pattern "%" and "_" of a key matched other keys, so a refund could take another refund's credit note.
     */
    /**
     * R38 (usability): the credit note correcting the invoice for the refund booked under $ledgerKey, for the refund
     * e-mail: the one issued under that key (creditBookedRefund()), else the one of the item refund (RMA) that refund
     * settles, booked under its key or its provider refund id. Null while none is issued (or none will be).
     */
    public static function refundCreditNote(int $orderId, string $ledgerKey): ?array {
        $db = Db::get();
        $own = self::refundCreditByKey($db, $orderId, $ledgerKey);
        if ($own !== null) return (string)($own['status'] ?? '') === self::STATUS_CANCELLED ? null : $own;
        $stmt = $db->prepare("SELECT i.* FROM order_refunds r JOIN invoices i ON i.id = r.credit_note_id
            WHERE r.order_id = :order AND r.store_id = :store AND r.status <> 'failed' AND i.status <> :cancelled
            AND (r.idempotency_key = :key OR (r.payment_reference IS NOT NULL AND r.payment_reference <> '' AND r.payment_reference =
                (SELECT t.provider_ref FROM payment_transactions t WHERE t.order_id = :order2 AND t.store_id = :store2 AND t.idempotency_key = :key2 LIMIT 1)))
            ORDER BY r.id DESC LIMIT 1");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED, ':key' => $ledgerKey,
            ':order2' => $orderId, ':store2' => StoreContext::current()->id(), ':key2' => $ledgerKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * R41 (low 4): refunds the ledger booked before the order had an invoice (a refund of a payment the shop still held
     * pending, then its late capture: PaymentService::settleLateCapture()) found nothing to correct and their
     * refund_credit_note job ended; the invoice issued afterwards was for the whole order. Once it is issued (issueAttempt()), every refund
     * of the order without its credit note gets the job again (creditBookedRefund(): item refunds and those credited already
     * are left alone). Returns how many were queued.
     * R44 (low 5): run again by every later issue() of the order, so not those whose job is still open.
     */
    public static function queueCreditsOfBookedRefunds(int $orderId): int {
        // R47 (review round 17, low 5): the queue is listed only for an order with a refund still lacking its credit note.
        $missing = self::uncreditedBookedRefunds(Db::get(), $orderId);
        if ($missing === []) return 0;
        $open = [];
        foreach (JobQueue::openJobs('refund_credit_note') ?? [] as $payload) {
            if ((int)($payload['order_id'] ?? 0) === $orderId) $open[(string)($payload['refund_key'] ?? '')] = true;
        }
        $queued = 0;
        foreach ($missing as $refund) {
            if (isset($open[$refund['refund_key']])) continue;
            JobQueue::push('refund_credit_note', ['order_id' => $orderId, 'refund_key' => $refund['refund_key']], 5);
            $queued++;
        }
        return $queued;
    }

    /**
     * R44 (low 5): refunds booked on the payment ledger of an invoiced order (its invoice not cancelled) without their
     * credit note: none was issued under the refund's key, and no item refund (RMA credit note) corrects the invoice for
     * it (creditBookedRefund() leaves those alone). One order's of the active store, or every store's; $bookedBefore
     * ('Y-m-d H:i:s') leaves out the refunds booked since.
     * @return list<array{store_id: string, order_id: int, order_number: string, refund_key: string}>
     */
    public static function uncreditedBookedRefunds(PDO $db, ?int $orderId = null, ?string $bookedBefore = null): array {
        $params = [':cancelled' => self::STATUS_CANCELLED];
        $where = '';
        if ($orderId !== null) {
            $where .= ' AND t.order_id = :order AND t.store_id = :store';
            $params += [':order' => $orderId, ':store' => StoreContext::current()->id()];
        }
        if ($bookedBefore !== null) {
            $where .= ' AND t.created_at < :before';
            $params[':before'] = $bookedBefore;
        }
        $stmt = $db->prepare("SELECT t.store_id, t.order_id, o.order_number, t.idempotency_key, t.provider_ref, t.raw_response
            FROM payment_transactions t JOIN orders o ON o.id = t.order_id
            WHERE t.status IN ('partially_refunded', 'refunded', 'refund_succeeded') AND t.amount > 0 AND " . PaymentService::goodsRefundSql('t.') . "
              AND t.idempotency_key IS NOT NULL AND t.idempotency_key <> ''{$where}
              AND EXISTS (SELECT 1 FROM invoices i WHERE i.order_id = t.order_id AND i.store_id = t.store_id AND i.type = 'invoice' AND i.status <> :cancelled)
            ORDER BY t.id");
        $stmt->execute($params);
        $item = $db->prepare("SELECT 1 FROM order_refunds WHERE order_id = :order AND store_id = :store AND status <> 'failed'
            AND (idempotency_key IN (:key, :settles) OR (payment_reference IS NOT NULL AND payment_reference <> '' AND payment_reference = :ref)) LIMIT 1");
        $credited = [];
        $missing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $store = (string)$row['store_id'];
            $order = (int)$row['order_id'];
            $key = (string)$row['idempotency_key'];
            $credited[$store . '|' . $order] ??= self::creditedRefundKeys($db, $store, $order);
            if (isset($credited[$store . '|' . $order][$key])) continue;
            $settles = json_decode((string)($row['raw_response'] ?? ''), true);
            $item->execute([':order' => $order, ':store' => $store, ':key' => $key, ':ref' => (string)$row['provider_ref'],
                ':settles' => is_array($settles) ? (string)($settles['settles_refund_request'] ?? '') : '']);
            $settled = $item->fetchColumn();
            $item->closeCursor();
            if ($settled === false) $missing[] = ['store_id' => $store, 'order_id' => $order, 'order_number' => (string)$row['order_number'], 'refund_key' => $key];
        }
        return $missing;
    }

    /** @return array<string, true> the refund keys the order's credit notes were issued under */
    private static function creditedRefundKeys(PDO $db, string $storeId, int $orderId): array {
        $stmt = $db->prepare("SELECT credit_snapshot FROM invoices WHERE store_id = :store AND order_id = :order AND type = 'credit_note'");
        $stmt->execute([':store' => $storeId, ':order' => $orderId]);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $snapshot) {
            $snapshot = json_decode((string)$snapshot, true);
            if (is_array($snapshot) && is_string($snapshot['refund_key'] ?? null)) $keys[$snapshot['refund_key']] = true;
        }
        return $keys;
    }

    private static function refundCreditByKey(PDO $db, int $orderId, string $refundKey): ?array {
        $stmt = $db->prepare("SELECT * FROM invoices WHERE store_id = :store AND order_id = :order AND type = 'credit_note' ORDER BY id");
        $stmt->execute([':store' => StoreContext::current()->id(), ':order' => $orderId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $snapshot = json_decode((string)($row['credit_snapshot'] ?? ''), true);
            if (is_array($snapshot) && ($snapshot['refund_key'] ?? null) === $refundKey) return $row;
        }
        return null;
    }

    /** Credit notes already issued on this RMA, whatever their refund outcome. */
    public static function creditAttempts(int $rmaId): int {
        $stmt = Db::get()->prepare('SELECT COUNT(*) FROM order_refunds WHERE rma_id=:rma AND store_id=:store AND credit_note_id IS NOT NULL');
        $stmt->execute([':rma' => $rmaId, ':store' => StoreContext::current()->id()]);
        return (int)$stmt->fetchColumn();
    }

    /** rma_item_id => quantity that a further credit note on this RMA may still cover. */
    public static function creditableQuantities(int $rmaId): array {
        $quantities = [];
        foreach (Rma::items($rmaId) as $item) {
            $remaining = self::uncommittedQuantity($item);
            if ($remaining > 0) $quantities[(int)$item['id']] = $remaining;
        }
        return $quantities;
    }

    /**
     * Money of the order not yet returned: the total less provider refunds (whole-order and completed item
     * refunds), a requested refund not booked yet, pending credit notes, and credit notes settled outside the gateway (no payment id). A pending
     * credit note whose provider refund is already booked on the ledger (under its key or its provider refund
     * id) is in the refunded amount and is not subtracted twice.
     */
    private static function refundableForCredit(array $order): int {
        $stmt = Db::get()->prepare("SELECT
                COALESCE(SUM(CASE WHEN r.status='pending' AND NOT EXISTS (
                    SELECT 1 FROM payment_transactions t
                    WHERE t.order_id=r.order_id AND t.store_id=r.store_id
                      AND t.status IN ('partially_refunded', 'refunded', 'refund_succeeded')
                      AND (t.idempotency_key=r.idempotency_key OR (r.payment_reference IS NOT NULL AND r.payment_reference<>'' AND t.provider_ref=r.payment_reference))
                ) THEN r.amount ELSE 0 END),0) AS pending,
                COALESCE(SUM(CASE WHEN r.status='succeeded' THEN r.amount ELSE 0 END),0) AS succeeded
            FROM order_refunds r WHERE r.order_id=:order AND r.store_id=:store");
        $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
        $credits = $stmt->fetch(PDO::FETCH_ASSOC);
        $offGateway = trim((string)($order['payment_id'] ?? '')) === '' ? (int)$credits['succeeded'] : 0;
        return (int)$order['total'] - PaymentService::refundedAmount((int)$order['id']) - (int)$credits['pending'] - $offGateway
            - PaymentService::requestedRefundInFlight($order);
    }

    /**
     * The lines a credit note of these received RMA quantities would carry, as deterministic slices of the source
     * invoice's financial snapshot, before any cap.
     * @return array{0: array, 1: array, 2: array, 3: list<array>} source invoice, order, financial snapshot, lines
     */
    private static function rmaCreditDraft(PDO $db, int $sourceInvoiceId, int $rmaId, array $quantities): array {
        $source = self::byId($sourceInvoiceId);
        if (!$source || (string)($source['type'] ?? 'invoice') !== 'invoice') throw new RuntimeException('Source invoice not found');
        $rma = Rma::byId($rmaId);
        if (!$rma || (int)$rma['order_id'] !== (int)$source['order_id']
            || !in_array((string)$rma['status'], ['received', 'refunded'], true)) {
            throw new LogicException('RMA is not eligible for a credit note');
        }
        $order = Orders::byId((int)$source['order_id']);
        if (!$order) throw new RuntimeException('Credit note order not found');
        $orderItems = Orders::items((int)$order['id']);
        $rmaItems = [];
        foreach (Rma::items($rmaId) as $item) $rmaItems[(int)$item['id']] = $item;

        $snapshot = json_decode((string)($source['financial_snapshot'] ?? ''), true);
        if (!is_array($snapshot)) throw new RuntimeException('Credit note requires the source financial snapshot');
        $taxProvider = Adapters::tax((string)($snapshot['providers']['tax'] ?? Adapters::defaultProviderCode('tax')));
        $taxProvider::validateSnapshot($snapshot);
        $components = array_values(array_filter($snapshot['components'], static fn(array $component): bool => ($component['type'] ?? '') === 'product'));
        if (count($components) !== count($orderItems)) throw new RuntimeException('Source snapshot does not match order items');
        $componentByItem = [];
        foreach ($orderItems as $position => $orderItem) $componentByItem[(int)$orderItem['id']] = $components[$position];

        $lines = [];
        $shippedRounding = null;
        foreach ($quantities as $rmaItemId => $quantity) {
            $rmaItemId = (int)$rmaItemId;
            $quantity = (int)$quantity;
            $rmaItem = $rmaItems[$rmaItemId] ?? null;
            if (!$rmaItem || $quantity <= 0) throw new InvalidArgumentException('Invalid credit note item');
            if ($quantity > self::uncommittedQuantity($rmaItem)) {
                throw new LogicException('Credit quantity exceeds received uncommitted quantity');
            }
            $orderItemId = (int)$rmaItem['order_item_id'];
            $orderItem = null;
            foreach ($orderItems as $candidate) if ((int)$candidate['id'] === $orderItemId) { $orderItem = $candidate; break; }
            if (!$orderItem || !isset($componentByItem[$orderItemId])) throw new RuntimeException('Credit source item not found');
            $priorStmt = $db->prepare("SELECT COALESCE(SUM(cni.quantity),0) FROM credit_note_items cni
                JOIN order_refunds r ON r.id=cni.refund_id
                WHERE cni.order_item_id=:item AND r.store_id=:store AND " . Rma::LIVE_REFUND_SQL);
            $priorStmt->execute([':item' => $orderItemId, ':store' => StoreContext::current()->id()]);
            $before = (int)$priorStmt->fetchColumn();
            // An unfinished SELECT keeps a SQLite read snapshot open, and the write below then fails at once with
            // "database is locked" instead of waiting for a concurrent writer.
            $priorStmt->closeCursor();
            $ordered = (int)$orderItem['quantity'];
            if ($before + $quantity > $ordered) throw new LogicException('Order item is already fully credited');
            $component = $componentByItem[$orderItemId];
            [$lineGross, $lineNet] = [(int)$component['gross'], (int)$component['net']];
            // R51: a set whose rest was cancelled while part of it had shipped got its unshipped share back then
            // (unshippedParts()); its return credits the shipped share only, so both never exceed the line.
            if (in_array((string)($order['status'] ?? ''), ['cancelled', 'refunded'], true)) {
                [$shippedPart, $whole] = Fulfillment::shippedShare($orderItem);
                $shippedUnits = Fulfillment::shippedUnits($orderItem);
                // R74 (review round 32, low 12): the line that gives back the rounding of the rest refunded in whole units.
                $rounding = ($shippedRounding ??= Fulfillment::shippedRounding($order))[0] === $orderItemId ? $shippedRounding[1] : 0;
                if ($shippedUnits > 0 && ($shippedPart * $ordered < $whole * $shippedUnits || $rounding !== 0)) {
                    [$fullGross, $fullNet] = [$lineGross, $lineNet];
                    [$lineGross, $lineNet] = [intdiv($lineGross * $shippedPart, $whole) - $rounding, intdiv($lineNet * $shippedPart, $whole)];
                    if ($rounding !== 0) $lineNet = min($lineGross, max(0, $lineNet - (int)round($rounding * $fullNet / max(1, $fullGross))));
                    if ($before + $quantity > $shippedUnits) throw new LogicException('Order item is already fully credited');
                    $ordered = $shippedUnits;
                }
            }
            $gross = self::proportionalSegment($lineGross, $before, $quantity, $ordered);
            $net = self::proportionalSegment($lineNet, $before, $quantity, $ordered);
            $vat = $gross - $net;
            $rate = (int)$component['rate_basis_points'];
            // The line's country and scheme when it was supplied abroad (an e-book under OSS or reverse charge).
            $supply = isset($component['rate_country'])
                ? ['country' => strtoupper((string)$component['rate_country']), 'supply' => (string)($component['supply'] ?? 'oss')] : [];
            $line = [
                'order_item_id' => $orderItemId, 'rma_item_id' => $rmaItemId,
                'sku' => (string)$orderItem['sku'], 'name' => (string)$orderItem['name'],
                'quantity' => $quantity, 'unit_gross' => (int)$component['unit_gross'],
                'gross' => $gross, 'net' => $net, 'vat' => $vat, 'rate_basis_points' => $rate,
            ] + $supply;
            $lines[] = $line;
        }
        $delivery = self::withdrawnDeliveryLine($db, $order, $snapshot, $orderItems, $rmaItems, $quantities, (string)$source['locale']);
        if ($delivery !== null) $lines[] = $delivery;
        return [$source, $order, $snapshot, $lines];
    }

    /**
     * R68 (review round 27, medium M7a): the credit line of the delivery cost when this return brings back the last goods
     * of an order the consumer withdrew from (Act 102/2014 § 10(1), Directive 2011/83/EU art. 13(1): all payments,
     * including the costs of delivery). Its gross is what the order paid for delivery (the invoice's shipping component),
     * at most the cheapest standard delivery the shop offers to that destination now (Withdrawal::cheapestStandardDelivery():
     * art. 13(2), § 10(3): the extra cost of a chosen faster or cash-on-delivery option is not refunded; in-store pickup is
     * no delivery). The payment fee (cash on delivery) is not a delivery cost and stays. Only when withdrawal statements
     * (or returns opened within the withdrawal period) cover every physical line and every unit is back after this credit,
     * and no live credit note credited the delivery yet: a partial withdrawal refunds no delivery. Was: never, the full
     * withdrawal refunded the goods only. The line names no return item (0) and, as its order line, minus the order id (no real line:
     * no download or report takes it for one; 0 matched legacy rows). Null when none is owed.
     */
    private static function withdrawnDeliveryLine(PDO $db, array $order, array $snapshot, array $orderItems, array $rmaItems, array $quantities, string $locale): ?array
    {
        if (!in_array((string)($order['status'] ?? ''), ['delivered', 'returned'], true)) return null;
        // R69 (review round 28, low): a business purchase has no consumer's right of withdrawal and no delivery refund.
        if (Withdrawal::businessPurchase($order)) return null;
        $shipping = null;
        foreach ((array)($snapshot['components'] ?? []) as $component) {
            if (is_array($component) && ($component['type'] ?? '') === 'shipping' && (int)($component['gross'] ?? 0) > 0) $shipping = $component;
        }
        if ($shipping === null) return null;
        $physical = array_values(array_filter($orderItems, static fn(array $item): bool => !Inventory::isDigitalLine($item)));
        if ($physical === [] || !Withdrawal::withdrewAllGoods($order, $physical)) return null;
        $back = Rma::unitsBack((int)$order['id']);
        foreach ($quantities as $rmaItemId => $quantity) {
            $orderItemId = (int)($rmaItems[(int)$rmaItemId]['order_item_id'] ?? 0);
            $back[$orderItemId] = ($back[$orderItemId] ?? 0) + (int)$quantity;
        }
        foreach ($physical as $item) {
            if (($back[(int)$item['id']] ?? 0) < (int)$item['quantity']) return null;
        }
        $credited = $db->prepare("SELECT 1 FROM credit_note_items cni JOIN invoices i ON i.id = cni.credit_note_id LEFT JOIN order_refunds r ON r.id = cni.refund_id
            WHERE i.order_id = :order AND i.store_id = :store AND i.status <> :cancelled AND cni.order_item_id = :line AND cni.rma_item_id = 0
              AND (cni.refund_id = 0 OR " . Rma::LIVE_REFUND_SQL . ") LIMIT 1");
        $credited->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED, ':line' => -(int)$order['id']]);
        $done = $credited->fetchColumn() !== false;
        $credited->closeCursor();
        if ($done) return null;
        [$gross, $net] = [(int)$shipping['gross'], (int)$shipping['net']];
        $cheapest = Withdrawal::cheapestStandardDelivery($order);
        if ($cheapest !== null && $cheapest < $gross) {
            $net = (int)round($net * max(0, $cheapest) / max(1, $gross));
            $gross = max(0, $cheapest);
        }
        if ($gross <= 0) return null;
        return [
            'order_item_id' => -(int)$order['id'], 'rma_item_id' => 0, 'sku' => '', 'name' => self::loadInvoiceLabels($locale)['shipping'] ?? 'Shipping',
            'quantity' => 1, 'unit_gross' => $gross, 'gross' => $gross, 'net' => $net, 'vat' => $gross - $net,
            'rate_basis_points' => (int)$shipping['rate_basis_points'],
        ];
    }

    /**
     * R51 (R49 open): [the returned goods' full value, what their credit pays after $outside money refunded outside the
     * returns]. The outside money is taken off the goods' value, then the invoice's uncredited rest caps it: that money's
     * own credit note already lowered the rest, and deducting it from the capped credit took it off twice.
     * R56 (M3): the outside money per VAT breakdown key (outsideDeduction()); third, what it takes off this return.
     * @return array{0: int, 1: int, 2: array<string, int>}
     */
    public static function rmaCreditOwed(int $sourceInvoiceId, int $rmaId, array $quantities, int $outside): array {
        if (!$quantities) return [0, 0, []];
        $db = Db::get();
        [$source, $order, , $lines] = self::rmaCreditDraft($db, $sourceInvoiceId, $rmaId, $quantities);
        $full = (int)self::creditTotals($lines)[1]['gross'];
        $deduction = $outside > 0 ? self::outsideDeduction((int)$order['id'], $lines) : [];
        $less = self::outsideLines($lines, $deduction, $source);
        $owed = $less === [] ? 0 : max(0, (int)self::capCredit($db, $less, $source, $order)[1]['gross']);
        return [$full, $owed, $deduction];
    }

    /**
     * R61 (review round 26, low 13): what the return's credit pays when the money refunded outside the returns stays with
     * the customer (Admin → Returns "Refunded in full"): the goods' value as capped by the invoice's uncredited rest.
     */
    public static function rmaCreditKeepingOutside(int $sourceInvoiceId, int $rmaId, array $quantities): int {
        if (!$quantities) return 0;
        $db = Db::get();
        [$source, $order, , $lines] = self::rmaCreditDraft($db, $sourceInvoiceId, $rmaId, $quantities);
        return max(0, (int)self::keepCredit($db, $lines, $source, $order, $order)[1]['gross']);
    }

    /**
     * capCredit() with the outside money kept, R65 (review round 25, low): and no more than the order can still refund
     * (refundableForCredit()). While the credit note of a refund booked outside the returns is still queued the invoice
     * shows that money uncredited, so the goods' full value could exceed it: "Refunded in full" announced 30 € of 25 €
     * left and was refused. The lines are scaled down together (gross in proportion, the last line takes the rest).
     * @return array{0: list<array>, 1: array{gross: int, net: int, vat: int}, 2: array<string, array>}
     */
    private static function keepCredit(PDO $db, array $lines, array $source, array $order, array $current): array {
        $credit = self::capCredit($db, $lines, $source, $order, true);
        $limit = max(0, self::refundableForCredit($current));
        $gross = (int)$credit[1]['gross'];
        if ($gross <= $limit) return $credit;
        $scaled = $credit[0];
        $left = $limit;
        $positive = array_keys(array_filter($scaled, static fn(array $line): bool => (int)$line['gross'] > 0));
        foreach ($positive as $position => $i) {
            $lineGross = (int)$scaled[$i]['gross'];
            $new = $position === count($positive) - 1 ? $left : intdiv($lineGross * $limit, max(1, $gross));
            $left -= $new;
            $scaled[$i]['net'] = (int)round((int)$scaled[$i]['net'] * $new / max(1, $lineGross));
            $scaled[$i]['gross'] = $new;
            $scaled[$i]['vat'] = $new - $scaled[$i]['net'];
        }
        return self::creditTotals($scaled);
    }

    /**
     * R49 (capability review of finding 3): an item credit less the money of the order refunded outside its returns
     * that no other return counted yet (Rma::refundedOutsideReturns()): the customer gets what is still owed, never the
     * same money twice. Refused when that money covers the whole credit: the return is closed without payout instead.
     * R56 (M3): taken per VAT breakdown key (outsideDeduction(), linesLess()); fourth and fifth, the money taken in all
     * and per key, for the credit snapshot.
     * @return array{0: list<array>, 1: array{gross: int, net: int, vat: int}, 2: array<string, array>, 3: int, 4: array<string, int>}
     */
    private static function lessOutside(array $lines, int $orderId, array $source): array {
        $deduction = self::outsideDeduction($orderId, $lines);
        if ($deduction === []) return [...self::creditTotals($lines), 0, []];
        $less = self::outsideLines($lines, $deduction, $source);
        if ((int)self::creditTotals($less)[1]['gross'] <= 0) throw new LogicException('Money refunded outside the return covers this credit: close the return without payout');
        return [...self::creditTotals($less), array_sum($deduction), $deduction];
    }

    /**
     * R56 (M3): what the money refunded outside the order's returns (and not counted by one yet) takes off these return
     * lines, per VAT breakdown key. A refund with a credit note credited the invoice at that note's rates, which lowered
     * what those rates have uncredited (capToUncredited()): it comes off the lines at those rates only. R51 took all of it
     * off the first return, so the share credited at the other rates came off twice: from this return and from the
     * capped rest of the return at those rates (goodwill 10 € on 20 € at 23 % and 10 € at 5 %, then both returned: 26.67
     * € of 30 €). The rest of the money (key '') comes off any line. Returns counted before R56 recorded no keys:
     * what is left in all caps the per-key rests.
     * @return array<string, int>
     */
    private static function outsideDeduction(int $orderId, array $lines): array {
        $remaining = Rma::refundedOutsideReturns($orderId);
        if ($remaining <= 0) return [];
        $db = Db::get();
        [$pools] = self::poolsAfterMoves($db, $orderId, self::outsidePools($db, $orderId));
        foreach (Rma::outsideCounted($orderId)['keys'] as $key => $counted) {
            if ($key !== '' && isset($pools[$key])) $pools[$key] = max(0, $pools[$key] - $counted);
        }
        $over = array_sum($pools) - $remaining;
        foreach ($pools as $key => $pool) {
            if ($over <= 0) break;
            $cut = min($pool, $over);
            $pools[$key] -= $cut;
            $over -= $cut;
        }
        $value = [];
        foreach ($lines as $line) $value[self::lineKey($line)] = ($value[self::lineKey($line)] ?? 0) + (int)$line['gross'];
        $deduction = [];
        foreach ($value as $key => $gross) {
            $taken = min($gross, $pools[$key] ?? 0);
            if ($taken > 0) $deduction[(string)$key] = $taken;
        }
        // R57 (review round 22, high V1): the rest of that money always comes off this return, whatever rates its credit
        // note credited. Was: only money without a credit note, so the share credited at rates this return does not have
        // was paid out again (B 10 € at 5 % returned after 10 € refunded in the dashboard: 6.67 € more).
        $free = min($remaining - array_sum($deduction), array_sum($value) - array_sum($deduction));
        // R58 (review round 23, medium S1): under the keys that money's credit notes credited it at beyond these goods'
        // value at that key (the largest rest first), which this return's credit note reverses (outsideLines()); key ''
        // only for money without a credit note. Was: all of it under '', taken off the returned goods at their own rate,
        // so the goods stayed partly uncredited and the money stayed credited at the rates of goods the customer kept.
        $rests = [];
        foreach ($pools as $key => $pool) $rests[(string)$key] = $pool - (int)($deduction[(string)$key] ?? 0);
        arsort($rests);
        foreach ($rests as $key => $rest) {
            $taken = min($rest, $free);
            if ($taken <= 0) continue;
            $deduction[(string)$key] = (int)($deduction[(string)$key] ?? 0) + $taken;
            $free -= $taken;
        }
        if ($free > 0) $deduction[''] = $free;
        return $deduction;
    }

    /**
     * Per VAT breakdown key, the gross the credit notes of the money refunded outside the order's returns credited there,
     * up to that money.
     * @return array<string, int>
     */
    private static function outsidePools(PDO $db, int $orderId): array {
        $pools = [];
        foreach (Rma::outsideRefunds($orderId) as [$ledgerKey, $amount]) {
            $note = $ledgerKey !== '' ? self::refundCreditByKey($db, $orderId, $ledgerKey) : null;
            if (!$note || (string)($note['status'] ?? '') === self::STATUS_CANCELLED) continue;
            foreach (json_decode((string)$note['vat_breakdown'], true) ?: [] as $key => $info) {
                $gross = is_array($info) ? -((int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0)) : 0;
                $gross = min($gross, $amount);
                if ($gross <= 0) continue;
                $pools[(string)$key] = ($pools[(string)$key] ?? 0) + $gross;
                $amount -= $gross;
            }
        }
        return $pools;
    }

    /**
     * R61 (review round 26, low 13): the refund of the cancelled unshipped rest credits its goods' rates as far as an
     * earlier outside refund's credit note left them room, the rest at the other rates (R60). That much of the outside
     * money's credit at the goods' rates is the goods' now, the money counts at those other rates instead. Was: the
     * outside money stayed counted at the cancelled goods' rate, a return reversed it there (the rate then had uncredited
     * what nobody kept) and the returned goods' rate came up short: their credit was capped, the customer paid less.
     * R62 (review round 27, finding 2): each move also names the net it carries at its new key (that refund's net there in
     * proportion), so outsideCredited() moves the net with the gross. Was: the gross only, so a return reversed the moved
     * gross with the net of the old key (5 %: -226/-154, 72 of VAT) and its goods kept too much net (19 %: 879/830/49).
     * @param array<string, int> $pools
     * @return array{0: array<string, int>, 1: list<array{0: string, 1: string, 2: int, 3: int}>} the pools, and every move
     *     [from key, to key, gross, net at the new key]
     */
    private static function poolsAfterUnshippedSpill(PDO $db, int $orderId, array $pools): array {
        if ($pools === []) return [$pools, []];
        $moves = [];
        $stmt = $db->prepare("SELECT vat_breakdown, credit_snapshot FROM invoices WHERE order_id = :order AND store_id = :store AND type = 'credit_note' AND status <> :cancelled ORDER BY id");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED]);
        $notes = array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static fn(array $note): bool => ((json_decode((string)$note['credit_snapshot'], true) ?: [])['split'] ?? '') === 'unshipped');
        $order = $notes !== [] ? Orders::byId($orderId) : null;
        $goods = $order ? self::unshippedParts($order) : null;
        if (!$goods) return [$pools, []];
        $credited = [];
        foreach ($notes as $note) {
            foreach (json_decode((string)$note['vat_breakdown'], true) ?: [] as $key => $info) {
                if (!is_array($info)) continue;
                $credited[(string)$key]['gross'] = ($credited[(string)$key]['gross'] ?? 0) - (int)($info['net'] ?? 0) - (int)($info['vat'] ?? 0);
                $credited[(string)$key]['net'] = ($credited[(string)$key]['net'] ?? 0) - (int)($info['net'] ?? 0);
            }
        }
        // R62 (review round 27, finding 4): what those refunds credited beyond the goods' own value at a key, also at a key
        // of other cancelled goods, is the spill; it replaces the outside money only at the goods' keys left short. Was:
        // only keys without cancelled goods counted, so of cancelled 19 % and 5 % goods the 19 % shortfall the refund
        // credited at 5 % stayed counted at 19 %, a return reversed it there and 19 % kept 0.19 € uncredited for good.
        $short = [];
        foreach ($goods as $key => $part) {
            $left = (int)$part['gross'] - (int)($credited[(string)$key]['gross'] ?? 0);
            if ($left > 0) $short[(string)$key] = $left;
        }
        foreach ($credited as $key => $part) {
            $key = (string)$key;
            $own = $goods[$key] ?? ['gross' => 0, 'net' => 0];
            $spill = $part['gross'] - (int)$own['gross'];
            if ($spill <= 0) continue;
            $spillNet = isset($goods[$key]) ? max(0, min($spill, $part['net'] - (int)$own['net'])) : min($spill, max(0, $part['net']));
            [$spillGross, $netLeft] = [$spill, $spillNet];
            foreach ($short as $goodsKey => $shortfall) {
                $goodsKey = (string)$goodsKey;
                $move = min($spill, $shortfall, (int)($pools[$goodsKey] ?? 0));
                if ($move <= 0) continue;
                $net = $move === $spill ? $netLeft : min($netLeft, self::netOf($move, ['gross' => $spillGross, 'net' => $spillNet]));
                $pools[$goodsKey] -= $move;
                $pools[$key] = ($pools[$key] ?? 0) + $move;
                $short[$goodsKey] -= $move;
                $spill -= $move;
                $netLeft -= $net;
                $moves[] = [$goodsKey, $key, $move, $net];
            }
        }
        return [array_filter($pools, static fn(int $pool): bool => $pool > 0), $moves];
    }

    /**
     * poolsAfterUnshippedSpill(), then R65 (review round 25, M4): a return refunded in full while money refunded outside
     * the returns stays with the customer ("Refunded in full", R60) credited what that money's credit took at its goods'
     * rates at the rates with room (legacySpill()): that much of the money counts at those rates now. Was: it stayed
     * counted at the returned goods' rates, so the next return "less the refunded money" reversed it there and that rate
     * kept it uncredited for good (A 20 € in full, then B 10 € less 5 €: 1.67 € instead of 5 €, 26.67 € of 30 €).
     * @param array<string, int> $pools
     * @return array{0: array<string, int>, 1: list<array{0: string, 1: string, 2: int, 3: int}>}
     */
    private static function poolsAfterMoves(PDO $db, int $orderId, array $pools): array {
        [$pools, $moves] = self::poolsAfterUnshippedSpill($db, $orderId, $pools);
        if ($pools === []) return [$pools, $moves];
        foreach (self::spillMoves($db, $orderId) as [$from, $to, $gross, $net]) {
            $move = min($gross, (int)($pools[$from] ?? 0));
            if ($move <= 0 || $from === $to) continue;
            $pools[$from] -= $move;
            $pools[$to] = ($pools[$to] ?? 0) + $move;
            $moves[] = [$from, $to, $move, $move === $gross ? $net : (int)round($net * $move / max(1, $gross))];
        }
        return [array_filter($pools, static fn(int $pool): bool => $pool > 0), $moves];
    }

    /**
     * R65: per spill line (legacySpill()) of the order's item credit notes that took no outside money off their goods,
     * [the key of the goods line it belongs to, its own key, gross, net].
     * @return list<array{0: string, 1: string, 2: int, 3: int}>
     */
    private static function spillMoves(PDO $db, int $orderId): array {
        $stmt = $db->prepare("SELECT id, credit_snapshot FROM invoices WHERE order_id = :order AND store_id = :store AND type = 'credit_note' AND status <> :cancelled
            AND (credit_snapshot LIKE :spill OR credit_snapshot LIKE :reversal) ORDER BY id");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED, ':spill' => '%"rma_item_id":-%',
            ':reversal' => '%"kind":"reversal"%']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // R68 (review round 27, medium M1): a reversed credit note (its payout cancelled, Rma::failRefund()) moves no outside
        // money any more: its spill went back with it. Was: still counted, so after a cancelled "Refunded in full" the
        // money's credit at the spilled rate was taken off the next "Refunded" a second time (30.21 € instead of 40.11 €).
        $reversed = [];
        foreach ($rows as $row) {
            $credit = json_decode((string)$row['credit_snapshot'], true);
            if (is_array($credit) && ($credit['kind'] ?? '') === 'reversal') $reversed[(int)($credit['reverses_credit_note_id'] ?? 0)] = true;
        }
        $moves = [];
        foreach ($rows as $row) {
            if (isset($reversed[(int)$row['id']])) continue;
            $credit = json_decode((string)$row['credit_snapshot'], true);
            if (!is_array($credit)) continue;
            if (($credit['kind'] ?? '') === 'reversal') {
                // R68 (review round 27, medium M2): what a reversal could not take back at a rate a later credit used up
                // stays credited there; that much of the outside money counts at the goods' rate instead (reverseCredit()).
                foreach ((array)($credit['outside_moves'] ?? []) as $move) {
                    if (is_array($move) && count($move) === 4) $moves[] = [(string)$move[0], (string)$move[1], (int)$move[2], (int)$move[3]];
                }
                continue;
            }
            if (isset($credit['outside_applied']) || isset($credit['split'])) continue;
            $goodsKey = [];
            foreach ((array)($credit['lines'] ?? []) as $line) {
                if (is_array($line) && (int)($line['rma_item_id'] ?? 0) > 0) $goodsKey[(int)$line['order_item_id']] = self::lineKey($line);
            }
            foreach ((array)($credit['lines'] ?? []) as $line) {
                if (!is_array($line) || (int)($line['rma_item_id'] ?? 0) >= 0 || (int)($line['gross'] ?? 0) <= 0) continue;
                $from = $goodsKey[(int)$line['order_item_id']] ?? null;
                if ($from !== null) $moves[] = [$from, self::lineKey($line), (int)$line['gross'], max(0, (int)$line['net'])];
            }
        }
        return $moves;
    }

    /**
     * R56 (M3): credit lines less $deduction (outsideDeduction()): each key's lines less that key's share, then all less
     * the money without a key in proportion to what is left per key; the lines of a key are scaled down together (gross
     * in proportion, the last line takes the remainder; net in proportion). [] when nothing is left.
     */
    private static function linesLess(array $lines, array $deduction, array $credited = []): array {
        if ($deduction === []) return $lines;
        $byKey = [];
        foreach ($lines as $i => $line) $byKey[self::lineKey($line)][] = $i;
        $value = $left = [];
        foreach ($byKey as $key => $indexes) {
            $value[$key] = array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['gross'], $indexes));
            $left[$key] = $value[$key] - min($value[$key], (int)($deduction[(string)$key] ?? 0));
        }
        $rest = array_sum($left);
        $free = (int)($deduction[''] ?? 0);
        if ($free >= $rest) return [];
        $shareLeft = $free;
        $keys = array_keys(array_filter($left, static fn(int $gross): bool => $gross > 0));
        foreach ($keys as $position => $key) {
            $share = $position === count($keys) - 1 ? $shareLeft : intdiv($left[$key] * $free, $rest);
            $share = min($share, $left[$key]);
            $shareLeft -= $share;
            $left[$key] -= $share;
        }
        foreach ($byKey as $key => $indexes) {
            $target = $left[$key];
            $remaining = $target;
            // R60 (review round 25, low): the share taken at this key leaves the goods the net that money's credit notes did
            // not credit there (outsideCredited()), so both documents together credit the goods' own net and VAT. Was: each
            // line in its own proportion, so the return credited a cent more VAT than the goods had left.
            $taken = min($value[$key], (int)($deduction[(string)$key] ?? 0));
            $netTarget = null;
            if ($taken > 0 && isset($credited[(string)$key]) && $credited[(string)$key]['gross'] > 0) {
                $own = array_sum(array_map(static fn(int $i): int => (int)$lines[$i]['net'], $indexes));
                $kept = max(0, min($value[$key] - $taken, $own - self::netOf($taken, $credited[(string)$key])));
                $netTarget = $value[$key] - $taken > 0 ? (int)round($kept * $target / ($value[$key] - $taken)) : 0;
            }
            $netLeft = $netTarget;
            foreach ($indexes as $position => $i) {
                $lineGross = (int)$lines[$i]['gross'];
                $last = $position === count($indexes) - 1;
                $scaled = $last ? $remaining : intdiv($lineGross * $target, max(1, $value[$key]));
                $remaining -= $scaled;
                $net = $lineGross > 0 ? (int)round((int)$lines[$i]['net'] * $scaled / $lineGross) : 0;
                if ($netLeft !== null) {
                    $net = $last ? $netLeft : min($net, $netLeft);
                    $net = max(0, min($net, $scaled));
                    $netLeft -= $net;
                }
                $lines[$i]['net'] = $net;
                $lines[$i]['gross'] = $scaled;
                $lines[$i]['vat'] = $scaled - $net;
            }
        }
        return $lines;
    }

    /**
     * R60 (review round 25, low): per VAT breakdown key the gross and net the credit notes of the money refunded outside
     * the order's returns credited (positive).
     * @return array<string, array{gross: int, net: int}>
     */
    private static function outsideCredited(int $orderId): array {
        $credited = [];
        foreach (Rma::outsideRefunds($orderId) as [$ledgerKey]) {
            $note = $ledgerKey !== '' ? self::refundCreditByKey(Db::get(), $orderId, $ledgerKey) : null;
            if (!$note || (string)($note['status'] ?? '') === self::STATUS_CANCELLED) continue;
            foreach (json_decode((string)$note['vat_breakdown'], true) ?: [] as $key => $info) {
                if (!is_array($info)) continue;
                $credited[(string)$key]['gross'] = ($credited[(string)$key]['gross'] ?? 0) - (int)($info['net'] ?? 0) - (int)($info['vat'] ?? 0);
                $credited[(string)$key]['net'] = ($credited[(string)$key]['net'] ?? 0) - (int)($info['net'] ?? 0);
            }
        }
        // R62 (review round 27, finding 2): what poolsAfterUnshippedSpill() moved to the other keys, with its net there;
        // R65: and the spill of returns refunded in full (poolsAfterMoves()).
        [, $moves] = self::poolsAfterMoves(Db::get(), $orderId, self::outsidePools(Db::get(), $orderId));
        foreach ($moves as [$from, $to, $gross, $net]) {
            if (!isset($credited[$from]) || $credited[$from]['gross'] <= 0) continue;
            $gross = min($gross, $credited[$from]['gross']);
            $credited[$from] = ['gross' => $credited[$from]['gross'] - $gross, 'net' => $credited[$from]['net'] - self::netOf($gross, $credited[$from])];
            $credited[$to] = ['gross' => ($credited[$to]['gross'] ?? 0) + $gross, 'net' => ($credited[$to]['net'] ?? 0) + min($net, $gross)];
        }
        return array_filter($credited, static fn(array $part): bool => $part['gross'] > 0);
    }

    /** The net of $gross out of $part (gross, net): all of it for the whole, else in proportion. */
    private static function netOf(int $gross, array $part): int {
        if ($gross >= (int)$part['gross']) return max(0, (int)$part['net']);
        return max(0, (int)round((int)$part['net'] * $gross / max(1, (int)$part['gross'])));
    }

    /**
     * R58 (review round 23, medium S1): the credit lines of returned goods less the money refunded outside the returns
     * that $deduction (outsideDeduction()) takes off them: the goods at their own rates less the share credited at those
     * rates and less money without a credit note (linesLess()), and per key a reversing line (negative gross) of what
     * that money's credit notes credited there beyond the goods' value at it, so the credit note credits the goods at
     * their own rates and gives the other rates back what that money took from them. Gross in all: the goods' value less
     * $deduction. Each reversing line names returned goods (credit_note_items.rma_item_id negative: no units), never more
     * than their line credits, so no order item is credited more than its value or less than nothing. A key the invoice
     * does not have comes off the goods like money without a credit note. [] when nothing is left.
     * Was (R57): all of it off the goods' own rates, and a later return of goods at the other rates credited what their
     * rate lacked at whatever rate had room (spillLines(), even 19 % for 2 € of returned 5 % books).
     * @return list<array>
     */
    private static function outsideLines(array $lines, array $deduction, array $source): array {
        if ($deduction === []) return $lines;
        $breakdown = json_decode((string)$source['vat_breakdown'], true) ?: [];
        $credited = self::outsideCredited((int)$source['order_id']);
        $own = [];
        foreach ($lines as $line) $own[self::lineKey($line)] = ($own[self::lineKey($line)] ?? 0) + (int)$line['gross'];
        $reversing = [];
        foreach ($deduction as $key => $amount) {
            $key = (string)$key;
            // What exceeds the goods' value at their own key was credited there for goods the customer kept: reversed too.
            $excess = (int)$amount - (int)($own[$key] ?? 0);
            if ($key === '' || $excess <= 0) continue;
            if (isset($own[$key])) $deduction[$key] = (int)$own[$key];
            else unset($deduction[$key]);
            $info = $breakdown[$key] ?? null;
            $gross = is_array($info) ? (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0) : 0;
            if (!is_array($info) || $gross <= 0) {
                $deduction[''] = (int)($deduction[''] ?? 0) + $excess;
                continue;
            }
            // R60 (review round 25, low): the net that money's credit notes credited there (the whole of it when all is
            // reversed). Was: in the invoice's proportion, so the rate kept a cent of VAT credited until its last return.
            $net = min($excess, isset($credited[$key]) ? self::netOf($excess, $credited[$key])
                : (int)round($excess * max(0, (int)($info['net'] ?? 0)) / $gross));
            $reversing[$key] = ['gross' => $excess, 'net' => $net, 'supply' => self::supplyOf($info)];
            // What of it the goods' own lines lose below is the rest of that credit.
            if (isset($credited[$key])) $credited[$key] = ['gross' => $credited[$key]['gross'] - $excess, 'net' => $credited[$key]['net'] - $net];
        }
        $less = self::linesLess($lines, $deduction, $credited);
        if ($less === [] || $reversing === []) return $less;
        // Spread over the goods lines in proportion to what each credits (the cents rounding leaves to any with room).
        $room = array_map(static fn(array $line): int => (int)$line['gross'], $less);
        $value = max(1, array_sum($room));
        $count = [];
        $lines = $less;
        foreach ($reversing as $key => $part) {
            $name = self::correctionName($source, (string)$key, $part['supply']);
            $takes = [];
            foreach ($less as $i => $line) $takes[$i] = min($room[$i], intdiv($part['gross'] * (int)$line['gross'], $value));
            for ($left = $part['gross'] - array_sum($takes), $i = 0; $left > 0 && $i < count($less); $i++) {
                $more = min($left, $room[$i] - $takes[$i]);
                $takes[$i] += $more;
                $left -= $more;
            }
            $takes = array_filter($takes, static fn(int $take): bool => $take > 0);
            [$left, $netLeft] = [$part['gross'], $part['net']];
            foreach ($takes as $i => $take) {
                $base = $less[$i];
                $net = $take === $left ? $netLeft : min($netLeft, (int)round($part['net'] * $take / $part['gross']));
                $room[$i] -= $take;
                $left -= $take;
                $netLeft -= $net;
                $number = $count[(int)$base['rma_item_id']] = ($count[(int)$base['rma_item_id']] ?? 0) + 1;
                $lines[] = [
                    'order_item_id' => (int)$base['order_item_id'], 'rma_item_id' => -((int)$base['rma_item_id'] * 16 + $number),
                    'sku' => (string)$base['sku'], 'name' => $name, 'quantity' => 0, 'unit_gross' => 0,
                    'gross' => -$take, 'net' => -$net, 'vat' => -($take - $net),
                    'rate_basis_points' => (int)round((float)explode(' ', (string)$key)[0] * 100),
                ] + (isset($part['supply']['country']) ? ['country' => (string)$part['supply']['country'], 'supply' => (string)($part['supply']['supply'] ?? 'oss')] : []);
            }
        }
        return $lines;
    }

    /**
     * R59 (review round 24, finding 5): the name of a reversing line (outsideLines()) in the document's language: the
     * credit notes of the money refunded outside the returns that credited at that rate, and the rate. Was: the returned
     * goods' name, so the note read "Product A, 5 %, +6.67" for goods sold at 23 %.
     */
    private static function correctionName(array $source, string $key, array $supply): string
    {
        $orderId = (int)$source['order_id'];
        $numbers = [];
        foreach (Rma::outsideRefunds($orderId) as [$ledgerKey]) {
            $note = $ledgerKey !== '' ? self::refundCreditByKey(Db::get(), $orderId, $ledgerKey) : null;
            if (!$note || (string)($note['status'] ?? '') === self::STATUS_CANCELLED) continue;
            if (array_key_exists($key, json_decode((string)$note['vat_breakdown'], true) ?: [])) $numbers[] = (string)$note['number'];
        }
        $label = self::loadInvoiceLabels((string)$source['locale'])['credit_correction'];
        $rate = self::rateLabel((float)explode(' ', $key)[0], $supply);
        return trim($label . ' ' . implode(', ', array_unique($numbers))) . ' (' . $rate . ')';
    }

    /** The VAT breakdown key of a credit line (capToUncredited(), creditTotals()). */
    private static function lineKey(array $line): string {
        return (string)VatService::breakdownKey((int)$line['rate_basis_points'], (string)($line['country'] ?? ''), (string)($line['supply'] ?? ''));
    }

    /**
     * Issue an immutable item-level credit note from received RMA quantities.
     * Amounts are deterministic slices of the original financial snapshot. $deductOutside: less the money refunded outside
     * the returns (lessOutside()); $keepOutside (R60): that money stays with the customer, the goods are credited in full.
     */
    public static function credit(
        int $sourceInvoiceId,
        int $rmaId,
        array $quantities,
        string $idempotencyKey,
        bool $deductOutside = false,
        bool $keepOutside = false,
        ?bool $againstDebt = null
    ): array {
        if ($idempotencyKey === '' || !$quantities) throw new InvalidArgumentException('Credit quantities and idempotency key are required');
        $requestedQuantities = [];
        foreach ($quantities as $itemId => $quantity) $requestedQuantities[(int)$itemId] = (int)$quantity;
        ksort($requestedQuantities, SORT_NUMERIC);
        $quantities = $requestedQuantities;
        $db = Db::get();
        $existing = $db->prepare("SELECT i.*, r.id AS refund_id, r.rma_id FROM order_refunds r JOIN invoices i ON i.id=r.credit_note_id
            WHERE r.store_id=:store AND r.idempotency_key=:key");
        $existing->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey]);
        if ($row = $existing->fetch(PDO::FETCH_ASSOC)) {
            // R75 (review round 33, medium 1): a return of paid and unpaid units issued the unpaid ones' credit note under the
            // sibling key (UNPAID_PART): the input repeated is either this note's units or both notes' together.
            $priorStmt = $db->prepare('SELECT ci.rma_item_id, ci.quantity, r.idempotency_key FROM credit_note_items ci JOIN order_refunds r ON r.id = ci.refund_id
                WHERE r.store_id = :store AND r.idempotency_key IN (:key, :unpaid) AND ci.rma_item_id > 0');
            $priorStmt->execute([':store' => StoreContext::current()->id(), ':key' => $idempotencyKey, ':unpaid' => $idempotencyKey . self::UNPAID_PART]);
            $priorQuantities = $bothQuantities = [];
            foreach ($priorStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
                $bothQuantities[(int)$line['rma_item_id']] = ($bothQuantities[(int)$line['rma_item_id']] ?? 0) + (int)$line['quantity'];
                if ((string)$line['idempotency_key'] === $idempotencyKey) $priorQuantities[(int)$line['rma_item_id']] = (int)$line['quantity'];
            }
            ksort($priorQuantities, SORT_NUMERIC);
            ksort($bothQuantities, SORT_NUMERIC);
            if ((int)$row['rma_id'] !== $rmaId || (int)$row['refers_to_invoice_id'] !== $sourceInvoiceId
                || ($priorQuantities !== $requestedQuantities && $bothQuantities !== $requestedQuantities)) {
                throw new LogicException('Credit idempotency key was reused with different input');
            }
            return $row;
        }

        [$source, $order, $snapshot, $fullLines] = self::rmaCreditDraft($db, $sourceInvoiceId, $rmaId, $quantities);
        // R75 (review round 33, medium 1): a credit note either lowers what the order owes or is paid out, whole (a failed
        // refund reverses its credit note: Rma::failRefund()). A return of units the customer paid for and units not paid
        // for (cash on delivery: a delivered parcel and a refused one) is two credit notes: the unpaid units first, set
        // against the debt, then the paid ones, paid out (ManualRefundPayout::unpaidQuantities()).
        // R76 (review round 34, medium 1): decided once for the whole return and handed to both parts ($againstDebt). Was:
        // each part decided again on its own units, so the unpaid part of a customer's return took the delivered places and
        // was paid out, the paid part then fell under the same key, and the refused unit was never credited.
        $unpaid = $againstDebt === null ? ManualRefundPayout::unpaidQuantities($order, $quantities) : [];
        if ($unpaid !== [] && $unpaid != $quantities) {
            self::credit($sourceInvoiceId, $rmaId, $unpaid, $idempotencyKey . self::UNPAID_PART, $deductOutside, $keepOutside, true);
            $paid = [];
            foreach ($quantities as $rmaItemId => $quantity) if ($quantity - ($unpaid[$rmaItemId] ?? 0) > 0) $paid[$rmaItemId] = $quantity - ($unpaid[$rmaItemId] ?? 0);
            return self::credit($sourceInvoiceId, $rmaId, $paid, $idempotencyKey, $deductOutside, $keepOutside, false);
        }
        // R51 (R49 open): the outside money comes off the goods' full value, then the uncredited rest caps it (rmaCreditOwed()).
        $draftLines = $deductOutside ? self::lessOutside($fullLines, (int)$order['id'], $source)[0] : $fullLines;
        $keep = $keepOutside && !$deductOutside;
        [$lines, $totals, $breakdown] = $keep ? self::keepCredit($db, $draftLines, $source, $order, $order) : self::capCredit($db, $draftLines, $source, $order);
        if ($totals['gross'] <= 0 || $totals['gross'] > (int)$source['total_gross']) throw new LogicException('Credit total is invalid');
        if ($totals['gross'] > self::refundableForCredit($order)) throw new LogicException('Credit exceeds the amount that can still be refunded');

        // The credit note continues the source invoice's seller (its series and snapshot), not the order's current store.
        [$sellerCode, $store] = self::creditSeller($source, $order);
        $issuedAt = ShopTime::dateIn('Y-m-d', StoreContext::timezoneFor($store));
        $legal = $store['legal'] ?? [];
        $prefix = self::numberPrefix($legal, 'credit_note');
        // Year of the number series and month of the PDF path from the issue date: one instant, as for invoices (issue()),
        // so a credit note issued around midnight on 31 December is not numbered in the next year's series.
        $year = (int)substr($issuedAt, 0, 4);
        $number = '';
        $invoiceId = 0;
        $refundId = 0;
        $db->beginTransaction();
        try {
            // The order lock every refund path takes (requestRefund, the refund job, webhooks), then the balance again: the
            // check above ran outside it, so a refund committed since could leave this credit note plus it over the paid sum.
            Orders::lockWithin((int)$order['id']);
            // R69 (review round 28): the lines again under the lock — whether this return brings back the last goods and so
            // refunds the delivery (withdrawnDeliveryLine()) was decided outside it: two returns credited at once each saw
            // the other's goods still out, and the delivery was never refunded.
            [$source, $order, $snapshot, $fullLines] = self::rmaCreditDraft($db, $sourceInvoiceId, $rmaId, $quantities);
            $lockedOrder = Orders::byId((int)$order['id']) ?: $order;
            // R75 (review round 33, medium 1): decided by the units of this credit note under the lock, before its own lines.
            // R76 (review round 34, medium 1): a part of a split return keeps the split decided for the whole.
            $unpaidLocked = $againstDebt === null ? ManualRefundPayout::unpaidQuantities($lockedOrder, $quantities) : [];
            $lowersDebt = $againstDebt !== null ? $againstDebt && PaymentService::paymentAwaited($lockedOrder)
                : $unpaidLocked !== [] && $unpaidLocked == array_filter($quantities, static fn($quantity): bool => (int)$quantity > 0);
            // R15 high 3: under the lock again, each VAT rate capped at what the invoice still has uncredited at that rate.
            $less = 0;
            $draftLines = $fullLines;
            $lessKeys = [];
            if ($deductOutside) [$draftLines, , , $less, $lessKeys] = self::lessOutside($fullLines, (int)$order['id'], $source);
            [$lines, $totals, $breakdown] = $keep ? self::keepCredit($db, $draftLines, $source, $order, $lockedOrder) : self::capCredit($db, $draftLines, $source, $order);
            if ($totals['gross'] <= 0) throw new LogicException('Credit exceeds what the invoice still has uncredited');
            if ($totals['gross'] > self::refundableForCredit($lockedOrder)) throw new LogicException('Credit exceeds the amount that can still be refunded');
            $creditData = [
                'version' => 1, 'source_invoice_id' => $sourceInvoiceId,
                'source_fingerprint' => (string)($snapshot['fingerprint'] ?? ''),
                'rounding' => 'source_component_prefix_allocation', 'currency' => (string)$source['currency'],
                'lines' => $lines, 'totals' => $totals,
            ] + ($less > 0 ? ['outside_applied' => $less, 'outside_applied_keys' => (object)$lessKeys] : []);
            $creditData['fingerprint'] = hash('sha256', json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            // R14 #2: all credit notes on one invoice together never exceed it.
            if ($totals['gross'] > self::uncredited($db, $source)['gross']) throw new LogicException('Credit exceeds what the invoice still has uncredited');
            // Take the RMA lock an exchange takes (MySQL row lock; SQLite's writer lock), then check the quantities again:
            // the check above ran outside any transaction, so a concurrent exchange or credit note could have committed
            // the same returned units since (customer refunded and sent a replacement for one unit).
            $db->prepare(Db::isMysql() ? 'SELECT id FROM rma_requests WHERE id = ? AND store_id = ? FOR UPDATE'
                : 'UPDATE rma_requests SET id = id WHERE id = ? AND store_id = ?')->execute([$rmaId, StoreContext::current()->id()]);
            $freshItems = array_column(Rma::items($rmaId), null, 'id');
            foreach ($lines as $line) {
                // R58: a reversing line (outsideLines()) has no units; R68: nor has the delivery (withdrawnDeliveryLine()).
                if ((int)$line['rma_item_id'] <= 0) continue;
                if ($line['quantity'] > self::uncommittedQuantity($freshItems[$line['rma_item_id']] ?? ['id' => $line['rma_item_id'], 'received_quantity' => 0])) {
                    throw new LogicException('Credit quantity exceeds received uncommitted quantity');
                }
            }
            $number = self::allocateNumber($db, $sellerCode, 'credit_note', $year, $prefix);
            $relPath = sprintf('%d/%02d/%s.pdf', $year, (int)substr($issuedAt, 5, 2), rawurlencode($number));
            $token = self::tokenHash(bin2hex(random_bytes(32)));
            $insert = $db->prepare("INSERT INTO invoices
                (order_id, store_id, number, issued_at, delivery_date, due_date, pdf_path,
                 total_net, total_vat, total_gross, currency, vat_breakdown,
                 customer_snapshot, seller_snapshot, payment_method, locale, status, download_token,
                 type, refers_to_invoice_id, vat_scenario, reverse_charge_note_key, financial_snapshot, credit_snapshot)
                VALUES (:order, :store, :number, :issued, :delivery, :due, :path,
                 :net, :vat, :gross, :currency, :breakdown, :customer, :seller, :payment, :locale, 'issued', :token,
                 'credit_note', :source, :scenario, :note, :financial, :credit)");
            $insert->execute([
                ':order' => (int)$order['id'], ':store' => StoreContext::current()->id(), ':number' => $number,
                ':issued' => $issuedAt, ':delivery' => $issuedAt, ':due' => $issuedAt, ':path' => $relPath,
                ':net' => -$totals['net'], ':vat' => -$totals['vat'], ':gross' => -$totals['gross'],
                ':currency' => (string)$source['currency'], ':breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':customer' => (string)$source['customer_snapshot'], ':seller' => (string)$source['seller_snapshot'],
                ':payment' => (string)$source['payment_method'], ':locale' => (string)$source['locale'], ':token' => $token,
                ':source' => $sourceInvoiceId, ':scenario' => $source['vat_scenario'] ?? null,
                ':note' => $source['reverse_charge_note_key'] ?? null, ':financial' => (string)$source['financial_snapshot'],
                ':credit' => json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $invoiceId = (int)$db->lastInsertId();
            self::recordSeller($db, $invoiceId, $sellerCode);
            OssThreshold::record($db, $invoiceId);
            $refund = $db->prepare("INSERT INTO order_refunds
                (store_id, order_id, rma_id, credit_note_id, amount, currency, status, idempotency_key)
                VALUES (:store, :order, :rma, :credit, :amount, :currency, 'pending', :key)");
            $refund->execute([
                ':store' => StoreContext::current()->id(), ':order' => (int)$order['id'], ':rma' => $rmaId,
                ':credit' => $invoiceId, ':amount' => $totals['gross'], ':currency' => (string)$source['currency'], ':key' => $idempotencyKey,
            ]);
            $refundId = (int)$db->lastInsertId();
            $lineInsert = $db->prepare("INSERT INTO credit_note_items
                (credit_note_id, refund_id, order_item_id, rma_item_id, sku, name, quantity, unit_gross, gross, net, vat, rate_basis_points)
                VALUES (:credit, :refund, :order_item, :rma_item, :sku, :name, :quantity, :unit, :gross, :net, :vat, :rate)");
            foreach ($lines as $line) {
                $lineInsert->execute([
                    ':credit' => $invoiceId, ':refund' => $refundId, ':order_item' => $line['order_item_id'], ':rma_item' => $line['rma_item_id'],
                    ':sku' => $line['sku'], ':name' => $line['name'], ':quantity' => $line['quantity'], ':unit' => $line['unit_gross'],
                    ':gross' => $line['gross'], ':net' => $line['net'], ':vat' => $line['vat'], ':rate' => $line['rate_basis_points'],
                ]);
            }
            // R71 (review round 30, medium 11): an order paid back by hand whose payment never came in (an unpaid invoice)
            // owes that much less; nothing is paid out. Was: the item refund awaited a payout and, confirmed, the customer
            // was told the money was sent — money the shop never got.
            // R73 (review round 31, medium 3): so the shipped part of an order cancelled before payment (PaymentService::paymentAwaited()).
            if ($lowersDebt) {
                Rma::completeRefund($refundId, ManualRefundPayout::RECEIVABLE_REFERENCE);
                AuditLog::log('order_refund', (int)$order['id'], 'pending', 'succeeded', 'Item credit of '
                    . AuditLogLabels::amount($totals['gross'], (string)$source['currency']) . ' set against the unpaid invoice (no payout)');
            }
            if (trim((string)($order['payment_id'] ?? '')) !== '') {
                $db->prepare("UPDATE orders SET payment_status='refund_pending', updated_at=" . Db::now() . "
                    WHERE id=:id AND store_id=:store AND payment_status IN ('paid','partially_refunded','disputed')")
                    ->execute([':id' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
            }
            SalesDaily::touchOrders([(int)$order['id']], $db);
            AuditLog::log('credit_note', $invoiceId, null, ['source_invoice_id' => $sourceInvoiceId, 'refund_id' => $refundId, 'gross' => $totals['gross']], 'Item credit issued');
            Outbox::record(DomainEvents::ORDER_REFUND_REQUESTED, 'order', (int)$order['id'], [
                'order_id' => (int)$order['id'], 'rma_id' => $rmaId, 'refund_id' => $refundId,
                'credit_note_id' => $invoiceId, 'amount' => $totals['gross'], 'currency' => strtolower((string)$source['currency']),
            ]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        $invoice = self::byId($invoiceId);
        $seller = json_decode((string)$source['seller_snapshot'], true) ?: [];
        $customer = json_decode((string)$source['customer_snapshot'], true) ?: [];
        $pdf = self::renderPdf($invoice, self::creditRows($lines), $seller, $customer,
            ['rates' => $breakdown, 'vat_total' => -$totals['vat'], 'services_only' => self::servicesOnly($order)]);
        self::writePdf(self::resolvePdfPath((string)$invoice['pdf_path']), $pdf);

        if (trim((string)($order['payment_id'] ?? '')) !== '') {
            JobQueue::push('payment_refund', [
                'order_id' => (int)$order['id'], 'payment_id' => (string)$order['payment_id'],
                'amount' => $totals['gross'], 'refund_id' => $refundId,
                'idempotency_key' => $idempotencyKey,
            ], 1);
        }
        $invoice['refund_id'] = $refundId;
        return $invoice;
    }

    /**
     * R58 (review round 23, medium S1): the credit note of a return closed without payout (Rma::closeWithoutPayout())
     * whose goods the money refunded outside the returns covered while that money's credit notes credited it at other
     * rates: the goods at their own rates and the reversal of that money's credit at the other rates (outsideLines()),
     * nothing in all, so no money moves and no item refund is booked. Was: no credit note, so the returned goods stayed
     * uncredited and the money stayed credited at the rates of the goods kept (A 20 € at 23 % and B 10 € at 5 %, 20 €
     * refunded in the dashboard, A returned and closed: 6.67 € uncredited at 23 %, 6.67 € too little at 5 %; R57 then
     * credited B's later return partly at 23 %). Null when nothing is credited at another rate (or nothing is left
     * after the caps). In the caller's transaction, under the order lock, before the return's units count as refunded.
     * @param array<string, int> $deduction the outside money the return uses up per key (rmaCreditOwed())
     */
    public static function balanceClosedReturn(int $sourceInvoiceId, int $rmaId, array $quantities, array $deduction): ?array
    {
        if (!$quantities || $deduction === []) return null;
        $db = Db::get();
        [$source, $order, $snapshot, $fullLines] = self::rmaCreditDraft($db, $sourceInvoiceId, $rmaId, $quantities);
        $key = 'outside_balance:' . $rmaId;
        if ($row = self::refundCreditByKey($db, (int)$order['id'], $key)) return $row;
        $draft = self::outsideLines($fullLines, $deduction, $source);
        if (array_filter($draft, static fn(array $line): bool => (int)$line['gross'] < 0) === []) return null;
        [$lines, $totals, $breakdown] = self::capToUncredited($draft, self::uncredited($db, $source)['rates'], $source);
        if ($totals['gross'] !== 0) return null;
        [$sellerCode, $store] = self::creditSeller($source, $order);
        $issuedAt = ShopTime::dateIn('Y-m-d', StoreContext::timezoneFor($store));
        $year = (int)substr($issuedAt, 0, 4);
        $creditData = [
            'version' => 1, 'kind' => 'outside_balance', 'source_invoice_id' => $sourceInvoiceId, 'refund_key' => $key, 'rma_id' => $rmaId,
            'source_fingerprint' => (string)($snapshot['fingerprint'] ?? ''), 'currency' => (string)$source['currency'],
            'lines' => $lines, 'totals' => $totals, 'outside_applied_keys' => (object)$deduction,
        ];
        $creditData['fingerprint'] = hash('sha256', json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $number = self::allocateNumber($db, $sellerCode, 'credit_note', $year, self::numberPrefix($store['legal'] ?? [], 'credit_note'));
        $db->prepare("INSERT INTO invoices
            (order_id, store_id, number, issued_at, delivery_date, due_date, pdf_path,
             total_net, total_vat, total_gross, currency, vat_breakdown,
             customer_snapshot, seller_snapshot, payment_method, locale, status, download_token,
             type, refers_to_invoice_id, vat_scenario, reverse_charge_note_key, financial_snapshot, credit_snapshot)
            VALUES (:order, :store, :number, :issued, :delivery, :due, :path,
             :net, :vat, :gross, :currency, :breakdown, :customer, :seller, :payment, :locale, 'issued', :token,
             'credit_note', :source, :scenario, :note, :financial, :credit)")->execute([
            ':order' => (int)$order['id'], ':store' => StoreContext::current()->id(), ':number' => $number,
            ':issued' => $issuedAt, ':delivery' => $issuedAt, ':due' => $issuedAt,
            ':path' => sprintf('%d/%02d/%s.pdf', $year, (int)substr($issuedAt, 5, 2), rawurlencode($number)),
            ':net' => -$totals['net'], ':vat' => -$totals['vat'], ':gross' => 0,
            ':currency' => (string)$source['currency'], ':breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':customer' => (string)$source['customer_snapshot'], ':seller' => (string)$source['seller_snapshot'],
            ':payment' => (string)$source['payment_method'], ':locale' => (string)$source['locale'],
            ':token' => self::tokenHash(bin2hex(random_bytes(32))), ':source' => $sourceInvoiceId, ':scenario' => $source['vat_scenario'] ?? null,
            ':note' => $source['reverse_charge_note_key'] ?? null, ':financial' => (string)$source['financial_snapshot'],
            ':credit' => json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
        $invoiceId = (int)$db->lastInsertId();
        self::recordSeller($db, $invoiceId, $sellerCode);
        OssThreshold::record($db, $invoiceId);
        // Its lines name the returned goods; refund_id 0: no item refund (its units are refunded by the closing).
        $lineInsert = $db->prepare("INSERT INTO credit_note_items
            (credit_note_id, refund_id, order_item_id, rma_item_id, sku, name, quantity, unit_gross, gross, net, vat, rate_basis_points)
            VALUES (:credit, 0, :order_item, :rma_item, :sku, :name, :quantity, :unit, :gross, :net, :vat, :rate)");
        foreach ($lines as $line) {
            $lineInsert->execute([
                ':credit' => $invoiceId, ':order_item' => $line['order_item_id'], ':rma_item' => $line['rma_item_id'],
                ':sku' => $line['sku'], ':name' => $line['name'], ':quantity' => $line['quantity'], ':unit' => $line['unit_gross'],
                ':gross' => $line['gross'], ':net' => $line['net'], ':vat' => $line['vat'], ':rate' => $line['rate_basis_points'],
            ]);
        }
        AuditLog::log('credit_note', $invoiceId, null, ['source_invoice_id' => $sourceInvoiceId, 'rma_id' => $rmaId, 'gross' => 0], 'Return closed without payout: credit moved to the returned goods\' rates');
        $invoice = self::byId($invoiceId);
        // R59 (review round 24, low): rendered here, written by the caller after its commit (writeBalancePdf()). Was
        // written in the caller's transaction: its rollback left a PDF of a number the next credit note then took.
        try {
            self::$balancePdfs[$invoiceId] = self::renderPdf($invoice, self::creditRows($lines), json_decode((string)$source['seller_snapshot'], true) ?: [],
                json_decode((string)$source['customer_snapshot'], true) ?: [], ['rates' => $breakdown, 'vat_total' => -$totals['vat'], 'services_only' => self::servicesOnly($order)]);
        } catch (Throwable $e) {
            Logger::warning('invoice.pdf_failed', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
        }
        return $invoice;
    }

    /** @var array<int, string> PDFs balanceClosedReturn() rendered, until writeBalancePdf() writes them. */
    private static array $balancePdfs = [];

    /**
     * The PDF of a credit note balanceClosedReturn() issued, once its transaction is committed. A PDF that cannot be
     * written does not undo the closing: pdfFile() renders it on first download (regeneratePdf()).
     */
    public static function writeBalancePdf(int $invoiceId): void
    {
        $pdf = self::$balancePdfs[$invoiceId] ?? null;
        unset(self::$balancePdfs[$invoiceId]);
        if ($pdf === null || !($invoice = self::byId($invoiceId))) return;
        try {
            self::writePdf(self::resolvePdfPath((string)$invoice['pdf_path']), $pdf);
        } catch (Throwable $e) {
            Logger::warning('invoice.pdf_failed', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Credit note of money returned without an item return (completeManualRefund(), creditBookedRefund()): the
     * amount comes off the order's invoice in proportion to its VAT breakdown, one "Refund" row per VAT rate. It books
     * nothing on the refund ledger (the payment ledger already holds the refund). Null when the order has no issued
     * invoice, which is then nothing to correct. A repeated call with the same $refundKey returns the same credit note.
     * $itemRates (gross and net per breakdown key) limits it to those rates: the money of a released item refund corrects
     * the returned items' rates, as the reversed item credit note did, not every rate of the invoice.
     * @param array<string, array{gross: int, net: int}> $itemRates
     */
    public static function creditRefund(int $orderId, int $amount, string $refundKey, string $reason = '', array $itemRates = []): ?array
    {
        if ($amount <= 0 || $refundKey === '') throw new InvalidArgumentException('A refund credit note needs an amount and the refund key');
        // R54 (review round 19, medium 7): the refund of a paid order whose unshipped rest was cancelled credits the goods
        // that never shipped, at their own rates (as creditClosure() does for an unpaid one). Was: split over the whole
        // invoice, so it ate into the shipped goods' rates and their later return was cut short (54.48 back of 60.00).
        // R55 (review round 20, medium 1): only for what of those goods no earlier refund credited. Was: every later refund
        // of the order (a dashboard or admin refund, the shipped goods' return) credited the unshipped goods' rate again,
        // and the return then failed ("Credit total is invalid") or left the shipped goods' rate uncredited.
        $unshipped = null;
        $restRounding = null;
        if ($itemRates === [] && ($order = Orders::byId($orderId)) && in_array((string)$order['status'], ['cancelled', 'refunded'], true)) {
            $unshipped = self::unshippedParts($order);
            if ($unshipped !== null) $restRounding = self::restRounding($order, $unshipped);
        }
        /** @var ArrayObject<string, bool> $split whether the split below credited the unshipped goods (read by the snapshot callback) */
        $split = new ArrayObject(['unshipped' => false]);
        return self::rateCredit($orderId, $refundKey, 'refund', $reason, static function (array $rates, int $uncredited, array $source) use ($orderId, $amount, $itemRates, $unshipped, $restRounding, $split): array {
            $ofUnshipped = $unshipped !== null;
            if ($unshipped !== null) $itemRates = self::unshippedUncredited($source, $unshipped);
            /** @var array<string, array{gross: int, net: int}> $own */
            $own = [];
            $back = [];
            foreach ($itemRates as $key => $part) {
                $key = (string)$key;
                if ($part['gross'] < 0) $back[$key] = $part;
                if (!isset($rates[$key]) || $part['gross'] <= 0) continue;
                $gross = min($part['gross'], $rates[$key]['gross']);
                if ($gross <= 0) continue;
                $own[$key] = ['gross' => $gross, 'net' => (int)round($part['net'] * $gross / $part['gross'])];
            }
            // R58 (review round 23, medium S1): the reversed credit note gave rates back (outsideLines()): its money,
            // paid out after all, credits exactly what that note did, those rates taken again, while the invoice has it.
            if ($back !== [] && $own !== [] && $amount === array_sum(array_column($itemRates, 'gross'))
                && array_sum(array_column($own, 'gross')) === array_sum(array_column($itemRates, 'gross')) - array_sum(array_column($back, 'gross'))
                && self::creditedAtLeast($source, $rates, $back)) {
                return $own + $back;
            }
            $ownGross = array_sum(array_column($own, 'gross'));
            // R75 (review round 33, low 6): the refund of the rest in whole units rounds the rate restRounding() names.
            if ($ofUnshipped && $restRounding !== null && $amount === $ownGross + $restRounding[1]) {
                [$key, $rounding] = [(string)$restRounding[0], $restRounding[1]];
                $gross = (int)($own[$key]['gross'] ?? 0) + $rounding;
                if (isset($rates[$key]) && $gross >= 0 && $gross <= $rates[$key]['gross']) {
                    $net = isset($own[$key]) ? (int)$own[$key]['net'] : 0;
                    $own[$key] = ['gross' => $gross, 'net' => min($gross, max(0, $net + (int)round($rounding * $rates[$key]['net'] / max(1, $rates[$key]['gross']))))];
                    $split['unshipped'] = true;
                    return array_filter($own, static fn(array $part): bool => $part['gross'] > 0);
                }
            }
            if ($own !== [] && $amount <= $ownGross) {
                $split['unshipped'] = $ofUnshipped;
                return self::proportionalShares($amount, $own);
            }
            if ($own !== [] && $amount <= $uncredited) {
                // R60 (review round 25, medium 4): an earlier partial refund split over the invoice left these rates less
                // than the goods: they are credited what they have left in full, only the rest goes to the other rates.
                // Was: the whole refund split over the invoice, so cancelled 5 % books after a 5 € goodwill refund were
                // credited largely at 23 %.
                $rest = [];
                foreach ($rates as $key => $rate) {
                    $left = $rate['gross'] - (int)($own[(string)$key]['gross'] ?? 0);
                    if ($left > 0) $rest[(string)$key] = ['gross' => $left, 'net' => max(0, min($left, $rate['net'] - (int)($own[(string)$key]['net'] ?? 0)))];
                }
                $parts = $own;
                foreach (self::proportionalShares($amount - $ownGross, $rest) as $key => $part) {
                    $parts[$key] ??= ['gross' => 0, 'net' => 0];
                    $parts[$key]['gross'] += $part['gross'];
                    $parts[$key]['net'] += $part['net'];
                }
                $split['unshipped'] = $ofUnshipped;
                return $parts;
            }
            if ($amount > $uncredited) {
                // R16: money that came in after a cancellation credit note (a cancelled purchase on invoice paid all the same) goes
                // back with that part of the invoice already credited: only the rest is credited. Was: refused, and the
                // refund_credit_note job failed for ever with a critical incident.
                if ($amount - $uncredited > self::cancellationCredited($orderId)) throw new RefundExceedsUncreditedException('The refund exceeds what the invoice still has uncredited');
                $amount = $uncredited;
                if ($amount <= 0) return [];
            }
            return self::proportionalShares($amount, $rates);
        }, static function () use ($split, $itemRates): array {
            // R56: every refund credit note names its split; one without (issued before R56) is read by unshippedUncredited().
            return ['split' => $split['unshipped'] ? 'unshipped' : ($itemRates !== [] ? 'items' : 'invoice')];
        });
    }

    /**
     * $amount split over $rates (gross and net per breakdown key): gross in proportion, net likewise. R23: the cents the
     * rounding down leaves go to the largest remainders, never past a rate's gross; the last rate took them all and, with
     * three or more rates, could credit a cent more than that rate had left.
     * @param array<string, array{gross: int, net: int}> $rates
     * @return array<string, array{gross: int, net: int}>
     */
    private static function proportionalShares(int $amount, array $rates): array
    {
        $sourceGross = array_sum(array_column($rates, 'gross'));
        if ($amount <= 0 || $sourceGross <= 0) return [];
        $shares = [];
        $remainders = [];
        foreach ($rates as $key => $rate) {
            $shares[(string)$key] = intdiv($amount * $rate['gross'], $sourceGross);
            $remainders[(string)$key] = ($amount * $rate['gross']) % $sourceGross;
        }
        arsort($remainders);
        for ($left = $amount - array_sum($shares); $left > 0;) {
            $before = $left;
            foreach (array_keys($remainders) as $key) {
                if ($left <= 0) break;
                if ($shares[$key] >= $rates[$key]['gross']) continue;
                $shares[$key]++;
                $left--;
            }
            if ($left === $before) break;
        }
        $parts = [];
        foreach ($shares as $key => $gross) {
            $parts[$key] = ['gross' => $gross, 'net' => (int)round($rates[$key]['net'] * $gross / $rates[$key]['gross'])];
        }
        return $parts;
    }

    /**
     * R58: whether $source has, per key of $back (negative gross), at least that much credited so far (invoiced less
     * $rates, uncredited()['rates']): a key given back never exceeds what the invoice has at it.
     * @param array<string, array{gross: int, net: int}> $back
     */
    private static function creditedAtLeast(array $source, array $rates, array $back): bool
    {
        $breakdown = json_decode((string)$source['vat_breakdown'], true) ?: [];
        foreach ($back as $key => $part) {
            $info = $breakdown[(string)$key] ?? null;
            if (!is_array($info)) return false;
            $credited = (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0) - (int)($rates[(string)$key]['gross'] ?? 0);
            if (-(int)$part['gross'] > $credited) return false;
        }
        return true;
    }

    /**
     * R55: $unshipped (unshippedParts()) less what the refund credit notes of those goods (credit_snapshot split
     * 'unshipped') issued on $source so far credited, per breakdown key. Read under the order lock (rateCredit()).
     * @param array<string, array{gross: int, net: int}> $unshipped
     * @return array<string, array{gross: int, net: int}>
     */
    private static function unshippedUncredited(array $source, array $unshipped): array
    {
        $stmt = Db::get()->prepare("SELECT vat_breakdown, credit_snapshot FROM invoices WHERE refers_to_invoice_id = :source AND type = 'credit_note' AND store_id = :store AND status <> :cancelled");
        $stmt->execute([':source' => (int)$source['id'], ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED]);
        $gross = static fn(array $info): int => (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0);
        $invoiceWeights = array_map(static fn($info): int => is_array($info) ? $gross($info) : 0, json_decode((string)$source['vat_breakdown'], true) ?: []);
        $unshippedWeights = array_map(static fn(array $part): int => (int)$part['gross'], $unshipped);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $credit) {
            $snapshot = json_decode((string)($credit['credit_snapshot'] ?? ''), true);
            $breakdown = json_decode((string)$credit['vat_breakdown'], true) ?: [];
            if (!is_array($snapshot) || !is_array($breakdown)) continue;
            // R56 (review round 21, low): a refund credit note issued before R55 has no split; R54 credited the unshipped
            // goods' rates alone just the same, so one of those rates only counts as theirs. Was: skipped, and N1's double
            // credit of the unshipped goods' rate stayed for the orders refunded before the upgrade.
            // R57 (review round 22, low): only when its rates are split like the unshipped goods and not like the invoice.
            // Was: any such note whose rates the unshipped goods also have, so a refund split over the whole invoice (all
            // a release before R54 issued) counted as theirs and the cancelled rest's refund then credited other rates.
            $noteWeights = array_map(static fn($info): int => is_array($info) ? -$gross($info) : 0, $breakdown);
            $legacy = !array_key_exists('split', $snapshot) && ($snapshot['kind'] ?? '') === 'refund' && $breakdown !== []
                && array_diff(array_map('strval', array_keys($breakdown)), array_map('strval', array_keys($unshipped))) === []
                && self::splitLike($noteWeights, $unshippedWeights) && !self::splitLike($noteWeights, $invoiceWeights);
            if (($snapshot['split'] ?? '') !== 'unshipped' && !$legacy) continue;
            foreach ($breakdown as $key => $info) {
                if (!is_array($info) || !isset($unshipped[(string)$key])) continue;
                $unshipped[(string)$key]['gross'] += (int)($info['net'] ?? 0) + (int)($info['vat'] ?? 0);
                $unshipped[(string)$key]['net'] += (int)($info['net'] ?? 0);
            }
        }
        return array_filter($unshipped, static fn(array $part): bool => $part['gross'] > 0);
    }

    /**
     * R57: whether gross per breakdown key $split is in proportion to $weights (within the cents a proportional split
     * rounds off per key); a key $weights lacks never is.
     * @param array<string|int, int> $split
     * @param array<string|int, int> $weights
     */
    private static function splitLike(array $split, array $weights): bool
    {
        $weights = array_filter($weights, static fn(int $weight): bool => $weight > 0);
        $total = array_sum($split);
        $whole = array_sum($weights);
        if ($total <= 0 || $whole <= 0) return false;
        foreach ($split as $key => $part) if (!isset($weights[$key]) && $part > 0) return false;
        foreach ($weights as $key => $weight) {
            if (abs((int)($split[$key] ?? 0) * $whole - $weight * $total) > $whole * count($weights)) return false;
        }
        return true;
    }

    /**
     * R15 high 4: the invoice of an order closed without its money (a purchase on invoice cancelled, a cash-on-delivery
     * parcel refused and returned) stayed issued and due, and in the VAT and OSS reports. It gets a cancellation credit
     * note for what the customer no longer owes: everything still uncredited when nothing was delivered (returned, or
     * cancelled before anything shipped); after a partial shipment the goods that never shipped, at their own rates
     * (shipping and fees stay charged, as for a paid order). Null when there is nothing to credit. Idempotent per order.
     */
    public static function creditClosure(int $orderId): ?array
    {
        $order = Orders::byId($orderId);
        if (!$order || !in_array((string)$order['status'], ['cancelled', 'returned'], true)) return null;
        // Money that came in goes back through the refund ledger, whose bookings get their own credit notes. R74 (review round
        // 32, medium 3): not the rest of a part-shipped order cancelled before payment (PaymentService::UNCHARGED), whose
        // shipped part was paid before this job ran (cash on delivery collected at the door before the cancellation). Was:
        // the invoice stayed at the whole order, the rest never charged.
        $uncharged = (string)$order['status'] === 'cancelled' && PaymentService::chargedTotal($order) < (int)$order['total'];
        if (!$uncharged && in_array((string)($order['payment_status'] ?? ''), ['paid', 'partially_refunded', 'refunded', 'refund_pending', 'disputed'], true)) return null;
        $unshipped = (string)$order['status'] === 'cancelled' ? self::unshippedParts($order) : null;
        // R73 (review round 31, low 17): the goods' slices rounded as the cancellation rounded them (whole forints, korunas).
        // Was: a credit note of -6 457,56 Ft next to a debt of 8 498,44 Ft.
        $rounding = 0;
        $roundingKey = null;
        if ($unshipped !== null) {
            $goods = array_sum(array_column($unshipped, 'gross'));
            $rounding = (int)Fulfillment::unshippedGross($orderId) - $goods;
            $roundingKey = self::restRounding($order, $unshipped)[0] ?? null;
            $unshipped = self::withUncollectedFees($order, $unshipped, $goods + $rounding);
        }
        return self::rateCredit($orderId, 'closure_' . $orderId, 'cancellation', (string)$order['status'],
            static function (array $rates, int $uncredited) use ($unshipped, $rounding, $roundingKey): array {
                $parts = [];
                foreach ($unshipped ?? $rates as $key => $part) {
                    if (!isset($rates[$key])) continue;
                    $gross = min($part['gross'], $rates[$key]['gross']);
                    $parts[$key] = ['gross' => $gross, 'net' => min($part['net'], $rates[$key]['net'], $gross)];
                }
                // The rounding at the rate the return of the shipped goods gives it back (restRounding()), else on the rate with
                // the most left on the invoice (a wholly unshipped line's rate has none).
                $room = null;
                foreach ($rates as $key => $rate) {
                    $left = $rounding > 0 ? $rate['gross'] - ($parts[$key]['gross'] ?? 0) : ($parts[$key]['gross'] ?? 0);
                    if ($left < abs($rounding)) continue;
                    if ($roundingKey !== null && (string)$key === (string)$roundingKey) { $room = [$key, PHP_INT_MAX]; break; }
                    if ($room === null || $left > $room[1]) $room = [$key, $left];
                }
                if ($rounding !== 0 && $room !== null) {
                    $key = $room[0];
                    $parts[$key] ??= ['gross' => 0, 'net' => 0];
                    $parts[$key]['gross'] += $rounding;
                    $parts[$key]['net'] = min($parts[$key]['gross'], max(0, $parts[$key]['net'] + (int)round($rounding * $rates[$key]['net'] / max(1, $rates[$key]['gross']))));
                }
                // Never more than the invoice has left in all (its credit notes may have rounded differently per rate).
                $excess = array_sum(array_column($parts, 'gross')) - $uncredited;
                foreach (array_reverse(array_keys($parts)) as $key) {
                    if ($excess <= 0) break;
                    $cut = min($excess, $parts[$key]['gross']);
                    $parts[$key]['gross'] -= $cut;
                    $parts[$key]['net'] = min($parts[$key]['net'], $parts[$key]['gross']);
                    $excess -= $cut;
                }
                return $parts;
            });
    }

    /**
     * Per VAT breakdown key, the gross and net of the order's goods that never shipped (financial snapshot slices, as
     * Fulfillment::unshippedGross()), or null when nothing shipped (then nothing of the order was delivered).
     * @return array<string, array{gross: int, net: int}>|null
     */
    private static function unshippedParts(array $order): ?array
    {
        if (Fulfillment::unshippedGross((int)$order['id']) === null) return null;
        $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $components = is_array($snapshot) ? array_values(array_filter((array)($snapshot['components'] ?? []),
            static fn($component): bool => is_array($component) && ($component['type'] ?? '') === 'product')) : [];
        $items = Orders::items((int)$order['id']);
        if (count($components) !== count($items)) throw new RuntimeException('Order snapshot does not match order items');
        $parts = [];
        foreach ($items as $position => $item) {
            $component = $components[$position];
            // R51: a set half shipped (split between warehouses) credits its unshipped half.
            [$shipped, $ordered] = Fulfillment::shippedShare($item);
            if ($shipped >= $ordered) continue;
            $supply = isset($component['rate_country']) ? ['country' => strtoupper((string)$component['rate_country']), 'supply' => (string)($component['supply'] ?? 'oss')] : [];
            $key = VatService::breakdownKey((int)$component['rate_basis_points'], $supply['country'] ?? '', $supply['supply'] ?? '');
            $parts[$key] ??= ['gross' => 0, 'net' => 0];
            $parts[$key]['gross'] += self::proportionalSegment((int)$component['gross'], $shipped, $ordered - $shipped, $ordered);
            $parts[$key]['net'] += self::proportionalSegment((int)$component['net'], $shipped, $ordered - $shipped, $ordered);
        }
        return $parts;
    }

    /**
     * R75 (review round 33, low 6): [breakdown key, cents] of the rounding the rest of $order was charged back in whole
     * units (Fulfillment::unshippedGross() less $unshipped, unshippedParts()), at the rate of the line whose return gives
     * it back (Fulfillment::shippedRounding()): the rest's credit note rounds that rate, so the two notes together credit
     * each rate exactly. Was: the refund split it over the rates in proportion (-31 at 27 %, -8 at 5 %) while the return
     * took all of it at 27 %, and 0,08 Ft stayed on the documents. Null when nothing was rounded.
     * @param array<string, array{gross: int, net: int}> $unshipped
     * @return array{0: string, 1: int}|null
     */
    private static function restRounding(array $order, array $unshipped): ?array
    {
        $rounding = (int)Fulfillment::unshippedGross((int)$order['id']) - array_sum(array_column($unshipped, 'gross'));
        [$lineId, $lineRounding] = Fulfillment::shippedRounding($order);
        if ($rounding === 0 || $lineId === 0 || $lineRounding !== $rounding) return null;
        $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $components = is_array($snapshot) ? array_values(array_filter((array)($snapshot['components'] ?? []),
            static fn($component): bool => is_array($component) && ($component['type'] ?? '') === 'product')) : [];
        foreach (Orders::items((int)$order['id']) as $position => $item) {
            if ((int)$item['id'] !== $lineId || !isset($components[$position])) continue;
            $component = $components[$position];
            $supply = isset($component['rate_country']) ? ['country' => strtoupper((string)$component['rate_country']), 'supply' => (string)($component['supply'] ?? 'oss')] : [];
            return [VatService::breakdownKey((int)$component['rate_basis_points'], $supply['country'] ?? '', $supply['supply'] ?? ''), $rounding];
        }
        return null;
    }

    /**
     * R73 (review round 31, medium 5): $parts (unshippedParts()) and the shipping and fees left uncharged with them (cash
     * on delivery: what no shipped parcel collects, OrderWorkflow::handleCancellation()), at the rates of those components.
     * $goods: the gross the cancellation left uncharged for the goods (Fulfillment::unshippedGross(), in whole units).
     * @param array<string, array{gross: int, net: int}> $parts
     * @return array<string, array{gross: int, net: int}>
     */
    private static function withUncollectedFees(array $order, array $parts, int $goods): array
    {
        $extra = (int)$order['total'] - PaymentService::chargedTotal($order) - $goods;
        if ($extra <= 0) return $parts;
        $snapshot = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $fees = is_array($snapshot) ? array_values(array_filter((array)($snapshot['components'] ?? []),
            static fn($component): bool => is_array($component) && ($component['type'] ?? '') !== 'product' && (int)($component['gross'] ?? 0) > 0)) : [];
        $whole = array_sum(array_map(static fn(array $component): int => (int)$component['gross'], $fees));
        $credit = min($extra, $whole);
        $left = $credit;
        foreach ($fees as $position => $component) {
            $gross = $position === count($fees) - 1 ? $left : min($left, intdiv((int)$component['gross'] * $credit, max(1, $whole)));
            $left -= $gross;
            if ($gross <= 0) continue;
            $supply = isset($component['rate_country']) ? ['country' => strtoupper((string)$component['rate_country']), 'supply' => (string)($component['supply'] ?? 'oss')] : [];
            $key = VatService::breakdownKey((int)$component['rate_basis_points'], $supply['country'] ?? '', $supply['supply'] ?? '');
            $parts[$key] ??= ['gross' => 0, 'net' => 0];
            $parts[$key]['gross'] += $gross;
            $parts[$key]['net'] += (int)round((int)($component['net'] ?? $component['gross']) * $gross / max(1, (int)$component['gross']));
        }
        return $parts;
    }

    /**
     * A credit note of whole VAT rates (no item lines) on the order's issued invoice, under $refundKey: $split gets the
     * invoice's uncredited rates and gross under the order lock and returns gross and net per breakdown key. Kind
     * 'refund' (money returned) or 'cancellation' (an unpaid order closed) names its rows.
     * $snapshot (called after $split) returns what else its credit_snapshot records.
     * @param callable(array<string, array{gross: int, net: int, supply: array}>, int, array): array<string, array{gross: int, net: int}> $split
     * @param (callable(): array<string, string>)|null $snapshot
     */
    private static function rateCredit(int $orderId, string $refundKey, string $kind, string $reason, callable $split, ?callable $snapshot = null): ?array
    {
        $db = Db::get();
        if ($row = self::refundCreditByKey($db, $orderId, $refundKey)) return $row;
        $source = self::byOrderId($orderId);
        $order = Orders::byId($orderId);
        if (!$source || !$order || (string)($source['type'] ?? '') !== 'invoice' || (string)($source['status'] ?? '') !== self::STATUS_ISSUED) return null;
        [$sellerCode, $store] = self::creditSeller($source, $order);
        $issuedAt = ShopTime::dateIn('Y-m-d', StoreContext::timezoneFor($store));
        $year = (int)substr($issuedAt, 0, 4);
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) $db->beginTransaction();
        try {
            // R14 #2: under the order lock every refund path takes, the key again (two calls for one manual refund issued
            // two credit notes) and the invoice less every credit note issued on it so far.
            Orders::lockWithin($orderId);
            if ($row = self::refundCreditByKey($db, $orderId, $refundKey)) {
                if ($ownTransaction) $db->commit();
                return $row;
            }
            ['rates' => $rates, 'gross' => $uncredited] = self::uncredited($db, $source);
            $lines = [];
            $totals = ['gross' => 0, 'net' => 0, 'vat' => 0];
            $breakdown = [];
            $sourceBreakdown = json_decode((string)$source['vat_breakdown'], true) ?: [];
            foreach ($split($rates, $uncredited, $source) as $key => $part) {
                $key = (string)$key;
                $gross = (int)$part['gross'];
                // R58: a key given back (negative gross, creditRefund() of a released item refund) is one of the invoice's.
                $supply = $gross < 0 && is_array($sourceBreakdown[$key] ?? null) ? self::supplyOf($sourceBreakdown[$key]) : ($rates[$key]['supply'] ?? null);
                if ($gross === 0 || $supply === null || ($gross > 0 && !isset($rates[$key]))) continue;
                $net = $gross > 0 ? max(0, min((int)$part['net'], $gross)) : min(0, max((int)$part['net'], $gross));
                // R60 (review round 25, low): as for item credits (capToUncredited()), the credit that leaves a rate nothing
                // uncredited takes its net rest too. Was: rounded alone, a fully credited rate could keep a cent of net.
                if ($gross > 0 && $gross === (int)$rates[$key]['gross'] && (int)$rates[$key]['net'] >= 0 && (int)$rates[$key]['net'] <= $gross) $net = (int)$rates[$key]['net'];
                $lines[] = ['rate' => (float)$key, 'gross' => $gross, 'net' => $net, 'vat' => $gross - $net] + $supply;
                foreach (['gross' => $gross, 'net' => $net, 'vat' => $gross - $net] as $name => $value) $totals[$name] += $value;
                $breakdown[$key] = ['net' => -$net, 'vat' => -($gross - $net)] + $supply;
            }
            if ($totals['gross'] > $uncredited) throw new LogicException('The credit exceeds what the invoice still has uncredited');
            if ($totals['gross'] <= 0) {
                if ($ownTransaction) $db->commit();
                return null;
            }
            $creditData = ['version' => 1, 'kind' => $kind, 'source_invoice_id' => (int)$source['id'], 'refund_key' => $refundKey,
                'reason' => mb_substr($reason, 0, 500), 'currency' => (string)$source['currency'], 'lines' => $lines, 'totals' => $totals]
                + ($snapshot !== null ? $snapshot() : []);
            $number = self::allocateNumber($db, $sellerCode, 'credit_note', $year, self::numberPrefix($store['legal'] ?? [], 'credit_note'));
            $relPath = sprintf('%d/%02d/%s.pdf', $year, (int)substr($issuedAt, 5, 2), rawurlencode($number));
            $db->prepare("INSERT INTO invoices
                (order_id, store_id, number, issued_at, delivery_date, due_date, pdf_path,
                 total_net, total_vat, total_gross, currency, vat_breakdown,
                 customer_snapshot, seller_snapshot, payment_method, locale, status, download_token,
                 type, refers_to_invoice_id, vat_scenario, reverse_charge_note_key, financial_snapshot, credit_snapshot)
                VALUES (:order, :store, :number, :issued, :delivery, :due, :path,
                 :net, :vat, :gross, :currency, :breakdown, :customer, :seller, :payment, :locale, 'issued', :token,
                 'credit_note', :source, :scenario, :note, :financial, :credit)")->execute([
                ':order' => $orderId, ':store' => StoreContext::current()->id(), ':number' => $number,
                ':issued' => $issuedAt, ':delivery' => $issuedAt, ':due' => $issuedAt, ':path' => $relPath,
                ':net' => -$totals['net'], ':vat' => -$totals['vat'], ':gross' => -$totals['gross'],
                ':currency' => (string)$source['currency'], ':breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':customer' => (string)$source['customer_snapshot'], ':seller' => (string)$source['seller_snapshot'],
                ':payment' => (string)$source['payment_method'], ':locale' => (string)$source['locale'],
                ':token' => self::tokenHash(bin2hex(random_bytes(32))), ':source' => (int)$source['id'], ':scenario' => $source['vat_scenario'] ?? null,
                ':note' => $source['reverse_charge_note_key'] ?? null, ':financial' => (string)$source['financial_snapshot'],
                ':credit' => json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $invoiceId = (int)$db->lastInsertId();
            self::recordSeller($db, $invoiceId, $sellerCode);
            OssThreshold::record($db, $invoiceId);
            AuditLog::log('credit_note', $invoiceId, null, ['source_invoice_id' => (int)$source['id'], 'refund_key' => $refundKey, 'gross' => $totals['gross']], $kind === 'cancellation' ? 'Cancellation credit issued' : 'Refund credit issued');
            if ($ownTransaction) $db->commit();
        } catch (Throwable $e) {
            if ($ownTransaction && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $invoice = self::byId($invoiceId);
        $pdf = self::renderPdf($invoice, self::rateCreditRows($kind, $lines), json_decode((string)$source['seller_snapshot'], true) ?: [], json_decode((string)$source['customer_snapshot'], true) ?: [],
            ['rates' => $breakdown, 'vat_total' => -$totals['vat'], 'services_only' => self::servicesOnly($order)]);
        self::writePdf(self::resolvePdfPath((string)$invoice['pdf_path']), $pdf);
        return $invoice;
    }

    /** One "Refund" (or "Invoice cancellation") row per VAT rate of a rateCredit() credit note, from its credit lines. */
    private static function rateCreditRows(string $kind, array $lines): array
    {
        return array_map(static fn(array $line): array => ['label' => $kind === 'cancellation' ? 'cancellation' : 'refund',
            'rate' => (float)$line['rate'], 'net' => -(int)$line['net'], 'gross' => -(int)$line['gross']] + self::supplyOf($line), $lines);
    }

    /**
     * Credit note of a refund booked on the payment ledger without an item return (admin refund, cancellation,
     * a refund made in the provider's dashboard): the invoice is corrected for every refund, not only one paid back by
     * hand. Run by the refund_credit_note job the booking queues (PaymentService::flushRefundMails()), so a provider
     * refund booked by its webhook before the refund job noted its id on an item refund (credit()) is recognised as
     * that item refund by then, and gets no second credit note.
     */
    public static function creditBookedRefund(int $orderId, string $ledgerKey, int $deferrals = 0, int $waits = 0): ?array
    {
        $db = Db::get();
        $stmt = $db->prepare("SELECT amount, provider_ref, raw_response FROM payment_transactions WHERE order_id = :order AND store_id = :store AND idempotency_key = :key
            AND status IN ('partially_refunded', 'refunded', 'refund_succeeded') AND amount > 0 AND " . PaymentService::goodsRefundSql());
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':key' => $ledgerKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // R50 (low): every read here is closed before the credit note writes; an open SQLite cursor held the read lock
        // and the job's own write waited on another connection's commit until "database is locked".
        $stmt->closeCursor();
        if (!$row) return null;
        // R24: a refund event without refund ids books the item refund it settles under the event's key; that item refund is
        // named in the row (a Stripe charge.refunded without its refund list did so up to 2.1.2).
        $settles = json_decode((string)($row['raw_response'] ?? ''), true);
        $settlesKey = is_array($settles) ? (string)($settles['settles_refund_request'] ?? '') : '';
        // An item refund (RMA credit note) already corrects the invoice: its refund is booked under its key or its provider refund id.
        // R34: not one that failed (released by the admin, declined): its credit note was reversed, the money needs one.
        $item = $db->prepare("SELECT 1 FROM order_refunds WHERE order_id = :order AND store_id = :store AND status <> 'failed'
            AND (idempotency_key IN (:key, :settles) OR (payment_reference IS NOT NULL AND payment_reference <> '' AND payment_reference = :ref)) LIMIT 1");
        $item->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':key' => $ledgerKey, ':settles' => $settlesKey, ':ref' => (string)$row['provider_ref']]);
        $isItem = $item->fetchColumn();
        $item->closeCursor();
        if ($isItem) return null;
        // R34 (capability review 437): the money of a released item refund credits the rates its reversed credit note did.
        $released = $db->prepare("SELECT i.vat_breakdown FROM order_refunds r JOIN invoices i ON i.id = r.credit_note_id
            WHERE r.order_id = :order AND r.store_id = :store AND r.status = 'failed' AND r.rma_id IS NOT NULL
            AND (r.idempotency_key IN (:key, :settles) OR (r.payment_reference IS NOT NULL AND r.payment_reference <> '' AND r.payment_reference = :ref))
            ORDER BY r.id DESC LIMIT 1");
        $released->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':key' => $ledgerKey, ':settles' => $settlesKey, ':ref' => (string)$row['provider_ref']]);
        $itemRates = [];
        $releasedBreakdown = (string)$released->fetchColumn();
        $released->closeCursor();
        foreach ((array)json_decode($releasedBreakdown, true) as $key => $rate) {
            if (is_array($rate)) $itemRates[(string)$key] = ['gross' => -(int)($rate['net'] ?? 0) - (int)($rate['vat'] ?? 0), 'net' => -(int)($rate['net'] ?? 0)];
        }
        // R14 #2: an item refund of the same amount whose provider refund id is not noted yet may be this very refund (its
        // webhook came before the refund job): wait for the job instead of issuing a second credit note.
        // R23: only a refund booked under a provider refund id can be that. A gateway that names none (GoPay, ThePay,
        // Comgate: the ledger holds the payment id) books an item refund under its own key, matched above; an unrelated
        // refund of the same amount waited 30 minutes and then failed.
        $paymentId = (string)(Orders::byId($orderId)['payment_id'] ?? '');
        $providerRefundId = (string)$row['provider_ref'];
        if ($providerRefundId === '' || $providerRefundId === $paymentId) return self::creditBookedOrWait($orderId, (int)$row['amount'], $ledgerKey, $itemRates, $deferrals, $waits);
        $inFlight = $db->prepare("SELECT 1 FROM order_refunds WHERE order_id = :order AND store_id = :store AND status = 'pending'
            AND (payment_reference IS NULL OR payment_reference = '') AND amount = :amount LIMIT 1");
        $inFlight->execute([':order' => $orderId, ':store' => StoreContext::current()->id(), ':amount' => (int)$row['amount']]);
        $waiting = $inFlight->fetchColumn();
        $inFlight->closeCursor();
        if ($waiting) {
            if (self::bookedRefundWaitedOut($deferrals)) {
                if (!IncidentMonitor::reportedForOrder('payment.credit_note_stalled', $orderId)) {
                    IncidentMonitor::report('payment.credit_note_stalled', 'payment', 'critical', ['order_id' => $orderId, 'refund_key' => $ledgerKey, 'deferrals' => $deferrals]);
                }
                throw new RuntimeException("Refund {$ledgerKey} of order {$orderId} may belong to an item refund still without its provider refund id; no credit note issued");
            }
            JobQueue::pushDelayed('refund_credit_note', ['order_id' => $orderId, 'refund_key' => $ledgerKey, 'deferrals' => $deferrals + 1, 'waits' => $waits], self::bookedRefundDelay($deferrals));
            return null;
        }
        return self::creditBookedOrWait($orderId, (int)$row['amount'], $ledgerKey, $itemRates, $deferrals, $waits);
    }

    /**
     * R36 (low, refund fuzzer): money refunded outside an item refund (in the Stripe dashboard, by an admin refund) while an
     * item refund of the order was in flight found the invoice credited already by that item refund's credit note, whose
     * money had not moved: "The refund exceeds what the invoice still has uncredited", and the job failed for good. The
     * provider cannot pay out both beyond the charge, so that item refund fails (its credit note is reversed) or the
     * money fits after all: the credit note waits for it, re-checked after 1, 2, 4 … at most 15 minutes. Was: the item
     * refund failed or was released later, and the money stayed on the ledger without a credit note.
     */
    private static function creditBookedOrWait(int $orderId, int $amount, string $ledgerKey, array $itemRates, int $deferrals, int $waits): ?array
    {
        try {
            return self::creditRefund($orderId, $amount, $ledgerKey, '', $itemRates);
        } catch (RefundExceedsUncreditedException $e) {
            if (PaymentService::unbookedCreditAmount($orderId) <= 0) throw $e;
            if ($waits >= 96) {
                if (!IncidentMonitor::reportedForOrder('payment.credit_note_stalled', $orderId)) IncidentMonitor::report('payment.credit_note_stalled', 'payment', 'critical', ['order_id' => $orderId, 'attempts' => $waits]);
                throw new RuntimeException("Credit note for refund {$ledgerKey} of order {$orderId} is still blocked after about 24 hours; reconcile the pending item refund and retry this job", 0, $e);
            }
            JobQueue::pushDelayed('refund_credit_note', ['order_id' => $orderId, 'refund_key' => $ledgerKey, 'deferrals' => $deferrals, 'waits' => $waits + 1],
                min(900, 60 * 2 ** min($waits, 4)));
            return null;
        }
    }

    /** Re-render PDF for an existing invoice (e.g. file accidentally deleted). */
    public static function regeneratePdf(int $invoiceId): string
    {
        $invoice = self::byId($invoiceId);
        if (!$invoice) throw new \RuntimeException("Invoice #{$invoiceId} not found");

        $order   = Orders::byId((int)$invoice['order_id']);
        $items   = Orders::items((int)$invoice['order_id']);
        $sellerSnap = json_decode((string)$invoice['seller_snapshot'], true) ?: [];
        $custSnap   = json_decode((string)$invoice['customer_snapshot'], true) ?: [];
        $vatRates   = json_decode((string)$invoice['vat_breakdown'], true) ?: [];
        $vatBreakdown = ['rates' => $vatRates, 'vat_total' => (int)$invoice['total_vat'], 'services_only' => self::servicesOnly($order ?: [])];

        $credit = json_decode((string)($invoice['credit_snapshot'] ?? ''), true);
        if (($invoice['type'] ?? 'invoice') === 'credit_note' && str_contains((string)($invoice['credit_snapshot'] ?? ''), '"kind":"reversal"')) {
            $rows = self::reversalRows($invoice);
        } elseif (($invoice['type'] ?? 'invoice') === 'credit_note' && in_array($credit['kind'] ?? null, ['refund', 'cancellation'], true) && is_array($credit['lines'] ?? null)) {
            // R59 (review round 24, low): a refund or cancellation credit note has no credit_note_items; its rows come from
            // its credit lines. Was: re-rendered (a lost file, a restore) with no rows, only the totals.
            $rows = self::rateCreditRows((string)$credit['kind'], $credit['lines']);
        } elseif (($invoice['type'] ?? 'invoice') === 'credit_note') {
            $stmt = Db::get()->prepare('SELECT name, quantity, net, gross, rate_basis_points FROM credit_note_items WHERE credit_note_id = :id ORDER BY id');
            $stmt->execute([':id' => $invoiceId]);
            $rows = self::creditRows($stmt->fetchAll(PDO::FETCH_ASSOC));
        } else {
            $snapshotJson = trim((string)($invoice['financial_snapshot'] ?? ''));
            $snapshot = $snapshotJson === '' ? null : json_decode($snapshotJson, true, 512, JSON_THROW_ON_ERROR);
            $rows = self::invoiceRows($invoice, $order ?: [], $items, is_array($snapshot) ? $snapshot : null);
        }
        $pdfBin = self::renderPdf($invoice, $rows, $sellerSnap, $custSnap, $vatBreakdown);
        $absPath = self::resolvePdfPath((string)$invoice['pdf_path']);
        self::writePdf($absPath, $pdfBin, false);
        return $absPath;
    }

    /**
     * R38 (low): the status, the OSS year total (OssThreshold::forget()) and the audit entry change together. Were three
     * writes: a failure after the first left a cancelled invoice still counted in oss_threshold_totals.
     */
    public static function cancel(int $invoiceId, ?string $note = null): void
    {
        $db = Db::get();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $now = Db::isSqlite() ? "datetime('now')" : 'NOW()';
            $stmt = $db->prepare("
                UPDATE invoices
                   SET status = :status, cancelled_at = {$now}
                 WHERE id = :id AND store_id = :store AND status = :issued
            ");
            $stmt->execute([
                ':status' => self::STATUS_CANCELLED,
                ':issued' => self::STATUS_ISSUED,
                ':id'     => $invoiceId,
                ':store'  => StoreContext::current()->id(),
            ]);
            if ($stmt->rowCount() === 1) OssThreshold::forget($db, $invoiceId);
            AuditLog::log('invoice_cancelled', $invoiceId, self::STATUS_ISSUED, self::STATUS_CANCELLED, $note);
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    /**
     * R23: a credit note whose refund failed is reversed by a new document of its series, not cancelled. A numbered credit
     * note may already be in a filed VAT or OSS return; cancelling it took it out of that period afterwards. The reversal
     * carries the credit note's amounts with the opposite sign, so the invoice counts as uncredited again from its date.
     * R68 (review round 27, M2): a rate the credit note gave back is credited again only as far as it still can be
     * (reversalBreakdown()). Null when $creditNoteId is not an issued credit note; a repeated call returns the same reversal.
     */
    public static function reverseCredit(int $creditNoteId, string $reason): ?array
    {
        $db = Db::get();
        $credit = self::byId($creditNoteId);
        if (!$credit || (string)($credit['type'] ?? '') !== 'credit_note' || (string)($credit['status'] ?? '') !== self::STATUS_ISSUED) return null;
        $orderId = (int)$credit['order_id'];
        $key = 'reversal:' . $creditNoteId;
        if ($row = self::refundCreditByKey($db, $orderId, $key)) return $row;
        $source = self::byId((int)$credit['refers_to_invoice_id']);
        $order = Orders::byId($orderId);
        if (!$source || !$order) return null;
        [$sellerCode, $store] = self::creditSeller($source, $order);
        $issuedAt = ShopTime::dateIn('Y-m-d', StoreContext::timezoneFor($store));
        $year = (int)substr($issuedAt, 0, 4);
        $ownTransaction = !$db->inTransaction();
        if ($ownTransaction) $db->beginTransaction();
        try {
            Orders::lockWithin($orderId);
            if ($row = self::refundCreditByKey($db, $orderId, $key)) {
                if ($ownTransaction) $db->commit();
                return $row;
            }
            [$breakdown, $totals, $moves] = self::reversalBreakdown($db, $credit, $source);
            $creditData = ['version' => 1, 'kind' => 'reversal', 'source_invoice_id' => (int)$source['id'], 'refund_key' => $key,
                'reverses_credit_note_id' => $creditNoteId, 'reverses_number' => (string)$credit['number'],
                'reason' => mb_substr($reason, 0, 500), 'currency' => (string)$credit['currency'], 'totals' => $totals]
                + ($moves !== [] ? ['outside_moves' => $moves] : []);
            $number = self::allocateNumber($db, $sellerCode, 'credit_note', $year, self::numberPrefix($store['legal'] ?? [], 'credit_note'));
            $relPath = sprintf('%d/%02d/%s.pdf', $year, (int)substr($issuedAt, 5, 2), rawurlencode($number));
            $db->prepare("INSERT INTO invoices
                (order_id, store_id, number, issued_at, delivery_date, due_date, pdf_path,
                 total_net, total_vat, total_gross, currency, vat_breakdown,
                 customer_snapshot, seller_snapshot, payment_method, locale, status, download_token,
                 type, refers_to_invoice_id, vat_scenario, reverse_charge_note_key, financial_snapshot, credit_snapshot)
                VALUES (:order, :store, :number, :issued, :delivery, :due, :path,
                 :net, :vat, :gross, :currency, :breakdown, :customer, :seller, :payment, :locale, 'issued', :token,
                 'credit_note', :source, :scenario, :note, :financial, :credit)")->execute([
                ':order' => $orderId, ':store' => StoreContext::current()->id(), ':number' => $number,
                ':issued' => $issuedAt, ':delivery' => $issuedAt, ':due' => $issuedAt, ':path' => $relPath,
                ':net' => $totals['net'], ':vat' => $totals['vat'], ':gross' => $totals['gross'],
                ':currency' => (string)$credit['currency'], ':breakdown' => json_encode($breakdown, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ':customer' => (string)$credit['customer_snapshot'], ':seller' => (string)$credit['seller_snapshot'],
                ':payment' => (string)$credit['payment_method'], ':locale' => (string)$credit['locale'],
                ':token' => self::tokenHash(bin2hex(random_bytes(32))), ':source' => (int)$source['id'], ':scenario' => $credit['vat_scenario'] ?? null,
                ':note' => $credit['reverse_charge_note_key'] ?? null, ':financial' => (string)$credit['financial_snapshot'],
                ':credit' => json_encode($creditData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $invoiceId = (int)$db->lastInsertId();
            self::recordSeller($db, $invoiceId, $sellerCode);
            OssThreshold::record($db, $invoiceId);
            AuditLog::log('credit_note', $invoiceId, null, ['reverses_credit_note_id' => $creditNoteId, 'gross' => $totals['gross']], 'Credit note reversed: ' . mb_substr($reason, 0, 200));
            if ($ownTransaction) $db->commit();
        } catch (Throwable $e) {
            if ($ownTransaction && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $invoice = self::byId($invoiceId);
        $pdf = self::renderPdf($invoice, self::reversalRows($invoice), json_decode((string)$credit['seller_snapshot'], true) ?: [],
            json_decode((string)$credit['customer_snapshot'], true) ?: [], ['rates' => $breakdown, 'vat_total' => $totals['vat'], 'services_only' => self::servicesOnly($order)]);
        self::writePdf(self::resolvePdfPath((string)$invoice['pdf_path']), $pdf);
        return $invoice;
    }

    /**
     * R68 (review round 27, medium M2): the VAT breakdown and totals of the reversal of $credit, and the outside money it
     * leaves moved. A key the credit note gave back (a reversing line of money refunded outside the returns, outsideLines())
     * is credited again only as far as it has uncredited now (net and VAT): a later return may have used that room. What
     * cannot be taken back there stays credited at the credit note's goods rates instead (their reversal is that much
     * smaller, the reversal's gross is still the credit note's), and that much of the outside money's credit counts at those
     * rates from now on (each move [from key, to key, gross, net at the new key], spillMoves()). Was: every line negated,
     * so once a later return had used the 23 % room, the cancelled payout of a 5 % book (5 € goodwill deducted) left 23 %
     * over-credited by 2.50 € (net -2.03, VAT -0.47).
     * @return array{0: array<string, array>, 1: array{gross: int, net: int, vat: int}, 2: list<array{0: string, 1: string, 2: int, 3: int}>}
     */
    private static function reversalBreakdown(PDO $db, array $credit, array $source): array
    {
        $parts = [];
        foreach (json_decode((string)$credit['vat_breakdown'], true) ?: [] as $rateKey => $info) {
            if (!is_array($info)) continue;
            // R58 (review round 23, S1): negated, not made positive: a key a credit note gave back (outsideLines()) is
            // taken again by its reversal.
            $net = -(int)($info['net'] ?? 0);
            $vat = -(int)($info['vat'] ?? 0);
            $parts[(string)$rateKey] = ['gross' => $net + $vat, 'net' => $net, 'vat' => $vat, 'supply' => self::supplyOf($info)];
        }
        $exact = ['gross' => -(int)$credit['total_gross'], 'net' => -(int)$credit['total_net'], 'vat' => -(int)$credit['total_vat']];
        $build = static function (array $parts, array $totals, array $moves): array {
            $breakdown = [];
            foreach ($parts as $key => $part) $breakdown[(string)$key] = ['net' => $part['net'], 'vat' => $part['vat']] + $part['supply'];
            return [$breakdown, $totals, $moves];
        };
        $room = self::uncreditedParts($db, $source);
        $short = [];
        foreach ($parts as $key => $part) {
            if ($part['gross'] >= 0) continue;
            [$want, $wantNet] = [-$part['gross'], -$part['net']];
            $roomNet = max(0, (int)($room[$key]['net'] ?? 0));
            $roomVat = max(0, (int)($room[$key]['vat'] ?? 0));
            if ($want <= $roomNet + $roomVat && $wantNet >= 0 && $wantNet <= $roomNet && $want - $wantNet <= $roomVat) continue;
            $gross = min($want, $roomNet + $roomVat);
            $net = $gross === $want ? $wantNet : self::netOf($gross, ['gross' => $want, 'net' => max(0, $wantNet)]);
            $net = max($gross - $roomVat, min($net, $roomNet, $gross));
            $short[$key] = [$want - $gross, $wantNet - $net];
            $parts[$key]['gross'] = -$gross;
            $parts[$key]['net'] = -$net;
            $parts[$key]['vat'] = -($gross - $net);
        }
        $missing = array_sum(array_column($short, 0));
        if ($short === []) return $build($parts, $exact, []);
        $goods = array_filter($parts, static fn(array $part): bool => $part['gross'] > 0);
        $goodsGross = array_sum(array_column($goods, 'gross'));
        if ($missing > $goodsGross) return $build($parts, $exact, []); // not possible for a credit note of a positive total
        // The goods rates are reversed that much less, in proportion to what each reverses (the last takes the rest).
        $less = [];
        $left = $missing;
        $keys = array_keys($goods);
        foreach ($keys as $position => $key) {
            $cut = $position === count($keys) - 1 ? $left : min($left, intdiv($goods[$key]['gross'] * $missing, max(1, $goodsGross)));
            $cut = min($cut, $goods[$key]['gross']);
            $less[(string)$key] = $cut;
            $left -= $cut;
        }
        for ($i = count($keys) - 1; $left > 0 && $i >= 0; $i--) {
            $key = (string)$keys[$i];
            $more = min($left, $goods[$key]['gross'] - $less[$key]);
            $less[$key] += $more;
            $left -= $more;
        }
        $moves = [];
        $taken = [];
        foreach ($less as $key => $cut) {
            if ($cut <= 0) continue;
            $part = $goods[$key];
            $netCut = self::netOf($cut, $part);
            $parts[$key]['gross'] = $part['gross'] - $cut;
            $parts[$key]['net'] = $part['net'] - $netCut;
            $parts[$key]['vat'] = $parts[$key]['gross'] - $parts[$key]['net'];
            // Paired with the keys left short, in order: that much of the outside money now counts here.
            [$cutLeft, $netLeft] = [$cut, $netCut];
            foreach ($short as $from => [$gross]) {
                $take = min($gross - ($taken[$from] ?? 0), $cutLeft);
                if ($take <= 0) continue;
                $net = $take === $cutLeft ? $netLeft : self::netOf($take, ['gross' => $cutLeft, 'net' => $netLeft]);
                $moves[] = [(string)$from, (string)$key, $take, $net];
                $taken[$from] = ($taken[$from] ?? 0) + $take;
                $cutLeft -= $take;
                $netLeft -= $net;
            }
        }
        $parts = array_filter($parts, static fn(array $part): bool => $part['net'] !== 0 || $part['vat'] !== 0);
        $totals = ['gross' => 0, 'net' => 0, 'vat' => 0];
        foreach ($parts as $part) {
            $totals['net'] += $part['net'];
            $totals['vat'] += $part['vat'];
        }
        $totals['gross'] = $totals['net'] + $totals['vat'];
        return $build($parts, $totals, $moves);
    }

    /**
     * Per VAT breakdown key of $source, the net and VAT (and their gross) the invoice has uncredited now: invoiced less
     * every credit note on it that is not cancelled (negative when a key is over-credited).
     * @return array<string, array{gross: int, net: int, vat: int}>
     */
    private static function uncreditedParts(PDO $db, array $source): array
    {
        $parts = [];
        foreach (json_decode((string)$source['vat_breakdown'], true) ?: [] as $key => $info) {
            if (is_array($info)) $parts[(string)$key] = ['net' => (int)($info['net'] ?? 0), 'vat' => (int)($info['vat'] ?? 0)];
        }
        $stmt = $db->prepare("SELECT vat_breakdown FROM invoices WHERE refers_to_invoice_id = :source AND type = 'credit_note' AND store_id = :store AND status <> :cancelled");
        $stmt->execute([':source' => (int)$source['id'], ':store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $breakdown) {
            foreach (json_decode((string)$breakdown, true) ?: [] as $key => $info) {
                if (!is_array($info)) continue;
                $parts[(string)$key]['net'] = ($parts[(string)$key]['net'] ?? 0) + (int)($info['net'] ?? 0);
                $parts[(string)$key]['vat'] = ($parts[(string)$key]['vat'] ?? 0) + (int)($info['vat'] ?? 0);
            }
        }
        foreach ($parts as &$part) $part['gross'] = $part['net'] + $part['vat'];
        unset($part);
        return $parts;
    }

    /** One row per VAT rate of a reversal (reverseCredit()), naming the credit note it reverses. */
    private static function reversalRows(array $reversal): array
    {
        $data = json_decode((string)($reversal['credit_snapshot'] ?? ''), true) ?: [];
        $label = (self::loadInvoiceLabels((string)$reversal['locale'])['credit_reversal'] ?? 'Reversal of credit note No.') . ' ' . (string)($data['reverses_number'] ?? '');
        $rows = [];
        foreach (json_decode((string)$reversal['vat_breakdown'], true) ?: [] as $rateKey => $info) {
            if (!is_array($info)) continue;
            $net = (int)($info['net'] ?? 0);
            $rows[] = ['name' => $label, 'qty' => 1, 'rate' => (float)$rateKey, 'net' => $net, 'gross' => $net + (int)($info['vat'] ?? 0)] + self::supplyOf($info);
        }
        return $rows;
    }

    public static function byId(int $id): ?array
    {
        $stmt = Db::get()->prepare("SELECT * FROM invoices WHERE id = :id AND store_id = :store");
        $stmt->execute([':id' => $id, ':store' => StoreContext::current()->id()]);
        return $stmt->fetch() ?: null;
    }

    public static function byOrderId(int $orderId): ?array
    {
        // Prefer the live invoice over voided 'duplicate'/'credit_note' rows.
        $stmt = Db::get()->prepare("SELECT * FROM invoices WHERE order_id = :oid AND store_id = :store
            ORDER BY CASE WHEN type = 'invoice' THEN 0 ELSE 1 END, id LIMIT 1");
        $stmt->execute([':oid' => $orderId, ':store' => StoreContext::current()->id()]);
        return $stmt->fetch() ?: null;
    }

    public static function byNumber(string $number): ?array
    {
        $stmt = Db::get()->prepare("SELECT * FROM invoices WHERE number = :n AND store_id = :store");
        $stmt->execute([':n' => $number, ':store' => StoreContext::current()->id()]);
        return $stmt->fetch() ?: null;
    }

    /** The stored form of a download token: a database read never yields a working link. */
    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * A fresh bearer link to the invoice PDF for one e-mail: the previous link stops working, the new one expires after
     * DOWNLOAD_LINK_TTL_DAYS. Only the token's hash is kept, so the link cannot be rebuilt from the database or the mail log.
     */
    public static function downloadLink(int $invoiceId): string
    {
        $token = bin2hex(random_bytes(32));
        Db::get()->prepare('UPDATE invoices SET download_token = :hash, download_token_expires_at = :expires WHERE id = :id')
            ->execute([':hash' => self::tokenHash($token), ':expires' => gmdate('Y-m-d H:i:s', time() + self::DOWNLOAD_LINK_TTL_DAYS * 86400), ':id' => $invoiceId]);
        // In the fragment: never sent to the server, so it stays out of access logs and Referer headers.
        return Template::storeUrl('/account.php?p=invoice') . '#' . $token;
    }

    /** The active store's invoice behind an e-mailed token, unless the link expired. */
    public static function byToken(string $token): ?array
    {
        if (strlen($token) !== 64 || !ctype_xdigit($token)) {
            return null;
        }
        $stmt = Db::get()->prepare("SELECT * FROM invoices WHERE download_token = :t AND store_id = :store
            AND download_token_expires_at IS NOT NULL AND download_token_expires_at > :now");
        $stmt->execute([':t' => self::tokenHash(strtolower($token)), ':store' => StoreContext::current()->id(), ':now' => gmdate('Y-m-d H:i:s')]);
        return $stmt->fetch() ?: null;
    }

    /** An invoice (or credit note) of the signed-in customer's own order in the active store, or null. */
    public static function ownedBy(int $customerId, int $invoiceId): ?array
    {
        $stmt = Db::get()->prepare("SELECT i.* FROM invoices i JOIN orders o ON o.id = i.order_id
            WHERE i.id = :invoice AND o.customer_id = :customer AND o.store_id = :order_store AND i.store_id = :invoice_store
              AND i.status != :cancelled");
        $stmt->execute([':invoice' => $invoiceId, ':customer' => $customerId, ':order_store' => StoreContext::current()->id(),
            ':invoice_store' => StoreContext::current()->id(), ':cancelled' => self::STATUS_CANCELLED]);
        return $stmt->fetch() ?: null;
    }

    /** Sends an invoice PDF to the browser; nothing of it stays in a (shared) browser's cache. */
    public static function sendPdf(array $invoice): void
    {
        $abs = self::pdfFile($invoice);
        if ($abs === null) {
            http_response_code(404);
            exit('PDF missing.');
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $invoice['number'] . '.pdf"');
        header('Content-Length: ' . filesize($abs));
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        readfile($abs);
        exit;
    }

    /** List invoices for a customer (logged-in scope). */
    public static function forCustomer(int $customerId, int $limit = 50): array
    {
        $stmt = Db::get()->prepare("
            SELECT i.* FROM invoices i
            JOIN orders o ON o.id = i.order_id
            WHERE o.customer_id = :cid AND o.store_id = :order_store AND i.store_id = :invoice_store
            ORDER BY i.id DESC LIMIT :lim
        ");
        $stmt->bindValue(':cid', $customerId, PDO::PARAM_INT);
        $stmt->bindValue(':order_store', StoreContext::current()->id());
        $stmt->bindValue(':invoice_store', StoreContext::current()->id());
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * R70 (review round 29, low): the status the admin shows for $invoice (a row with id, type, status, total_gross and
     * vat_breakdown). An issued invoice stays issued (its credit notes cancel it in the VAT and OSS reports), but one
     * its credit notes cover in full is 'credited' and one covered in part 'partly_credited'. Was: a refused unpaid
     * cash-on-delivery invoice, fully credited by its cancellation credit note, still read "Issued", as if due.
     */
    public static function adminStatus(array $invoice): string
    {
        $status = (string)($invoice['status'] ?? '');
        if ($status !== self::STATUS_ISSUED || (string)($invoice['type'] ?? 'invoice') !== 'invoice' || (int)($invoice['total_gross'] ?? 0) <= 0) return $status;
        $left = self::uncredited(Db::get(), $invoice)['gross'];
        return $left <= 0 ? 'credited' : ($left < (int)$invoice['total_gross'] ? 'partly_credited' : $status);
    }

    /**
     * R73 (R71 #18 remainder): the type and status the admin's document list of an order shows for $invoice, among $all
     * of the order's documents (rows with credit_snapshot): a reversal (a cancelled payout or a failed refund,
     * reverseCredit()) is "Reversal of credit note No. X" and the credit note it reverses "Reversed" (was: both a plain
     * credit note, "Issued").
     * @param list<array<string, mixed>> $all
     * @return array{type: string, status: string}
     */
    public static function adminLabels(array $invoice, array $all): array
    {
        $credit = static fn(array $row): array => ($row['type'] ?? 'invoice') === 'credit_note' ? (json_decode((string)($row['credit_snapshot'] ?? ''), true) ?: []) : [];
        $data = $credit($invoice);
        if (($data['kind'] ?? '') === 'reversal') {
            return ['type' => I18n::format('admin.invoice.type.credit_reversal', ['number' => (string)($data['reverses_number'] ?? '')]), 'status' => (string)$invoice['status']];
        }
        $type = I18n::t('admin.invoice.type.' . (($invoice['type'] ?? 'invoice') === 'credit_note' ? 'credit_note' : 'invoice'));
        foreach ($all as $row) {
            $other = $credit($row);
            if (($other['kind'] ?? '') === 'reversal' && (int)($other['reverses_credit_note_id'] ?? 0) === (int)$invoice['id'] && $row['status'] !== self::STATUS_CANCELLED) {
                return ['type' => $type, 'status' => 'reversed'];
            }
        }
        return ['type' => $type, 'status' => self::adminStatus($invoice)];
    }

    /** Admin paginated list. */
    public static function adminList(?int $year = null, int $offset = 0, int $limit = 50): array
    {
        $where = ['store_id = :store'];
        $params = [':store' => StoreContext::current()->id()];
        if ($year !== null) {
            // Parenthesized so the year filter never escapes the store filter; the issue date (not the number,
            // whose prefix may itself contain dashes, e.g. "CZ-CN-") gives the year.
            $where[] = "(substr(issued_at, 1, 4) = :y)";
            $params[':y'] = (string)$year;
        }
        $sql = "SELECT * FROM invoices";
        if ($where) $sql .= " WHERE " . implode(' AND ', $where);
        $sql .= " ORDER BY id DESC LIMIT :lim OFFSET :off";
        $stmt = Db::get()->prepare($sql);
        foreach ($params as $k => $v) $stmt->bindValue($k, $v);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function pdfAbsolutePath(array $invoice): string
    {
        return self::resolvePdfPath((string)($invoice['pdf_path'] ?? ''));
    }

    /** Absolute path of a PDF kept in invoice_storage_dir under $relativePath (validated as the invoices' own paths): UploadedInvoices. */
    public static function storagePath(string $relativePath): string
    {
        return self::resolvePdfPath($relativePath);
    }

    /**
     * The invoice's PDF file, or null. A lost file (e.g. a database restored without the invoice storage) is
     * re-rendered from the snapshots stored at issue time, so the document reads as it was issued.
     */
    public static function pdfFile(array $invoice): ?string
    {
        $abs = self::pdfAbsolutePath($invoice);
        if (is_file($abs)) return $abs;
        try {
            return self::regeneratePdf((int)$invoice['id']);
        } catch (\Throwable $e) {
            Logger::phpLog("Invoice #{$invoice['id']} PDF could not be re-rendered: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Reverse-charge applies if (a) seller and customer are in different EU countries
     * and (b) customer has a VAT ID (B2B intra-community supply).
     */
    public static function isReverseCharge(array $sellerSnap, array $customerSnap): bool
    {
        $sCountry = strtoupper((string)($sellerSnap['country'] ?? ''));
        $cCountry = strtoupper((string)($customerSnap['country'] ?? ''));
        $cVat     = trim((string)($customerSnap['ic_dph'] ?? ''));

        if ($sCountry === '' || $cCountry === '' || $sCountry === $cCountry) return false;
        if ($cVat === '') return false;
        return in_array($sCountry, self::EU_COUNTRIES, true) && in_array($cCountry, self::EU_COUNTRIES, true);
    }

    // ──────────────────────────────────────────────────────────────────
    // Internal helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * Number prefix of a seller's document type: legal.invoice_prefix for invoices; legal.credit_note_prefix for
     * credit notes, by default "<invoice_prefix>CN-" so sellers with distinct invoice prefixes never share a series.
     */
    public static function numberPrefix(array $legal, string $type): string
    {
        $invoicePrefix = (string)($legal['invoice_prefix'] ?? '');
        return $type === 'credit_note' ? (string)($legal['credit_note_prefix'] ?? $invoicePrefix . 'CN-') : $invoicePrefix;
    }

    /** stores.json as InvoiceService reads it (the test override when one is set). */
    public static function storesRoot(): array
    {
        return self::storesConfig();
    }

    /** Replace stores.json for tests (null reads the file again). */
    public static function setStoresConfigForTesting(?array $root): void
    {
        self::$storesOverride = $root;
    }

    /**
     * Seller of a configured store: the legal entity whose invoice and credit-note number series (and counters) the
     * store's documents use. R58 (review round 23, high V1): resolved by SellerLegal, which checkout, shipping, payments
     * and the legal pages read too, so an invoice never names another seller than the one the order was priced for.
     * Null for an unknown store, or a legal.seller that names no seller (numberingConflicts() reports it).
     */
    public static function sellerCode(array $root, string $storeCode, ?string $currency = null): ?string
    {
        return SellerLegal::sellerCode($root, $storeCode, $currency);
    }

    /**
     * Number series of the configured sellers that cannot be issued: "store/type" => message. A prefix shared by two
     * series belongs to the default store's seller when it is one of them (its invoices first): the default store's
     * '' / 'CN-' series keep working, the other series sharing the prefix are refused. Without the default seller
     * involved every series sharing the prefix is refused. A legal.seller naming no seller is refused as well.
     * Stores without a legal block are no sellers (see sellerCode()) and never conflict.
     * Reported by cli/setup.php doctor and cli/staging-preflight.php; issuing refuses the series with an incident.
     */
    public static function numberingConflicts(array $root): array
    {
        $stores = self::storeMap($root);
        $byPrefix = [];
        $conflicts = [];
        foreach ($stores as $storeId => $store) {
            $storeId = (string)$storeId;
            $legal = self::legalBlock($store);
            if ($legal === null) continue;
            $target = trim((string)($legal['seller'] ?? ''));
            if ($target !== '' && $target !== $storeId) {
                if (!SellerLegal::ownsSeries($stores, $target)) {
                    foreach (['invoice', 'credit_note'] as $type) {
                        $conflicts["{$storeId}/{$type}"] = "Store {$storeId}: legal.seller '{$target}' is not a store with its own legal block; name a seller store or remove legal.seller in stores.json";
                    }
                }
                continue;
            }
            foreach (['invoice', 'credit_note'] as $type) $byPrefix[self::numberPrefix($legal, $type)][] = "{$storeId}/{$type}";
        }
        $default = SellerLegal::defaultSeller($root);
        foreach ($byPrefix as $prefix => $series) {
            if (count($series) < 2) continue;
            $owner = null;
            foreach (['invoice', 'credit_note'] as $type) {
                if ($owner === null && $default !== null && in_array("{$default}/{$type}", $series, true)) $owner = "{$default}/{$type}";
            }
            foreach ($series as $one) {
                if ($one === $owner) continue;
                $conflicts[$one] = 'Number series ' . implode(', ', $series) . " share the prefix '{$prefix}'"
                    . ($owner !== null ? " (it belongs to {$owner})" : '')
                    . '; give each seller its own invoice_prefix / credit_note_prefix in stores.json, or let storefronts of one company share a series with legal.seller';
            }
        }
        return $conflicts;
    }

    /**
     * Prefix => [seller, type] of every number series that may be issued (numberingConflicts() excluded): the owner
     * of a prefix by configuration, also of a legacy shared counter with that prefix (invoice_number_counters migration).
     */
    public static function configuredSeries(?array $root = null): array
    {
        $root ??= self::storesConfig();
        $conflicts = self::numberingConflicts($root);
        $series = [];
        foreach (self::storeMap($root) as $storeId => $store) {
            $legal = self::legalBlock($store);
            if ($legal === null || self::sellerCode($root, $storeId) !== $storeId) continue;
            foreach (['invoice', 'credit_note'] as $type) {
                if (isset($conflicts["{$storeId}/{$type}"])) continue;
                $series[self::numberPrefix($legal, $type)] ??= [$storeId, $type];
            }
        }
        return $series;
    }

    /** @return array<string,array<mixed>> */
    private static function storeMap(array $root): array
    {
        return SellerLegal::storeMap($root);
    }

    private static function legalBlock(array $store): ?array
    {
        return SellerLegal::legalBlock($store);
    }

    /** Identity of the seller of $order (name, address, ids, e-mail, phone) for consumer notices; [] when none is configured. */
    public static function sellerIdentity(array $order): array
    {
        $root = self::storesConfig();
        $stores = self::storeMap($root);
        if ($stores === []) return [];
        $orderStore = (string)($order['store_id'] ?? '');
        $code = isset($stores[$orderStore]) ? $orderStore : self::detectStoreCode($order, $root);
        $seller = self::sellerCode($root, $code, strtolower((string)($order['currency'] ?? '')));
        return $seller === null ? [] : self::sellerSnapshot(SellerLegal::effective($root, $code, $seller));
    }

    /**
     * [seller code, store config carrying the seller's effective legal block] for documents of $storeCode in
     * $sellerCode's series of $type. A series numberingConflicts() refuses (or a store without any seller) is reported
     * as an operational incident and refused with the configuration error: the job fails loudly, nothing is numbered twice.
     */
    private static function sellerStore(array $root, string $storeCode, ?string $sellerCode, string $type, int $orderId): array
    {
        $stores = self::storeMap($root);
        if ($stores === []) return [$storeCode, []];
        $conflicts = self::numberingConflicts($root);
        $conflict = $sellerCode === null
            ? ($conflicts["{$storeCode}/{$type}"] ?? "Store {$storeCode} has no seller: add a legal block to a store in stores.json")
            : ($conflicts["{$sellerCode}/{$type}"] ?? null);
        if ($conflict !== null || $sellerCode === null) {
            IncidentMonitor::report('invoice.numbering_conflict', 'invoicing', 'error', ['order_id' => $orderId]);
            throw new \RuntimeException('Invoice numbering configuration conflict: ' . $conflict . ' (see php cli/setup.php doctor)');
        }
        $store = $stores[$storeCode] ?? $stores[$sellerCode] ?? [];
        $store['legal'] = SellerLegal::effective($root, $storeCode, $sellerCode);
        return [$sellerCode, $store];
    }

    /**
     * Seller of a credit note: the seller of its source invoice, never the order's current store. Invoices record
     * their seller (seller_code); for invoices issued before that, the seller whose configured invoice prefix the
     * invoice number carries, else the seller whose legal details the invoice's seller snapshot shows, else the
     * order's seller.
     */
    private static function creditSeller(array $source, array $order): array
    {
        $root = self::storesConfig();
        $stores = self::storeMap($root);
        $seller = null;
        $recorded = (string)($source['seller_code'] ?? '');
        if ($recorded !== '' && isset($stores[$recorded])) $seller = self::sellerCode($root, $recorded);
        $seller ??= self::sellerByInvoiceNumber($root, (string)($source['number'] ?? ''), (string)($source['issued_at'] ?? ''));
        $seller ??= self::sellerBySnapshot($root, json_decode((string)($source['seller_snapshot'] ?? ''), true) ?: []);
        if ($seller === null) return self::resolveStore($order, null, 'credit_note');
        return self::sellerStore($root, $seller, $seller, 'credit_note', (int)($order['id'] ?? 0));
    }

    private static function sellerByInvoiceNumber(array $root, string $number, string $issuedAt): ?string
    {
        $year = substr($issuedAt, 0, 4);
        if (!preg_match('/^\d{4}$/', $year) || !preg_match('/^(.*?)' . $year . '\d{4,}$/s', $number, $m)) return null;
        $series = self::configuredSeries($root)[$m[1]] ?? null;
        return $series !== null && $series[1] === 'invoice' ? $series[0] : null;
    }

    private static function sellerBySnapshot(array $root, array $snapshot): ?string
    {
        $ico = trim((string)($snapshot['ico'] ?? ''));
        $name = trim((string)($snapshot['name'] ?? ''));
        if ($ico === '' && $name === '') return null;
        $stores = self::storeMap($root);
        foreach ($stores as $code => $store) {
            if (!SellerLegal::ownsSeries($stores, $code)) continue;
            $legal = self::legalBlock($store) ?? [];
            if (trim((string)($legal['ico'] ?? '')) === $ico && trim((string)($legal['name'] ?? '')) === $name) return $code;
        }
        return null;
    }

    /**
     * Next gapless number of one seller's document series (store, type, year, prefix). Runs inside the caller's
     * issuing transaction, so a rolled-back issue gives its number back. A prefix that another seller or document
     * type already numbers in that year is refused: both would issue the same numbers.
     * Before the invoice_number_counters migration ran, numbers come from the legacy per-(year, prefix) table
     * invoice_counters; the migration carries its last numbers over, so no number is issued twice.
     */
    private static function allocateNumber(PDO $db, string $storeId, string $type, int $year, string $prefix): string
    {
        if (!Db::tableExists('invoice_number_counters', $db)) return self::allocateLegacyNumber($db, $year, $prefix);
        $key = [':s' => $storeId, ':t' => $type, ':y' => $year, ':p' => $prefix];
        $shared = $db->prepare("SELECT store_id, type FROM invoice_number_counters
            WHERE year = :y AND prefix = :p AND last_number > 0 AND NOT (store_id = :s AND type = :t) LIMIT 1");
        $shared->execute($key);
        if ($owner = $shared->fetch(PDO::FETCH_ASSOC)) {
            throw new \RuntimeException("Number prefix '{$prefix}' is already used in {$year} by {$owner['store_id']}/{$owner['type']}; "
                . "give store {$storeId} its own " . ($type === 'credit_note' ? 'credit_note_prefix' : 'invoice_prefix') . ' in stores.json');
        }

        // Row-locking increment first, then read back inside the same transaction (portable to SQLite and MySQL/MariaDB).
        // Only the series' first number inserts the counter row: an INSERT IGNORE on an existing row takes a shared
        // lock in MySQL, and two issuers holding it both waited for the other's increment (a deadlock per collision).
        $where = 'store_id = :s AND type = :t AND year = :y AND prefix = :p';
        $increment = $db->prepare("UPDATE invoice_number_counters SET last_number = last_number + 1 WHERE {$where}");
        $increment->execute($key);
        if ($increment->rowCount() === 0) {
            $db->prepare(Db::insertIgnore() . " INTO invoice_number_counters (store_id, type, year, prefix, last_number) VALUES (:s, :t, :y, :p, 0)")
               ->execute($key);
            $increment->execute($key);
        }
        $stmt = $db->prepare("SELECT last_number FROM invoice_number_counters WHERE {$where}");
        $stmt->execute($key);
        $number = sprintf('%s%d%04d', $prefix, $year, (int)$stmt->fetchColumn());
        while (self::pdfIssued($year, $number)) {
            $increment->execute($key);
            $stmt->execute($key);
            $number = sprintf('%s%d%04d', $prefix, $year, (int)$stmt->fetchColumn());
        }
        return $number;
    }

    /**
     * R50: the invoice storage outlives the database. A number whose PDF is already there (in any month of its year) was
     * issued, e.g. before an older backup was restored onto a lost, empty or new database whose counters are lower; it is
     * skipped, so no number is issued twice whatever the restored counters say.
     */
    private static function pdfIssued(int $year, string $number): bool
    {
        try {
            $yearDir = self::storageDir() . DIRECTORY_SEPARATOR . $year;
        } catch (\RuntimeException $e) {
            Logger::exception('invoice_number_storage_check', $e, ['number' => $number]);
            return false;
        }
        if (!is_dir($yearDir)) return false;
        $base = rawurlencode($number);
        $name = $base . '.pdf';
        foreach (scandir($yearDir) ?: [] as $month) {
            if ($month === '.' || $month === '..') continue;
            $monthDir = $yearDir . DIRECTORY_SEPARATOR . $month;
            // R54 (review round 19): also a link in its place (writePdf() sets it aside too) and a PDF of the number set
            // aside before (was: only a regular <number>.pdf counted, so the number was issued again and the file renamed).
            $file = $monthDir . DIRECTORY_SEPARATOR . $name;
            if (!is_file($file) && !is_link($file) && (glob(PathPattern::quote($monthDir . DIRECTORY_SEPARATOR . $base) . '.superseded-*.pdf') ?: []) === []) continue;
            Logger::warning('invoice_number_skipped', ['number' => $number, 'pdf' => "{$year}/{$month}/{$name}",
                'reason' => 'its PDF is already in invoice_storage_dir (restored older database?)']);
            return true;
        }
        return false;
    }

    /** The seller whose series numbered the document (credit notes of it follow it); skipped before its migration ran. */
    private static function recordSeller(PDO $db, int $invoiceId, string $sellerCode): void
    {
        if (!Db::hasColumn('invoices', 'seller_code', $db)) return;
        $db->prepare('UPDATE invoices SET seller_code = :seller WHERE id = :id')->execute([':seller' => $sellerCode, ':id' => $invoiceId]);
    }

    /** Migration window: the pre-upgrade sequence shared per (year, prefix), which the migration carries over. */
    private static function allocateLegacyNumber(PDO $db, int $year, string $prefix): string
    {
        $key = [':y' => $year, ':p' => $prefix];
        $increment = $db->prepare("UPDATE invoice_counters SET last_number = last_number + 1 WHERE year = :y AND prefix = :p");
        $increment->execute($key);
        if ($increment->rowCount() === 0) {
            $db->prepare(Db::insertIgnore() . " INTO invoice_counters (year, prefix, last_number) VALUES (:y, :p, 0)")->execute($key);
            $increment->execute($key);
        }
        $stmt = $db->prepare("SELECT MAX(last_number) FROM invoice_counters WHERE year = :y AND prefix = :p");
        $stmt->execute($key);
        $number = sprintf('%s%d%04d', $prefix, $year, (int)$stmt->fetchColumn());
        while (self::pdfIssued($year, $number)) {
            $increment->execute($key);
            $stmt->execute($key);
            $number = sprintf('%s%d%04d', $prefix, $year, (int)$stmt->fetchColumn());
        }
        return $number;
    }

    private static function sellerSnapshot(array $legal): array
    {
        $keys = ['name', 'street', 'city', 'zip', 'country', 'ico', 'dic', 'ic_dph',
                 'iban', 'bic', 'bank', 'email', 'phone', 'register_note', 'vat_registered'];
        $out = [];
        foreach ($keys as $k) $out[$k] = (string)($legal[$k] ?? '');
        return $out;
    }

    private static function customerSnapshot(array $order): array
    {
        // R31: issued to the billing address; an order without one is billed to its delivery address as before.
        $addr = OrderAddress::billing($order);
        $snapshot = [
            'name'    => (string)($addr['name'] ?? $order['customer_name'] ?? ''),
            'email'   => (string)($order['customer_email'] ?? ''),
            'phone'   => (string)($order['customer_phone'] ?? ''),
            'company' => (string)($addr['company']  ?? ''),
            'street'  => (string)($addr['street']   ?? $addr['address'] ?? ''),
            'city'    => (string)($addr['city']     ?? ''),
            'zip'     => (string)($addr['zip']      ?? ''),
            'country' => strtoupper((string)($addr['country'] ?? '')),
            'ico'     => (string)($addr['ico']      ?? ''),
            'dic'     => (string)($addr['dic']      ?? ''),
            'ic_dph'  => (string)($addr['ic_dph']   ?? ''),
        ];
        // R34 (low): an IČ DPH VIES could not check (CheckoutService::withoutInvalidVatId()) is printed as unverified.
        if ($snapshot['ic_dph'] !== '' && !empty($addr['ic_dph_unverified'])) $snapshot['ic_dph_unverified'] = true;
        // The goods went elsewhere: the document also names the delivery address (not for a digital-only order).
        // R33: for a pick-up order the pick-up point, not the home address the order also carries; none at the shop.
        $delivery = OrderAddress::deliveryPlace($order);
        if (OrderAddress::billingDiffers($order) && $delivery !== null) {
            $snapshot['delivery'] = ['name' => (string)$delivery['name'], 'street' => (string)$delivery['street'], 'city' => (string)($delivery['city'] ?? ''),
                'zip' => (string)($delivery['zip'] ?? ''), 'country' => strtoupper((string)($delivery['country'] ?? ''))];
        }
        return $snapshot;
    }

    private static function financialSnapshot(array $order): ?array
    {
        $json = trim((string)($order['financial_snapshot'] ?? ''));
        if ($json === '') return null;
        $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot)) throw new \RuntimeException('Order financial snapshot is invalid');
        $taxProvider = Adapters::tax((string)($snapshot['providers']['tax'] ?? Adapters::defaultProviderCode('tax')));
        $taxProvider::validateSnapshot($snapshot);
        if ((int)$snapshot['totals']['gross'] !== (int)($order['total'] ?? 0)
            || strtolower((string)$snapshot['currency']) !== strtolower((string)($order['currency'] ?? 'eur'))) {
            throw new \RuntimeException('Order financial snapshot does not match persisted order');
        }
        return $snapshot;
    }

    /**
     * VAT breakdown: derived from order_items per-line VAT data when available;
     * falls back to ratio heuristic for legacy orders without per-line snapshot.
     *
     * Returns ['rates' => {rate_str => {net,vat}}, 'vat_total' => int,
     *          'scenario' => string|null, 'note_key' => string|null].
     */
    private static function computeVatBreakdown(array $order, array $items, ?array $financialSnapshot = null): array
    {
        if ($financialSnapshot !== null) {
            $rates = [];
            // A line supplied in another country (OSS, reverse charge) keeps its country and scheme for the recap and the OSS report.
            foreach ($financialSnapshot['breakdown'] as $rate => $group) {
                $rates[(string)$rate] = ['net' => (int)$group['net'], 'vat' => (int)$group['vat']] + self::supplyOf($group);
            }
            return [
                'rates' => $rates,
                'vat_total' => (int)$financialSnapshot['totals']['vat'],
                'scenario' => (string)$financialSnapshot['scenario'],
                'note_key' => (string)$financialSnapshot['note_key'] ?: null,
            ];
        }

        $orderTotal = (int)($order['total'] ?? 0);
        $discount   = (int)($order['discount_amount'] ?? 0);
        $shipping   = (int)($order['shipping_cost'] ?? 0);
        $paymentFee = (int)($order['payment_fee'] ?? 0);
        $scenario   = (string)($order['vat_scenario'] ?? '');
        // Reverse-charge, export and non-VAT-payer invoices carry no VAT on any component.
        $vatApplies = !in_array($scenario, ['reverse_charge', 'export', 'non_vat_payer'], true);

        // Preferred: aggregate per-line VAT snapshot from order_items
        $hasLineVat = false;
        foreach ($items as $it) {
            if (isset($it['vat_amount']) && $it['vat_amount'] !== null) { $hasLineVat = true; break; }
        }

        if ($hasLineVat) {
            // Total product gross (pre-discount) for proportional discount spread.
            $productsGross = 0;
            foreach ($items as $it) $productsGross += (int)($it['total'] ?? 0);

            // 1. Products — spread the order-level coupon discount proportionally
            //    across lines (by gross share), then re-extract VAT per line at its
            //    own rate so the coupon reduces the VAT base, not just the gross.
            $rates = [];
            $distributed = 0;
            $n = count($items);
            $idx = 0;
            foreach ($items as $it) {
                $idx++;
                $lineGross = (int)($it['total'] ?? 0);
                $rate = (float)($it['vat_rate'] ?? 0);
                // Last line absorbs the rounding residual of the discount spread.
                if ($idx < $n) {
                    $share = $productsGross > 0 ? (int)round($discount * $lineGross / $productsGross) : 0;
                    $distributed += $share;
                } else {
                    $share = $discount - $distributed;
                }
                $grossAfter = max(0, $lineGross - $share);
                [$net, $vat] = self::extractVat($grossAfter, $vatApplies ? $rate : 0.0);
                self::addRate($rates, $vatApplies ? $rate : 0.0, $net, $vat);
            }

            // 2. Shipping — its own VAT-bearing component. Follows the standard
            //    (highest product) rate when VAT applies, else 0%. Merged into the
            //    matching rate group for the VAT recap.
            if ($shipping > 0) {
                $shipRate = $vatApplies ? self::maxRate($rates) : 0.0;
                [$sNet, $sVat] = self::extractVat($shipping, $shipRate);
                self::addRate($rates, $shipRate, $sNet, $sVat);
            }

            // 3. Payment fee — VAT-exempt financial service → its own 0% line.
            if ($paymentFee > 0) {
                self::addRate($rates, 0.0, $paymentFee, 0);
            }

            // 4. Reconcile to order.total: fold any rounding residual into the
            //    largest-net group so sum(net+vat) == gross exactly.
            $vatTotal = self::reconcileRates($rates, $orderTotal);

            return [
                'rates'     => $rates,
                'vat_total' => $vatTotal,
                'scenario'  => $scenario ?: null,
                'note_key'  => self::scenarioNoteKey($scenario),
            ];
        }

        // Legacy fallback (no per-line VAT) — single-rate ratio heuristic.
        $taxAmt = (int)($order['tax_amount'] ?? 0);
        $sub    = (int)($order['subtotal'] ?? 0) - $discount + $shipping;
        $netForVat = max(0, $sub - $taxAmt);
        $rate = $netForVat > 0 ? (int)round($taxAmt * 100 / $netForVat) : 0;
        if ($rate < 0 || $rate > 50) $rate = 0;
        $rates = [];
        if ($taxAmt > 0 || $netForVat > 0) {
            self::addRate($rates, (float)$rate, $netForVat, $taxAmt);
        }
        $vatTotal = self::reconcileRates($rates, $orderTotal);
        return ['rates' => $rates, 'vat_total' => $vatTotal, 'scenario' => $scenario ?: null, 'note_key' => self::scenarioNoteKey($scenario)];
    }

    /** Extract net + VAT from a gross-inclusive amount at the given rate. */
    private static function extractVat(int $gross, float $rate): array
    {
        if ($rate <= 0) return [$gross, 0];
        $net = (int)round($gross / (1 + $rate / 100));
        return [$net, $gross - $net];
    }

    /** Deterministic prefix allocation; all partial credits sum exactly to the source component. */
    private static function proportionalSegment(int $total, int $before, int $quantity, int $ordered): int
    {
        if ($total < 0 || $before < 0 || $quantity <= 0 || $ordered <= 0 || $before + $quantity > $ordered) {
            throw new InvalidArgumentException('Invalid proportional credit allocation');
        }
        return intdiv($total * ($before + $quantity), $ordered) - intdiv($total * $before, $ordered);
    }

    /** Canonical rate-group key: "23", "10", "0" (trailing zeros trimmed). */
    private static function rateKey(float $rate): string
    {
        $key = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
        return $key === '' ? '0' : $key;
    }

    /** Accumulate net/vat into the rate group keyed by $rate. */
    private static function addRate(array &$rates, float $rate, int $net, int $vat): void
    {
        $key = self::rateKey($rate);
        if (!isset($rates[$key])) $rates[$key] = ['net' => 0, 'vat' => 0];
        $rates[$key]['net'] += $net;
        $rates[$key]['vat'] += $vat;
    }

    /** Highest positive rate currently present in the breakdown (0 if none). */
    private static function maxRate(array $rates): float
    {
        $max = 0.0;
        foreach (array_keys($rates) as $k) $max = max($max, (float)$k);
        return $max;
    }

    /**
     * Force sum(net+vat) across all rate groups to equal $orderTotal by folding
     * the rounding residual into the largest-net group's net. Returns total VAT.
     */
    private static function reconcileRates(array &$rates, int $orderTotal): int
    {
        $vatTotal = 0;
        $groupGross = 0;
        $largestKey = null;
        $largestNet = PHP_INT_MIN;
        foreach ($rates as $key => $info) {
            $vatTotal   += (int)$info['vat'];
            $groupGross += (int)$info['net'] + (int)$info['vat'];
            if ((int)$info['net'] > $largestNet) { $largestNet = (int)$info['net']; $largestKey = $key; }
        }
        $residual = $orderTotal - $groupGross;
        if ($residual !== 0 && $largestKey !== null) {
            $rates[$largestKey]['net'] += $residual;
        } elseif ($residual !== 0) {
            self::addRate($rates, 0.0, $residual, 0);
        }
        return $vatTotal;
    }

    /** Map a VAT scenario to its on-invoice i18n note key. */
    private static function scenarioNoteKey(string $scenario): ?string
    {
        switch ($scenario) {
            case 'reverse_charge': return 'vat.reverse_charge_note';
            case 'export':         return 'vat.export_note';
            case 'non_vat_payer':  return 'vat.non_vat_payer_note';
            default:               return null;
        }
    }

    /**
     * [seller code, store config] of the order's legal seller: the seller of the explicit store code, else of the
     * order's own store, else of the first store selling in the order's currency (orders written before stores were
     * scoped). See sellerCode(): a store without a legal block invoices as another seller. Refuses (with an incident)
     * a series numberingConflicts() reports.
     */
    private static function resolveStore(array $order, ?string $storeCode, string $type = 'invoice'): array
    {
        $root = self::storesConfig();
        $stores = self::storeMap($root);
        $orderStore = (string)($order['store_id'] ?? '');
        $code = $storeCode ?? (isset($stores[$orderStore]) ? $orderStore : self::detectStoreCode($order, $root));
        if (!isset($stores[$code])) $code = (string)(array_key_first($stores) ?? $code);
        $seller = self::sellerCode($root, $code, strtolower((string)($order['currency'] ?? '')));
        return self::sellerStore($root, $code, $seller, $type, (int)($order['id'] ?? 0));
    }

    private static function detectStoreCode(array $order, array $stores): string
    {
        $orderCurrency = strtolower((string)($order['currency'] ?? ''));
        foreach (($stores['stores'] ?? []) as $code => $store) {
            if (strtolower((string)($store['currency'] ?? '')) === $orderCurrency) return $code;
        }
        return array_key_first($stores['stores'] ?? []) ?? 'sk';
    }

    /**
     * Payment method as the document prints it: the label the customer chose at checkout (the order's payment
     * snapshot, in the order's language), never the internal code ('stripe', 'manual', 'free') that
     * invoices.payment_method stores. See PaymentService::orderLabel().
     */
    public static function paymentText(array $invoice, string $locale): string
    {
        $stored = (string)($invoice['payment_method'] ?? '');
        $stmt = Db::get()->prepare('SELECT * FROM orders WHERE id = :id');
        $stmt->execute([':id' => (int)($invoice['order_id'] ?? 0)]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        $code = (string)($order['payment_method'] ?? '');
        // A stored value other than the order's code is already a label (written by hand or by a later version).
        if ($order === null || ($stored !== '' && $stored !== $code)) return $stored !== '' ? $stored : '—';
        $label = PaymentService::orderLabel($order, $locale);
        return $label !== '' ? $label : '—';
    }

    /** R65: the label key of a credit note's reason for the correction, from its kind (credit_snapshot). */
    private static function creditReasonLabel(array $invoice): string
    {
        $credit = json_decode((string)($invoice['credit_snapshot'] ?? ''), true) ?: [];
        return match ((string)($credit['kind'] ?? '')) {
            'cancellation' => 'reason_cancellation',
            'reversal' => 'reason_correction',
            'refund' => 'reason_refund',
            default => 'reason_return',
        };
    }

    /** R65: whether the order's money goes back over its payment gateway (a payment id), else by bank transfer. */
    private static function refundsToOriginal(array $invoice): bool
    {
        $stmt = Db::get()->prepare('SELECT payment_id FROM orders WHERE id = :id');
        $stmt->execute([':id' => (int)($invoice['order_id'] ?? 0)]);
        return trim((string)$stmt->fetchColumn()) !== '';
    }

    /** True when the order's payment has arrived (also after a later refund or dispute): its invoice is not a request to pay. */
    private static function orderSettled(int $orderId): bool
    {
        $stmt = Db::get()->prepare('SELECT payment_status FROM orders WHERE id = :id');
        $stmt->execute([':id' => $orderId]);
        return in_array((string)$stmt->fetchColumn(), ['paid', 'partially_refunded', 'refunded', 'disputed'], true);
    }

    /** True when the order's money is still to be collected by the carrier (cash on delivery). */
    private static function orderPaysOnDelivery(int $orderId): bool
    {
        $stmt = Db::get()->prepare('SELECT * FROM orders WHERE id = :id');
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $order !== false && OrderWorkflow::isUnpaidCashOnDelivery($order);
    }

    private static function resolveLocale(array $order, array $store): string
    {
        return (string)($order['locale'] ?? $store['default_locale'] ?? 'en');
    }

    private static function storesConfig(): array
    {
        if (self::$storesOverride !== null) return self::$storesOverride;
        return DataOverrides::readStores(self::baseDir()) ?? [];
    }

    private static function storageDir(): string
    {
        if (self::$storageDir !== null) return self::$storageDir;

        $cfg = require AppConfig::path(dirname(__DIR__));
        $dir = (string)($cfg['invoice_storage_dir'] ?? dirname(self::baseDir()) . '/bareboneseshop-private/invoices');
        if (!self::isAbsolutePath($dir)) {
            throw new \RuntimeException('invoice_storage_dir must be an absolute path outside the application root');
        }
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create invoice_storage_dir: {$dir}");
        }

        $realDir = realpath($dir);
        if ($realDir === false) {
            throw new \RuntimeException("Cannot resolve invoice_storage_dir: {$dir}");
        }
        $root = self::normalizePath($realDir);
        $appRoot = self::normalizePath(self::baseDir());
        if (self::pathIsWithin($root, $appRoot)) {
            throw new \RuntimeException('invoice_storage_dir must be outside the application root');
        }
        self::$storageDir = str_replace('/', DIRECTORY_SEPARATOR, $root);
        return self::$storageDir;
    }

    private static function resolvePdfPath(string $relativePath): string
    {
        $path = str_replace('\\', '/', trim($relativePath));
        if (str_starts_with($path, 'storage/invoices/')) {
            $path = substr($path, strlen('storage/invoices/'));
        }
        if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path)) {
            throw new \RuntimeException('Invalid invoice PDF path');
        }
        $parts = explode('/', $path);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_contains($part, ':')) {
                throw new \RuntimeException('Invalid invoice PDF path');
            }
        }
        if (strtolower((string)pathinfo(end($parts), PATHINFO_EXTENSION)) !== 'pdf') {
            throw new \RuntimeException('Invalid invoice PDF extension');
        }

        $root = self::storageDir();
        return $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }

    /**
     * $fresh: the PDF of a document just numbered. R50: a file already there is an issued document of the same number
     * (e.g. from before an older backup was restored); it is kept next to it as *.superseded-*.pdf, never overwritten.
     */
    private static function writePdf(string $path, string $contents, bool $fresh = true): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create invoice directory: {$dir}");
        }
        $root = realpath(self::storageDir());
        $realDir = realpath($dir);
        if ($root === false || $realDir === false || !self::pathIsWithin(self::normalizePath($realDir), self::normalizePath($root))) {
            throw new \RuntimeException('Invoice PDF path escapes invoice_storage_dir');
        }
        if ($fresh && (is_file($path) || is_link($path))) {
            $aside = substr($path, 0, -4) . '.superseded-' . gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(3)) . '.pdf';
            if (!@rename($path, $aside)) {
                throw new \RuntimeException("An issued PDF of this number exists and cannot be set aside: {$path}");
            }
            Logger::phpLog("[invoice] {$path} existed before its number was issued (restored older database?); kept as {$aside}");
        }

        $tmp = tempnam($dir, '.invoice-');
        if ($tmp === false) {
            throw new \RuntimeException("Cannot create temporary invoice file in {$dir}");
        }
        try {
            $written = file_put_contents($tmp, $contents, LOCK_EX);
            if ($written !== strlen($contents)) {
                throw new \RuntimeException("Cannot write complete invoice PDF: {$path}");
            }
            @chmod($tmp, 0640);
            if (@rename($tmp, $path)) {
                return;
            }

            if (DIRECTORY_SEPARATOR === '\\' && is_file($path)) {
                $old = $path . '.old-' . bin2hex(random_bytes(4));
                if (@rename($path, $old)) {
                    if (@rename($tmp, $path)) {
                        @unlink($old);
                        return;
                    }
                    if (!@rename($old, $path)) {
                        throw new \RuntimeException("Cannot restore previous invoice PDF; preserved copy: {$old}");
                    }
                }
            }
            throw new \RuntimeException("Cannot atomically replace invoice PDF: {$path}");
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function normalizePath(string $path): string
    {
        $normalized = rtrim(str_replace('\\', '/', $path), '/');
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($normalized) : $normalized;
    }

    private static function pathIsWithin(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root . '/');
    }

    private static function baseDir(): string
    {
        return realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    }

    /**
     * Render PDF binary. Routes through mPDF if available, else MinimalPdf.
     */
    /**
     * Document lines of an invoice. Every line carries its net and gross amount, and the lines add up exactly to the
     * invoice totals: products before discount, the discount per VAT rate, shipping, the payment fee and, for legacy
     * orders without a financial snapshot, a rounding line for whatever the stored totals differ by.
     * @return list<array{name?:string, label?:string, qty?:int, rate:float, net:int, gross:int}>
     */
    public static function invoiceRows(array $invoice, array $order, array $items, ?array $snapshot): array
    {
        $rows = [];
        if ($snapshot !== null) {
            $items = array_values($items);
            $discounts = [];
            $position = 0;
            foreach ($snapshot['components'] as $component) {
                $rate = (int)$component['rate_basis_points'] / 100;
                if ($component['type'] !== 'product') {
                    $rows[] = ['label' => $component['type'] === 'shipping' ? 'shipping' : 'payment_fee', 'rate' => $rate,
                        'net' => (int)$component['net'], 'gross' => (int)$component['gross']];
                    continue;
                }
                $grossBefore = (int)$component['gross_before_discount'];
                [$netBefore] = self::extractVat($grossBefore, $rate);
                $name = (string)($items[$position]['name'] ?? $component['sku']);
                $position++;
                $supply = self::supplyOf($component);
                $rows[] = ['name' => $name, 'qty' => (int)$component['quantity'], 'rate' => $rate, 'net' => $netBefore, 'gross' => $grossBefore] + $supply;
                if ($grossBefore !== (int)$component['gross']) {
                    $key = self::rateKey($rate) . ' ' . ($supply['country'] ?? '');
                    $discounts[$key] ??= ['rate' => $rate, 'net' => 0, 'gross' => 0] + $supply;
                    $discounts[$key]['net'] += $netBefore - (int)$component['net'];
                    $discounts[$key]['gross'] += $grossBefore - (int)$component['gross'];
                }
            }
            $discountRows = array_map(static fn(array $d): array => ['label' => 'discount', 'rate' => $d['rate'], 'net' => -$d['net'], 'gross' => -$d['gross']] + self::supplyOf($d), array_values($discounts));
            $productRows = array_values(array_filter($rows, static fn(array $row): bool => isset($row['name'])));
            $otherRows = array_values(array_filter($rows, static fn(array $row): bool => !isset($row['name'])));
            return array_merge($productRows, $discountRows, $otherRows);
        }

        $vatApplies = !in_array((string)($order['vat_scenario'] ?? ''), ['reverse_charge', 'export', 'non_vat_payer'], true);
        $maxRate = 0.0;
        foreach ($items as $item) {
            $rate = $vatApplies ? (float)($item['vat_rate'] ?? 0) : 0.0;
            $maxRate = max($maxRate, $rate);
            [$net] = self::extractVat((int)$item['total'], $rate);
            $rows[] = ['name' => (string)$item['name'], 'qty' => (int)$item['quantity'], 'rate' => $rate, 'net' => $net, 'gross' => (int)$item['total']];
        }
        foreach (['discount' => -(int)($order['discount_amount'] ?? 0), 'shipping' => (int)($order['shipping_cost'] ?? 0),
                  'payment_fee' => (int)($order['payment_fee'] ?? 0)] as $label => $gross) {
            if ($gross === 0) continue;
            $rate = $label === 'payment_fee' ? 0.0 : $maxRate;
            [$net] = self::extractVat(abs($gross), $rate);
            $rows[] = ['label' => $label, 'rate' => $rate, 'net' => $gross < 0 ? -$net : $net, 'gross' => $gross];
        }
        $netLeft = (int)$invoice['total_net'] - array_sum(array_column($rows, 'net'));
        $grossLeft = (int)$invoice['total_gross'] - array_sum(array_column($rows, 'gross'));
        if ($netLeft !== 0 || $grossLeft !== 0) $rows[] = ['label' => 'rounding', 'rate' => 0.0, 'net' => $netLeft, 'gross' => $grossLeft];
        return $rows;
    }

    /**
     * Lines of a credit note: the credited quantities with their own net and VAT, negative.
     * @return list<array{name:string, qty:int, rate:float, net:int, gross:int}>
     */
    private static function creditRows(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            $row = [
                'name' => (string)$line['name'], 'qty' => (int)$line['quantity'], 'rate' => (int)$line['rate_basis_points'] / 100,
                // R58: a reversing line (outsideLines(), negative gross) is printed positive: it gives that rate back.
                'net' => -(int)$line['net'], 'gross' => -(int)$line['gross'],
            ] + self::supplyOf($line);
            // R59 (review round 24, finding 5): the reversing lines of one rate are one row (spread over the goods lines).
            $merge = (int)$line['gross'] < 0 ? 'correction:' . $row['name'] : count($rows);
            if (isset($rows[$merge])) {
                $rows[$merge]['net'] += $row['net'];
                $rows[$merge]['gross'] += $row['gross'];
            } else {
                $rows[$merge] = $row;
            }
        }
        return array_values($rows);
    }

    /**
     * Country and scheme of a breakdown group or line supplied in another country (an e-book under OSS: ['country' =>
     * 'AT', 'supply' => 'oss']; reverse charged: 'reverse_charge'), or [] for one taxed as the invoice's scenario.
     * @return array{country?: string, supply?: string}
     */
    private static function supplyOf(array $info): array
    {
        $country = strtoupper(trim((string)($info['country'] ?? $info['rate_country'] ?? '')));
        return $country === '' ? [] : ['country' => $country, 'supply' => (string)($info['supply'] ?? 'oss')];
    }

    /**
     * Rate as the document prints it: "10%", and for a line supplied in another country "10% AT". R34: on an OSS invoice
     * ($ossCountry) a taxed line of the invoice's own scenario (goods, shipping) names the consumer country's rate too.
     */
    private static function rateLabel(float $rate, array $info, string $ossCountry = ''): string
    {
        $country = self::supplyOf($info)['country'] ?? ($rate > 0 ? $ossCountry : '');
        return self::rateKey($rate) . '%' . ($country === '' ? '' : ' ' . $country);
    }

    /** The country whose rates an OSS invoice charges (its snapshot's rate_country), or '' for any other scenario. */
    private static function ossCountry(array $invoice): string
    {
        if ((string)($invoice['vat_scenario'] ?? '') !== VatService::SCENARIO_OSS) return '';
        $snapshot = json_decode((string)($invoice['financial_snapshot'] ?? ''), true);
        return is_array($snapshot) ? strtoupper((string)($snapshot['rate_country'] ?? '')) : '';
    }

    private static function renderPdf(
        array $invoice, array $rows,
        array $sellerSnap, array $customerSnap, array $vatBreakdown
    ): string {
        $mpdfAuto = self::baseDir() . '/vendor/mpdf/vendor/autoload.php';
        if (file_exists($mpdfAuto) && class_exists('Mpdf\\Mpdf', false)) {
            // mPDF integration intentionally minimal — the heavy lifting belongs
            // in a dedicated renderer file shipped alongside vendor/mpdf.
            // For v1 we fall through to MinimalPdf even if mPDF is present.
        }
        $currency = (string)$invoice['currency'];
        $rates = $vatBreakdown['rates'] ?? [];
        if (!empty($rates)) {
            $gross = array_map(static fn(array $info): int => (int)$info['net'] + (int)$info['vat'], $rates);
            $net = self::displayAmounts(array_map(static fn(array $info): int => (int)$info['net'], $rates), $currency);
            $gross = self::displayAmounts($gross, $currency);
            foreach ($rates as $key => $info) $rates[$key] = ['net' => $net[$key], 'vat' => $gross[$key] - $net[$key]] + $info;
            $vatBreakdown['rates'] = $rates;
        }
        $lineNet = self::displayAmounts(array_map(static fn(array $row): int => (int)$row['net'], $rows), $currency);
        $lineGross = self::displayAmounts(array_map(static fn(array $row): int => (int)$row['gross'], $rows), $currency);
        foreach ($rows as $i => $row) $rows[$i] = ['net' => $lineNet[$i], 'gross' => $lineGross[$i]] + $row;
        return self::renderMinimalPdf($invoice, $rows, $sellerSnap, $customerSnap, $vatBreakdown);
    }

    /**
     * Amounts as the document shows them. A currency without minor units (CZK, HUF) prints every line in whole
     * units; rounding each line on its own left the lines 1 Kč/Ft off the total printed below them. The lines are
     * rounded cumulatively instead (each takes the change of the rounded running sum), so they always add up to
     * the rounded total. Amounts of a two-decimal currency are returned unchanged.
     * @param array<array-key, int> $amounts
     * @return array<array-key, int>
     */
    public static function displayAmounts(array $amounts, string $currency): array
    {
        if (Money::decimals($currency) === 2) return $amounts;
        $running = 0;
        $shown = 0;
        foreach ($amounts as $key => $amount) {
            $running += $amount;
            $rounded = Money::round($running, $currency);
            $amounts[$key] = $rounded - $shown;
            $shown = $rounded;
        }
        return $amounts;
    }

    /** Country whose national VAT act the exemption wording of a document language cites. */
    private const NOTICE_LAW_COUNTRY = ['sk' => 'SK', 'cs' => 'CZ', 'pl' => 'PL', 'hu' => 'HU', 'de' => 'DE', 'es' => 'ES', 'ro' => 'RO'];

    /**
     * Text of the document's VAT notice (exemption / reverse charge wording), or null. The exemption is granted by
     * the seller's country: the national act a language's wording cites is only quoted for a seller established
     * there ($sellerCountry), anyone else gets the same wording citing only the VAT Directive.
     */
    public static function vatNotice(array $invoice, string $locale, bool $servicesOnly, string $sellerCountry): ?string
    {
        $noteKey = str_replace('vat.', '', (string)($invoice['reverse_charge_note_key'] ?? ''));
        if ($noteKey === '') return null;
        // Electronically supplied services to an EU business are not an exempt supply of goods: the customer
        // accounts for the VAT (Art. 196 of the VAT Directive).
        if ($noteKey === 'reverse_charge_note' && $servicesOnly) $noteKey = 'reverse_charge_services_note';
        $labels = self::loadInvoiceLabels($locale);
        $lawCountry = self::NOTICE_LAW_COUNTRY[$locale] ?? null;
        if ($lawCountry !== null && strtoupper(trim($sellerCountry)) !== $lawCountry && isset($labels[$noteKey . '_eu'])) {
            return $labels[$noteKey . '_eu'];
        }
        return $labels[$noteKey] ?? null;
    }

    /**
     * R34 (low): every VAT notice of a document. A mixed invoice holds two schemes (exported goods next to an e-book
     * reverse charged for an EU business): the document's notice, plus the reverse charge one (Art. 196) for its
     * reverse-charged download group ("0 DE RC") when the document's notice is another. Was: only the first.
     * @return list<string>
     */
    public static function vatNotices(array $invoice, string $locale, array $vatBreakdown, string $sellerCountry): array
    {
        $servicesOnly = !empty($vatBreakdown['services_only']);
        $notices = [];
        $notice = self::vatNotice($invoice, $locale, $servicesOnly, $sellerCountry);
        if ($notice !== null) $notices[] = $notice;
        $rcGroup = array_filter((array)($vatBreakdown['rates'] ?? []), static fn($info): bool => is_array($info) && ($info['supply'] ?? '') === VatService::SCENARIO_REVERSE_CHARGE);
        $services = self::vatNotice(['reverse_charge_note_key' => 'vat.reverse_charge_services_note'], $locale, true, $sellerCountry);
        if ($rcGroup !== [] && $services !== null && !in_array($services, $notices, true)) $notices[] = $services;
        return $notices;
    }

    private static function renderMinimalPdf(
        array $invoice, array $rows,
        array $sellerSnap, array $customerSnap, array $vatBreakdown
    ): string {
        $locale = (string)$invoice['locale'];
        $L = self::loadInvoiceLabels($locale);
        $currency = (string)$invoice['currency'];
        $ossCountry = self::ossCountry($invoice);

        $pdf = new MinimalPdf();
        $pdf->addPage();

        $y = 18.0;
        // Title
        $creditNote = ($invoice['type'] ?? 'invoice') === 'credit_note';
        // R68 (review round 27, low L8): a reversal (reverseCredit()) is titled as one and moves no money. Was: "Dobropis č."
        // like the credit note it reverses, with "Spôsob vrátenia: bankovým prevodom" — three "credit notes" after a payout
        // was cancelled and sent again.
        $reversal = $creditNote && str_contains((string)($invoice['credit_snapshot'] ?? ''), '"kind":"reversal"');
        $documentTitle = $reversal ? $L['reversal_title'] : ($creditNote ? $L['credit_title'] : $L['title']);
        $pdf->text(20, $y, $documentTitle . ' ' . $invoice['number'], ['size' => 18, 'bold' => true]);

        // R19: the dates sit under the title row — a long credit-note title ("Factura rectificativa n.º …", ~130 mm at
        // 18 pt) ran into them, and the "corrects invoice" line ran into the due date.
        $date = static fn(mixed $ymd): string => I18n::date((string)$ymd, $locale);
        $pdf->text(120, $y + 9, $L['issued_at'] . ': ' . $date($invoice['issued_at']), ['size' => 9]);
        $pdf->text(120, $y + 14, $L['delivery_date'] . ': ' . $date($invoice['delivery_date']), ['size' => 9]);
        $pdf->text(120, $y + 19, $L['due_date'] . ': ' . $date($invoice['due_date']), ['size' => 9]);

        // A credit note names the invoice it corrects (left column, two short lines).
        $source = $creditNote && !empty($invoice['refers_to_invoice_id']) ? self::byId((int)$invoice['refers_to_invoice_id']) : null;
        if ($source !== null) {
            $pdf->text(20, $y + 9, $L['refers_to'] . ' ' . $source['number'], ['size' => 9]);
            // R20: the corrected invoice's date has its own label — two "Dátum vystavenia" read as two dates of one document.
            $pdf->text(20, $y + 14, $L['refers_to_issued_at'] . ': ' . $date($source['issued_at']), ['size' => 9]);
            // R65 (review round 25, low): and why (CZ § 45 ZDPH, SK § 71 ods. 2 písm. g: the reason for the correction).
            $pdf->text(20, $y + 19, $L['correction_reason'] . ': ' . $L[self::creditReasonLabel($invoice)], ['size' => 9]);
        }

        $y += 25;
        $pdf->line(20, $y, 190, $y);
        $y += 5;

        // Seller (left) / Customer (right)
        $pdf->text(20, $y, $L['seller'], ['size' => 10, 'bold' => true]);
        $pdf->text(110, $y, $L['customer'], ['size' => 10, 'bold' => true]);
        $y += 6;
        $sy = $y; $cy = $y;
        foreach (self::partyLines($sellerSnap, $L, $locale) as $line) { $pdf->text(20, $sy, $line, ['size' => 9]); $sy += 4.5; }
        foreach (self::partyLines($customerSnap, $L, $locale) as $line) { $pdf->text(110, $cy, $line, ['size' => 9]); $cy += 4.5; }
        // R31: billed to one address, delivered to another — the delivery address under the customer.
        if (is_array($customerSnap['delivery'] ?? null)) {
            $cy += 2;
            $pdf->text(110, $cy, $L['delivery_address'], ['size' => 9, 'bold' => true]);
            $cy += 4.5;
            foreach (self::partyLines($customerSnap['delivery'], $L, $locale) as $line) { $pdf->text(110, $cy, $line, ['size' => 9]); $cy += 4.5; }
        }
        $y = max($sy, $cy) + 4;

        $pdf->line(20, $y, 190, $y);
        $y += 6;

        // Items header (repeated on every continuation page)
        // R20: a label wider than its column wraps onto a second line — the English "Unit price excl. VAT" ran into "Qty".
        // R21: the item column gives up 12 mm so "Unit price excl. VAT" / "Einzelpreis netto" fit on one line (no needless wrap).
        $col = self::PDF_ITEM_COLUMNS;
        $itemsHeader = static function () use ($pdf, $L, $col, &$y): void {
            $lines = 1;
            foreach ($col as $key => [$x, $width]) {
                $cell = $pdf->wrap($L[$key], $width, 8, true);
                foreach ($cell as $i => $text) $pdf->text($x, $y + $i * 3.2, $text, ['size' => 8, 'bold' => true, 'align' => $key === 'col_item' ? 'left' : 'right', 'width' => $width]);
                $lines = max($lines, count($cell));
            }
            $y += 4 + ($lines - 1) * 3.2;
            $pdf->line(20, $y, 190, $y);
            $y += 4;
        };
        // Start a new A4 page when the next block would run into the footer area (y ≥ 280 mm);
        // long invoices used to keep writing below the page edge, losing items and totals.
        $ensureSpace = static function (float $needed, bool $withItemsHeader = false) use ($pdf, $itemsHeader, &$y): void {
            if ($y + $needed <= self::PDF_CONTENT_BOTTOM_MM) return;
            $pdf->addPage();
            $y = 20.0;
            if ($withItemsHeader) $itemsHeader();
        };
        $itemsHeader();

        // Each line shows its OWN VAT rate (mixed-rate invoices: a 23% line and a 10% line coexist) and its price
        // without VAT; the lines add up to the totals below.
        foreach ($rows as $row) {
            // A discount split per VAT rate is one "Zľava" row per rate: the rate is in the VAT column, never in the name,
            // where "Zľava 23 %" read as a 23 % discount.
            $name = isset($row['label']) ? $L[$row['label']] : (string)$row['name'];
            // R22: a long name wraps inside its column (it was cut at 32 characters, and capitals still ran into "Qty").
            $nameLines = $pdf->wrap($name, $col['col_item'][1], 8);
            $ensureSpace(5 + (count($nameLines) - 1) * 3.2, true);
            $cell = static fn(string $key, string $text) => $pdf->text($col[$key][0], $y, $text, ['size' => 8, 'align' => 'right', 'width' => $col[$key][1]]);
            foreach ($nameLines as $i => $line) $pdf->text($col['col_item'][0], $y + $i * 3.2, $line, ['size' => 8]);
            if (isset($row['qty']) && $row['qty'] !== 0) {
                $cell('col_qty', (string)$row['qty']);
                $cell('col_unit_net', I18n::price((int)round($row['net'] / $row['qty']), $currency));
            }
            $cell('col_vat', self::rateLabel((float)$row['rate'], $row, $ossCountry));
            $cell('col_net_total', I18n::price($row['net'], $currency));
            $cell('col_total', I18n::price($row['gross'], $currency));
            $y += 5 + (count($nameLines) - 1) * 3.2;
        }

        $pdf->line(20, $y, 190, $y);
        $y += 6;

        // Totals
        $ensureSpace(18);
        $pdf->text(120, $y, $L['total_net'] . ': ' . I18n::price((int)$invoice['total_net'], $currency),
            ['size' => 9, 'align' => 'right', 'width' => 70]);
        $y += 5;
        // Net and gross print rounded (whole units for CZK/HUF); the VAT shown is their difference so the three add up.
        $shownVat = Money::round((int)$invoice['total_gross'], $currency) - Money::round((int)$invoice['total_net'], $currency);
        $pdf->text(120, $y, $L['total_vat'] . ': ' . I18n::price($shownVat, $currency),
            ['size' => 9, 'align' => 'right', 'width' => 70]);
        $y += 5;
        // An invoice of an order already paid (card, gateway) states it was paid: no amount due, no IBAN to pay to.
        $settled = !$creditNote && self::orderSettled((int)($invoice['order_id'] ?? 0));
        $pdf->text(120, $y, ($creditNote ? $L['credit_total'] : ($settled ? $L['total_paid'] : $L['total_gross'])) . ': ' . I18n::price((int)$invoice['total_gross'], $currency),
            ['size' => 11, 'bold' => true, 'align' => 'right', 'width' => 70]);
        $y += 8;

        // VAT breakdown table
        if (!empty($vatBreakdown['rates'])) {
            $ensureSpace(10);
            $pdf->text(20, $y, $L['vat_recap'], ['size' => 9, 'bold' => true]);
            $y += 5;
            foreach ($vatBreakdown['rates'] as $r => $info) {
                $ensureSpace(5);
                $pdf->text(20, $y, self::rateLabel((float)$r, $info, $ossCountry), ['size' => 9]);
                $pdf->text(40, $y, $L['col_net'] . ' ' . I18n::price((int)$info['net'], $currency), ['size' => 9]);
                $pdf->text(100, $y, $L['col_vat'] . ' ' . I18n::price((int)$info['vat'], $currency), ['size' => 9]);
                $y += 5;
            }
            $y += 3;
        }

        // VAT scenario notice: the legal ground of the exemption / reverse charge, wrapped to the page width.
        $noteKey = (string)($invoice['reverse_charge_note_key'] ?? $vatBreakdown['note_key'] ?? '');
        foreach (self::vatNotices(['reverse_charge_note_key' => $noteKey] + $invoice, $locale, $vatBreakdown, (string)($sellerSnap['country'] ?? '')) as $notice) {
            foreach (explode("\n", wordwrap($notice, 95, "\n", true)) as $noticeLine) {
                $ensureSpace(5);
                $pdf->text(20, $y, $noticeLine, ['size' => 9, 'bold' => true]);
                $y += 5;
            }
        }

        // Payment info
        $ensureSpace($settled || $creditNote ? 15 : 40); // an invoice to pay may carry the 30 mm payment QR
        $qrBottom = null;
        // R65 (review round 25, low): a credit note names how the money goes back, not how the order was paid (was:
        // "Payment method: Cash on delivery" on the credit note of a cash-on-delivery order).
        if (!$reversal) {
            $pdf->text(20, $y, $creditNote ? $L['refund_method'] . ': ' . $L[self::refundsToOriginal($invoice) ? 'refund_original' : 'refund_transfer']
                : $L['payment_method'] . ': ' . self::paymentText($invoice, $locale), ['size' => 9]);
            $y += 5;
        }
        // A credit note is paid out by the seller: no seller IBAN to pay to. An invoice carries the variable
        // symbol of the order's payment instructions, so a transfer made from either matches the same order.
        if ($settled) {
            $pdf->text(20, $y, $L['paid_note'], ['size' => 9, 'bold' => true]);
            $y += 5;
        } elseif (!$creditNote && !empty($sellerSnap['iban']) && !self::orderPaysOnDelivery((int)($invoice['order_id'] ?? 0))) {
            // R14 T18: cash on delivery is paid to the carrier; the IBAN read as a second request to pay.
            // R28: with the BIC the installer and Admin → Stores collect for it (payments from abroad); was never printed.
            $bic = strtoupper(trim((string)($sellerSnap['bic'] ?? '')));
            $pdf->text(20, $y, $L['iban'] . ': ' . $sellerSnap['iban'] . ($bic !== '' ? '   BIC: ' . $bic : ''), ['size' => 9]);
            $y += 5;
            $qrBottom = self::drawPaymentQr($pdf, $invoice, $sellerSnap, $customerSnap, $y - 9);
        }
        $pdf->text(20, $y, $L['variable_symbol'] . ': ' . self::variableSymbol($invoice), ['size' => 9]);
        $y = max($y + 8, $qrBottom ?? 0.0);

        // Footer (register note)
        if (!empty($sellerSnap['register_note'])) {
            $pdf->text(20, 285, mb_substr((string)$sellerSnap['register_note'], 0, 110), ['size' => 7]);
        }

        return $pdf->render();
    }

    /**
     * Variable symbol printed on the document: an invoice repeats the order's bank-transfer symbol (the
     * customer pays by it); a credit note has its own from its own number series, never one of an invoice: the digits
     * of "CN-20260007" are those of invoice 20260007 (R17), so it is "9" + the last nine digits of its number. Invoice
     * numbers start with their year and invoice symbols are order IDs, so neither starts with 9 in practice.
     */
    /**
     * R23: the payment QR of an invoice still to pay by transfer (PaymentQr: SPAYD for CZK, PAY by square for EUR from
     * Slovakia, the SEPA EPC code for EUR from elsewhere), 30 mm at the right of the payment lines. Returns the y below
     * it, null when the invoice's currency has no QR standard.
     */
    private static function drawPaymentQr(MinimalPdf $pdf, array $invoice, array $sellerSnap, array $customerSnap, float $top): ?float
    {
        // R29: an IBAN with wrong check digits (an old snapshot, config.php edited by hand) printed a QR the bank refuses
        // or, worse, one paying a mistyped account; the invoice then has the text lines only.
        $iban = BankTransferInstructions::storeIban(['iban' => (string)($sellerSnap['iban'] ?? '')]);
        if ($iban === '') return null;
        $due = preg_replace('/\D/', '', substr((string)($invoice['due_date'] ?? ''), 0, 10)) ?? '';
        // R30: a malformed BIC went into the QR (the e-mail's QR left it out, BankTransferInstructions::forOrder()).
        $bic = strtoupper(trim((string)($sellerSnap['bic'] ?? '')));
        $qr = PaymentQr::for(['iban' => $iban, 'bic' => BankTransferInstructions::validBic($bic) ? $bic : '',
            'amount' => (int)$invoice['total_gross'], 'currency' => (string)$invoice['currency'],
            'variable_symbol' => self::variableSymbol($invoice), 'due_date' => $due, 'note' => (string)$invoice['number'],
            'beneficiary' => (string)($sellerSnap['name'] ?? '')], (string)($customerSnap['country'] ?? '') ?: (string)($sellerSnap['country'] ?? ''));
        if ($qr['payload'] === '') return null;
        $matrix = QrCode::matrix($qr['payload']);
        $module = 30.0 / count($matrix);
        foreach ($matrix as $row => $cells) {
            // One rectangle per run of dark modules: fewer operators, no hairline gaps between neighbours.
            $run = null;
            foreach ($cells + [count($cells) => false] as $col => $dark) {
                if ($dark && $run === null) $run = $col;
                if (!$dark && $run !== null) {
                    $pdf->rect(160 + $run * $module, $top + $row * $module, ($col - $run) * $module, $module, true);
                    $run = null;
                }
            }
        }
        return $top + 30.0 + 4.0;
    }

    public static function variableSymbol(array $invoice): string
    {
        if (($invoice['type'] ?? 'invoice') === 'credit_note') {
            return '9' . substr((string)preg_replace('/\D/', '', (string)$invoice['number']), -9);
        }
        return BankTransferInstructions::variableSymbol(['id' => (int)$invoice['order_id']]);
    }

    private static function partyLines(array $p, array $L, string $locale): array
    {
        $out = [];
        if (!empty($p['name']))    $out[] = $p['name'];
        if (!empty($p['company'])) $out[] = $p['company'];
        if (!empty($p['street']))  $out[] = $p['street'];
        if (!empty($p['city']) || !empty($p['zip'])) {
            $out[] = trim(OrderAddress::displayPostcode((string)($p['zip'] ?? ''), (string)($p['country'] ?? '')) . ' ' . ($p['city'] ?? ''));
        }
        // R34: the country by name in the document's language, as the address reads everywhere else (OrderAddress::lines).
        if (!empty($p['country'])) $out[] = ShippingService::countryNameIn((string)$p['country'], $locale);
        if (!empty($p['ico']))     $out[] = $L['ico'] . ': ' . $p['ico'];
        if (($dic = SellerLegal::distinctTaxNumber((string)($p['dic'] ?? ''), (string)($p['ic_dph'] ?? ''))) !== '') $out[] = $L['dic'] . ': ' . $dic;
        if (!empty($p['ic_dph']))  $out[] = $L['ic_dph'] . ': ' . $p['ic_dph'] . (!empty($p['ic_dph_unverified']) ? ' (' . $L['ic_dph_unverified'] . ')' : '');
        if (!empty($p['email']))   $out[] = $p['email'];
        if (!empty($p['phone']))   $out[] = $p['phone'];
        return $out;
    }

    /** Inline labels per locale — kept here so InvoiceService is self-contained. */
    private static function loadInvoiceLabels(string $locale): array
    {
        $all = [
            'sk' => [
                'title' => 'Faktúra č.', 'issued_at' => 'Dátum vystavenia',
                'delivery_date' => 'Dátum dodania', 'due_date' => 'Splatnosť',
                'seller' => 'Predávajúci', 'customer' => 'Odberateľ', 'delivery_address' => 'Adresa dodania',
                'col_item' => 'Položka', 'col_qty' => 'Množ.', 'col_unit_price' => 'J. cena',
                'col_vat' => 'DPH', 'col_total' => 'Spolu',
                'shipping' => 'Doprava',
                'total_net' => 'Spolu bez DPH', 'total_vat' => 'DPH spolu', 'total_gross' => 'Spolu k úhrade', 'total_paid' => 'Spolu (uhradené)', 'paid_note' => 'Uhradené – nič neplaťte.',
                'vat_recap' => 'Rekapitulácia DPH', 'col_net' => 'Základ', 'reverse_charge_note' => 'Dodanie tovaru do iného členského štátu oslobodené od dane podľa § 43 zákona o DPH (čl. 138 smernice 2006/112/ES)',
                'export_note' => 'Vývoz tovaru oslobodený od dane podľa § 47 zákona o DPH (čl. 146 smernice 2006/112/ES)', 'non_vat_payer_note' => 'Predávajúci nie je platiteľom DPH',
                'payment_method' => 'Spôsob úhrady', 'iban' => 'IBAN', 'variable_symbol' => 'Variabilný symbol',
                'ico' => 'IČO', 'dic' => 'DIČ', 'ic_dph' => 'IČ DPH', 'ic_dph_unverified' => 'neoverené v systéme VIES',
                'reverse_charge_note_eu' => 'Dodanie tovaru do iného členského štátu oslobodené od dane (čl. 138 smernice 2006/112/ES)', 'export_note_eu' => 'Vývoz tovaru oslobodený od dane (čl. 146 smernice 2006/112/ES)',
                'reverse_charge_services_note' => 'Prenesenie daňovej povinnosti — daň odvádza príjemca služby (čl. 196 smernice 2006/112/ES)',
                'credit_title' => 'Dobropis č.', 'reversal_title' => 'Storno dobropisu č.',
                'refers_to' => 'Opravný doklad k faktúre č.', 'refers_to_issued_at' => 'Dátum vystavenia faktúry', 'credit_total' => 'Spolu dobropis', 'refund' => 'Vrátenie platby', 'cancellation' => 'Storno faktúry', 'credit_reversal' => 'Storno dobropisu č.', 'credit_correction' => 'Oprava dobropisu č.', 'correction_reason' => 'Dôvod opravy', 'reason_return' => 'Vrátenie tovaru', 'reason_refund' => 'Zníženie ceny (vrátenie platby)', 'reason_cancellation' => 'Zrušenie objednávky', 'reason_correction' => 'Oprava chybného dobropisu', 'refund_method' => 'Spôsob vrátenia', 'refund_original' => 'na pôvodný platobný prostriedok', 'refund_transfer' => 'bankovým prevodom',
                'discount' => 'Zľava',
                'payment_fee' => 'Poplatok za platbu',
                'rounding' => 'Zaokrúhlenie',
                'col_unit_net' => 'J. cena bez DPH',
                'col_net_total' => 'Spolu bez DPH',
            ],
            'cs' => [
                'title' => 'Faktura č.', 'issued_at' => 'Datum vystavení',
                'delivery_date' => 'Datum dodání', 'due_date' => 'Splatnost',
                'seller' => 'Prodávající', 'customer' => 'Odběratel', 'delivery_address' => 'Adresa dodání',
                'col_item' => 'Položka', 'col_qty' => 'Množ.', 'col_unit_price' => 'J. cena',
                'col_vat' => 'DPH', 'col_total' => 'Celkem',
                'shipping' => 'Doprava',
                'total_net' => 'Celkem bez DPH', 'total_vat' => 'DPH celkem', 'total_gross' => 'Celkem k úhradě', 'total_paid' => 'Celkem (uhrazeno)', 'paid_note' => 'Uhrazeno – nic neplaťte.',
                'vat_recap' => 'Rekapitulace DPH', 'col_net' => 'Základ', 'reverse_charge_note' => 'Dodání zboží do jiného členského státu osvobozené od daně podle § 64 zákona o DPH (čl. 138 směrnice 2006/112/ES)',
                'export_note' => 'Vývoz zboží osvobozený od daně podle § 66 zákona o DPH (čl. 146 směrnice 2006/112/ES)', 'non_vat_payer_note' => 'Prodávající není plátcem DPH',
                'payment_method' => 'Způsob úhrady', 'iban' => 'IBAN', 'variable_symbol' => 'Variabilní symbol',
                'ico' => 'IČO', 'dic' => 'DIČ', 'ic_dph' => 'DIČ (pro DPH)', 'ic_dph_unverified' => 'neověřeno v systému VIES',
                'reverse_charge_note_eu' => 'Dodání zboží do jiného členského státu osvobozené od daně (čl. 138 směrnice 2006/112/ES)', 'export_note_eu' => 'Vývoz zboží osvobozený od daně (čl. 146 směrnice 2006/112/ES)',
                'reverse_charge_services_note' => 'Daň odvede zákazník — přenesení daňové povinnosti (čl. 196 směrnice 2006/112/ES)',
                'credit_title' => 'Dobropis č.', 'reversal_title' => 'Storno dobropisu č.',
                'refers_to' => 'Opravný daňový doklad k faktuře č.', 'refers_to_issued_at' => 'Datum vystavení faktury', 'credit_total' => 'Celkem dobropis', 'refund' => 'Vrácení platby', 'cancellation' => 'Storno faktury', 'credit_reversal' => 'Storno dobropisu č.', 'credit_correction' => 'Oprava dobropisu č.', 'correction_reason' => 'Důvod opravy', 'reason_return' => 'Vrácení zboží', 'reason_refund' => 'Snížení ceny (vrácení platby)', 'reason_cancellation' => 'Zrušení objednávky', 'reason_correction' => 'Oprava chybného dobropisu', 'refund_method' => 'Způsob vrácení', 'refund_original' => 'na původní platební prostředek', 'refund_transfer' => 'bankovním převodem',
                'discount' => 'Sleva',
                'payment_fee' => 'Poplatek za platbu',
                'rounding' => 'Zaokrouhlení',
                'col_unit_net' => 'J. cena bez DPH',
                'col_net_total' => 'Celkem bez DPH',
            ],
            'pl' => [
                'title' => 'Faktura nr', 'issued_at' => 'Data wystawienia',
                'delivery_date' => 'Data dostawy', 'due_date' => 'Termin płatności',
                'seller' => 'Sprzedawca', 'customer' => 'Nabywca', 'delivery_address' => 'Adres dostawy',
                'col_item' => 'Pozycja', 'col_qty' => 'Ilość', 'col_unit_price' => 'Cena j.',
                'col_vat' => 'VAT', 'col_total' => 'Razem',
                'shipping' => 'Wysyłka',
                'total_net' => 'Razem netto', 'total_vat' => 'VAT razem', 'total_gross' => 'Do zapłaty', 'total_paid' => 'Razem (zapłacono)', 'paid_note' => 'Zapłacono – nie trzeba nic płacić.',
                'vat_recap' => 'Rekapitulacja VAT', 'col_net' => 'Netto', 'reverse_charge_note' => 'Wewnątrzwspólnotowa dostawa towarów, stawka 0% (art. 42 ustawy o VAT, art. 138 dyrektywy 2006/112/WE)',
                'export_note' => 'Eksport towarów, stawka 0% (art. 41 ust. 4 ustawy o VAT, art. 146 dyrektywy 2006/112/WE)', 'non_vat_payer_note' => 'Sprzedawca nie jest czynnym podatnikiem VAT',
                'payment_method' => 'Forma płatności', 'iban' => 'IBAN', 'variable_symbol' => 'Nr referencyjny',
                'ico' => 'NIP/REGON', 'dic' => 'NIP', 'ic_dph' => 'NIP UE', 'ic_dph_unverified' => 'niezweryfikowany w systemie VIES',
                'reverse_charge_note_eu' => 'Wewnątrzwspólnotowa dostawa towarów zwolniona z podatku (art. 138 dyrektywy 2006/112/WE)', 'export_note_eu' => 'Eksport towarów zwolniony z podatku (art. 146 dyrektywy 2006/112/WE)',
                'reverse_charge_services_note' => 'Odwrotne obciążenie — podatek rozlicza nabywca (art. 196 dyrektywy 2006/112/WE)',
                'credit_title' => 'Faktura korygująca nr', 'reversal_title' => 'Anulowanie korekty nr',
                'refers_to' => 'Korekta faktury nr', 'refers_to_issued_at' => 'Data wystawienia faktury', 'credit_total' => 'Razem korekta', 'refund' => 'Zwrot płatności', 'cancellation' => 'Anulowanie faktury', 'credit_reversal' => 'Anulowanie korekty nr', 'credit_correction' => 'Korekta do korekty nr', 'correction_reason' => 'Przyczyna korekty', 'reason_return' => 'Zwrot towaru', 'reason_refund' => 'Obniżenie ceny (zwrot płatności)', 'reason_cancellation' => 'Anulowanie zamówienia', 'reason_correction' => 'Korekta błędnej korekty', 'refund_method' => 'Sposób zwrotu', 'refund_original' => 'na pierwotny środek płatności', 'refund_transfer' => 'przelewem bankowym',
                'discount' => 'Rabat',
                'payment_fee' => 'Opłata za płatność',
                'rounding' => 'Zaokrąglenie',
                'col_unit_net' => 'Cena j. netto',
                'col_net_total' => 'Wartość netto',
            ],
            'hu' => [
                'title' => 'Számla sz.', 'issued_at' => 'Kiállítás dátuma',
                'delivery_date' => 'Teljesítés dátuma', 'due_date' => 'Fizetési határidő',
                'seller' => 'Eladó', 'customer' => 'Vevő', 'delivery_address' => 'Szállítási cím',
                'col_item' => 'Tétel', 'col_qty' => 'Menny.', 'col_unit_price' => 'Egys. ár',
                'col_vat' => 'ÁFA', 'col_total' => 'Összesen',
                'shipping' => 'Szállítás',
                'total_net' => 'Nettó összesen', 'total_vat' => 'ÁFA összesen', 'total_gross' => 'Fizetendő összesen', 'total_paid' => 'Összesen (kifizetve)', 'paid_note' => 'Kifizetve – nincs teendő.',
                'vat_recap' => 'ÁFA összesítés', 'col_net' => 'Nettó', 'reverse_charge_note' => 'Adómentes Közösségen belüli termékértékesítés (Áfa tv. 89. §, 2006/112/EK irányelv 138. cikk)',
                'export_note' => 'Adómentes termékexport (Áfa tv. 98. §, 2006/112/EK irányelv 146. cikk)', 'non_vat_payer_note' => 'Az eladó nem ÁFA-alany',
                'payment_method' => 'Fizetési mód', 'iban' => 'IBAN', 'variable_symbol' => 'Hivatkozási szám',
                'ico' => 'Cégjegyzékszám', 'dic' => 'Adószám', 'ic_dph' => 'Közösségi adószám', 'ic_dph_unverified' => 'a VIES rendszerben nem ellenőrzött',
                'reverse_charge_note_eu' => 'Adómentes Közösségen belüli termékértékesítés (2006/112/EK irányelv 138. cikk)', 'export_note_eu' => 'Adómentes termékexport (2006/112/EK irányelv 146. cikk)',
                'reverse_charge_services_note' => 'Fordított adózás — az adót a vevő fizeti (2006/112/EK irányelv 196. cikk)',
                'credit_title' => 'Helyesbítő számla sz.', 'reversal_title' => 'Helyesbítés sztornó sz.',
                'refers_to' => 'Az alábbi számla helyesbítése:', 'refers_to_issued_at' => 'A számla kiállítása', 'credit_total' => 'Helyesbítés összesen', 'refund' => 'Visszatérítés', 'cancellation' => 'Számla sztornó', 'credit_reversal' => 'Helyesbítő számla sztornója, sz.', 'credit_correction' => 'Helyesbítő számla javítása, sz.', 'correction_reason' => 'A helyesbítés oka', 'reason_return' => 'Termék visszaküldése', 'reason_refund' => 'Árcsökkentés (visszatérítés)', 'reason_cancellation' => 'Rendelés lemondása', 'reason_correction' => 'Hibás helyesbítő számla javítása', 'refund_method' => 'Visszatérítés módja', 'refund_original' => 'az eredeti fizetési eszközre', 'refund_transfer' => 'banki átutalással',
                'discount' => 'Kedvezmény',
                'payment_fee' => 'Fizetési díj',
                'rounding' => 'Kerekítés',
                'col_unit_net' => 'Nettó egységár',
                'col_net_total' => 'Nettó érték',
            ],
            'de' => [
                'title' => 'Rechnung Nr.', 'issued_at' => 'Rechnungsdatum',
                'delivery_date' => 'Leistungsdatum', 'due_date' => 'Fällig am',
                'seller' => 'Verkäufer', 'customer' => 'Kunde', 'delivery_address' => 'Lieferadresse',
                'col_item' => 'Position', 'col_qty' => 'Menge', 'col_unit_price' => 'Einzelpreis',
                'col_vat' => 'MwSt.', 'col_total' => 'Gesamt',
                'shipping' => 'Versand',
                'total_net' => 'Netto gesamt', 'total_vat' => 'MwSt. gesamt', 'total_gross' => 'Gesamtbetrag', 'total_paid' => 'Gesamtbetrag (bezahlt)', 'paid_note' => 'Bezahlt – bitte nicht überweisen.',
                'vat_recap' => 'MwSt.-Aufschlüsselung', 'col_net' => 'Netto', 'reverse_charge_note' => 'Steuerfreie innergemeinschaftliche Lieferung (§ 4 Nr. 1b i.V.m. § 6a UStG, Art. 138 MwStSystRL)',
                'export_note' => 'Steuerfreie Ausfuhrlieferung (§ 4 Nr. 1a i.V.m. § 6 UStG, Art. 146 MwStSystRL)', 'non_vat_payer_note' => 'Der Verkäufer ist nicht umsatzsteuerpflichtig',
                'payment_method' => 'Zahlungsart', 'iban' => 'IBAN', 'variable_symbol' => 'Zahlungsreferenz',
                'ico' => 'HR-Nr.', 'dic' => 'Steuernr.', 'ic_dph' => 'USt-IdNr.', 'ic_dph_unverified' => 'im VIES-System nicht bestätigt',
                'reverse_charge_note_eu' => 'Steuerfreie innergemeinschaftliche Lieferung (Art. 138 MwStSystRL)', 'export_note_eu' => 'Steuerfreie Ausfuhrlieferung (Art. 146 MwStSystRL)',
                'reverse_charge_services_note' => 'Steuerschuldnerschaft des Leistungsempfängers — Reverse Charge (Art. 196 MwStSystRL)',
                'credit_title' => 'Rechnungskorrektur Nr.', 'reversal_title' => 'Storno-Rechnungskorrektur Nr.',
                'refers_to' => 'Korrektur zur Rechnung Nr.', 'refers_to_issued_at' => 'Datum der Rechnung', 'credit_total' => 'Korrekturbetrag', 'refund' => 'Rückerstattung', 'cancellation' => 'Rechnungsstorno', 'credit_reversal' => 'Storno der Rechnungskorrektur Nr.', 'credit_correction' => 'Berichtigung der Rechnungskorrektur Nr.', 'correction_reason' => 'Grund der Korrektur', 'reason_return' => 'Warenrücksendung', 'reason_refund' => 'Preisminderung (Rückerstattung)', 'reason_cancellation' => 'Stornierung der Bestellung', 'reason_correction' => 'Berichtigung einer fehlerhaften Rechnungskorrektur', 'refund_method' => 'Art der Rückerstattung', 'refund_original' => 'auf das ursprüngliche Zahlungsmittel', 'refund_transfer' => 'per Banküberweisung',
                'discount' => 'Rabatt',
                'payment_fee' => 'Zahlungsgebühr',
                'rounding' => 'Rundung',
                'col_unit_net' => 'Einzelpreis netto',
                'col_net_total' => 'Netto',
            ],
            'es' => [
                'title' => 'Factura n.º', 'issued_at' => 'Fecha de emisión',
                'delivery_date' => 'Fecha de entrega', 'due_date' => 'Vencimiento',
                'seller' => 'Vendedor', 'customer' => 'Cliente', 'delivery_address' => 'Dirección de entrega',
                'col_item' => 'Artículo', 'col_qty' => 'Cant.', 'col_unit_price' => 'Precio unit.',
                'col_vat' => 'IVA', 'col_total' => 'Total',
                'shipping' => 'Envío',
                'total_net' => 'Total sin IVA', 'total_vat' => 'IVA total', 'total_gross' => 'Total a pagar', 'total_paid' => 'Total (pagado)', 'paid_note' => 'Pagado – no hay nada que pagar.',
                'vat_recap' => 'Desglose del IVA', 'col_net' => 'Base', 'reverse_charge_note' => 'Entrega intracomunitaria de bienes exenta (art. 25 Ley 37/1992 del IVA, art. 138 Directiva 2006/112/CE)',
                'export_note' => 'Exportación de bienes exenta (art. 21 Ley 37/1992 del IVA, art. 146 Directiva 2006/112/CE)', 'non_vat_payer_note' => 'El vendedor no está registrado a efectos del IVA',
                'payment_method' => 'Forma de pago', 'iban' => 'IBAN', 'variable_symbol' => 'Referencia',
                'ico' => 'N.º de registro', 'dic' => 'NIF', 'ic_dph' => 'NIF-IVA', 'ic_dph_unverified' => 'no verificado en el sistema VIES',
                'reverse_charge_note_eu' => 'Entrega intracomunitaria de bienes exenta (art. 138 Directiva 2006/112/CE)', 'export_note_eu' => 'Exportación de bienes exenta (art. 146 Directiva 2006/112/CE)',
                'reverse_charge_services_note' => 'Inversión del sujeto pasivo (art. 196 Directiva 2006/112/CE)',
                'credit_title' => 'Factura rectificativa n.º', 'reversal_title' => 'Anulación de rectificativa n.º', 'refers_to' => 'Rectifica la factura n.º', 'refers_to_issued_at' => 'Fecha de la factura', 'credit_total' => 'Total rectificado', 'refund' => 'Reembolso', 'cancellation' => 'Anulación de factura', 'credit_reversal' => 'Anulación de la factura rectificativa n.º', 'credit_correction' => 'Corrección de la factura rectificativa n.º', 'correction_reason' => 'Motivo de la rectificación', 'reason_return' => 'Devolución de mercancía', 'reason_refund' => 'Reducción del precio (reembolso)', 'reason_cancellation' => 'Cancelación del pedido', 'reason_correction' => 'Corrección de una factura rectificativa errónea', 'refund_method' => 'Forma de reembolso', 'refund_original' => 'al medio de pago original', 'refund_transfer' => 'por transferencia bancaria', 'discount' => 'Descuento',
                'payment_fee' => 'Comisión de pago', 'rounding' => 'Redondeo', 'col_unit_net' => 'Precio unit. sin IVA', 'col_net_total' => 'Sin IVA',
            ],
            'ro' => [
                'title' => 'Factura nr.', 'issued_at' => 'Data emiterii',
                'delivery_date' => 'Data livrării', 'due_date' => 'Scadența',
                'seller' => 'Vânzător', 'customer' => 'Cumpărător', 'delivery_address' => 'Adresa de livrare',
                'col_item' => 'Articol', 'col_qty' => 'Cant.', 'col_unit_price' => 'Preț unitar',
                'col_vat' => 'TVA', 'col_total' => 'Total',
                'shipping' => 'Livrare',
                'total_net' => 'Total fără TVA', 'total_vat' => 'Total TVA', 'total_gross' => 'Total de plată', 'total_paid' => 'Total (plătit)', 'paid_note' => 'Plătit – nu mai aveți nimic de plătit.',
                'vat_recap' => 'Recapitularea TVA', 'col_net' => 'Baza', 'reverse_charge_note' => 'Livrare intracomunitară de bunuri scutită de TVA (art. 294 din Legea nr. 227/2015 privind Codul fiscal, art. 138 din Directiva 2006/112/CE)',
                'export_note' => 'Export de bunuri scutit de TVA (art. 294 din Legea nr. 227/2015 privind Codul fiscal, art. 146 din Directiva 2006/112/CE)', 'non_vat_payer_note' => 'Vânzătorul nu este înregistrat în scopuri de TVA',
                'payment_method' => 'Metoda de plată', 'iban' => 'IBAN', 'variable_symbol' => 'Referința plății',
                'ico' => 'Nr. de înregistrare', 'dic' => 'CUI', 'ic_dph' => 'Cod de TVA', 'ic_dph_unverified' => 'neverificat în sistemul VIES',
                'reverse_charge_note_eu' => 'Livrare intracomunitară de bunuri scutită de TVA (art. 138 din Directiva 2006/112/CE)', 'export_note_eu' => 'Export de bunuri scutit de TVA (art. 146 din Directiva 2006/112/CE)',
                'reverse_charge_services_note' => 'Taxare inversă — TVA se plătește de către beneficiar (art. 196 din Directiva 2006/112/CE)',
                'credit_title' => 'Factură de stornare nr.', 'reversal_title' => 'Anularea facturii de stornare nr.',
                'refers_to' => 'Corectează factura nr.', 'refers_to_issued_at' => 'Data facturii', 'credit_total' => 'Total stornat', 'refund' => 'Rambursare', 'cancellation' => 'Anularea facturii', 'credit_reversal' => 'Anularea facturii de stornare nr.', 'credit_correction' => 'Corectarea facturii de stornare nr.', 'correction_reason' => 'Motivul corectării', 'reason_return' => 'Returnarea bunurilor', 'reason_refund' => 'Reducerea prețului (rambursare)', 'reason_cancellation' => 'Anularea comenzii', 'reason_correction' => 'Corectarea unei facturi de stornare eronate', 'refund_method' => 'Metoda de rambursare', 'refund_original' => 'pe instrumentul de plată inițial', 'refund_transfer' => 'prin transfer bancar',
                'discount' => 'Reducere',
                'payment_fee' => 'Taxă de plată',
                'rounding' => 'Rotunjire',
                'col_unit_net' => 'Preț unitar fără TVA',
                'col_net_total' => 'Fără TVA',
            ],
            'en' => [
                'title' => 'Invoice No.', 'issued_at' => 'Issue date',
                'delivery_date' => 'Delivery date', 'due_date' => 'Due date',
                'seller' => 'Seller', 'customer' => 'Customer', 'delivery_address' => 'Delivery address',
                'col_item' => 'Item', 'col_qty' => 'Qty', 'col_unit_price' => 'Unit price',
                'col_vat' => 'VAT', 'col_total' => 'Total',
                'shipping' => 'Shipping',
                'total_net' => 'Total net', 'total_vat' => 'Total VAT', 'total_gross' => 'Total due', 'total_paid' => 'Total (paid)', 'paid_note' => 'Paid – nothing to pay.',
                'vat_recap' => 'VAT breakdown', 'col_net' => 'Net', 'reverse_charge_note' => 'Exempt intra-Community supply of goods (Article 138 of Directive 2006/112/EC)',
                'export_note' => 'Exempt export of goods (Article 146 of Directive 2006/112/EC)', 'non_vat_payer_note' => 'The seller is not registered for VAT',
                'payment_method' => 'Payment method', 'iban' => 'IBAN', 'variable_symbol' => 'Reference',
                'ico' => 'Company ID', 'dic' => 'Tax ID', 'ic_dph' => 'VAT ID', 'ic_dph_unverified' => 'not verified in VIES',
                'reverse_charge_services_note' => 'Reverse charge — VAT to be accounted for by the recipient (Article 196 of Directive 2006/112/EC)',
                'credit_title' => 'Credit note No.', 'reversal_title' => 'Credit note reversal No.',
                'refers_to' => 'Corrects invoice No.', 'refers_to_issued_at' => 'Invoice date', 'credit_total' => 'Total credited', 'refund' => 'Refund', 'cancellation' => 'Invoice cancellation', 'credit_reversal' => 'Reversal of credit note No.', 'credit_correction' => 'Correction of credit note No.', 'correction_reason' => 'Reason for correction', 'reason_return' => 'Return of goods', 'reason_refund' => 'Price reduction (refund)', 'reason_cancellation' => 'Order cancelled', 'reason_correction' => 'Correction of an incorrect credit note', 'refund_method' => 'Refund method', 'refund_original' => 'to the original payment method', 'refund_transfer' => 'by bank transfer',
                'discount' => 'Discount',
                'payment_fee' => 'Payment fee',
                'rounding' => 'Rounding',
                'col_unit_net' => 'Unit price excl. VAT',
                'col_net_total' => 'Excl. VAT',
            ],
        ];
        return $all[$locale] ?? $all['en'];
    }
}

<?php
declare(strict_types=1);

/**
 * Invoices issued in the merchant's own accounting system (operator request 2026-12-18). A store with "invoicing":
 * "external" in stores.json issues no invoice of its own (no invoice_issue job, no admin "Issue invoice"): the admin
 * uploads the PDF the accounting system issued to the order and mails it to the customer as an attachment.
 * The files live in invoice_storage_dir under uploaded/<year>/<month>/ (outside the webroot); the admin serves them.
 */
final class UploadedInvoices
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_NUMBER = 64;
    public const TEMPLATE = 'invoice_uploaded';

    /** Whether the store invoices in its own accounting system (default: the shop issues its invoices). */
    public static function external(?array $storeConfig = null): bool
    {
        $storeConfig ??= StoreContext::hasCurrent() ? StoreContext::current()->config() : [];
        return ($storeConfig['invoicing'] ?? 'auto') === 'external';
    }

    /** @return list<array> the order's uploaded invoices, newest first */
    public static function forOrder(int $orderId): array
    {
        if (!Db::tableExists('order_uploaded_invoices')) return [];
        $stmt = Db::get()->prepare('SELECT * FROM order_uploaded_invoices WHERE store_id = :store AND order_id = :order ORDER BY id DESC');
        $stmt->execute([':store' => StoreContext::current()->id(), ':order' => $orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function byId(int $id): ?array
    {
        if (!Db::tableExists('order_uploaded_invoices')) return null;
        $stmt = Db::get()->prepare('SELECT * FROM order_uploaded_invoices WHERE id = :id AND store_id = :store');
        $stmt->execute([':id' => $id, ':store' => StoreContext::current()->id()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The invoice number as entered, or null when it is empty, too long or has control characters. */
    public static function cleanNumber(string $number): ?string
    {
        $number = trim(preg_replace('/\s+/u', ' ', $number) ?? '');
        if ($number === '' || mb_strlen($number) > self::MAX_NUMBER || preg_match('/[\x00-\x1F\x7F]/', $number)) return null;
        return $number;
    }

    /**
     * Stores the PDF at $tmpPath (already checked to be the request's upload) as the order's invoice $number.
     * @return array{ok: bool, error?: string, row?: array} error: an admin.order.uploaded.err.* key suffix
     */
    public static function add(int $orderId, string $number, string $tmpPath, string $originalName, string $by): array
    {
        $number = self::cleanNumber($number);
        if ($number === null) return ['ok' => false, 'error' => 'number'];
        if (!Db::tableExists('order_uploaded_invoices')) return ['ok' => false, 'error' => 'schema'];
        $size = is_file($tmpPath) ? (int)filesize($tmpPath) : 0;
        if ($size <= 0) return ['ok' => false, 'error' => 'file'];
        if ($size > self::MAX_BYTES) return ['ok' => false, 'error' => 'size'];
        $head = (string)file_get_contents($tmpPath, false, null, 0, 1024);
        if (!str_contains($head, '%PDF-')) return ['ok' => false, 'error' => 'type'];
        $relative = 'uploaded/' . gmdate('Y/m') . '/' . $orderId . '-' . bin2hex(random_bytes(8)) . '.pdf';
        $abs = InvoiceService::storagePath($relative);
        $dir = dirname($abs);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'store'];
        if (!@copy($tmpPath, $abs)) return ['ok' => false, 'error' => 'store'];
        @chmod($abs, 0640);
        $name = mb_substr(basename(str_replace('\\', '/', $originalName)), 0, 200);
        $db = Db::get();
        $db->prepare('INSERT INTO order_uploaded_invoices (store_id, order_id, number, file_path, original_name, size_bytes, uploaded_by, created_at)
            VALUES (:store, :order, :number, :path, :name, :size, :by, :at)')->execute([
            ':store' => StoreContext::current()->id(), ':order' => $orderId, ':number' => $number, ':path' => $relative,
            ':name' => $name, ':size' => $size, ':by' => $by, ':at' => gmdate('Y-m-d H:i:s'),
        ]);
        $id = (int)$db->lastInsertId();
        AuditLog::log('order', $orderId, null, ['uploaded_invoice_id' => $id, 'number' => $number, 'file' => $name], 'Invoice PDF uploaded');
        return ['ok' => true, 'row' => self::byId($id)];
    }

    /** The PDF of an uploaded invoice, or null when the file is gone. */
    public static function file(array $row): ?string
    {
        try {
            $abs = InvoiceService::storagePath((string)$row['file_path']);
        } catch (\Throwable $e) {
            Logger::exception('invoice.uploaded_path_invalid', $e, ['uploaded_invoice_id' => (int)($row['id'] ?? 0)]);
            return null;
        }
        return is_file($abs) ? $abs : null;
    }

    /**
     * Mails the uploaded invoice to the order's customer (the PDF attached). Marked sent once the mail server took it;
     * a mail only written to the log (no provider configured) is not.
     * @return array MailService::send() result, or ['status' => 'failed', 'error' => …] when the order or file is missing
     */
    public static function send(array $row): array
    {
        $order = Orders::byId((int)$row['order_id']);
        $file = self::file($row);
        if ($order === null || $file === null) return ['status' => 'failed', 'adapter' => '', 'error' => $order === null ? 'order not found' : 'file missing'];
        $locale = (string)($order['locale'] ?? '');
        $seller = ConsumerNotice::sellerLegal($order);
        $provider = MailService::providerCode($order, $fellBack);
        $result = MailService::send(self::TEMPLATE, (string)($order['customer_email'] ?? ''), $locale, [
            'customer_name' => (string)($order['customer_name'] ?? ''),
            'order_number' => (string)($order['order_number'] ?? ''),
            'invoice_number' => (string)$row['number'],
            'seller_name' => (string)($seller['name'] ?? ''),
        ], (int)$order['id'], [[
            'filename' => self::attachmentName((string)$row['number']),
            'path' => $file,
            'content_type' => 'application/pdf',
        ]], $provider);
        if (($result['status'] ?? '') === 'sent' && !MailService::logged($result)) {
            Db::get()->prepare('UPDATE order_uploaded_invoices SET sent_at = :at, sent_to = :to WHERE id = :id AND store_id = :store')->execute([
                ':at' => gmdate('Y-m-d H:i:s'), ':to' => strtolower(trim((string)$order['customer_email'])), ':id' => (int)$row['id'],
                ':store' => StoreContext::current()->id(),
            ]);
            AuditLog::log('order', (int)$order['id'], null, ['uploaded_invoice_id' => (int)$row['id'], 'number' => (string)$row['number']], 'Uploaded invoice mailed to the customer');
        }
        return $result;
    }

    /** Removes an uploaded invoice (a wrong file) with its PDF. */
    public static function delete(array $row): void
    {
        $file = self::file($row);
        Db::get()->prepare('DELETE FROM order_uploaded_invoices WHERE id = :id AND store_id = :store')
            ->execute([':id' => (int)$row['id'], ':store' => StoreContext::current()->id()]);
        if ($file !== null) @unlink($file);
        AuditLog::log('order', (int)$row['order_id'], ['uploaded_invoice_id' => (int)$row['id'], 'number' => (string)$row['number']], null, 'Uploaded invoice removed');
    }

    /** File name of the attachment and the download: the invoice number, safe for a header. */
    public static function attachmentName(string $number): string
    {
        $name = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', $number), '-.');
        return ($name !== '' ? $name : 'invoice') . '.pdf';
    }
}

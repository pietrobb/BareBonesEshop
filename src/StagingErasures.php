<?php
declare(strict_types=1);

/**
 * R66 (review 26, medium 7): a staging copy holds live's customers as they were at the clone; an erasure on live
 * (GDPR Art. 17) left them on staging until the next refresh, however long that was. The live shop's
 * `php cli/staging-clone.php --maintain` (daily cron) reads live's erasures since the copy's cursor (gdpr_events ids)
 * and hands them to the copy's own cli/staging-erasures.php, which erases the same people there with the copy's code
 * and database. Only ids and salted e-mail hashes cross over; the copy shares live's GDPR salt (copied secrets).
 */
final class StagingErasures
{
    /**
     * Live side: the erasures after gdpr_events id $afterId.
     * @return list<array{id: int, store_id: ?string, customer_id: ?int, email_hash: ?string}>
     */
    public static function since(PDO $db, int $afterId): array
    {
        $stmt = $db->prepare("SELECT id, store_id, customer_id, email_hash FROM gdpr_events WHERE action = 'erase' AND id > ? ORDER BY id");
        $stmt->execute([$afterId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['id' => (int)$row['id'], 'store_id' => $row['store_id'] !== null ? (string)$row['store_id'] : null,
                'customer_id' => $row['customer_id'] !== null ? (int)$row['customer_id'] : null,
                'email_hash' => $row['email_hash'] !== null ? (string)$row['email_hash'] : null];
        }
        return $out;
    }

    /** The highest gdpr_events id of $db (the cursor of a fresh copy: everything up to it is already in it). */
    public static function lastId(PDO $db): int
    {
        return Db::tableExists('gdpr_events', $db) ? (int)$db->query('SELECT MAX(id) FROM gdpr_events')->fetchColumn() : 0;
    }

    /**
     * Staging side: erases each account (by id) and each guest (the addresses of the store's guest orders, carts and
     * back-in-stock requests whose hash matches). Someone the copy does not hold, or holds erased already, is skipped.
     * @param list<array<string, mixed>> $erasures as decoded from the live shop's JSON (ids, store_id, customer_id, email_hash)
     * @return array{customers: int, guests: int, skipped: int}
     */
    public static function apply(array $erasures): array
    {
        if (!StagingGuard::active()) throw new RuntimeException('Live erasures are applied only to a staging copy');
        $done = ['customers' => 0, 'guests' => 0, 'skipped' => 0];
        $stores = Bootstrap::stores();
        $guestEmails = [];
        foreach ($erasures as $erasure) {
            $store = isset($erasure['store_id']) && is_string($erasure['store_id']) && isset($stores['stores'][$erasure['store_id']]) ? $erasure['store_id'] : null;
            StoreContext::activate(StoreContext::resolve($stores, null, null, $store));
            $customerId = isset($erasure['customer_id']) ? (int)$erasure['customer_id'] : 0;
            try {
                if ($customerId > 0) {
                    $result = GdprService::anonymizeCustomer($customerId, 'live-erasure');
                    $done[$result['status'] === 'anonymized' ? 'customers' : 'skipped']++;
                    continue;
                }
                $hash = (string)($erasure['email_hash'] ?? '');
                $storeId = StoreContext::current()->id();
                $guestEmails[$storeId] ??= self::guestEmails($storeId);
                $email = $hash !== '' ? ($guestEmails[$storeId][$hash] ?? null) : null;
                if ($email === null) {
                    $done['skipped']++;
                    continue;
                }
                GdprService::anonymizeGuest($email, 'live-erasure');
                unset($guestEmails[$storeId][$hash]);
                $done['guests']++;
            } catch (RuntimeException $e) {
                // Not on the copy (an account made on live after the clone, or a guest without data here).
                if (!preg_match('/not found|No guest data/', $e->getMessage())) throw $e;
                $done['skipped']++;
            }
        }
        return $done;
    }

    /** @return array<string, string> hash => address of the store's guest data */
    private static function guestEmails(string $storeId): array
    {
        $db = Db::get();
        $queries = ['orders' => 'SELECT DISTINCT customer_email FROM orders WHERE store_id = ? AND customer_id IS NULL',
            'abandoned_carts' => 'SELECT DISTINCT customer_email FROM abandoned_carts WHERE store_id = ? OR store_id IS NULL',
            'back_in_stock_requests' => 'SELECT DISTINCT email FROM back_in_stock_requests WHERE store_id = ?'];
        $out = [];
        foreach ($queries as $table => $sql) {
            if (!Db::tableExists($table, $db)) continue; // a table this schema does not have
            $stmt = $db->prepare($sql);
            $stmt->execute([$storeId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
                $email = Str::normalizeEmail((string)$email);
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $out[GdprService::hashPii(strtolower($email))] = $email;
            }
        }
        return $out;
    }
}

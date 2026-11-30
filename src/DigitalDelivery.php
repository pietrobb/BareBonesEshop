<?php
/**
 * Secure delivery of files mapped to purchased SKUs.
 * Raw download tokens are returned once; only SHA-256 hashes are persisted.
 */
class DigitalDelivery {
    private static ?array $configOverride = null;

    public static function setConfigForTesting(?array $config): void {
        self::$configOverride = $config;
    }

    public static function orderHasAssets(int $orderId): bool {
        $stmt = Db::get()->prepare("SELECT 1
            FROM order_items oi
            JOIN digital_assets da ON da.sku = oi.sku AND da.active = 1
            WHERE oi.order_id = :order_id LIMIT 1");
        $stmt->execute([':order_id' => $orderId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * When a consumer's digital content may be supplied, or null for now. Supplying it within the withdrawal period
     * needs the consumer's express consent and acknowledgement of losing the right (Directive 2011/83/EU art. 16(m),
     * recorded as ConsentService::DIGITAL_KEY); without it (consent turned off, an API order) the content is held
     * until the period has passed. A business buyer has no withdrawal right and is never held.
     */
    public static function holdUntil(array $order, ?int $now = null): ?int {
        $consents = array_column(ConsentService::forOrder((int)$order['id']), 'consent_key');
        if (in_array(ConsentService::DIGITAL_KEY, $consents, true) || Customers::isBusinessBuyer(isset($order['customer_id']) ? (int)$order['customer_id'] : null)) return null;
        $ordered = Withdrawal::orderedAt($order);
        if ($ordered === false) return null;
        // Held until the whole withdrawal period has run out (the end of its last day on the shop's calendar), never released
        // while the consumer may still withdraw.
        $until = Withdrawal::periodEnd($ordered, Withdrawal::periodDays(), $order) + 1;
        return $until > ($now ?? ShopTime::now()) ? $until : null;
    }

    /**
     * R65 (review round 25, high 1): whether an admin may deliver the order's downloads by hand ("Deliver e-book"):
     * a paid order with a downloadable item, not cancelled, refunded or withdrawn from. The delivery itself is the
     * digital_fulfill job, so a link already delivered is not granted or mailed again.
     */
    public static function manualDeliveryAllowed(array $order): bool {
        $orderId = (int)($order['id'] ?? 0);
        return $orderId > 0 && (string)($order['payment_status'] ?? '') === 'paid'
            && !in_array((string)($order['status'] ?? ''), ['cancelled', 'refunded'], true)
            && self::orderHasAssets($orderId) && !self::withdrawn($orderId);
    }

    /**
     * Queue the hand-triggered delivery of manualDeliveryAllowed(). R66 (review round 26, low): what it will do, for the
     * admin's message — 'queued' (links will be mailed), 'delivered' (every download was delivered already: nothing to
     * send), 'held' (no consent to supply within the withdrawal period: the delivery waits for its end, holdUntil()),
     * 'refused'. Was: "the customer receives the download links" even when nothing was going to be sent.
     */
    public static function queueManualDelivery(array $order, string $actor): string {
        if (!self::manualDeliveryAllowed($order)) return 'refused';
        if (self::undelivered((int)$order['id']) === 0) return 'delivered';
        if (self::holdUntil($order) !== null) return 'held';
        JobQueue::push('digital_fulfill', ['order_id' => (int)$order['id'], 'manual' => true], 1);
        AuditLog::log('digital_delivery', (int)$order['id'], '', 'queued', 'E-book delivery started by hand by ' . $actor);
        return 'queued';
    }

    /** How many downloads of the order (line × active asset) grant() would still deliver. */
    public static function undelivered(int $orderId): int {
        $stmt = Db::get()->prepare("SELECT COUNT(*) FROM order_items oi JOIN digital_assets da ON da.sku = oi.sku AND da.active = 1
            WHERE oi.order_id = :order_id AND NOT EXISTS (SELECT 1 FROM digital_entitlements e WHERE e.order_item_id = oi.id AND e.asset_id = da.id
                AND e.status = 'active' AND e.delivered_at IS NOT NULL)");
        $stmt->execute([':order_id' => $orderId]);
        return (int)$stmt->fetchColumn();
    }

    /** Whether the consumer sent a withdrawal statement for the order (any store; before the table exists: no). */
    public static function withdrawn(int $orderId): bool {
        try {
            $stmt = Db::get()->prepare('SELECT 1 FROM withdrawal_requests WHERE order_id = ? LIMIT 1');
            $stmt->execute([$orderId]);
            return (bool)$stmt->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Create fresh entitlements for all active assets in a paid order.
     * Existing delivered entitlements are left unchanged. Undelivered tokens are
     * rotated so a retried worker never needs a raw token from the database.
     *
     * @return array<int,array{id:int,label:string,url:string,expires_at:?int,download_limit:?int}>
     */
    public static function grant(int $orderId): array {
        $order = Orders::byId($orderId);
        if (!$order || ($order['payment_status'] ?? '') !== 'paid') {
            throw new RuntimeException("Digital delivery requires paid order #{$orderId}");
        }

        $stmt = Db::get()->prepare("SELECT oi.id AS order_item_id, da.*
            FROM order_items oi
            JOIN digital_assets da ON da.sku = oi.sku AND da.active = 1
            WHERE oi.order_id = :order_id
            ORDER BY oi.id, da.id");
        $stmt->execute([':order_id' => $orderId]);
        $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $links = [];

        foreach ($assets as $asset) {
            $existing = self::activeForItemAsset((int)$asset['order_item_id'], (int)$asset['id']);
            if ($existing && !empty($existing['delivered_at'])) continue;
            if (!$existing && self::reinstateDisputed((int)$asset['order_item_id'], (int)$asset['id'])) continue;
            if ($existing) self::revokeIds([(int)$existing['id']], 'delivery_retry');

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $expirySeconds = $asset['expiry_seconds'] !== null ? max(0, (int)$asset['expiry_seconds']) : 0;
            $expiresAt = $expirySeconds > 0 ? time() + $expirySeconds : null;
            $limit = $asset['download_limit'] !== null ? max(1, (int)$asset['download_limit']) : null;

            $insert = Db::get()->prepare("INSERT INTO digital_entitlements
                (order_id, order_item_id, asset_id, token_hash, status, download_count, download_limit, expires_at)
                VALUES (:order_id, :order_item_id, :asset_id, :token_hash, 'active', :download_count, :download_limit, :expires_at)");
            $insert->execute([
                ':order_id' => $orderId,
                ':order_item_id' => (int)$asset['order_item_id'],
                ':asset_id' => (int)$asset['id'],
                ':token_hash' => $tokenHash,
                ':download_count' => self::retriedDownloads((int)$asset['order_item_id'], (int)$asset['id']),
                ':download_limit' => $limit,
                ':expires_at' => $expiresAt,
            ]);
            $id = (int)Db::get()->lastInsertId();
            $links[] = [
                'id' => $id,
                'label' => (string)($asset['label'] ?: $asset['download_name'] ?: $asset['asset_key']),
                'url' => self::downloadUrl($rawToken),
                'expires_at' => $expiresAt,
                'download_limit' => $limit,
            ];
        }

        return $links;
    }

    /**
     * R66 (review round 26, low): a dispute the shop won pays the order again ('paid' → digital_fulfill). The delivered
     * download the dispute revoked (FulfillmentDispatcher: reason 'disputed') becomes active again with its link and
     * its download count. Was: a new link was mailed with the count back at 0. True when one was reinstated.
     */
    private static function reinstateDisputed(int $orderItemId, int $assetId): bool {
        $stmt = Db::get()->prepare("SELECT id FROM digital_entitlements WHERE order_item_id = ? AND asset_id = ? AND status = 'revoked'
            AND revoked_reason = 'disputed' AND delivered_at IS NOT NULL ORDER BY id DESC LIMIT 1");
        $stmt->execute([$orderItemId, $assetId]);
        $id = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        if ($id <= 0) return false;
        Db::get()->prepare("UPDATE digital_entitlements SET status = 'active', revoked_at = NULL, revoked_reason = NULL, updated_at = " . Db::now() . "
            WHERE id = ? AND status = 'revoked'")->execute([$id]);
        return true;
    }

    /**
     * Why a delivery attempt revoked its entitlements: grant() rotating them, or the delivery mail failing (WorkerJobs).
     * R66: also a dispute (won later) that revoked a download not delivered yet: its new link keeps the count.
     */
    public const DELIVERY_RETRY_REASONS = ['delivery_retry', 'delivery_email_failed', 'delivery_email_logged', 'disputed'];

    /**
     * R54 (review round 19, medium 2): the downloads already counted on the entitlement an earlier delivery attempt of the
     * same line and asset revoked. Each retry of the delivery mail started again at download_count 0, so with a limit of 3
     * nine full copies were downloaded while the mail kept failing.
     */
    private static function retriedDownloads(int $orderItemId, int $assetId): int {
        $placeholders = implode(',', array_fill(0, count(self::DELIVERY_RETRY_REASONS), '?'));
        $stmt = Db::get()->prepare("SELECT download_count FROM digital_entitlements
            WHERE order_item_id = ? AND asset_id = ? AND status = 'revoked' AND revoked_reason IN ({$placeholders})
            ORDER BY id DESC LIMIT 1");
        $stmt->execute([$orderItemId, $assetId, ...self::DELIVERY_RETRY_REASONS]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Lease of a fulfilment claim: longer than grant() plus a slow delivery mail (SMTP/API timeouts), short enough to
     * recover a crashed worker. The worker also renews the claim right before mailing (renewFulfilment()).
     */
    public const FULFIL_CLAIM_SECONDS = 600;
    /** claimed_at values from this value up are claim tokens (microseconds + random), below it Unix seconds. */
    private const TOKEN_FLOOR = 100000000000;

    /**
     * Claim the fulfilment of one order (grant + delivery mail) so two workers never run it at
     * the same time: grant() rotates undelivered tokens, so a concurrent run would revoke the links
     * the other one is mailing. Returns the claim ("<key>#<token>"), or null while another worker holds it.
     * The token (processed_events.claimed_at: microseconds plus a random part) is unique per claim, so a worker
     * whose lease ran out can never renew or release the claim another worker has taken over in the same second.
     */
    public static function claimFulfilment(int $orderId): ?string {
        $key = 'digital_fulfill_' . $orderId;
        $db = Db::get();
        if (!Db::hasColumn('processed_events', 'claimed_at', $db) || !Db::hasColumn('processed_events', 'state', $db)) {
            return Idempotency::claim($key, self::FULFIL_CLAIM_SECONDS) === 'claimed' ? $key : null;
        }
        $now = time();
        $token = self::claimToken($now);
        try {
            $db->prepare("INSERT INTO processed_events (event_id, state, claimed_at) VALUES (:id, 'processing', :token)")
               ->execute([':id' => $key, ':token' => $token]);
            return $key . '#' . $token;
        } catch (\PDOException $e) {
            if (!in_array($e->getCode(), ['23000', '23505'], true)) throw $e;
        }
        // Take over a lapsed claim (claimed_at in seconds was written by Idempotency::claim() before this format).
        $cutoff = $now - self::FULFIL_CLAIM_SECONDS;
        $takeover = $db->prepare("UPDATE processed_events SET claimed_at = :token
            WHERE event_id = :id AND state = 'processing'
              AND (claimed_at IS NULL OR claimed_at < :cutoff_s OR (claimed_at >= :floor AND claimed_at < :cutoff_token))");
        $takeover->execute([':token' => $token, ':id' => $key, ':cutoff_s' => min($cutoff, self::TOKEN_FLOOR), ':floor' => self::TOKEN_FLOOR, ':cutoff_token' => $cutoff * 1000000]);
        return $takeover->rowCount() === 1 ? $key . '#' . $token : null;
    }

    /**
     * Renew a fulfilment claim for another full lease (call before the slow delivery mail). Returns the renewed claim,
     * or null when it was lost (lapsed and taken over by another worker): then the caller must not mail its links.
     */
    public static function renewFulfilment(string $claim): ?string {
        [$key, $token] = array_pad(explode('#', $claim, 2), 2, '');
        if ($token === '') return $claim; // legacy claim (migration pending): nothing to renew
        $next = self::claimToken(time());
        $stmt = Db::get()->prepare("UPDATE processed_events SET claimed_at = :next WHERE event_id = :id AND state = 'processing' AND claimed_at = :token");
        $stmt->execute([':next' => $next, ':id' => $key, ':token' => (int)$token]);
        return $stmt->rowCount() === 1 ? $key . '#' . $next : null;
    }

    /** Release a fulfilment claim (also after a failure, so the job's retry can claim it again); never another worker's. */
    public static function releaseFulfilment(string $claim): void {
        [$key, $token] = array_pad(explode('#', $claim, 2), 2, '');
        if ($token === '') { Idempotency::unmark($key); return; }
        Db::get()->prepare("DELETE FROM processed_events WHERE event_id = :id AND state = 'processing' AND claimed_at = :token")
            ->execute([':id' => $key, ':token' => (int)$token]);
    }

    private static function claimToken(int $now): int {
        return $now * 1000000 + random_int(0, 999999);
    }

    public static function markDelivered(array $ids): void {
        $ids = array_values(array_filter(array_map('intval', $ids), fn(int $id) => $id > 0));
        if (!$ids) return;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        Db::get()->prepare("UPDATE digital_entitlements
            SET delivered_at = " . Db::now() . ", updated_at = " . Db::now() . "
            WHERE id IN ({$placeholders}) AND status = 'active'")->execute($ids);
    }

    public static function revokeIssued(array $ids, string $reason): int {
        return self::revokeIds($ids, $reason);
    }

    public static function revokeOrder(int $orderId, string $reason): int {
        $stmt = Db::get()->prepare("UPDATE digital_entitlements
            SET status = 'revoked', revoked_at = " . Db::now() . ", revoked_reason = :reason, updated_at = " . Db::now() . "
            WHERE order_id = :order_id AND status = 'active'");
        $stmt->execute([':order_id' => $orderId, ':reason' => substr($reason, 0, 255)]);
        return $stmt->rowCount();
    }

    /**
     * Entitlements of an order. download_blocked: an active entitlement the order no longer pays for (its line
     * refunded through a return, the order cancelled or unpaid), so the download is refused (R17: the admin showed
     * it as Active).
     */
    public static function forOrder(int $orderId): array {
        $stmt = Db::get()->prepare("SELECT de.id, de.order_item_id, de.status, de.download_count,
                de.download_limit, de.expires_at, de.delivered_at, de.revoked_at,
                de.revoked_reason, da.sku, da.asset_key, da.label, da.download_name,
                o.status AS order_status, o.payment_status
            FROM digital_entitlements de
            JOIN digital_assets da ON da.id = de.asset_id
            JOIN orders o ON o.id = de.order_id
            WHERE de.order_id = :order_id ORDER BY de.id");
        $stmt->execute([':order_id' => $orderId]);
        return array_map(static fn(array $row): array => $row + ['download_blocked' => $row['status'] === 'active' && !self::orderCoversDownload($row)],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Active, delivered entitlements of a customer's orders in the current store, newest first (account downloads page).
     * R54: not one whose delivery mail is still being sent or retried (delivered_at NULL): the page reissued its link and
     * counted downloads on an entitlement the next attempt replaced.
     */
    public static function forCustomer(int $customerId): array {
        $stmt = Db::get()->prepare("SELECT de.id, de.order_item_id, de.download_count, de.download_limit, de.expires_at,
                da.label, da.download_name, da.asset_key, da.active AS asset_active,
                o.id AS order_id, o.order_number, o.status AS order_status, o.payment_status
            FROM digital_entitlements de
            JOIN digital_assets da ON da.id = de.asset_id
            JOIN orders o ON o.id = de.order_id
            WHERE o.customer_id = :customer AND o.store_id = :store AND de.status = 'active' AND de.delivered_at IS NOT NULL
            ORDER BY de.id DESC LIMIT 200");
        $stmt->execute([':customer' => $customerId, ':store' => StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Whether a forCustomer() row may start a new download (the same rules as resolve() and consume()). */
    public static function downloadable(array $row, ?int $now = null): bool {
        return (int)$row['asset_active'] === 1 && self::orderCoversDownload($row)
            && ($row['expires_at'] === null || (int)$row['expires_at'] >= ($now ?? time()))
            && ($row['download_limit'] === null || (int)$row['download_count'] < (int)$row['download_limit']);
    }

    /**
     * A fresh download link for the signed-in customer's own entitlement, or null. Only the token hash is stored, so
     * the link rotates the token: the previously e-mailed link stops working; limit and expiry stay as they were.
     */
    public static function reissueForCustomer(int $customerId, int $entitlementId): ?string {
        foreach (self::forCustomer($customerId) as $row) {
            if ((int)$row['id'] !== $entitlementId) continue;
            if (!self::downloadable($row)) return null;
            $rawToken = bin2hex(random_bytes(32));
            $stmt = Db::get()->prepare("UPDATE digital_entitlements SET token_hash = :hash, updated_at = " . Db::now() . "
                WHERE id = :id AND status = 'active'");
            $stmt->execute([':hash' => hash('sha256', $rawToken), ':id' => $entitlementId]);
            return $stmt->rowCount() === 1 ? self::downloadUrl($rawToken) : null;
        }
        return null;
    }

    public static function resolve(string $rawToken): ?array {
        if (!preg_match('/^[0-9a-f]{64}$/', $rawToken)) return null;
        $stmt = Db::get()->prepare("SELECT de.*, da.storage_path, da.download_name, da.content_type,
                da.active AS asset_active, o.status AS order_status, o.payment_status
            FROM digital_entitlements de
            JOIN digital_assets da ON da.id = de.asset_id
            JOIN orders o ON o.id = de.order_id
            WHERE de.token_hash = :token_hash LIMIT 1");
        $stmt->execute([':token_hash' => hash('sha256', $rawToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'active' || !(int)$row['asset_active'] || !self::orderCoversDownload($row)) return null;
        if ($row['expires_at'] !== null && time() > (int)$row['expires_at']) return null;
        // A spent limit still lets the last counted download resume inside its window (see authorizeTransfer()).
        if ($row['download_limit'] !== null && (int)$row['download_count'] >= (int)$row['download_limit'] && !self::canResume($row)) return null;
        return $row;
    }

    /**
     * Whether the entitlement's order (payment_status, order_status, order_item_id) still pays for its download:
     * a partial refund keeps paid downloads, except of the line it credited (digital_revoke handles whole reversals).
     * R15 high 6: the credited line is checked whatever the payment status — a refund without a provider payment
     * (bank transfer, cash on delivery, refunded by hand) leaves the order 'paid'. consume() and claimResume() check
     * the same payment, order and credit states in SQL (notCreditedLineSql()).
     */
    private static function orderCoversDownload(array $row): bool {
        $paymentStatus = (string)($row['payment_status'] ?? '');
        if (!in_array($paymentStatus, ['paid', 'partially_refunded', 'refund_pending'], true)) return false;
        if (in_array($row['order_status'] ?? '', ['cancelled', 'refunded'], true)) return false;
        return !self::lineCredited((int)$row['order_item_id']);
    }

    /**
     * SQL condition: the entitlement's order line is not on a credit note whose refund is pending or done.
     * Before the returns/credit-note migrations ran there is nothing credited to check (downloads degrade, not fail).
     */
    private static function notCreditedLineSql(): string {
        if (!Db::hasColumn('digital_entitlements', 'order_item_id') || !Db::tableExists('credit_note_items')) return '';
        return " AND NOT EXISTS (SELECT 1 FROM credit_note_items cni JOIN order_refunds r ON r.id = cni.refund_id
                  WHERE cni.order_item_id = digital_entitlements.order_item_id AND " . Rma::LIVE_REFUND_SQL . ")";
    }

    /** Free resumes of one counted download (inside its window, never past the bytes it already served). */
    public const MAX_FREE_RESUMES = 5;

    /**
     * A resume continues where the interrupted transfer stopped: the client has received a little less than the
     * server sent (buffers in flight), so a free resume must start within this many bytes below the recorded offset.
     * Without the lower bound "Range: bytes=1-" after a long partial transfer would be a free near-complete copy.
     */
    public const RESUME_SLACK_BYTES = 16 * 1024 * 1024;

    /**
     * R51 (low): a transfer's lease lapses this long after its last heartbeat (holdTransfer(), download.php renews it
     * at least every LEASE_RENEW_SECONDS while it streams). A request killed without its shutdown function (SIGKILL,
     * request_terminate_timeout) kept its lease for good: no free resume of that download was possible any more.
     */
    public const LEASE_SECONDS = 300;
    public const LEASE_RENEW_SECONDS = 60;

    /**
     * R54 (review round 19, low): download.php records a streaming transfer's offset after every this many bytes (and on
     * each lease heartbeat). A killed request leaves at most this much unrecorded, so a resume after its lease lapsed may
     * start up to this far past the recorded offset (the client holds those bytes). It was recorded every 8 MiB and a
     * resume had to start at or below it: after a killed request the resume nearly always counted as a new download.
     */
    public const PROGRESS_BYTES = 1048576;

    /** Seconds after a counted download in which Range requests resume it without counting again. */
    public static function resumeWindowSeconds(): int {
        return max(0, (int)(self::config()['digital_download_resume_minutes'] ?? 30)) * 60;
    }

    /**
     * Whether this transfer may start (see beginTransfer()).
     */
    public static function authorizeTransfer(array $entitlement, int $rangeStart, int $size, ?int $now = null): bool {
        return self::beginTransfer($entitlement, $rangeStart, $size, $now) !== null;
    }

    /**
     * Start a transfer: the time of the counted download it belongs to (pass it to recordProgress()), or null when it
     * is refused. A download is counted once: a request from the first byte (no Range, or a range starting at 0)
     * consumes one download. A request resuming later in the file is free only when it continues the last counted
     * download: inside the resume window, starting at most RESUME_SLACK_BYTES below the bytes that download already
     * served and no later than them (last_download_offset, see recordProgress()), at most MAX_FREE_RESUMES times. Any other request counts as a new
     * download, so once the limit is spent it is refused ("Range: bytes=1-" is no free copy). HEAD never counts.
     * R50: only a download that has not served the whole $size-byte file yet resumes, and at most an eighth of the file
     * below where it stopped (resumeSlack()): a finished download "resumed" from byte 1 was a free near-complete copy.
     */
    public static function beginTransfer(array $entitlement, int $rangeStart, int $size, ?int $now = null): ?int {
        return self::openTransfer($entitlement, $rangeStart, $size, $now)['counted_at'] ?? null;
    }

    /**
     * beginTransfer() that also returns the transfer's lease: pass the result to endTransfer() when the transfer stops.
     * R50 (capability review run 620): while a counted download or a free resume is still streaming, its lease is held
     * and no free resume starts next to it ("Range: bytes=1-" beside a running download was a free second copy). A
     * transfer that never ends (killed request) holds its lease until it lapses (LEASE_SECONDS after its last heartbeat).
     * @return array{counted_at:int, lease:string}|null
     */
    public static function openTransfer(array $entitlement, int $rangeStart, int $size, ?int $now = null): ?array {
        $now ??= time();
        $lease = self::newLease($now);
        if ($rangeStart > 0 && self::claimResume($entitlement, $rangeStart, $size, $now, $lease)) {
            return ['counted_at' => (int)$entitlement['last_download_at'], 'lease' => $lease];
        }
        return self::consume((int)$entitlement['id'], $now, $lease) ? ['counted_at' => $now, 'lease' => $lease] : null;
    }

    /** The transfer opened by openTransfer() stopped after serving the file up to byte $offset: record it, release the lease. */
    public static function endTransfer(int $entitlementId, array $transfer, int $offset): void {
        self::recordProgress($entitlementId, (int)$transfer['counted_at'], $offset);
        if (!Db::hasColumn('digital_entitlements', 'transfer_lease')) return;
        Db::get()->prepare("UPDATE digital_entitlements SET transfer_lease = NULL WHERE id = :id AND SUBSTR(transfer_lease, 11) = :secret")
            ->execute([':id' => $entitlementId, ':secret' => substr((string)$transfer['lease'], 10)]);
    }

    /** Heartbeat of a transfer that is still streaming: its lease runs LEASE_SECONDS from $now (unless it ended or lapsed and was taken). */
    public static function holdTransfer(int $entitlementId, array $transfer, ?int $now = null): void {
        if (!Db::hasColumn('digital_entitlements', 'transfer_lease')) return;
        $secret = substr((string)$transfer['lease'], 10);
        Db::get()->prepare("UPDATE digital_entitlements SET transfer_lease = :lease WHERE id = :id AND SUBSTR(transfer_lease, 11) = :secret")
            ->execute([':lease' => sprintf('%010d', $now ?? time()) . $secret, ':id' => $entitlementId, ':secret' => $secret]);
    }

    /**
     * A lease: the 10-digit time of its last heartbeat, then a random secret (32 characters, the column's width). The
     * time prefix makes a lapsed lease the one that sorts below the cut-off (claimResume()).
     */
    private static function newLease(int $now): string {
        return sprintf('%010d', $now) . bin2hex(random_bytes(11));
    }

    /**
     * The counted download started at $countedAt has served the file up to byte $offset (exclusive): later free
     * resumes may start up to there. Only ever grows, and only while that download is still the last counted one.
     */
    public static function recordProgress(int $entitlementId, int $countedAt, int $offset): void {
        if ($offset <= 0 || !self::resumeTracked()) return;
        Db::get()->prepare("UPDATE digital_entitlements
            SET last_download_offset = CASE WHEN last_download_offset IS NULL OR last_download_offset < :grow THEN :offset ELSE last_download_offset END
            WHERE id = :id AND last_download_at = :counted_at")
            ->execute([':grow' => $offset, ':offset' => $offset, ':id' => $entitlementId, ':counted_at' => $countedAt]);
    }

    /** Take one free resume of the last counted download (atomic: the limit of free resumes holds under concurrency). */
    private static function claimResume(array $entitlement, int $rangeStart, int $size, int $now, string $lease): bool {
        $served = (int)($entitlement['last_download_offset'] ?? 0);
        $slack = self::resumeSlack($size);
        // R50: one free resume per recorded offset — concurrent resumes before any of them recorded progress are not
        // each a free copy (they count as new downloads instead). Before migration 20261120120500 only the cap holds.
        $claim = Db::hasColumn('digital_entitlements', 'resume_claimed_offset');
        // R50 (run 620): and only once the transfer before it stopped (its lease released, see openTransfer()) or, R51,
        // its lease lapsed (LEASE_SECONDS without a heartbeat: the request was killed).
        $leased = Db::hasColumn('digital_entitlements', 'transfer_lease');
        // R54: a killed transfer (lease still set, lapsed) served up to PROGRESS_BYTES past its last recorded offset.
        $ahead = $leased && ($entitlement['transfer_lease'] ?? null) !== null ? self::PROGRESS_BYTES : 0;
        if (!self::canResume($entitlement, $now) || $served >= $size || $rangeStart > $served + $ahead || $rangeStart < $served - $slack) return false;
        $stmt = Db::get()->prepare("UPDATE digital_entitlements
            SET resume_count = resume_count + 1, " . ($claim ? 'resume_claimed_offset = last_download_offset, ' : '')
              . ($leased ? 'transfer_lease = :lease, ' : '') . "updated_at = " . Db::now() . "
            WHERE id = :id AND status = 'active' AND last_download_at = :counted_at AND last_download_at >= :since"
              . ($claim ? ' AND (resume_claimed_offset IS NULL OR last_download_offset > resume_claimed_offset)' : '')
              . ($leased ? ' AND (transfer_lease IS NULL OR transfer_lease < :lapsed)' : '') . "
              AND resume_count < :max_resumes AND last_download_offset <= :start_plus_slack
              AND (last_download_offset >= :start" . ($leased ? ' OR (transfer_lease IS NOT NULL AND last_download_offset >= :start_less_ahead)' : '') . ")
              AND last_download_offset < :size AND (expires_at IS NULL OR expires_at >= :now)
              AND EXISTS (
                  SELECT 1 FROM orders o
                  WHERE o.id = digital_entitlements.order_id
                    AND o.payment_status IN ('paid', 'partially_refunded', 'refund_pending')
                    AND o.status NOT IN ('cancelled', 'refunded')
              )" . self::notCreditedLineSql());
        $params = [
            ':id' => (int)$entitlement['id'], ':counted_at' => (int)$entitlement['last_download_at'], ':since' => $now - self::resumeWindowSeconds(),
            ':max_resumes' => self::MAX_FREE_RESUMES, ':start' => $rangeStart, ':start_plus_slack' => $rangeStart + $slack, ':size' => $size, ':now' => $now,
        ];
        if ($leased) $params += [':lease' => $lease, ':lapsed' => sprintf('%010d', $now - self::LEASE_SECONDS), ':start_less_ahead' => $rangeStart - self::PROGRESS_BYTES];
        $stmt->execute($params);
        return $stmt->rowCount() === 1;
    }

    /** How far below the served bytes a free resume may start: RESUME_SLACK_BYTES, at most an eighth of the file. */
    private static function resumeSlack(int $size): int {
        return min(self::RESUME_SLACK_BYTES, intdiv(max(0, $size), 8));
    }

    /** Resume tracking needs the columns of migrations 20261016142000 and 20261016161000 (before them every transfer counts). */
    private static function resumeTracked(): bool {
        return Db::hasColumn('digital_entitlements', 'last_download_at')
            && Db::hasColumn('digital_entitlements', 'last_download_offset')
            && Db::hasColumn('digital_entitlements', 'resume_count');
    }

    /**
     * One "bytes=" range of a file of $size bytes: null = serve the whole file (no header, several
     * ranges, or a syntax this endpoint does not support), false = unsatisfiable (HTTP 416),
     * otherwise [start, end] inclusive.
     * @return array{0:int,1:int}|false|null
     */
    public static function parseRange(string $header, int $size): array|false|null {
        $header = trim($header);
        if ($header === '' || !preg_match('/^bytes=(\d*)-(\d*)$/i', $header, $m) || ($m[1] === '' && $m[2] === '')) return null;
        if ($m[1] === '') {
            // Suffix range: the last N bytes.
            $length = (int)$m[2];
            if ($length <= 0 || $size <= 0) return false;
            return [max(0, $size - $length), $size - 1];
        }
        $start = (int)$m[1];
        $end = $m[2] === '' ? $size - 1 : min((int)$m[2], $size - 1);
        if ($start >= $size || $end < $start) return false;
        return [$start, $end];
    }

    /** The last counted download may still be resumed for free: inside its window, with bytes served and resumes left. */
    private static function canResume(array $entitlement, ?int $now = null): bool {
        $last = $entitlement['last_download_at'] ?? null;
        return $last !== null && (int)$last >= ($now ?? time()) - self::resumeWindowSeconds()
            && (int)($entitlement['last_download_offset'] ?? 0) > 0
            && array_key_exists('resume_count', $entitlement) && (int)$entitlement['resume_count'] < self::MAX_FREE_RESUMES;
    }

    /** Count one download; its transfer holds $lease (a fresh one when null) until endTransfer(). */
    public static function consume(int $entitlementId, ?int $now = null, ?string $lease = null): bool {
        // Before the resume migrations ran the columns are missing: count without resume tracking instead of failing.
        $leased = self::resumeTracked() && Db::hasColumn('digital_entitlements', 'transfer_lease');
        $tracking = !Db::hasColumn('digital_entitlements', 'last_download_at') ? ''
            : (self::resumeTracked() ? 'last_download_at = :counted_at, last_download_offset = 0, resume_count = 0, '
                . (Db::hasColumn('digital_entitlements', 'resume_claimed_offset') ? 'resume_claimed_offset = NULL, ' : '')
                . ($leased ? 'transfer_lease = :lease, ' : '') : 'last_download_at = :counted_at, ');
        $stmt = Db::get()->prepare("UPDATE digital_entitlements
            SET download_count = download_count + 1, {$tracking}updated_at = " . Db::now() . "
            WHERE id = :id AND status = 'active'
              AND (expires_at IS NULL OR expires_at >= :now)
              AND (download_limit IS NULL OR download_count < download_limit)
              AND EXISTS (
                  SELECT 1 FROM orders o
                  WHERE o.id = digital_entitlements.order_id
                    AND o.payment_status IN ('paid', 'partially_refunded', 'refund_pending')
                    AND o.status NOT IN ('cancelled', 'refunded')
              )" . self::notCreditedLineSql());
        $now ??= time();
        $params = [':id' => $entitlementId, ':now' => $now];
        if ($tracking !== '') $params[':counted_at'] = $now;
        if ($leased) $params[':lease'] = $lease ?? self::newLease($now);
        $stmt->execute($params);
        return $stmt->rowCount() === 1;
    }

    public static function resolvedPath(array $entitlement): ?string {
        $base = rtrim((string)(self::config()['digital_assets_base_dir'] ?? ''), '/\\');
        if ($base === '' || !is_dir($base)) return null;
        $baseReal = realpath($base);
        if ($baseReal === false) return null;

        $relative = str_replace('\\', '/', ltrim((string)($entitlement['storage_path'] ?? ''), '/\\'));
        if ($relative === '' || str_contains($relative, "\0")) return null;
        $real = realpath($baseReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($real === false || !is_file($real) || !is_readable($real)) return null;
        if ($real !== $baseReal && !str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR)) return null;
        // A "<catalog_id>/..." row must stay inside that store's directory: a symlink there must not reach another
        // store's files (or other files below the base). Legacy base-relative rows only need to stay below the base.
        $segment = explode('/', $relative, 2)[0];
        if (str_contains($relative, '/') && in_array($segment, self::catalogIds(), true)) {
            $storeDir = realpath($baseReal . DIRECTORY_SEPARATOR . $segment);
            if ($storeDir === false || !str_starts_with($real, $storeDir . DIRECTORY_SEPARATOR)) return null;
        }
        return $real;
    }

    /**
     * storage_path to save for the path an admin entered for an asset of the active catalog, or [null, lang key] with
     * the reason it is refused. The file must exist in the store directory <base>/<catalog_id>/. An asset saved before
     * per-store directories keeps its base-relative path when it is re-saved unchanged and its file still exists (it is
     * never rewritten to a path where no file is); a path whose file is only found at the old base-relative location
     * is refused with a message to move the file into the store directory.
     * @return array{0:?string,1:?string}
     */
    public static function assetPathForSave(string $input, ?string $currentPath, ?string $catalogId = null): array {
        $catalogId ??= StoreContext::current()->catalogId();
        $input = str_replace('\\', '/', trim($input));
        $base = rtrim((string)(self::config()['digital_assets_base_dir'] ?? ''), '/\\');
        if ($currentPath !== null && $input === $currentPath && !str_starts_with($currentPath, $catalogId . '/')) {
            return self::resolvedPath(['storage_path' => $currentPath]) !== null ? [$currentPath, null] : [null, 'admin.digital.file_missing'];
        }
        $stored = self::storePath($input, $catalogId);
        if ($stored === null) return [null, 'admin.digital.invalid'];
        $storeDir = $base === '' ? false : realpath($base . DIRECTORY_SEPARATOR . $catalogId);
        $file = $storeDir === false ? false : realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stored));
        if ($file !== false && is_file($file) && str_starts_with($file, $storeDir . DIRECTORY_SEPARATOR)) return [$stored, null];
        if (!str_starts_with($input, $catalogId . '/') && self::resolvedPath(['storage_path' => $input]) !== null) return [null, 'admin.digital.legacy_location'];
        return [null, 'admin.digital.file_missing'];
    }

    /** Catalog ids (and store codes) of the configured stores: the store directories below digital_assets_base_dir. */
    private static function catalogIds(): array {
        $ids = [StoreContext::current()->catalogId()];
        foreach ((array)(Bootstrap::stores()['stores'] ?? []) as $code => $store) {
            $ids[] = (string)$code;
            if (is_array($store) && isset($store['catalog_scope'])) $ids[] = (string)$store['catalog_scope'];
        }
        return array_values(array_unique($ids));
    }

    /**
     * storage_path (relative to digital_assets_base_dir) for a path an admin entered for the active catalog: every
     * new or edited asset lives under <base>/<catalog_id>/, so one store can never point a download at another
     * store's files. The input is relative to that store directory (a leading "<catalog_id>/" is accepted as well).
     * Null for an absolute or traversing path, an unsafe catalog id, or an existing file that resolves (symlink)
     * outside the store directory. Rows saved before this rule keep their base-relative path and keep working.
     */
    public static function storePath(string $input, ?string $catalogId = null): ?string {
        $catalogId ??= StoreContext::current()->catalogId();
        $path = str_replace('\\', '/', trim($input));
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $catalogId) || $path === '' || str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:\//', $path) || str_contains($path, "\0")) return null;
        if (str_starts_with($path, $catalogId . '/')) $path = substr($path, strlen($catalogId) + 1);
        $segments = explode('/', $path);
        if ($path === '' || in_array('..', $segments, true) || in_array('', $segments, true)) return null;
        $stored = $catalogId . '/' . $path;
        $base = rtrim((string)(self::config()['digital_assets_base_dir'] ?? ''), '/\\');
        $storeDir = $base === '' ? false : realpath($base . DIRECTORY_SEPARATOR . $catalogId);
        $file = $storeDir === false ? false : realpath($storeDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
        if ($file !== false && !str_starts_with($file, $storeDir . DIRECTORY_SEPARATOR)) return null;
        return $stored;
    }

    /**
     * The admin form's uploaded file ($_FILES entry): null when none was chosen, false when the upload failed or is
     * not a real HTTP upload, else its temporary path, client name and detected content type.
     * @return array{tmp:string, name:string, type:string}|false|null
     */
    public static function uploadedFile(mixed $file): array|false|null {
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        $tmp = (string)($file['tmp_name'] ?? '');
        if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) return false;
        $type = function_exists('mime_content_type') ? (string)(@mime_content_type($tmp) ?: '') : '';
        return ['tmp' => $tmp, 'name' => basename(str_replace('\\', '/', (string)($file['name'] ?? ''))), 'type' => $type !== '' ? $type : 'application/octet-stream'];
    }

    /**
     * Moves a file the admin uploaded (already checked with is_uploaded_file) into the active store's directory
     * <base>/<catalog_id>/ at the entered relative path, or at its own sanitized name when none was entered.
     * A different file already there is never replaced: only the asset's own current file may be overwritten.
     * @return array{0:?string,1:?string} [storage_path, null] or [null, lang key]
     */
    public static function storeUpload(string $source, string $originalName, string $pathInput, ?string $currentPath, ?string $catalogId = null): array {
        $catalogId ??= StoreContext::current()->catalogId();
        $base = rtrim((string)(self::config()['digital_assets_base_dir'] ?? ''), '/\\');
        if ($base === '' || !is_dir($base)) return [null, 'admin.digital.upload_failed'];
        $name = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '-', basename(str_replace('\\', '/', $originalName))), '.-');
        $stored = self::storePath(trim($pathInput) !== '' ? $pathInput : $name, $catalogId);
        if ($stored === null || strlen($stored) > 500) return [null, 'admin.digital.invalid'];
        $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stored);
        if (file_exists($target) && $stored !== $currentPath) return [null, 'admin.digital.file_exists'];
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return [null, 'admin.digital.upload_failed'];
        // A symlinked subdirectory must not carry the file out of the store directory.
        $storeDir = realpath($base . DIRECTORY_SEPARATOR . $catalogId);
        $realDir = realpath($dir);
        if ($storeDir === false || $realDir === false || ($realDir !== $storeDir && !str_starts_with($realDir, $storeDir . DIRECTORY_SEPARATOR))
            || !@rename($source, $target)) return [null, 'admin.digital.upload_failed'];
        @chmod($target, 0640);
        return [$stored, null];
    }

    public static function safeDownloadName(array $entitlement): string {
        $name = basename(str_replace('\\', '/', (string)($entitlement['download_name'] ?? 'download.bin')));
        $name = preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name) ?: 'download.bin';
        return substr($name, 0, 180);
    }

    public static function downloadUrl(string $rawToken): string {
        $path = '/download.php?token=' . rawurlencode($rawToken);
        $baseUrl = rtrim((string)(self::config()['app_url'] ?? ''), '/');
        return $baseUrl !== '' ? $baseUrl . $path : $path;
    }

    private static function activeForItemAsset(int $orderItemId, int $assetId): ?array {
        $stmt = Db::get()->prepare("SELECT * FROM digital_entitlements
            WHERE order_item_id = :order_item_id AND asset_id = :asset_id AND status = 'active'
            ORDER BY id DESC LIMIT 1");
        $stmt->execute([':order_item_id' => $orderItemId, ':asset_id' => $assetId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The order line is on a credit note whose refund is pending or done. */
    private static function lineCredited(int $orderItemId): bool {
        if (!Db::tableExists('credit_note_items')) return false;
        $stmt = Db::get()->prepare("SELECT 1 FROM credit_note_items cni JOIN order_refunds r ON r.id = cni.refund_id
            WHERE cni.order_item_id = :item AND " . Rma::LIVE_REFUND_SQL . " LIMIT 1");
        $stmt->execute([':item' => $orderItemId]);
        return (bool)$stmt->fetchColumn();
    }

    private static function revokeIds(array $ids, string $reason): int {
        $ids = array_values(array_filter(array_map('intval', $ids), fn(int $id) => $id > 0));
        if (!$ids) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "UPDATE digital_entitlements SET status = 'revoked', revoked_at = " . Db::now()
            . ", revoked_reason = ?, updated_at = " . Db::now()
            . " WHERE id IN ({$placeholders}) AND status = 'active'";
        $stmt = Db::get()->prepare($sql);
        $stmt->execute([substr($reason, 0, 255), ...$ids]);
        return $stmt->rowCount();
    }

    private static function config(): array {
        return self::$configOverride ?? require AppConfig::path(dirname(__DIR__));
    }
}

<?php
/**
 * Round 8: complaints (reklamácie) about defective goods — not a return and not a withdrawal.
 *
 * The seller is liable for a lack of conformity that appears within 24 months of delivery (Directive (EU) 2019/771
 * art. 10). A consumer (guest or customer, identified by order number + the order's e-mail) files a complaint for one
 * delivered line with the defect and the remedy wanted, gets a receipt on a durable medium, and the merchant decides
 * in writing (accepted / rejected / resolved, with a note) — the decision is e-mailed to the consumer. National law
 * sets the decision deadline (SK/CZ 30 days); DECISION_DAYS shows it in admin. Wording is for a lawyer to review.
 */
class Complaints {
    public const STATUSES = ['received', 'in_review', 'accepted', 'rejected', 'resolved'];
    public const REMEDIES = ['repair', 'replacement', 'price_reduction', 'refund'];
    public const DECISION_DAYS = 30;
    /** New complaints one order may file per 24 hours (each sends e-mails). */
    public const MAX_PER_ORDER_PER_DAY = 3;

    public const NEXT = [
        'received' => ['in_review', 'accepted', 'rejected'],
        'in_review' => ['accepted', 'rejected'],
        'accepted' => ['resolved'],
    ];
    /** Statuses whose change the consumer is told about in writing. */
    private const DECISIONS = ['accepted', 'rejected', 'resolved'];
    /** Order statuses whose goods reached (or are on the way to) the consumer even without a delivered_at. */
    private const SHIPPED_STATUSES = ['shipped', 'delivered'];

    /**
     * null when a complaint can be filed for $order, else 'not_delivered' or 'period_over'. Digital content is never
     * shipped: its liability period runs from its first supply (Directive (EU) 2019/770 art. 11).
     */
    public static function refusal(array $order, ?int $now = null): ?string {
        $deliveredAt = (string)($order['delivered_at'] ?? '');
        if ($deliveredAt === '' && !in_array((string)($order['status'] ?? ''), self::SHIPPED_STATUSES, true)) {
            $supplied = array_filter(array_column(DigitalDelivery::forOrder((int)($order['id'] ?? 0)), 'delivered_at'));
            if ($supplied === []) return 'not_delivered';
            $deliveredAt = (string)min($supplied);
        }
        if ($deliveredAt === '') return null;
        $delivered = strtotime($deliveredAt . ' UTC');
        if ($delivered === false) return null;
        $until = strtotime('+' . ConsumerNotice::LIABILITY_MONTHS . ' months', $delivered);
        return ($now ?? time()) <= $until ? null : 'period_over';
    }

    /**
     * Record a complaint for one line of $order and send the receipt.
     * @return array{ok: bool, error: ?string, id: int, number: string, received_at: string, confirmation: string}
     */
    public static function submit(array $order, int $orderItemId, string $name, string $defect, string $remedy): array {
        $fail = static fn(string $error): array => ['ok' => false, 'error' => $error, 'id' => 0, 'number' => '', 'received_at' => '', 'confirmation' => ''];
        $refusal = self::refusal($order);
        if ($refusal !== null) return $fail($refusal);
        // R54 (review round 19, low): without bidi controls (Security::plainText()).
        $defect = mb_substr(Security::typedText($defect), 0, 4000);
        $name = Security::typedText($name);
        if ($defect === '') return $fail('defect_required');
        if (!in_array($remedy, self::REMEDIES, true)) return $fail('remedy_required');
        $line = null;
        foreach (Orders::items((int)$order['id']) as $item) if ((int)$item['id'] === $orderItemId) $line = $item;
        if ($line === null) return $fail('no_items');
        // Each complaint e-mails the order's address from the shop: whoever knows an order number and its e-mail must
        // not be able to flood that inbox (and the merchant's). One open complaint per line, a few new ones a day.
        $stmt = Db::get()->prepare("SELECT COUNT(CASE WHEN order_item_id = ? AND status IN ('received', 'in_review') THEN 1 END),
            COUNT(CASE WHEN received_at >= ? THEN 1 END) FROM complaints WHERE order_id = ? AND store_id = ?");
        $stmt->execute([$orderItemId, gmdate('Y-m-d H:i:s', time() - 86400), (int)$order['id'], StoreContext::current()->id()]);
        [$openForLine, $today] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0]);
        if ($openForLine > 0) return $fail('already_open');
        if ($today >= self::MAX_PER_ORDER_PER_DAY) return $fail('too_many');
        $name = mb_substr(trim($name), 0, 191) ?: (string)$order['customer_name'];
        $receivedAt = gmdate('Y-m-d H:i:s');
        $number = 'REK-' . (int)$order['id'] . '-' . strtoupper(bin2hex(random_bytes(3)));
        Db::get()->prepare('INSERT INTO complaints (store_id, complaint_number, order_id, order_item_id, order_number, customer_name, customer_email,
            item_name, defect, remedy, status, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            StoreContext::current()->id(), $number, (int)$order['id'], $orderItemId, (string)$order['order_number'], $name,
            (string)$order['customer_email'], (string)$line['name'], $defect, $remedy, 'received', $receivedAt,
        ]);
        $id = (int)Db::get()->lastInsertId();
        AuditLog::log('complaint', $id, null, ['order_id' => (int)$order['id'], 'order_item_id' => $orderItemId, 'remedy' => $remedy, 'received_at' => $receivedAt]);
        // R74 (capability review 803, low 19's sibling): refused, rate-limited or only logged, the receipt is sent again by
        // its job (was: sent once inline, never again).
        $received = self::receipt($id) ?? ['status' => 'failed'];
        WorkerJobs::retryCustomerMail('complaint_mail', ['order_id' => (int)$order['id'], 'complaint_id' => $id, 'template' => 'complaint_received'], $received);
        $status = MailService::shownStatus($received);
        JobQueue::push('merchant_notify', ['order_id' => (int)$order['id'], 'event' => 'complaint:' . $id], 6);
        return ['ok' => true, 'error' => null, 'id' => $id, 'number' => $number, 'received_at' => $receivedAt, 'confirmation' => $status];
    }

    /**
     * Merchant step; accepted / rejected / resolved need a note and are e-mailed to the consumer. Returns an error key or null.
     * R50 (review round 20, medium): a complaint is rejected only on an expert assessment of the goods ($assessment: who
     * assessed them and the finding), which the decision e-mail names together with the ADR body of the seller's country.
     */
    public static function setStatus(int $id, string $status, string $note, string $assessment = ''): ?string {
        $complaint = self::byId($id);
        if ($complaint === null) return 'not_found';
        if (!in_array($status, self::NEXT[(string)$complaint['status']] ?? [], true)) return 'transition_refused';
        $note = mb_substr(trim($note), 0, 4000);
        $assessment = mb_substr(trim($assessment), 0, 4000);
        $decision = in_array($status, self::DECISIONS, true);
        if ($decision && $note === '') return 'note_required';
        if ($status === 'rejected' && $assessment === '') return 'assessment_required';
        $withAssessment = $status === 'rejected' && Db::hasColumn('complaints', 'assessment');
        $stmt = Db::get()->prepare('UPDATE complaints SET status = ?, decision_note = ?, decided_at = ' . ($decision ? Db::now() : 'decided_at')
            . ($withAssessment ? ', assessment = ?' : '') . ' WHERE id = ? AND status = ? AND store_id = ?');
        $stmt->execute(array_merge([$status, $decision ? $note : (string)($complaint['decision_note'] ?? '')], $withAssessment ? [$assessment] : [],
            [$id, (string)$complaint['status'], StoreContext::current()->id()]));
        if ($stmt->rowCount() !== 1) return 'transition_refused';
        AuditLog::log('complaint', $id, ['status' => $complaint['status']], ['status' => $status, 'note' => $note] + ($assessment !== '' ? ['assessment' => $assessment] : []));
        if ($decision) {
            $decided = self::decisionMail($id, $status);
            if ($decided !== null) WorkerJobs::retryCustomerMail('complaint_mail', ['order_id' => (int)$complaint['order_id'], 'complaint_id' => $id,
                'template' => 'complaint_decided', 'status' => $status], $decided);
        }
        return null;
    }

    /**
     * R74 (capability review 803): the complaint's receipt, from its row, recording how it went (confirmation_status). Its
     * job (complaint_mail) sends it again when refused, rate-limited or only logged (WorkerJobs::retryCustomerMail()).
     * Null: nothing to send (unknown complaint or receipt already sent). R75 (review round 33, low 12): sent also after the
     * customer's erasure — the complaint is retained for the liability period (GdprService: retain) and its receipt and
     * decision are owed to the consumer, unlike a return's acknowledgement (Rma::acknowledge()).
     */
    public static function receipt(int $id): ?array {
        $complaint = self::byId($id);
        $order = $complaint !== null ? Orders::byId((int)$complaint['order_id']) : null;
        if ($complaint === null || $order === null || (string)($complaint['confirmation_status'] ?? '') === 'sent') return null;
        $result = self::mail('complaint_received', $complaint, $order);
        // R25: 'logged' when the log provider only wrote it down: the page and the admin do not say it was sent.
        Db::get()->prepare('UPDATE complaints SET confirmation_status = ? WHERE id = ?')->execute([MailService::shownStatus($result), $id]);
        return $result;
    }

    /**
     * R74 (capability review 803): the decision $status e-mailed to the consumer, from the complaint's row; sent again by
     * its job. Null: nothing to send (unknown complaint, or decided anew since: that decision has its own e-mail).
     */
    public static function decisionMail(int $id, string $status): ?array {
        $complaint = self::byId($id);
        $order = $complaint !== null ? Orders::byId((int)$complaint['order_id']) : null;
        if ($complaint === null || $order === null || (string)$complaint['status'] !== $status) return null;
        return self::mail('complaint_decided', $complaint, $order);
    }

    public static function byId(int $id): ?array {
        $stmt = Db::get()->prepare('SELECT * FROM complaints WHERE id = ? AND store_id = ?');
        $stmt->execute([$id, StoreContext::current()->id()]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Complaints of the active store, newest first, optionally of one status. */
    public static function all(?string $status = null, int $limit = 200): array {
        $sql = 'SELECT * FROM complaints WHERE store_id = ?' . ($status !== null ? ' AND status = ?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, $limit);
        $stmt = Db::get()->prepare($sql);
        $stmt->execute($status !== null ? [StoreContext::current()->id(), $status] : [StoreContext::current()->id()]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The day (Y-m-d, on the store's calendar) by which the merchant has to decide. */
    public static function decideBy(array $complaint): string {
        $received = ShopTime::date('Y-m-d', (int)strtotime((string)$complaint['received_at'] . ' UTC'), (string)($complaint['store_id'] ?? '') ?: null);
        return ShopTime::addDays($received, self::DECISION_DAYS);
    }

    /** @return array MailService::send()'s result, 'fell_back' when written to the log for a misconfigured provider. */
    private static function mail(string $template, array $complaint, array $order): array {
        $locale = (string)($order['locale'] ?? '');
        $seller = InvoiceService::sellerIdentity($order);
        $adr = ($complaint['status'] ?? '') === 'rejected' ? ConsumerNotice::adr(ConsumerNotice::sellerLegal($order)) : ['name' => '', 'url' => ''];
        $provider = MailService::providerCode($order, $fellBack);
        $result = MailService::send($template, (string)$complaint['customer_email'], $locale, [
            'customer_name' => (string)$complaint['customer_name'],
            'order_number' => (string)$complaint['order_number'],
            'complaint_number' => (string)$complaint['complaint_number'],
            'item_name' => (string)$complaint['item_name'],
            'defect' => (string)$complaint['defect'],
            'remedy' => I18n::tIn('complaint.remedy.' . $complaint['remedy'], $locale),
            'received_at' => ShopTime::stamp((string)$complaint['received_at'], $locale, (string)($complaint['store_id'] ?? '') ?: null),
            'decide_by' => I18n::date(self::decideBy($complaint), $locale !== '' ? $locale : null),
            'status' => I18n::tIn('complaint.status.' . $complaint['status'], $locale),
            'decision_note' => (string)($complaint['decision_note'] ?? ''),
            'assessment' => ($complaint['status'] ?? '') === 'rejected' ? (string)($complaint['assessment'] ?? '') : '',
            'adr_name' => $adr['name'], 'adr_url' => $adr['url'],
            'seller_name' => (string)($seller['name'] ?? ''),
            'seller_email' => (string)($seller['email'] ?? ''),
        ], (int)$complaint['order_id'], [], $provider);
        return ['fell_back' => $fellBack] + $result;
    }
}

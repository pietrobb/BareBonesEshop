<?php
$pdo ??= test_commerce_fixture();

// R70 (review round 29, lows of labels and GDPR): a label created for an order whose customer was erased (before or while
// the carrier answered) stored the carrier's label — name, address, phone — on the order; the printed labels were kept as
// long as the order (no retention); and the erasure record (gdpr_events) was deleted after 5 years while the orders it
// erased stay 10, after which their labels counted as not erased and were stored again.
echo "\n--- R70 labels and GDPR: no label stored for an erased order, labels expire, the erasure record outlives the order ---\n";
$r70lFail = static fn(string $case, Throwable $e) => assert_true(false, 'R70 label GDPR ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$r70lGuest = static function (string $email, string $number) use ($pdo): int {
    $pdo->prepare("INSERT INTO orders (order_number, store_id, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, locale, created_at, shipping_addr)
        VALUES (?, 'default', 'processing', 'paid', 'R70 Guest', ?, 'bank', 1000, 1000, 'EUR', 'sk', ?, ?)")
        ->execute([$number, $email, gmdate('Y-m-d H:i:s', time() - 3600), json_encode(['name' => 'R70 Guest', 'street' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '81101', 'country' => 'SK'])]);
    return (int)$pdo->lastInsertId();
};
$r70lLabel = static fn(int $orderId): string => (string)$pdo->query("SELECT label_data FROM shipping_labels WHERE order_id = {$orderId} ORDER BY id DESC LIMIT 1")->fetchColumn();

try {
    $r70lSuffix = bin2hex(random_bytes(3));
    $r70lErasedEmail = "r70-label-before-{$r70lSuffix}@example.test";
    $r70lDuringEmail = "r70-label-during-{$r70lSuffix}@example.test";
    $r70lErased = $r70lGuest($r70lErasedEmail, "R70L-A-{$r70lSuffix}");
    $r70lDuring = $r70lGuest($r70lDuringEmail, "R70L-B-{$r70lSuffix}");
    $r70lKept = $r70lGuest("r70-label-kept-{$r70lSuffix}@example.test", "R70L-C-{$r70lSuffix}");
    $r70lCarrier = new class implements ShippingAdapter {
        public ?string $eraseDuring = null;
        public function getRates(array $params): array { return []; }
        public function generateLabel(array $order): array {
            // The customer is erased while the carrier answers.
            if ($this->eraseDuring !== null) GdprService::anonymizeGuest($this->eraseDuring, 'r70-test');
            return ['awb' => 'R70L-' . bin2hex(random_bytes(5)), 'label_data' => base64_encode('%PDF-r70 R70 Guest, Hlavná 1, Bratislava')];
        }
        public function trackShipment(string $awb): array { return []; }
        public function supportsCOD(): bool { return false; }
        public function carrierId(): string { return 'r70l'; }
    };
    ShippingService::setAdapters(['r70l' => $r70lCarrier]);
    GdprService::anonymizeGuest($r70lErasedEmail, 'r70-test');
    ShippingService::generateLabel($r70lErased, 'r70l');
    $r70lCarrier->eraseDuring = $r70lDuringEmail;
    ShippingService::generateLabel($r70lDuring, 'r70l');
    $r70lCarrier->eraseDuring = null;
    ShippingService::generateLabel($r70lKept, 'r70l');
    assert_equals(['', '', true], [$r70lLabel($r70lErased), $r70lLabel($r70lDuring), $r70lLabel($r70lKept) !== ''],
        'R70 low: a label created for an order whose customer was erased, before or while the carrier answered, is not stored (was: name, address and phone stored again); another order\'s is');
} catch (Throwable $e) {
    $r70lFail('erased order', $e);
} finally {
    ShippingService::setAdapters([]);
}

try {
    $r70lPolicies = json_decode((string)file_get_contents(dirname(TEST_CLI_DIR) . '/config/data-retention.json'), true)['policies'] ?? [];
    $r70lApply = static function (string $table) use ($r70lPolicies): void {
        foreach ($r70lPolicies as $key => $policy) {
            if (($policy['table'] ?? '') === $table) GdprService::applyRetention((string)$key, $policy, 'apply');
        }
    };
    // The erasure record stays as long as the orders it erased (the longest accounting period); other events 5 years.
    $r70lSuffix = bin2hex(random_bytes(3));
    $r70lOld = gmdate('Y-m-d H:i:s', time() - 86400 * 2200);
    $r70lEvent = $pdo->prepare("INSERT INTO gdpr_events (action, customer_id, email_hash, actor, note, store_id, created_at) VALUES (?, NULL, ?, 'r70-test', ?, 'default', ?)");
    $r70lEvent->execute(['erase', 'r70-erase-' . $r70lSuffix, 'r70', $r70lOld]);
    $r70lEvent->execute(['export', 'r70-export-' . $r70lSuffix, 'r70', $r70lOld]);
    $r70lApply('gdpr_events');
    $r70lLeft = $pdo->prepare("SELECT action FROM gdpr_events WHERE email_hash IN (?, ?) ORDER BY action");
    $r70lLeft->execute(['r70-erase-' . $r70lSuffix, 'r70-export-' . $r70lSuffix]);
    $r70lErasureDays = 0;
    foreach ($r70lPolicies as $policy) {
        if (($policy['table'] ?? '') === 'gdpr_events' && in_array('erase', (array)($policy['action_in'] ?? []), true)) $r70lErasureDays = min([(int)($policy['ttl_days'] ?? 0), ...array_map('intval', (array)($policy['ttl_days_by_country'] ?? []))]);
    }
    $r70lOrderDays = min([(int)($r70lPolicies['orders_pii']['ttl_days'] ?? 0), ...array_map('intval', (array)($r70lPolicies['orders_pii']['ttl_days_by_country'] ?? []))]);
    assert_equals([['erase'], true], [$r70lLeft->fetchAll(PDO::FETCH_COLUMN), $r70lErasureDays >= $r70lOrderDays && $r70lErasureDays > 0],
        'R70 low: a 6-year-old erasure record stays (at least as long as any order it erased), a 6-year-old export record is deleted (was: both deleted after 5 years, the orders stay 10)');

    // A printed label expires (retention) and a later download does not store it again.
    $r70lOrder = $r70lGuest("r70-label-old-{$r70lSuffix}@example.test", "R70L-D-{$r70lSuffix}");
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, created_at) VALUES (?, 'default', 'r70l', ?, 'created', ?, ?)")
        ->execute([$r70lOrder, "R70L-OLD-{$r70lSuffix}", base64_encode('%PDF-r70 old R70 Guest'), gmdate('Y-m-d H:i:s', time() - 86400 * 400)]);
    $r70lOldLabel = (int)$pdo->lastInsertId();
    $r70lApply('shipping_labels');
    $r70lScrubbed = $r70lLabel($r70lOrder);
    ShippingService::setAdapters(['r70l' => new class implements ShippingAdapter {
        public function getRates(array $params): array { return []; }
        public function generateLabel(array $order): array { throw new LogicException('no labels'); }
        public function trackShipment(string $awb): array { return []; }
        public function supportsCOD(): bool { return false; }
        public function carrierId(): string { return 'r70l'; }
        public function labelPdf(string $awb, array &$fetched): string { return '%PDF-r70 refetched R70 Guest'; }
    }]);
    $r70lDocument = ShippingService::labelDocument($r70lOrder, $r70lOldLabel);
    assert_equals([false, true, $r70lScrubbed], [str_contains(base64_decode($r70lScrubbed, true) ?: '', 'R70 Guest'), str_contains($r70lScrubbed, 'erased'), $r70lLabel($r70lOrder)],
        'R70 low: a printed label is erased by the retention (shipping_labels) and a later download prints it without storing it again (was: kept for the order\'s 10 years)');
    unset($r70lDocument);
} catch (Throwable $e) {
    $r70lFail('retention', $e);
} finally {
    ShippingService::setAdapters([]);
}

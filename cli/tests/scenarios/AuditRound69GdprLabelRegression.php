<?php
$pdo ??= test_commerce_fixture();

// R69 (review round 28, medium): ShippingService::orderErased() decides whether a label download may store the
// carrier's label (name, address, phone) on the order again. It knew only an erased account (the order's own) and a
// guest erasure; a guest order erased together with a verified account of the same address (GdprService's ownership
// takes such guest orders) counted as not erased, and the next download stored the erased personal data back.
echo "\n--- R69 GDPR label: a guest order erased with the account of its address stores no label again ---\n";

try {
    $r69gSuffix = bin2hex(random_bytes(3));
    $r69gOrder = static function (string $email, string $number, string $createdAt) use ($pdo): array {
        $pdo->prepare("INSERT INTO orders (order_number, store_id, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, locale, created_at)
            VALUES (?, 'default', 'shipped', 'paid', 'R69 Guest', ?, 'bank', 1000, 1000, 'EUR', 'sk', ?)")->execute([$number, $email, $createdAt]);
        return Orders::byId((int)$pdo->lastInsertId()) ?? [];
    };
    $r69gEmail = "r69-gdpr-label-{$r69gSuffix}@example.test";
    $r69gBefore = $r69gOrder($r69gEmail, "R69G-A-{$r69gSuffix}", gmdate('Y-m-d H:i:s', time() - 3600));
    $pdo->prepare("INSERT INTO customers (email, password_hash, name, store_id, email_verified_at) VALUES (?, 'x', 'R69 Account', 'default', ?)")
        ->execute([$r69gEmail, gmdate('Y-m-d H:i:s', time() - 7200)]);
    $r69gCustomer = (int)$pdo->lastInsertId();
    $r69gOther = $r69gOrder("r69-gdpr-other-{$r69gSuffix}@example.test", "R69G-B-{$r69gSuffix}", gmdate('Y-m-d H:i:s', time() - 3600));
    $r69gNotYet = ShippingService::orderErased($r69gBefore);
    GdprService::anonymizeCustomer($r69gCustomer, 'r69-test');
    // A guest order placed with the address after the erasure is the new order's data, not erased.
    $r69gAfter = $r69gOrder($r69gEmail, "R69G-C-{$r69gSuffix}", gmdate('Y-m-d H:i:s', time() + 60));
    assert_equals([false, true, false, false],
        [$r69gNotYet, ShippingService::orderErased(Orders::byId((int)$r69gBefore['id']) ?? []), ShippingService::orderErased($r69gOther), ShippingService::orderErased($r69gAfter)],
        'R69 medium: a guest order erased with the verified account of its address counts as erased; another address and a later order do not (was: not erased, the label was stored again)');
} catch (Throwable $e) {
    assert_true(false, 'R69 GDPR label (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

// Capability review of #715: what tells a guest order erased is written in the erasing transaction. Was: only the
// best-effort audit row written after the commit; when it failed, the erasure had blanked the label, the order counted
// as not erased and the next download stored the label (name, address, phone) back.
echo "\n--- R69 GDPR label: the erasure is known even when its audit row cannot be written ---\n";
$r69gTrigger = false;
try {
    $r69gSuffix = bin2hex(random_bytes(3));
    $r69gEmail = "r69-gdpr-audit-{$r69gSuffix}@example.test";
    $pdo->prepare("INSERT INTO orders (order_number, store_id, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, locale, created_at)
        VALUES (?, 'default', 'shipped', 'paid', 'R69 Guest', ?, 'bank', 1000, 1000, 'EUR', 'sk', ?)")->execute(["R69G-D-{$r69gSuffix}", $r69gEmail, gmdate('Y-m-d H:i:s', time() - 3600)]);
    $r69gOrderId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data) VALUES (?, 'default', 'r69g', ?, 'created', ?)")
        ->execute([$r69gOrderId, "R69G-AWB-{$r69gSuffix}", base64_encode('%PDF-r69 Jana Novakova')]);
    $r69gLabelId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO customers (email, password_hash, name, store_id, email_verified_at) VALUES (?, 'x', 'R69 Account', 'default', ?)")
        ->execute([$r69gEmail, gmdate('Y-m-d H:i:s', time() - 7200)]);
    $r69gCustomer = (int)$pdo->lastInsertId();
    $r69gLabelData = static fn(): string => (string)$pdo->query("SELECT label_data FROM shipping_labels WHERE id = {$r69gLabelId}")->fetchColumn();
    ShippingService::setAdapters(['r69g' => new class implements ShippingAdapter {
        public function getRates(array $params): array { return []; }
        public function generateLabel(array $order): array { throw new LogicException('no labels'); }
        public function trackShipment(string $awb): array { return []; }
        public function supportsCOD(): bool { return false; }
        public function carrierId(): string { return 'r69g'; }
        public function labelPdf(string $awb, array &$fetched): string { return '%PDF-r69'; }
    }]);
    $pdo->exec($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "CREATE TRIGGER r69_block_gdpr_events BEFORE INSERT ON gdpr_events BEGIN SELECT RAISE(ABORT, 'r69 audit down'); END"
        : "CREATE TRIGGER r69_block_gdpr_events BEFORE INSERT ON gdpr_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'r69 audit down'");
    $r69gTrigger = true;
    $r69gStatus = null;
    try {
        $r69gStatus = (string)(with_expected_error_log('GDPR erase audit failed', static fn() => GdprService::anonymizeCustomer($r69gCustomer, 'r69-test'))['status'] ?? '');
    } catch (Throwable $e) {
        $r69gStatus = str_contains($e->getMessage(), 'r69 audit down') ? 'refused' : get_class($e) . ': ' . $e->getMessage();
    }
    $pdo->exec('DROP TRIGGER IF EXISTS r69_block_gdpr_events');
    $r69gTrigger = false;
    $r69gBlanked = $r69gLabelData();
    $r69gErased = ShippingService::orderErased(Orders::byId($r69gOrderId) ?? []);
    $r69gDocument = ShippingService::labelDocument($r69gOrderId, $r69gLabelId);
    $r69gAfter = $r69gLabelData();
    // Either the erasure is refused as a whole (nothing blanked, nothing to protect yet) or it is known to the label.
    $r69gOutcome = $r69gStatus === 'refused'
        ? ['refused', $r69gBlanked !== '', (string)(Customers::byId($r69gCustomer)['status'] ?? '') !== 'anonymized']
        : [$r69gStatus, $r69gBlanked, $r69gErased, $r69gDocument['body'] ?? null, $r69gAfter];
    assert_true(in_array($r69gOutcome, [['refused', true, true], ['anonymized', '', true, '%PDF-r69', '']], true),
        'R69 medium (review): with the audit row failing, the erasure is refused whole or the label is printed and not stored again (was: '
        . json_encode($r69gOutcome) . ')');
} catch (Throwable $e) {
    assert_true(false, 'R69 GDPR label audit (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    if ($r69gTrigger) $pdo->exec('DROP TRIGGER IF EXISTS r69_block_gdpr_events');
    ShippingService::setAdapters([]);
}

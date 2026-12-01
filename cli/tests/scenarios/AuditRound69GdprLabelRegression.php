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

<?php
// R73 money harness helpers on top of lib50 (R72). Usage in scripts: [, $driver, $target] = $argv; $db = r73_boot($driver, $target);
require_once __DIR__ . '/lib50.php';

function r73_boot(string $driver, string $target, array $patch = [], bool $setup = true): PDO {
    $db = r50_boot($driver, $target, $setup);
    $stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541'] + $patch);
    (new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
    r36_store('default'); r50_set_pricing();
    return $db;
}
function r73_wh(PDO $db, string $store = 'default'): int {
    $s = $db->prepare("SELECT id FROM warehouses WHERE store_id=? AND is_default=1"); $s->execute([$store]); return (int)$s->fetchColumn();
}
function r73_company(PDO $db, string $code, int $limit = 15000): int {
    $db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, vat_id, vat_country, approval_status, credit_limit, payment_terms_days, invoice_purchase, active)
        VALUES ('default', ?, ?, '12345678', NULL, NULL, 'approved', ?, 14, 1, 1)")->execute([$code, 'Firma ' . $code . ' s.r.o.', $limit]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES (?, 'x', 'Buyer', 'active', '2026-01-01 00:00:00', 'default', ?)")
        ->execute([$code . '@example.test', $cid]);
    return (int)$db->lastInsertId();
}
function r73_order_as(int $customerId, array $lines, string $pay, array $extra = []): array {
    $_SESSION = ['customer_id' => $customerId];
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    foreach ($lines as $l) Cart::add($l[0], $l[2] ?? null, $l[1]);
    $c = Customers::byId($customerId);
    $in = $extra + ['name' => 'Buyer', 'email' => $c['email'], 'phone' => '+421900000073', 'street' => 'Str 1', 'city' => 'City', 'zip' => '81101', 'country' => 'SK',
        'shipping_method' => 'pickup', 'payment_method' => $pay];
    $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', Cart::enriched()['items']), 'key'), true);
    VatService::reset();
    return checkoutExecute($in, require R36_ROOT . '/config.php');
}
/** Ship the given [itemIndex => qty] of the order in one parcel; returns the shipment id. */
function r73_ship(int $oid, int $wh, array $byIndex, string $tag = 'T'): int {
    $items = Orders::items($oid); $lines = [];
    foreach ($byIndex as $i => $q) $lines[] = ['order_item_id' => (int)$items[$i]['id'], 'sku' => (string)$items[$i]['sku'], 'quantity' => $q];
    $sid = Fulfillment::createShipment($oid, $wh, $lines, 'shp-' . $oid . '-' . $tag . bin2hex(random_bytes(2)));
    Fulfillment::ship($sid, 'gls', $tag . $oid . bin2hex(random_bytes(2)));
    return $sid;
}
function r73_deliver_parcel(PDO $db, int $sid): void {
    $db->prepare("UPDATE shipments SET tracking_status='delivered', delivered_at=" . Db::now() . " WHERE id=?")->execute([$sid]);
}
function r73_tx(PDO $db, int $oid): string {
    $o = [];
    foreach ($db->query("SELECT status, amount FROM payment_transactions WHERE order_id=$oid ORDER BY id")->fetchAll() as $t) $o[] = $t['status'] . ':' . $t['amount'];
    return implode(' ', $o);
}
function r73_docs(PDO $db, int $oid): string {
    $o = [];
    foreach ($db->query("SELECT number, type, status, total_gross, vat_breakdown FROM invoices WHERE order_id=$oid ORDER BY id")->fetchAll() as $d) $o[] = "{$d['type']}/{$d['status']}:{$d['total_gross']} {$d['vat_breakdown']}";
    return implode(' | ', $o);
}
function r73_state(PDO $db, int $oid): string {
    $o = Orders::byId($oid);
    return "status={$o['status']} pay={$o['payment_status']} total={$o['total']} charged=" . PaymentService::chargedTotal($o) . " refunded=" . PaymentService::refundedAmount($oid)
        . " refundable=" . PaymentService::refundableBalance($oid) . " owedAfterCancel=" . PaymentService::owedAfterCancel($o);
}
function r73_pay_webhook(int $oid, int $amount, string $suffix = ''): array {
    $o = Orders::byId($oid);
    return PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p{$oid}{$suffix}", 'data' => ['order_id' => $oid, 'amount' => $amount, 'currency' => strtolower($o['currency']), 'payment_intent' => 'pi_' . $oid]], 'stripe');
}

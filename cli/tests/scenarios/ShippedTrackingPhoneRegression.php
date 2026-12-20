<?php

// aeon.sk 2026-12-20 (order 33): the Packeta label wrote its number to the parcel, then "shipped" in the admin shipped the
// parcel without a number and blanked it; and the order reached its pick-up point without a phone, so Packeta sent no
// text with the pick-up code. A parcel shipped without a number keeps its label's; goods that travel need a phone.
echo "\n--- Shipped parcel keeps its label's tracking; checkout requires a phone for physical goods ---\n";
require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';
ConsentService::setDefinitionsForTesting([]);
$sttFail = static fn(string $case, Throwable $e) => assert_true(false, 'Shipped tracking/phone ' . $case . ' (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
$sttCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
$sttWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
$pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock, inventory_policy)
    VALUES (97281, 'default', {$sttCategory}, 'STT book', 'stt-book', 'STT-BOOK', 'simple', 1500, 'eur', 'active', 20, 'deny')");
$pdo->exec("INSERT INTO products (id, store_id, category_id, name, slug, sku, product_type, price, currency, status, stock)
    VALUES (97282, 'default', {$sttCategory}, 'STT ebook', 'stt-ebook', 'STT-EBOOK', 'digital', 500, 'eur', 'active', 100)");
$pdo->exec("INSERT INTO digital_assets (sku, asset_key, label, storage_path, download_name, content_type, active)
    VALUES ('STT-EBOOK', 'pdf', 'PDF', 'stt.pdf', 'stt.pdf', 'application/pdf', 1)");
Warehouse::setStock($sttWarehouse, 'STT-BOOK', 20, 'count', 'test', 'stt-opening');
Security::setRateDbForTesting(new PDO('sqlite::memory:'));
$_SERVER['REQUEST_METHOD'] = 'POST';
$sttCheckout = static function (int $productId, array $post, string $ip): array {
    $_SESSION['csrf_token'] = 'stt-checkout'; // a placed order rotates the token
    Cart::clear();
    Cart::add($productId, null, 1);
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_POST = ['csrf_token' => 'stt-checkout', 'name' => 'STT Buyer', 'country' => 'SK', 'payment_method' => 'bank_transfer'] + $post;
    try {
        return apiCheckout();
    } finally {
        $_POST = [];
        Cart::clear();
    }
};
$sttParcel = ['street' => 'Tracking 1', 'city' => 'Bratislava', 'zip' => '81101', 'pickup_point' => '9101', 'shipping_method' => 'packeta'];

$sttStores = Bootstrap::stores();
$sttStoresProperty = new ReflectionProperty(Bootstrap::class, 'stores');
$sttActivate = static fn() => StoreContext::activate(StoreContext::resolve(Bootstrap::stores(), '/', '', 'default'));
try {
    // The default (no "checkout_phone"); the suite's own stores ask only where the carrier needs it (TestHarness).
    $sttDefault = $sttStores;
    unset($sttDefault['stores']['default']['checkout_phone']);
    $sttStoresProperty->setValue(null, $sttDefault);
    $sttActivate();
    $sttNoPhone = $sttCheckout(97281, $sttParcel + ['email' => 'stt-nophone@example.com'], '127.0.7.81');
    assert_equals(['checkout.error.phone_required', 'phone', 0], [$sttNoPhone['error_code'] ?? null, $sttNoPhone['field'] ?? null, (int)($sttNoPhone['order_id'] ?? 0)],
        'Phone: a parcel to a pick-up point without a phone is refused at the phone field (was: placed, Packeta sent no pick-up code by text)');
    assert_true(CheckoutService::invalidFields(['error_code' => 'checkout.error.phone_required']) === ['phone' => true],
        'Phone: the HTML checkout marks and focuses the phone field');
    $sttEbook = $sttCheckout(97282, ['email' => 'stt-ebook@example.com', 'shipping_method' => 'digital', 'consents' => ['digital_delivery' => true]], '127.0.7.82');
    assert_true((int)($sttEbook['order_id'] ?? 0) > 0, 'Phone: an order of downloads only is placed without a phone: ' . json_encode($sttEbook['error_code'] ?? null));
    foreach (['cs', 'de', 'en', 'es', 'hu', 'pl', 'sk'] as $sttLang) {
        $sttLangFile = require dirname(TEST_CLI_DIR) . "/lang/{$sttLang}.php";
        assert_true(trim((string)($sttLangFile['checkout.error.phone_required'] ?? '')) !== '', "Phone: the refusal is translated ({$sttLang})");
    }
    $sttTemplate = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/blocks/storefront/checkout.html');
    $sttPage = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Entrypoints/Storefront/CheckoutPages.php');
    assert_true(str_contains($sttTemplate, 'name="phone" autocomplete="tel" value="{{values.phone}}"{{#if phone_required}} required{{/if}}')
        && str_contains($sttPage, "'phone_required' => !\$quote['digital']"),
        'Phone: the checkout form marks the phone field required for physical goods only');
    $sttCarrierOnly = $sttDefault;
    $sttCarrierOnly['stores']['default']['checkout_phone'] = 'carrier';
    $sttStoresProperty->setValue(null, $sttCarrierOnly);
    $sttActivate();
    $sttOptional = $sttCheckout(97281, $sttParcel + ['email' => 'stt-optional@example.com'], '127.0.7.84');
    assert_true((int)($sttOptional['order_id'] ?? 0) > 0 && !CheckoutService::phoneRequired(),
        'Phone: a store with "checkout_phone": "carrier" places a pick-up order without a phone: ' . json_encode($sttOptional['error_code'] ?? null));
} catch (Throwable $e) {
    $sttFail('checkout', $e);
} finally {
    $sttStoresProperty->setValue(null, $sttStores);
    $sttActivate();
}

try {
    $sttPlaced = $sttCheckout(97281, $sttParcel + ['email' => 'stt-buyer@example.com', 'phone' => '+421 900 123 456'], '127.0.7.83');
    $sttOrder = (int)($sttPlaced['order_id'] ?? 0);
    assert_true($sttOrder > 0, 'Tracking fixture: a parcel order with a phone is placed: ' . json_encode($sttPlaced['error_code'] ?? null));
    $pdo->prepare("UPDATE orders SET status = 'processing', payment_status = 'paid' WHERE id = ?")->execute([$sttOrder]);
    Fulfillment::planOrder($sttOrder);
    $sttShipment = (int)$pdo->query("SELECT id FROM shipments WHERE order_id = {$sttOrder} ORDER BY id LIMIT 1")->fetchColumn();
    ShippingService::setAdapters(['packeta' => new class implements ShippingAdapter {
        public function getRates(array $params): array { return []; }
        public function generateLabel(array $order): array { return ['awb' => 'Z4158696262', 'label_data' => base64_encode('%PDF-stt')]; }
        public function trackShipment(string $awb): array { return []; }
        public function supportsCOD(): bool { return false; }
        public function carrierId(): string { return 'packeta'; }
    }]);
    ShippingService::generateLabel($sttOrder, 'packeta', $sttShipment);
    // The admin then sets the order to "shipped" (OrderWorkflow → Fulfillment::shipOrder → ship() without a number).
    OrderWorkflow::transition($sttOrder, 'shipped');
    $sttRow = $pdo->query("SELECT status, carrier, tracking_number FROM shipments WHERE id = {$sttShipment}")->fetch(PDO::FETCH_ASSOC);
    assert_equals(['shipped', 'packeta', 'Z4158696262'], [$sttRow['status'] ?? null, $sttRow['carrier'] ?? null, $sttRow['tracking_number'] ?? null],
        'Tracking: a parcel shipped from the order status keeps the carrier and number its label wrote (was: both blanked, aeon.sk order 33)');
    LogMail::clearCaptured();
    MailService::useAdapter(new LogMail(['log_file' => test_fixture_path('stt-mail') . '/emails.log']));
    WorkerJobs::handleEmailSend(['template' => 'order_shipped', 'to' => 'stt-buyer@example.com', 'order_id' => $sttOrder], []);
    assert_true(str_contains((string)(LogMail::lastCaptured()['html'] ?? ''), 'Z4158696262'), 'Tracking: the shipped e-mail carries the label\'s number');
    // A number typed when shipping still sets carrier and number (a second parcel: shipping one twice would deduct stock twice).
    $sttTyped = (int)($sttCheckout(97281, $sttParcel + ['email' => 'stt-typed@example.com', 'phone' => '+421 900 123 457'], '127.0.7.85')['order_id'] ?? 0);
    $pdo->prepare("UPDATE orders SET status = 'processing', payment_status = 'paid' WHERE id = ?")->execute([$sttTyped]);
    Fulfillment::planOrder($sttTyped);
    $sttTypedShipment = (int)$pdo->query("SELECT id FROM shipments WHERE order_id = {$sttTyped} ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE shipments SET carrier = 'packeta', tracking_number = 'Z0000000001' WHERE id = ?")->execute([$sttTypedShipment]);
    Fulfillment::ship($sttTypedShipment, 'GLS', '6100 12');
    $sttRow = $pdo->query("SELECT carrier, tracking_number FROM shipments WHERE id = {$sttTypedShipment}")->fetch(PDO::FETCH_ASSOC);
    assert_equals(['GLS', '6100 12'], [$sttRow['carrier'] ?? null, $sttRow['tracking_number'] ?? null], 'Tracking: a number given when shipping replaces the label\'s');
} catch (Throwable $e) {
    $sttFail('shipped parcel', $e);
} finally {
    ShippingService::setAdapters([]);
}

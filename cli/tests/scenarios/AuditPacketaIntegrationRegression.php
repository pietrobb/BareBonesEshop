<?php
$pdo ??= test_commerce_fixture();

// Packeta (Zásilkovna) integration (docs/PACKETA.md), all against a mock transport — no Packeta call ever leaves the suite:
//  - the Packet API client: XML built with every value escaped and the API password first, faults (also per attribute)
//    as one readable admin message, no XXE, transport errors without the password;
//  - nothing changes while Packeta is not configured (no label, no widget, no CSP host, no tracking job);
//  - settings in Admin → Shipping → Packeta: shipping.manage in every store, CSRF, password encrypted, never echoed or
//    logged (audit and structured log), environment wins;
//  - labels: createPacket with the order's point, COD rounded per currency (CZK whole, HUF by 5), AWB = barcode, PDF stored
//    and downloadable, "Validate with Packeta" (dry run), cancelPacket;
//  - tracking: the worker job (every few hours, only when on) marks delivered (7) and flags returned (10);
//  - the checkout widget: CSP sources only while on, a point checked against the feed or the widget validate endpoint
//    (refused when invalid, on vacation or unreachable), the snapshot kept on the order.
echo "\n--- Packeta integration: Packet API client, settings, labels, tracking, checkout widget (mock transport) ---\n";
if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/PacketaAdmin.php';
if (!function_exists('handlePost')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Request.php';
if (!function_exists('pageShippingLabel')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/ShipmentLabels.php';

$pkFail = static function (string $what, Throwable $e): void {
    assert_true(false, "Packeta {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$pkKey = 'PkTest0123456789';
$pkPassword = 'PkSecretPassword0123456789abcdef';
$pkEnvNames = ['SHIP_PACKETA_API_KEY', 'SHIP_PACKETA_API_PASSWORD', 'SHIP_PACKETA_SENDER', 'SHIP_MOCK_LABELS', 'BBE_ADMIN_IDENTITY_KEY'];
$pkEnv = [];
foreach ($pkEnvNames as $pkName) {
    $pkEnv[$pkName] = [getenv($pkName), $_ENV[$pkName] ?? null];
    putenv($pkName);
    unset($_ENV[$pkName]);
}
putenv('BBE_ADMIN_IDENTITY_KEY=' . bin2hex(random_bytes(32)));
$pkDir = test_fixture_path('packeta-data');
@mkdir($pkDir, 0750, true);
DataOverrides::setDirForTesting($pkDir);
PacketaSettings::forget();
$pkSession = $_SESSION ?? [];
$pkLocale = I18n::locale();
$pkAdaptersProp = new ReflectionProperty(ShippingService::class, 'adapters');
$pkAdaptersBefore = $pkAdaptersProp->getValue();
$pkAdapter = Adapters::provider('shipping', 'packeta');
ShippingService::setAdapters(['packeta' => $pkAdapter]);
$pkPointsDir = rtrim((string)(new ReflectionProperty($pkAdapter, 'pointsDir'))->getValue($pkAdapter), '/\\');
$pkFeed = $pkPointsDir . '/branch-SK.json';
$pkHadFeed = is_file($pkFeed);
if ($pkHadFeed) rename($pkFeed, $pkFeed . '.pk');
$pkLogProp = new ReflectionProperty(Logger::class, 'config');
$pkLogBefore = $pkLogProp->getValue();
$pkLog = test_fixture_path('packeta-log') . '.jsonl';
$pkLogProp->setValue(null, ['structured_log_file' => $pkLog]);

// The mock Packeta: records every request and answers by method (an answer may be a callable of the body or an exception).
$pkCalls = [];
$pkAnswers = [];
PacketaApi::setFixtureTransport(static function (string $url, string $body, array $headers, int $timeout) use (&$pkCalls, &$pkAnswers): array {
    $method = str_contains($url, 'widget.packeta.com') ? 'widget' : (preg_match('~<(\w+)><apiPassword>~', $body, $m) ? $m[1] : '?');
    $pkCalls[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers, 'timeout' => $timeout];
    $answer = $pkAnswers[$method] ?? ($method === 'widget' ? '{"isValid":false}' : '<response><status>ok</status></response>');
    if (is_callable($answer)) $answer = $answer($body);
    if ($answer instanceof Throwable) throw $answer;
    return ['status' => 200, 'body' => (string)$answer];
});
$pkPdf = "%PDF-1.4\n% packeta test label\n";
$pkCreated = static fn(string $id): string => "<response><status>ok</status><result><id>{$id}</id><barcode>Z{$id}</barcode><barcodeText>Z {$id}</barcodeText></result></response>";
$pkFault = '<response><status>fault</status><fault>PacketAttributesFault</fault><string>Failed to validate attributes</string>'
    . '<detail><attributes><fault><name>phone</name><fault>Invalid phone number</fault></fault><fault><name>addressId</name><fault>Unknown branch</fault></fault></attributes></detail></response>';
$pkAttributes = static function (string $body): array {
    $doc = new DOMDocument();
    $doc->loadXML($body, LIBXML_NONET);
    $out = [];
    foreach ($doc->getElementsByTagName('packetAttributes')->item(0)?->childNodes ?? [] as $node) {
        if ($node instanceof DOMElement) $out[$node->nodeName] = $node->textContent;
    }
    return $out;
};
$pkOwner = ['admin_role' => 'owner', 'admin_user' => 'pk-owner'];

try {
    Bootstrap::initStoreContext('/', '', 'default');
    I18n::setLocale('en');

    // 1. The client: escaped XML, apiPassword first, faults as one readable line, no XXE, no password in errors.
    $pkXml = PacketaApi::buildRequest('createPacket', $pkPassword, ['packetAttributes' => ['number' => 'A1', 'name' => "Ján <b>&\"x\"\x01", 'note' => null]]);
    $pkDoc = new DOMDocument();
    $pkDoc->loadXML($pkXml);
    assert_equals(['createPacket', 'apiPassword', $pkPassword, 'Ján <b>&"x"', false, true], [
        $pkDoc->documentElement->nodeName, $pkDoc->documentElement->firstChild->nodeName, $pkDoc->documentElement->firstChild->textContent,
        $pkDoc->getElementsByTagName('name')->item(0)->textContent, str_contains($pkXml, '<note'), str_contains($pkXml, '&lt;b&gt;&amp;'),
    ], 'Packeta client: the method is the root, apiPassword its first child, every value escaped (control characters dropped), null left out');
    $pkFaultText = '';
    try { PacketaApi::parseResponse($pkFault); } catch (PacketaApiException $e) { $pkFaultText = $e->fault . ' | ' . $e->getMessage() . ' | ' . count($e->attributeFaults); }
    assert_equals('PacketAttributesFault | Failed to validate attributes (PacketAttributesFault): phone: Invalid phone number; addressId: Unknown branch | 2', $pkFaultText,
        'Packeta client: a fault becomes one readable admin message naming every refused attribute');
    $pkRefused = [];
    foreach (['<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><response><status>ok</status><result>&x;</result></response>',
        '<html>bad gateway</html>', '<response><status>maybe</status></response>'] as $pkBad) {
        try { PacketaApi::parseResponse($pkBad); $pkRefused[] = 'accepted'; } catch (PacketaApiException $e) { $pkRefused[] = $e->fault; }
    }
    assert_equals(['InvalidResponse', 'InvalidResponse', 'InvalidResponse'], $pkRefused, 'Packeta client: a DOCTYPE/entity (XXE), a non-API answer and an unknown status are refused');
    $pkAnswers['packetStatus'] = new RuntimeException('Connection timed out to www.zasilkovna.cz with ' . $pkPassword);
    $pkTransport = '';
    try { (new PacketaApi($pkPassword))->packetStatus('Z1234567890'); } catch (PacketaApiException $e) { $pkTransport = $e->fault . ': ' . $e->getMessage(); }
    unset($pkAnswers['packetStatus']);
    assert_true(str_starts_with($pkTransport, 'Transport: Packeta API could not be reached') && !str_contains($pkTransport, $pkPassword)
        && ($pkCalls[0]['url'] ?? '') === PacketaApi::ENDPOINT && str_contains(implode("\n", $pkCalls[0]['headers'] ?? []), 'Content-Type: ' . PacketaApi::REQUEST_CONTENT_TYPE)
        && str_contains($pkCalls[0]['body'] ?? '', '<packetId>1234567890</packetId>') && (int)($pkCalls[0]['timeout'] ?? 0) > 0,
        'Packeta client: POST to the REST endpoint with a timeout, a barcode is sent as its packet id, a transport error never carries the password');
    assert_equals(['124', '123', '1235', '1240', '12.34', '0.05'], [
        PacketaShipping::codAmount(12350, 'CZK'), PacketaShipping::codAmount(12349, 'czk'), PacketaShipping::codAmount(123700, 'HUF'),
        PacketaShipping::codAmount(123750, 'HUF'), PacketaShipping::codAmount(1234, 'EUR'), PacketaShipping::codAmount(5, 'PLN'),
    ], 'Packeta COD: CZK in whole crowns, HUF in multiples of 5 forints, other currencies with two decimals (rounded half up)');
    assert_equals(['ORD20261130ABC123', 'ORD20261130ABC123S77', 'created', 'in_transit', 'ready_for_pickup', 'delivered', 'failed', 'failed', null], [
        PacketaShipping::packetNumber(['order_number' => 'ORD-20261130-ABC123', 'shipment_id' => 77, 'parcel_count' => 1]),
        PacketaShipping::packetNumber(['order_number' => 'ORD-20261130-ABC123', 'shipment_id' => 77, 'parcel_count' => 2]),
        PacketaShipping::trackingStatus(1), PacketaShipping::trackingStatus(4), PacketaShipping::trackingStatus(5), PacketaShipping::trackingStatus(7),
        PacketaShipping::trackingStatus(10), PacketaShipping::trackingStatus(11), PacketaShipping::trackingStatus(999),
    ], 'Packeta: the packet number is the order number in letters and digits (+ parcel when several); status codes map to the core tracking statuses');

    // 2. Not configured: exactly as before — no label (no invented AWB), no widget, no CSP host, no tracking job, no call.
    $pkCalls = [];
    $pkQueue = new class implements QueueBackend {
        /** @var list<string> */
        public array $pushed = [];
        public function name(): string { return 'pk-probe'; }
        public function push(string $type, array $payload, int $priority = 5): string { $this->pushed[] = $type; return 'pk'; }
        public function pull(int $limit = 10): array { return []; }
        public function markProcessing(array $job): string { return ''; }
        public function complete(string $claim): void {}
        public function fail(string $claim, array $job, string $error): void {}
        public function extendLease(string $claim): bool { return true; }
        public function stats(): array { return []; }
        public function failures(int $limit = 20): array { return []; }
    };
    JobQueue::useBackend($pkQueue);
    $pkMarker = $pkDir . '/packeta-tracking.last';
    $pkNoLabel = '';
    try { $pkAdapter->generateLabel(['id' => 1, 'pickup_point_id' => '910001']); } catch (RuntimeException $e) { $pkNoLabel = $e->getMessage(); }
    $pkUnconfiguredChecks = array_column(Setup::packetaChecks(), 'status', 'name');
    assert_equals([true, true, false, null, false, false, false, [], ['provider.packeta' => 'info'], false, [], false], [
        str_contains((string)$pkAdapter->labelUnavailableReason(), 'not connected'), str_contains($pkNoLabel, 'not connected'),
        str_contains(Security::contentSecurityPolicy(), 'packeta'), $pkAdapter->pickupWidget('SK'), $pkAdapter->pickupPointsListed('SK'),
        PacketaTracking::enqueueIfDue($pkMarker), is_file($pkMarker), $pkQueue->pushed, $pkUnconfiguredChecks,
        is_file($pkDir . '/' . PacketaSettings::FILE), $pkCalls, PacketaSettings::configured(),
    ], 'Packeta not configured: labels refused as not connected, no widget, no CSP host, no tracking job, no file, no Packeta call');

    // 3. Settings: shipping.manage in every store, CSRF, password encrypted and never shown or logged, environment wins.
    $_SESSION = ['admin_identity_id' => 9971, 'admin_role' => 'owner', 'admin_user' => 'pk-one-store', 'admin_store_permissions' => ['default' => ['shipping.manage']]];
    $pkStores = array_keys(Bootstrap::stores()['stores'] ?? []);
    $pkOneStore = packetaSettingsSave(['api_key' => $pkKey, 'api_password' => $pkPassword]);
    assert_equals([count($pkStores) > 1, false, false], [count($pkStores) > 1, $pkOneStore['ok'], is_file($pkDir . '/' . PacketaSettings::FILE)],
        'Packeta settings: an admin managing shipping in one store only cannot save the settings of every store');
    $_SESSION = $pkOwner + ['csrf_token' => 'pk-real-token'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['csrf_token' => 'forged', 'api_key' => $pkKey, 'api_password' => $pkPassword];
    handlePost('shipping', 'packeta_save');
    assert_equals([false, I18n::t('admin.msg.csrf_invalid')], [is_file($pkDir . '/' . PacketaSettings::FILE), (string)($_SESSION['flash']['msg'] ?? '')],
        'Packeta settings: a POST without the CSRF token saves nothing');
    $_POST = [];
    [, $pkErrors] = PacketaSettings::validate(['api_key' => 'short', 'api_password' => 'with space 123', 'sender' => 'x;y', 'label_format' => 'A0', 'default_weight_kg' => '0']);
    assert_equals(['api_key', 'api_password', 'sender', 'label_format', 'default_weight_kg'], array_keys($pkErrors), 'Packeta settings: invalid key, password, sender, format and weight are refused');
    $pkAuditBefore = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
    $pkSaved = packetaSettingsSave(['api_key' => $pkKey, 'api_password' => $pkPassword, 'sender' => '', 'label_format' => 'A6 on A6', 'default_weight_kg' => '0,75']);
    $pkFile = (string)file_get_contents($pkDir . '/' . PacketaSettings::FILE);
    $pkAudit = implode("\n", array_map(static fn(array $r): string => (string)$r['old_value'] . (string)$r['new_value'],
        $pdo->query("SELECT old_value, new_value FROM audit_log WHERE id > {$pkAuditBefore} AND entity = 'packeta_settings'")->fetchAll(PDO::FETCH_ASSOC)));
    ob_start();
    renderPacketaSettings();
    $pkForm = (string)ob_get_clean();
    assert_equals([true, false, true, $pkPassword, 'A6 on A6', 750, true, true, false, false, true, false, 'configured'], [
        $pkSaved['ok'], str_contains($pkFile, $pkPassword), str_contains($pkFile, '"api_password": "v1:'), PacketaSettings::apiPassword(),
        PacketaSettings::labelFormat(), PacketaSettings::defaultWeightG(), $pkAudit !== '', str_contains($pkAudit, '"api_password":"set"'),
        str_contains($pkAudit, $pkPassword), str_contains($pkAudit, $pkKey), str_contains($pkForm, 'data-packeta-password-saved'), str_contains($pkForm, $pkPassword),
        preg_match('~data-packeta-status="(\w+)"~', $pkForm, $pkM) ? $pkM[1] : '',
    ], 'Packeta settings: saved by an owner; the password is encrypted in the file, opened for the API, only "set" in the audit log and never in the form');
    if (DIRECTORY_SEPARATOR === '/') assert_equals('600', substr(sprintf('%o', fileperms($pkDir . '/' . PacketaSettings::FILE)), -3), 'Packeta settings: packeta.json is readable by the owner only');
    packetaSettingsSave(['api_key' => $pkKey, 'api_password' => '', 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'default_weight_kg' => '']);
    $pkKept = PacketaSettings::apiPassword();
    putenv('SHIP_PACKETA_API_PASSWORD=EnvPassword0123456789');
    putenv('SHIP_PACKETA_SENDER=env-sender');
    ob_start();
    renderPacketaSettings();
    $pkEnvForm = (string)ob_get_clean();
    assert_equals([$pkPassword, 'EnvPassword0123456789', 'env-sender', ['api_password' => 'SHIP_PACKETA_API_PASSWORD', 'sender' => 'SHIP_PACKETA_SENDER'], true, 1000], [
        $pkKept, PacketaSettings::apiPassword(), PacketaSettings::sender(),
        PacketaSettings::environmentOverrides(), str_contains($pkEnvForm, 'data-packeta-env="SHIP_PACKETA_SENDER"'), PacketaSettings::defaultWeightG(),
    ], 'Packeta settings: an empty password field keeps the saved one; SHIP_PACKETA_* variables win and lock their fields');
    // A staging copy (R66 Env) sees no SHIP_PACKETA_* variable: it must not book, cancel or track live packets.
    Env::resetForTesting(true);
    try {
        $pkStaging = [PacketaSettings::apiPassword(), PacketaSettings::sender(), PacketaSettings::environmentOverrides()];
    } finally {
        Env::resetForTesting(null);
    }
    assert_equals([$pkPassword, 'PK test sender', []], $pkStaging, 'Packeta settings: on a staging copy the SHIP_PACKETA_* variables read as unset');
    putenv('SHIP_PACKETA_API_PASSWORD');
    putenv('SHIP_PACKETA_SENDER');
    // One key for the whole Packeta: without one in packeta.json, the key saved in Alerts & integrations (R66) is used.
    rename($pkDir . '/' . PacketaSettings::FILE, $pkDir . '/' . PacketaSettings::FILE . '.pk');
    PacketaSettings::forget();
    try {
        OperationsSettings::save(['packeta_api_key' => 'PkOpsKey01234567']);
        $pkFallback = [PacketaSettings::apiKey(), PacketaSettings::configured()];
        OperationsSettings::save(['packeta_api_key' => '', 'clear_packeta_api_key' => true]);
    } finally {
        rename($pkDir . '/' . PacketaSettings::FILE . '.pk', $pkDir . '/' . PacketaSettings::FILE);
        PacketaSettings::forget();
    }
    assert_equals(['PkOpsKey01234567', false], $pkFallback, 'Packeta settings: the API key saved in Alerts & integrations serves labels and the widget too (no password: not connected)');
    assert_equals($pkKey, PacketaSettings::apiKey(), 'Packeta settings: the key saved in Shipping → Packeta wins over the one in Alerts & integrations');
} catch (Throwable $e) {
    $pkFail('client and settings', $e);
}

// 3b. The live v5 point feed is 1.7 MB for SK and 5.7 MB for CZ (measured 2026-11-30): the download must not stop at 1 MiB.
try {
    $pkFeedUrls = [];
    $pkBig = [];
    for ($i = 0; $i < 3500; $i++) {
        $pkBig[] = ['id' => (string)(920000 + $i), 'name' => "PK Bod {$i}", 'street' => "Ulica {$i}", 'city' => 'Bratislava', 'zip' => '811 01', 'country' => 'sk',
            'status' => ['statusId' => '1', 'description' => 'V prevádzke'], 'displayFrontend' => '1', 'directions' => str_repeat('Vchod z dvora, 2. poschodie. ', 50)];
    }
    $pkBigBody = json_encode($pkBig, JSON_UNESCAPED_UNICODE);
    JsonHttpClient::setFixtureTransport(static function (string $method, string $url) use (&$pkFeedUrls, $pkBigBody): array {
        $pkFeedUrls[] = $url;
        return ['status' => 200, 'body' => $pkBigBody];
    });
    try {
        $pkStored = $pkAdapter->syncPickupPoints('SK');
    } finally {
        JsonHttpClient::setFixtureTransport(null);
    }
    assert_equals([true, 3500, 1], [strlen($pkBigBody) > 5 * 1048576, $pkStored, count($pkFeedUrls)],
        'Packeta feed: a point feed the size of the live CZ one (over 5 MiB) is downloaded and stored, not refused at 1 MiB');
    $pkTooBig = '';
    JsonHttpClient::setFixtureTransport(static fn(): array => ['status' => 200, 'body' => '"' . str_repeat('x', 1048576) . '"']);
    try {
        JsonHttpClient::request('https://example.test', '/ops', 'GET');
    } catch (RuntimeException $e) {
        $pkTooBig = $e->getMessage();
    } finally {
        JsonHttpClient::setFixtureTransport(null);
    }
    assert_equals('Integration response exceeds 1 MiB', $pkTooBig, 'Other integrations keep the 1 MiB answer limit');
} catch (Throwable $e) {
    $pkFail('point feed size', $e);
}

// 4. Labels: a COD order to a stored point; createPacket with the documented attributes, AWB = barcode, PDF stored.
$pkOrderIds = [];
$pkCod = $pkPrepaid = $pkReturned = 0;
try {
    $_SESSION = $pkOwner;
    $pkAdapter->storePickupPoints('SK', [['id' => '910001', 'name' => 'PK Bratislava Hlavná', 'street' => 'Hlavná 1', 'city' => 'Bratislava',
        'zip' => '811 01', 'country' => 'sk', 'status' => ['statusId' => '1'], 'displayFrontend' => '1']]);
    $pkCategory = (int)$pdo->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status, weight_g) VALUES ('default', ?, 'PKT-INT-BOOK', 'pkt-int-book', 'Packeta Test Book', 2490, 50, 'active', 600)")
        ->execute([$pkCategory ?: null]);
    $pkWarehouse = (int)$pdo->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($pkWarehouse > 0) $pdo->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) VALUES (?, 'PKT-INT-BOOK', 50, 0)")->execute([$pkWarehouse]);
    $pkManual = static function (string $payment, int $n) use (&$pkOrderIds): int {
        $_SESSION['cart'] = [];
        $created = ManualOrder::create(ManualOrder::parseLines('PKT-INT-BOOK 1')['lines'], ['name' => 'Ján Novák-Malý', 'email' => "pk-{$n}@example.test",
            'phone' => '0905 123 456', 'country' => 'SK', 'street' => 'Hlavná 9', 'city' => 'Bratislava', 'zip' => '81101',
            'shipping_method' => 'packeta', 'pickup_point' => '910001', 'payment_method' => $payment, 'locale' => 'sk'], false);
        if (empty($created['ok'])) throw new RuntimeException('manual order refused: ' . (string)($created['error'] ?? '?'));
        return $pkOrderIds[] = (int)$created['order_id'];
    };
    $pkCod = $pkManual('cod', 1);
    $pkOrder = Orders::byId($pkCod) ?? [];
    $pkCalls = [];
    $pkAnswers['createPacket'] = $pkCreated('4000000001');
    $pkAnswers['packetLabelPdf'] = '<response><status>ok</status><result>' . base64_encode($pkPdf) . '</result></response>';
    $pkLabel = ShippingService::generateLabel($pkCod, 'packeta');
    $pkSent = $pkAttributes($pkCalls[0]['body'] ?? '');
    $pkRow = $pdo->query("SELECT * FROM shipping_labels WHERE order_id = {$pkCod} AND carrier = 'packeta' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    assert_equals([
        ['number', 'name', 'surname', 'email', 'phone', 'addressId', 'currency', 'cod', 'value', 'weight', 'eshop'],
        preg_replace('/[^A-Za-z0-9]/', '', (string)$pkOrder['order_number']), 'Ján', 'Novák-Malý', '910001', 'EUR',
        PacketaShipping::codAmount((int)$pkOrder['total'], 'EUR'), '24.90', '0.6', 'PK test sender', '0905123456',
    ], [array_keys($pkSent), $pkSent['number'] ?? '', $pkSent['name'] ?? '', $pkSent['surname'] ?? '', $pkSent['addressId'] ?? '', $pkSent['currency'] ?? '',
        $pkSent['cod'] ?? '', $pkSent['value'] ?? '', $pkSent['weight'] ?? '', $pkSent['eshop'] ?? '', $pkSent['phone'] ?? ''],
        'Packeta label: createPacket carries the order number, the recipient split in name/surname, the point as addressId, the order currency, COD, goods value, weight in kg and the sender');
    $pkDocument = ShippingService::labelDocument($pkCod, (int)($pkRow['id'] ?? 0));
    assert_equals(['Z4000000001', 'Z4000000001', base64_encode($pkPdf), 'Z4000000001', ['createPacket', 'packetLabelPdf'], 'application/pdf', $pkPdf, 'label-Z4000000001.pdf'], [
        $pkLabel['awb'] ?? '', $pkRow['awb'] ?? '', $pkRow['label_data'] ?? '', (string)(Orders::byId($pkCod)['tracking_number'] ?? ''),
        array_column($pkCalls, 'method'), $pkDocument['type'] ?? '', $pkDocument['body'] ?? '', $pkDocument['filename'] ?? '',
    ], 'Packeta label: the barcode is the AWB and the order\'s tracking number, the label PDF is stored and downloadable');
    assert_true(str_contains($pkCalls[1]['body'] ?? '', '<packetId>4000000001</packetId><format>A6 on A4</format>'),
        'Packeta label: the PDF is asked for the created packet id in the configured format');

    // The label PDF failed the first time: the packet is kept, the download fetches the PDF again and stores it.
    $pkPrepaid = $pkManual('bank_transfer', 2);
    $pkAnswers['createPacket'] = $pkCreated('4000000002');
    $pkAnswers['packetLabelPdf'] = '<response><status>fault</status><fault>UnknownLabelFormatFault</fault><string>Unknown format</string></response>';
    $pkCalls = [];
    ShippingService::generateLabel($pkPrepaid, 'packeta');
    $pkPrepaidSent = $pkAttributes($pkCalls[0]['body'] ?? '');
    $pkPrepaidRow = $pdo->query("SELECT * FROM shipping_labels WHERE order_id = {$pkPrepaid} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    $pkAnswers['packetLabelPdf'] = '<response><status>ok</status><result>' . base64_encode($pkPdf) . '</result></response>';
    $pkRefetched = ShippingService::labelDocument($pkPrepaid, (int)($pkPrepaidRow['id'] ?? 0));
    assert_equals([false, 'Z4000000002', '', $pkPdf, base64_encode($pkPdf)], [
        isset($pkPrepaidSent['cod']), $pkPrepaidRow['awb'] ?? '', $pkPrepaidRow['label_data'] ?? null, $pkRefetched['body'] ?? '',
        (string)$pdo->query("SELECT label_data FROM shipping_labels WHERE id = " . (int)($pkPrepaidRow['id'] ?? 0))->fetchColumn(),
    ], 'Packeta label: a prepaid order sends no COD; a label PDF that failed is fetched again on download and kept');

    // Validate with Packeta: a dry run (packetAttributesValid) answering ok or with every refused attribute.
    $pkCalls = [];
    $pkValid = packetaValidateResult($pkCod, null);
    $pkAnswers['packetAttributesValid'] = $pkFault;
    $pkInvalid = packetaValidateResult($pkCod, null);
    unset($pkAnswers['packetAttributesValid']);
    assert_equals([true, false, true, ['packetAttributesValid', 'packetAttributesValid']], [
        $pkValid['ok'], $pkInvalid['ok'], str_contains($pkInvalid['message'], 'phone: Invalid phone number; addressId: Unknown branch'), array_column($pkCalls, 'method'),
    ], 'Packeta validate: the dry run reports success, or every attribute Packeta refused, and creates nothing');

    // Cancel: cancelPacket with the packet id; a parcel already handed in stays (CancelNotAllowedFault).
    $pkCalls = [];
    $pkCancelled = ShippingService::cancelLabel($pkPrepaid, 'packeta');
    $pkAnswers['cancelPacket'] = '<response><status>fault</status><fault>CancelNotAllowedFault</fault><string>Packet was already submitted</string></response>';
    $pkNotCancelled = '';
    try { ShippingService::cancelLabel($pkCod, 'packeta'); } catch (PacketaApiException $e) { $pkNotCancelled = $e->fault; }
    unset($pkAnswers['cancelPacket']);
    assert_equals(['cancelled', 'cancelled', true, 'CancelNotAllowedFault', 'created'], [
        $pkCancelled['status'] ?? '', (string)$pdo->query("SELECT status FROM shipping_labels WHERE order_id = {$pkPrepaid} ORDER BY id DESC LIMIT 1")->fetchColumn(),
        str_contains($pkCalls[0]['body'] ?? '', '<cancelPacket><apiPassword>' . $pkPassword . '</apiPassword><packetId>4000000002</packetId></cancelPacket>'),
        $pkNotCancelled, (string)$pdo->query("SELECT status FROM shipping_labels WHERE order_id = {$pkCod} ORDER BY id DESC LIMIT 1")->fetchColumn(),
    ], 'Packeta cancel: cancelPacket cancels a packet not yet handed in; one Packeta refuses to cancel stays active');
} catch (Throwable $e) {
    $pkFail('labels', $e);
}

// 5. Tracking: the job is queued at most every few hours and only while on; 7 delivers the order, 10 is flagged.
try {
    $pkAnswers['createPacket'] = $pkCreated('4000000003');
    $pkReturned = $pkManual('bank_transfer', 3);
    ShippingService::generateLabel($pkReturned, 'packeta');
    $pdo->exec("UPDATE orders SET status = 'shipped' WHERE id IN ({$pkCod}, {$pkReturned})");
    $pkQueue->pushed = [];
    $pkOff = PacketaTracking::enqueueIfDue($pkMarker, 1000000);
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'tracking' => '1']);
    $pkDue = [PacketaTracking::enqueueIfDue($pkMarker, 1000000), PacketaTracking::enqueueIfDue($pkMarker, 1000000 + 3600), PacketaTracking::enqueueIfDue($pkMarker, 1000000 + PacketaTracking::INTERVAL_SECONDS)];
    assert_equals([false, [true, false, true], [PacketaTracking::JOB, PacketaTracking::JOB]], [$pkOff, $pkDue, $pkQueue->pushed],
        'Packeta tracking: no job while off; once on, at most one job every few hours');
    $pkCodes = ['4000000001' => 4, '4000000003' => 10];
    $pkAnswers['packetStatus'] = static function (string $body) use (&$pkCodes): string {
        $id = preg_match('~<packetId>(\d+)</packetId>~', $body, $m) ? $m[1] : '';
        $code = $pkCodes[$id] ?? 999;
        return "<response><status>ok</status><result><dateTime>2026-11-30T10:00:{$code}</dateTime><statusCode>{$code}</statusCode><codeText>c{$code}</codeText><statusText>Status {$code}</statusText></result></response>";
    };
    $pkFirst = PacketaTracking::pollStore($pkAdapter);
    $pkLabelStatus = static fn(int $orderId): string => (string)$pdo->query("SELECT status FROM shipping_labels WHERE order_id = {$orderId} AND status <> 'cancelled' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $pkMid = [$pkLabelStatus($pkCod), (string)(Orders::byId($pkCod)['status'] ?? ''), $pkLabelStatus($pkReturned), IncidentMonitor::reportedForOrder('shipping.packeta_parcel_returned', $pkReturned)];
    $pkCodes['4000000001'] = 7;
    $pkSecond = PacketaTracking::pollStore($pkAdapter);
    $pkThird = PacketaTracking::pollStore($pkAdapter);
    assert_equals([['in_transit', 'shipped', 'failed', true], 'delivered', 'delivered', 'failed', 'shipped', 2, 1, 1, 0, 0], [
        $pkMid, $pkLabelStatus($pkCod), (string)(Orders::byId($pkCod)['status'] ?? ''), $pkLabelStatus($pkReturned), (string)(Orders::byId($pkReturned)['status'] ?? ''),
        $pkFirst['updated'], $pkFirst['flagged'], $pkSecond['updated'], $pkThird['updated'], $pkThird['flagged'],
    ], 'Packeta tracking: in transit is recorded, 7 delivers the label and the order, 10 (returned) ends the label as failed and is flagged once; final parcels are not asked again');
    $pkJob = PacketaTracking::handleJob();
    assert_true(array_key_exists('polled', $pkJob), 'Packeta tracking: the worker job polls every store');
} catch (Throwable $e) {
    $pkFail('tracking', $e);
}

// 6. Checkout widget: CSP only while on; a point checked against the feed, else with the widget validate endpoint.
try {
    $pkRate = ['carrier' => 'packeta', 'service_type' => 'pickup', 'method_code' => 'packeta'];
    $pkCspOff = Security::contentSecurityPolicy();
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'widget' => '1']);
    $pkCspOn = Security::contentSecurityPolicy();
    $pkDirective = static fn(string $csp, string $name): string => preg_match('~(?:^|; )' . $name . ' ([^;]*)~', $csp, $m) ? $m[1] : '';
    assert_equals([false, true, true, true, false], [
        str_contains($pkCspOff, 'widget.packeta.com'), str_contains($pkDirective($pkCspOn, 'script-src'), 'https://widget.packeta.com'),
        str_contains($pkDirective($pkCspOn, 'frame-src'), 'https://widget.packeta.com'), str_contains($pkDirective($pkCspOn, 'connect-src'), 'https://widget.packeta.com'),
        str_contains($pkDirective($pkCspOn, 'img-src') . $pkDirective($pkCspOn, 'form-action'), 'packeta'),
    ], 'Packeta widget: its host is allowed for scripts, frames and calls only while the widget is on');

    $pkCalls = [];
    $pkFromFeed = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '910001', ['weight_g' => 600]);
    // The live answer (recorded 2026-11-30): the address is nested under point.address, the point has no id.
    $pkAnswers['widget'] = '{"isValid":true,"point":{"name":"Z-BOX Bratislava Eurovea","address":{"street":"Pribinova 8","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk","group":"zbox"},"errors":[]}';
    $pkZbox = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '920002', ['weight_g' => 600, 'label' => 'shown label']);
    $pkRequest = json_decode((string)($pkCalls[0]['body'] ?? ''), true) ?: [];
    $pkAnswers['widget'] = '{"isValid":true,"point":{"id":"920003","name":"On vacation","error":"vacation"}}';
    $pkVacation = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '920003');
    $pkAnswers['widget'] = '{"isValid":false,"errors":[{"code":"InvalidVendor"}]}';
    $pkInvalidPoint = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '920004');
    $pkAnswers['widget'] = new RuntimeException('widget validate unreachable');
    $pkUnreachable = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '920005');
    $pkAnswers['widget'] = '{"isValid":true,"point":{"id":"920006"}}';
    $pkNameless = ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '920006', ['label' => "Z-BOX Ružinov\x07"]);
    assert_equals([
        '910001', null,
        ['id' => '920002', 'name' => 'Z-BOX Bratislava Eurovea', 'address' => 'Pribinova 8, 811 09 Bratislava', 'street' => 'Pribinova 8', 'city' => 'Bratislava', 'zip' => '811 09', 'country' => 'SK', 'group' => 'zbox'],
        [$pkKey, '920002', 'sk', 0.6, [['country' => 'sk'], ['country' => 'sk', 'group' => 'zbox']]],
        // R68 (review round 27, low): a nameless answer names the point "Packeta <id>", never the label the browser posted.
        'pickup_point_invalid', 'pickup_point_invalid', 'pickup_point_invalid', 'Packeta 920006', 'pickup_point_required',
        ['widget', 'widget', 'widget', 'widget', 'widget'],
    ], [
        $pkFromFeed['point']['id'] ?? '', $pkFromFeed['error'], $pkZbox['point'],
        [$pkRequest['apiKey'] ?? '', $pkRequest['point']['id'] ?? '', $pkRequest['options']['country'] ?? '', $pkRequest['options']['weight'] ?? null, $pkRequest['options']['vendors'] ?? null],
        $pkVacation['error'], $pkInvalidPoint['error'], $pkUnreachable['error'], $pkNameless['point']['name'] ?? '',
        ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '')['error'], array_column($pkCalls, 'method'),
    ], 'Packeta widget: a point of the stored feed needs no call; another (a Z-BOX) is checked with the validate endpoint and kept with its address; invalid, on vacation or unreachable is refused');

    // Cash on delivery to a Z-BOX only when the sender allows it. Live 2026-11-30: COD to a branch validated, to a Z-BOX
    // "COD cannot be entered for this pick-up point due to your sender's settings" — the shop took such an order anyway.
    Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $pkCheckout = static function (string $point, string $payment) use ($pdo): string {
        Cart::clear();
        Cart::add((int)$pdo->query("SELECT id FROM products WHERE sku = 'PKT-INT-BOOK'")->fetchColumn(), null, 1);
        $result = checkoutExecute(['name' => 'Ján Novák', 'email' => 'pk-zbox-' . bin2hex(random_bytes(3)) . '@example.test', 'phone' => '0905123456',
            'country' => 'SK', 'street' => 'Hlavná 9', 'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'packeta', 'payment_method' => $payment, 'pickup_point' => $point]);
        http_response_code(200);
        Cart::clear();
        return !empty($result['success']) ? 'ordered' : (string)($result['error_code'] ?? $result['error'] ?? 'other');
    };
    $pkAnswers['widget'] = '{"isValid":true,"point":{"name":"Z-BOX","address":{"street":"Landererova 12","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk","group":"zbox"},"errors":[]}';
    $pkCodRows = [$pkCheckout('920002', 'cod'), $pkCheckout('920002', 'bank_transfer'), $pkCheckout('910001', 'cod')];
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'widget' => '1', 'cod_zbox' => '1']);
    $pkCodRows[] = $pkCheckout('920002', 'cod');
    $pkCodRows[] = (bool)(PacketaSettings::raw()['cod_zbox'] ?? false);
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'widget' => '1']);
    I18n::setLocale('sk');
    $pkCodRows[] = I18n::t('checkout.error.cod_zbox') !== 'checkout.error.cod_zbox';
    I18n::setLocale('en');
    assert_equals(['checkout.error.cod_zbox', 'ordered', 'ordered', 'ordered', true, true], $pkCodRows,
        'Packeta: cash on delivery to a Z-BOX is refused at checkout unless "COD to Z-BOX" is on; prepaid to a Z-BOX and COD to a branch are ordered');

    // Without a stored feed the widget alone offers Packeta: the rate stays, a missing point asks to choose one.
    rename($pkFeed, $pkFeed . '.widget');
    $pkWidgetOnly = [$pkAdapter->pickupPointsListed('SK'), ShippingService::choosePickupPoint($pkRate, 'SK', '81101', '')['error'],
        in_array('packeta', array_column(ShippingService::calculateRates('SK', 600, 2490), 'carrier'), true)];
    rename($pkFeed . '.widget', $pkFeed);
    I18n::setLocale('sk');
    $pkView = CheckoutService::pickupView(ShippingService::calculateRates('SK', 600, 2490), $pkRate, 'SK', '81101', '920002', '', 1200, 'Z-BOX Eurovea — Pribinova 8');
    $pkWidget = $pkView['pickup_widget'] ?? [];
    $pkOptions = json_decode((string)($pkWidget['options_json'] ?? ''), true) ?: [];
    $pkHtml = Template::render('storefront/checkout', ['pickup_show' => true, 'pickup_widget' => $pkWidget, 't' => []]);
    I18n::setLocale('en');
    assert_equals([[true, 'pickup_point_required', true], $pkKey, PacketaSettings::WIDGET_LIBRARY, true, 'sk', 1.2, 'bareboneseshop', '920002', 'Z-BOX Eurovea — Pribinova 8', 'Vybrať výdajné miesto', true, true, true], [
        $pkWidgetOnly, $pkWidget['api_key'] ?? '', $pkWidget['library'] ?? '', in_array('packeta', explode(' ', (string)($pkWidget['methods'] ?? '')), true),
        $pkOptions['language'] ?? '', $pkOptions['weight'] ?? null, $pkOptions['appIdentity'] ?? '', $pkWidget['point'] ?? '', $pkWidget['chosen'] ?? '', $pkWidget['button_label'] ?? '',
        str_contains($pkHtml, 'data-packeta-widget') && str_contains($pkHtml, 'data-api-key="' . $pkKey . '"'),
        str_contains($pkHtml, 'name="pickup_point" value="920002" disabled data-packeta-point'),
        str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/assets/storefront.js'), 'window.Packeta.Widget.pick(box.dataset.apiKey'),
    ], 'Packeta widget: without a feed the widget offers Packeta; the checkout gets its key, library, options (language, weight, Z-BOX) and keeps the chosen point');

    // 7. Home delivery (packeta_home): carrier per country, the carrier list (weight, COD), phone at checkout, the packet to
    // the address with the carrier's own label. Answers as recorded live on 2026-11-30 (SK Home, CZ, AT Post, HU).
    $pkHome = Adapters::provider('shipping', 'packeta_home');
    ShippingService::setAdapters(['packeta' => $pkAdapter, 'packeta_home' => $pkHome]);
    // In the full suite an earlier scenario seeds this database's Packeta method after the migrations ran, so the
    // migration is applied here (a second run leaves a migrated price list alone).
    (require dirname(TEST_CLI_DIR) . '/migrations/20261201090000_packeta_home_delivery.php')->up($pdo, Db::driver() === 'sqlite');
    $pkMigrated = $pdo->query("SELECT active, adapter_class, supports_pickup FROM shipping_methods WHERE store_id = 'default' AND code = 'packeta_home'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $pkHomeCod = (bool)$pdo->query("SELECT 1 FROM payment_method_shipping WHERE store_id = 'default' AND method_code = 'cod' AND shipping_method_code = 'packeta_home'")->fetchColumn();
    $pkInactive = in_array('packeta_home', array_column(ShippingService::calculateRates('SK', 600, 2490), 'method_code'), true);
    assert_equals([[0, 'PacketaHomeShipping', 0], true, false],
        [[(int)($pkMigrated['active'] ?? -1), (string)($pkMigrated['adapter_class'] ?? ''), (int)($pkMigrated['supports_pickup'] ?? -1)], $pkHomeCod, $pkInactive],
        'Packeta home: the migration adds the method inactive (checkout unchanged until the merchant turns it on), COD goes with it as with Packeta');
    $pdo->exec("UPDATE shipping_methods SET active = 1 WHERE store_id = 'default' AND code = 'packeta_home'");

    $pkCarrierFeed = [
        ['id' => '131', 'name' => 'SK Packeta Home HD', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'true', 'separateHouseNumber' => 'false',
            'customsDeclarations' => 'false', 'requiresSize' => 'false', 'disallowsCod' => 'false', 'country' => 'sk', 'maxWeight' => '10'],
        ['id' => '106', 'name' => 'CZ Zásilkovna domů HD', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'true', 'disallowsCod' => 'false', 'country' => 'cz', 'maxWeight' => '15'],
        ['id' => '80', 'name' => 'AT Austrian Post HD', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'true', 'disallowsCod' => 'true', 'country' => 'at', 'maxWeight' => '30'],
        ['id' => '4159', 'name' => 'HU Doručení na adresu', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'false', 'disallowsCod' => 'false', 'country' => 'hu', 'maxWeight' => '20'],
        ['id' => '14052', 'name' => 'PL Polská pošta PP', 'available' => 'true', 'pickupPoints' => 'true', 'apiAllowed' => 'true', 'country' => 'pl', 'maxWeight' => '20'],
        ['id' => '13613', 'name' => 'DE Doručení na adresu', 'available' => 'false', 'pickupPoints' => 'false', 'country' => 'de', 'maxWeight' => '30'],
    ];
    $pkCarrierUrls = [];
    JsonHttpClient::setFixtureTransport(static function (string $method, string $url) use (&$pkCarrierUrls, $pkCarrierFeed): array {
        $pkCarrierUrls[] = $url;
        // Only SK's feed answers (as stored above): no other country's point file is written by this test.
        if (!str_contains($url, '/carrier/') && !str_contains($url, 'country=sk')) return ['status' => 503, 'body' => '{}'];
        return ['status' => 200, 'body' => json_encode(str_contains($url, '/carrier/') ? $pkCarrierFeed
            : [['id' => '910001', 'name' => 'PK Bratislava Hlavná', 'street' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '811 01', 'country' => 'sk', 'status' => ['statusId' => '1'], 'displayFrontend' => '1']])];
    });
    try {
        $pkSynced = OperationsTasks::refreshPickupPoints(true);
    } finally {
        JsonHttpClient::setFixtureTransport(null);
    }
    $pkCarrierUrl = array_values(array_filter($pkCarrierUrls, static fn(string $u): bool => str_contains($u, '/carrier/')))[0] ?? '';
    assert_equals([4, ['106', '131', '4159', '80'], true, false, true], [
        $pkSynced['carriers'] ?? null, (static function (array $ids): array { sort($ids, SORT_STRING); return $ids; })(array_map('strval', array_keys($pkHome->homeCarrierList()))),
        str_contains($pkCarrierUrl, '/v5/' . $pkKey . '/carrier/json'), $pkHome->homeCarrierList()['4159']['carrier_label'] ?? null, $pkHome->homeCarrierList()['131']['cod'] ?? null,
    ], 'Packeta home: the pick-up point refresh also stores the home-delivery carriers (available, no points) with weight, COD and label flags');

    assert_equals([true, false, false, true, false, false, false, true], [
        $pkHome->deliversTo('SK', 600, true), $pkHome->deliversTo('SK', 12000, false), $pkHome->deliversTo('AT', 600, true), $pkHome->deliversTo('AT', 600, false),
        $pkHome->deliversTo('DE', 600, false), $pkHome->deliversTo('FR', 600, false), $pkHome->deliversTo('PL', 600, false), $pkHome->deliversTo('HU', 600, true),
    ], 'Packeta home: a parcel goes only with a carrier for the country, within its weight, COD only where it takes it; a carrier gone from the list delivers nothing');
    $pkHomeRates = static fn(string $country, bool $cod): bool => in_array('packeta_home', array_column(ShippingService::calculateRates($country, 600, 2490, $cod), 'method_code'), true);
    assert_equals([true, true, true, false, true], [$pkHomeRates('SK', false), $pkHomeRates('SK', true), $pkHomeRates('AT', false), $pkHomeRates('AT', true), $pkHomeRates('HU', true)],
        'Packeta home: the store\'s own rates are offered where the carrier delivers; AT Post takes no cash on delivery, so COD to Austria is not offered');

    assert_equals([['Hlavná', '12'], ['Českomoravská', '2408/1a'], ['Andrássy út', '1'], ['Námestie SNP', ''], ['Ulica 9. mája', '14b'], ['Hlavná', '5']], [
        PacketaHomeShipping::splitStreet('Hlavná 12'), PacketaHomeShipping::splitStreet('Českomoravská 2408/1a'), PacketaHomeShipping::splitStreet('Andrássy út 1'),
        PacketaHomeShipping::splitStreet('Námestie SNP'), PacketaHomeShipping::splitStreet('Ulica 9. mája 14b'), PacketaHomeShipping::splitStreet('Hlavná, 5'),
    ], 'Packeta home: the house number is split off the street when it ends in one');
    assert_equals(['checkout.error.phone_required_home', null, 'checkout.error.phone_country_home', null, null, null], [
        $pkHome->checkoutError('SK', ''), $pkHome->checkoutError('SK', '+420 777 123 456'), $pkHome->checkoutError('HU', '+421 905 123 456'),
        $pkHome->checkoutError('HU', '+36 30 123 4567'), $pkHome->checkoutError('HU', '0036301234567'), $pkHome->checkoutError('HU', '06 30 123 4567'),
    ], 'Packeta home: checkout needs a phone; to Hungary an international number must be Hungarian (live: "requires a valid phone number of the destination country")');

    $pkHomeCheckout = static function (string $country, string $street, string $zip, string $phone, string $payment) use ($pdo): array {
        Cart::clear();
        Cart::add((int)$pdo->query("SELECT id FROM products WHERE sku = 'PKT-INT-BOOK'")->fetchColumn(), null, 1);
        $result = checkoutExecute(['name' => 'Ján Novák', 'email' => 'pk-home-' . bin2hex(random_bytes(3)) . '@example.test', 'phone' => $phone,
            'country' => $country, 'street' => $street, 'city' => $country === 'HU' ? 'Budapest' : 'Bratislava', 'zip' => $zip, 'shipping_method' => 'packeta_home', 'payment_method' => $payment]);
        http_response_code(200);
        Cart::clear();
        return [!empty($result['success']) ? 'ordered' : (string)($result['error_code'] ?? $result['error'] ?? 'other'), (int)($result['order_id'] ?? 0)];
    };
    [$pkNoPhone] = $pkHomeCheckout('SK', 'Hlavná 9', '81101', '', 'cod');
    [$pkForeign] = $pkHomeCheckout('HU', 'Andrássy út 1', '1061', '+421905123456', 'bank_transfer');
    [$pkSkHome, $pkSkOrder] = $pkHomeCheckout('SK', 'Hlavná 9', '811 01', '0905 123 456', 'cod');
    [$pkHuHome, $pkHuOrder] = $pkHomeCheckout('HU', 'Andrássy út 1', '1061', '+36 30 123 4567', 'bank_transfer');
    $pkSkSnapshot = json_decode((string)$pdo->query("SELECT shipping_rate_snapshot FROM orders WHERE id = {$pkSkOrder}")->fetchColumn(), true) ?: [];
    assert_equals(['checkout.error.phone_required_home', 'checkout.error.phone_country_home', 'ordered', 'ordered', 'packeta_home', 'packeta_home', null], [
        $pkNoPhone, $pkForeign, $pkSkHome, $pkHuHome, (string)$pdo->query("SELECT shipping_method FROM orders WHERE id = {$pkSkOrder}")->fetchColumn(),
        $pkSkSnapshot['carrier'] ?? '', $pkSkSnapshot['pickup_point'] ?? null,
    ], 'Packeta home: checkout refuses it without a phone (and a foreign phone to Hungary); with one the order is placed for home delivery, no pick-up point');

    $pkCourierPdf = "%PDF-1.7\n% carrier label\n";
    $pkCalls = [];
    $pkAnswers['createPacket'] = $pkCreated('4100000001');
    $pkAnswers['packetCourierNumber'] = '<response><status>ok</status><result>0293460958</result></response>';
    $pkAnswers['packetCourierLabelPdf'] = '<response><status>ok</status><result>' . base64_encode($pkCourierPdf) . '</result></response>';
    $pkHomeLabel = ShippingService::generateLabel($pkSkOrder, 'packeta_home');
    $pkHomeSent = $pkAttributes($pkCalls[0]['body'] ?? '');
    $pkHomeRow = $pdo->query("SELECT * FROM shipping_labels WHERE order_id = {$pkSkOrder} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    // R68 (review round 27, low): packetCourierNumberV2 first; an answer without a courier number falls back to packetCourierNumber.
    assert_equals([['createPacket', 'packetCourierNumberV2', 'packetCourierNumber', 'packetCourierLabelPdf'], '131', 'Hlavná', '9', 'Bratislava', '81101', true, 'Z4100000001', 'packeta_home', base64_encode($pkCourierPdf), true], [
        array_column($pkCalls, 'method'), $pkHomeSent['addressId'] ?? '', $pkHomeSent['street'] ?? '', $pkHomeSent['houseNumber'] ?? '', $pkHomeSent['city'] ?? '', $pkHomeSent['zip'] ?? '',
        isset($pkHomeSent['cod'], $pkHomeSent['phone']), $pkHomeLabel['awb'] ?? '', $pkHomeRow['carrier'] ?? '', $pkHomeRow['label_data'] ?? '',
        str_contains($pkCalls[3]['body'] ?? '', '<packetId>4100000001</packetId><courierNumber>0293460958</courierNumber>'),
    ], 'Packeta home: the packet goes to the country\'s carrier with street, house number, city and postal code; the label is the carrier\'s own (courier number, then its PDF)');
    $pkCalls = [];
    $pkAnswers['createPacket'] = $pkCreated('4100000002');
    ShippingService::generateLabel($pkHuOrder, 'packeta_home');
    $pkHuSent = $pkAttributes($pkCalls[0]['body'] ?? '');
    $pkHomeValid = packetaValidateResult($pkSkOrder, null);
    $pkValidSent = $pkAttributes($pkCalls[2]['body'] ?? '');
    assert_equals([['createPacket', 'packetLabelPdf', 'packetAttributesValid'], '4159', 'Andrássy út', '1', '+36301234567', false, true, '131'], [
        array_column($pkCalls, 'method'), $pkHuSent['addressId'] ?? '', $pkHuSent['street'] ?? '', $pkHuSent['houseNumber'] ?? '', $pkHuSent['phone'] ?? '', isset($pkHuSent['cod']),
        $pkHomeValid['ok'], $pkValidSent['addressId'] ?? '',
    ], 'Packeta home: a carrier without API labels gets Packeta\'s label; "Validate with Packeta" checks the home-delivery packet');

    $pdo->exec("UPDATE orders SET status = 'shipped' WHERE id = {$pkSkOrder}");
    $pkCodes['4100000001'] = 7;
    $pkCalls = [];
    PacketaTracking::pollStore($pkAdapter);
    $pkCalls = [];
    $pkHomeCancel = ShippingService::cancelLabel($pkHuOrder, 'packeta_home');
    assert_equals(['delivered', 'delivered', 'cancelled', true], [
        $pkLabelStatus($pkSkOrder), (string)(Orders::byId($pkSkOrder)['status'] ?? ''), $pkHomeCancel['status'] ?? '',
        str_contains($pkCalls[0]['body'] ?? '', '<cancelPacket><apiPassword>' . $pkPassword . '</apiPassword><packetId>4100000002</packetId></cancelPacket>'),
    ], 'Packeta home: tracking polls home-delivery packets too (7 delivers the order); cancelling cancels the packet at Packeta');

    [$pkHomeValues, $pkHomeErrors] = PacketaSettings::validate(['api_key' => $pkKey, 'home_carriers' => ['sk' => '131', 'AT' => '', 'HU' => 'x1']]);
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'widget' => '1', 'home_carriers' => ['SK' => '131', 'AT' => '']]);
    ob_start();
    renderPacketaSettings();
    $pkHomeForm = (string)ob_get_clean();
    $pkHomeKept = PacketaSettings::homeCarrier('SK');
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => 'PK test sender', 'label_format' => 'A6 on A4', 'widget' => '1']);
    assert_equals([['home_carriers' => 'home_carriers'], '131', '', '106', '131', true, true, true], [
        array_intersect_key($pkHomeErrors, ['home_carriers' => 1]), $pkHomeValues['home_carriers']['SK'] ?? '', $pkHomeValues['home_carriers']['AT'] ?? 'x',
        PacketaSettings::homeCarrier('CZ'), $pkHomeKept, PacketaSettings::homeCarrier('AT') === '',
        str_contains($pkHomeForm, 'name="home_carriers[SK]"') && str_contains($pkHomeForm, '<option value="131" selected>SK Packeta Home HD (131)</option>'),
        str_contains($pkHomeForm, '<select id="packeta-home-at" name="home_carriers[AT]">'),
    ], 'Packeta home settings: a carrier per country chosen from the stored list ("none" turns the country off), invalid ids refused, a save without the table keeps the choice');

    $pkHomeKeys = [];
    foreach (['en', 'sk', 'cs', 'de', 'pl', 'hu', 'es'] as $pkLang) {
        I18n::setLocale($pkLang);
        foreach (['carrier.packeta_home', 'carrier_name.packeta_home', 'methods.shipping.packeta_home', 'checkout.error.phone_required_home', 'checkout.error.phone_country_home',
            'admin.packeta.home_heading', 'admin.packeta.home_hint', 'admin.packeta.home_hint_no_list', 'admin.packeta.home_none', 'admin.packeta.error.home_carriers'] as $pkName) {
            if (I18n::t($pkName) === $pkName) $pkHomeKeys[] = "{$pkLang}:{$pkName}";
        }
    }
    I18n::setLocale('en');
    assert_equals([[], 'Packeta (home delivery)', 'https://tracking.packeta.com/en/Z4100000001'], [$pkHomeKeys, MethodLabels::carrier('packeta_home'),
        Fulfillment::trackingUrl('packeta_home', 'Z4100000001', null, 'en')],
        'Packeta home: every text exists in every language; the parcel has its carrier name and Packeta tracking link');
    $pdo->exec("UPDATE shipping_methods SET active = 0 WHERE store_id = 'default' AND code = 'packeta_home'");
    ShippingService::setAdapters(['packeta' => $pkAdapter]);

    // Doctor: connected; the widget on without a key warns and stays off.
    $pkConnected = array_column(Setup::packetaChecks(), 'status', 'name');
    packetaSettingsSave(['api_key' => $pkKey, 'sender' => '', 'label_format' => 'A6 on A4', 'widget' => '1']);
    assert_equals(['provider.packeta' => 'pass', 'provider.packeta_sender' => 'warn'], array_column(Setup::packetaChecks(), 'status', 'name'),
        'Packeta doctor: a connected account without the sender indication warns');
    packetaSettingsSave(['api_key' => '', 'clear_password' => '1', 'widget' => '1']);
    $pkWidgetNoKey = array_column(Setup::packetaChecks(), 'status', 'name');
    $pkTitles = [];
    foreach (['en', 'sk', 'cs', 'de', 'pl', 'hu', 'es'] as $pkLang) {
        I18n::setLocale($pkLang);
        foreach (['provider.packeta', 'provider.packeta_sender', 'provider.packeta_widget'] as $pkName) if (SetupChecklist::title($pkName) === null) $pkTitles[] = "{$pkLang}:{$pkName}";
    }
    I18n::setLocale('en');
    assert_equals([['provider.packeta' => 'pass'], ['provider.packeta' => 'info', 'provider.packeta_widget' => 'warn'], [], 'shipping', false, false],
        [$pkConnected, $pkWidgetNoKey, $pkTitles, SetupChecklist::fixPage('provider.packeta_sender'), PacketaSettings::widgetEnabled(), str_contains(Security::contentSecurityPolicy(), 'packeta')],
        'Packeta doctor: connected passes; the widget on without an API key warns (and stays off); every check has a title in every admin language');

    // Nothing of the API password reached the structured log.
    $pkLogText = is_file($pkLog) ? (string)file_get_contents($pkLog) : '';
    assert_true($pkLogText !== '' && !str_contains($pkLogText, $pkPassword) && str_contains($pkLogText, 'packeta.packet_created'),
        'Packeta: the structured log records packets and faults, never the API password');
} catch (Throwable $e) {
    $pkFail('widget and doctor', $e);
} finally {
    PacketaApi::setFixtureTransport(null);
    JobQueue::useBackend(null);
    $pkLogProp->setValue(null, $pkLogBefore);
    @unlink($pkLog);
    $pkAdaptersProp->setValue(null, $pkAdaptersBefore);
    @unlink($pkFeed);
    @unlink($pkPointsDir . '/carriers-home.json');
    if ($pkHadFeed && is_file($pkFeed . '.pk')) rename($pkFeed . '.pk', $pkFeed);
    foreach ($pkEnv as $pkName => [$pkValue, $pkEnvValue]) {
        putenv($pkValue === false ? $pkName : "{$pkName}={$pkValue}");
        if ($pkEnvValue !== null) $_ENV[$pkName] = $pkEnvValue;
    }
    @unlink($pkDir . '/' . PacketaSettings::FILE);
    @unlink($pkDir . '/' . OperationsSettings::FILE);
    @unlink($pkDir . '/packeta-tracking.last');
    @rmdir($pkDir);
    DataOverrides::setDirForTesting(null);
    PacketaSettings::forget();
    $_SESSION = $pkSession;
    $_POST = [];
    I18n::setLocale($pkLocale);
    Bootstrap::initStoreContext('/', '', 'default');
}

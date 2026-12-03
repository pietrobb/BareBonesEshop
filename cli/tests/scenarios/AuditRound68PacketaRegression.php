<?php
$pdo ??= test_commerce_fixture();

// R68 (review round 27): Packeta integration. All against the fixture transports — no request ever leaves the suite (the
// Packet API, the widget validate endpoint and every JSON feed are answered or refused here).
//  1 (medium) a label download after a GDPR erasure stored the erased name, address and phone again;
//  2 (medium) home delivery cut street and city at 64 characters (Packeta takes 32) instead of asking for a shorter form;
//  3 (medium) the house number was the last number of the street line ("Bratislavská 1, byt 4" → 4); separateHouseNumber unused;
//  4 (medium) cash on delivery to a point the validate answer named no group for, a point in another country, a manual
//    order's COD to a Z-BOX, and the checkout's payment methods after a Z-BOX was chosen;
//  5 (medium) an admin edit of the order lines asked the widget validate endpoint inside the stock transaction;
//  lows: label kind on reprint, packetCourierNumberV2, "Download label" of a shipped parcel, the tracking run's circuit
//    breaker, budget and 9 → 10, geolocation for the widget, the doctor and checkout without JavaScript, the browser's
//    point label, the EUR rates seeded into a non-EUR list, phone length and requiresPhone/requiresEmail, the docs.
echo "\n--- R68 Packeta: erasure, home address limits and house number, COD at points, no carrier call in a transaction, lows ---\n";
if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shipments.php';
if (!function_exists('pageShippingLabel')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/ShipmentLabels.php';
require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/PacketaAdmin.php';
if (!function_exists('apiPaymentMethods')) require_once dirname(TEST_CLI_DIR) . '/src/Http/ApiHandlers.php';

$r68Fail = static function (string $what, Throwable $e): void {
    assert_true(false, "R68 Packeta {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};
$r68Key = 'R68Key0123456789';
$r68Password = 'R68SecretPassword0123456789abcd';
$r68EnvNames = ['SHIP_PACKETA_API_KEY', 'SHIP_PACKETA_API_PASSWORD', 'SHIP_PACKETA_SENDER', 'SHIP_MOCK_LABELS', 'BBE_ADMIN_IDENTITY_KEY'];
$r68Env = [];
foreach ($r68EnvNames as $r68Name) {
    $r68Env[$r68Name] = [getenv($r68Name), $_ENV[$r68Name] ?? null];
    putenv($r68Name);
    unset($_ENV[$r68Name]);
}
putenv('BBE_ADMIN_IDENTITY_KEY=' . bin2hex(random_bytes(32)));
$r68Dir = test_fixture_path('r68-packeta-data');
@mkdir($r68Dir, 0750, true);
DataOverrides::setDirForTesting($r68Dir);
PacketaSettings::forget();
$r68Session = $_SESSION ?? [];
$r68Locale = I18n::locale();
$r68Get = $_GET;
$r68Method = $_SERVER['REQUEST_METHOD'] ?? null;
$r68AdaptersProp = new ReflectionProperty(ShippingService::class, 'adapters');
$r68AdaptersBefore = $r68AdaptersProp->getValue();
$r68Pk = Adapters::provider('shipping', 'packeta');
$r68Home = Adapters::provider('shipping', 'packeta_home');
ShippingService::setAdapters(['packeta' => $r68Pk, 'packeta_home' => $r68Home]);
$r68PointsDir = rtrim((string)(new ReflectionProperty($r68Pk, 'pointsDir'))->getValue($r68Pk), '/\\');
$r68Kept = [];
foreach (['branch-SK.json', 'carriers-home.json'] as $r68File) {
    if (is_file($r68PointsDir . '/' . $r68File)) {
        rename($r68PointsDir . '/' . $r68File, $r68PointsDir . '/' . $r68File . '.r68');
        $r68Kept[] = $r68File;
    }
}
$r68LogProp = new ReflectionProperty(Logger::class, 'config');
$r68LogBefore = $r68LogProp->getValue();
$r68LogFile = test_fixture_path('r68-packeta-log') . '.jsonl';
$r68LogProp->setValue(null, ['structured_log_file' => $r68LogFile]);
$r68HomeActive = $pdo->query("SELECT active FROM shipping_methods WHERE store_id = 'default' AND code = 'packeta_home'")->fetchColumn();

// The mock Packeta: every request is recorded (with whether a database transaction was open) and answered by method.
$r68Calls = [];
$r68Answers = [];
PacketaApi::setFixtureTransport(static function (string $url, string $body, array $headers, int $timeout) use (&$r68Calls, &$r68Answers): array {
    $method = str_contains($url, 'widget.packeta.com') ? 'widget' : (preg_match('~<(\w+)><apiPassword>~', $body, $m) ? $m[1] : '?');
    $r68Calls[] = ['method' => $method, 'body' => $body, 'tx' => Db::get()->inTransaction()];
    $answer = $r68Answers[$method] ?? ($method === 'widget' ? '{"isValid":false}' : '<response><status>ok</status></response>');
    if (is_callable($answer)) $answer = $answer($body);
    if ($answer instanceof Throwable) throw $answer;
    return ['status' => 200, 'body' => (string)$answer];
});
// No feed or other JSON integration is reached either.
JsonHttpClient::setFixtureTransport(static function (): array { throw new RuntimeException('R68: no network in the suite'); });
$r68Queue = new class implements QueueBackend {
    public function name(): string { return 'r68-probe'; }
    public function push(string $type, array $payload, int $priority = 5): string { return 'r68'; }
    public function pull(int $limit = 10): array { return []; }
    public function markProcessing(array $job): string { return ''; }
    public function complete(string $claim): void {}
    public function fail(string $claim, array $job, string $error): void {}
    public function extendLease(string $claim): bool { return true; }
    public function stats(): array { return []; }
    public function failures(int $limit = 20): array { return []; }
};
JobQueue::useBackend($r68Queue);
$r68Pdf = "%PDF-1.4\n% r68 label\n";
$r68PdfAnswer = '<response><status>ok</status><result>' . base64_encode($r68Pdf) . '</result></response>';
$r68Created = static fn(string $id): string => "<response><status>ok</status><result><id>{$id}</id><barcode>Z{$id}</barcode><barcodeText>Z {$id}</barcodeText></result></response>";
$r68Attributes = static function (string $body): array {
    $doc = new DOMDocument();
    if ($body === '' || !$doc->loadXML($body, LIBXML_NONET)) return [];
    $out = [];
    foreach ($doc->getElementsByTagName('packetAttributes')->item(0)?->childNodes ?? [] as $node) {
        if ($node instanceof DOMElement) $out[$node->nodeName] = $node->textContent;
    }
    return $out;
};
$r68Methods = static function () use (&$r68Calls): array { return array_column($r68Calls, 'method'); };
$r68Orders = [];
$r68Settings = static function (array $values): void {
    PacketaSettings::forget();
    $error = PacketaSettings::save(PacketaSettings::validate($values + ['api_key' => 'R68Key0123456789', 'api_password' => '', 'sender' => 'R68 sender', 'label_format' => 'A6 on A4'])[0], null, 'r68-test');
    if ($error !== null) throw new RuntimeException('R68: Packeta settings not saved: ' . $error);
    PacketaSettings::forget();
};

try {
    Bootstrap::initStoreContext('/', '', 'default');
    I18n::setLocale('en');
    $_SESSION = ['admin_role' => 'owner', 'admin_user' => 'r68-owner'];
    $r68Settings(['api_password' => $r68Password, 'widget' => '1', 'tracking' => '1', 'home_carriers' => ['SK' => '131', 'CZ' => '106', 'HU' => '4159']]);
    $r68Pk->storePickupPoints('SK', [['id' => '910001', 'name' => 'R68 Bratislava Hlavná', 'street' => 'Hlavná 1', 'city' => 'Bratislava',
        'zip' => '811 01', 'country' => 'sk', 'status' => ['statusId' => '1'], 'displayFrontend' => '1']]);
    $r68Home->storeCarriers([
        ['id' => '131', 'name' => 'SK Packeta Home HD', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'true', 'separateHouseNumber' => 'false',
            'requiresPhone' => 'true', 'requiresEmail' => 'false', 'disallowsCod' => 'false', 'country' => 'sk', 'maxWeight' => '10'],
        ['id' => '106', 'name' => 'CZ Zásilkovna domů HD', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'true', 'separateHouseNumber' => 'true',
            'requiresPhone' => 'false', 'requiresEmail' => 'true', 'disallowsCod' => 'false', 'country' => 'cz', 'maxWeight' => '15'],
        ['id' => '4159', 'name' => 'HU Doručení na adresu', 'available' => 'true', 'pickupPoints' => 'false', 'apiAllowed' => 'false', 'disallowsCod' => 'false', 'country' => 'hu', 'maxWeight' => '20'],
    ]);
    $r68Category = (int)$pdo->query("SELECT id FROM categories WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("INSERT INTO products (store_id, category_id, sku, slug, name, price, stock, status, weight_g) VALUES ('default', ?, 'R68PK-BOOK', 'r68pk-book', 'R68 Packeta Book', 2490, 80, 'active', 600)")
        ->execute([$r68Category ?: null]);
    $r68Warehouse = (int)$pdo->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($r68Warehouse > 0) $pdo->prepare("INSERT INTO warehouse_stock (warehouse_id, sku, qty, reserved) VALUES (?, 'R68PK-BOOK', 80, 0)")->execute([$r68Warehouse]);
    // In the full suite this database predates the label migrations (other scenarios apply them by hand): applied here,
    // each leaves a migrated table alone.
    foreach (['20261101130000_shipping_label_shipment', '20261101140000_shipment_cod_amount', '20261201090000_packeta_home_delivery', '20261202090000_packeta_label_kind'] as $r68Migration) {
        if (is_file(dirname(TEST_CLI_DIR) . "/migrations/{$r68Migration}.php")) (require dirname(TEST_CLI_DIR) . "/migrations/{$r68Migration}.php")->up($pdo, Db::driver() === 'sqlite');
    }
    Db::forgetSchema();
    $pdo->exec("UPDATE shipping_methods SET active = 1 WHERE store_id = 'default' AND code = 'packeta_home'");
} catch (Throwable $e) {
    $r68Fail('setup', $e);
}

$r68Checkout = static function (array $input) use ($pdo, &$r68Orders): array {
    Cart::clear();
    Cart::add((int)$pdo->query("SELECT id FROM products WHERE sku = 'R68PK-BOOK'")->fetchColumn(), null, 1);
    $result = checkoutExecute($input + ['name' => 'Ján Novák', 'email' => 'r68-' . bin2hex(random_bytes(3)) . '@example.test', 'phone' => '0905 123 456',
        'country' => 'SK', 'city' => 'Bratislava', 'zip' => '81101', 'payment_method' => 'bank_transfer']);
    http_response_code(200);
    Cart::clear();
    if (!empty($result['order_id'])) $r68Orders[] = (int)$result['order_id'];
    return [!empty($result['success']) ? 'ordered' : (string)($result['error_code'] ?? $result['error'] ?? 'other'), (int)($result['order_id'] ?? 0)];
};
$r68Manual = static function (array $buyer) use (&$r68Orders): array {
    $_SESSION['cart'] = [];
    $created = ManualOrder::create(ManualOrder::parseLines('R68PK-BOOK 1')['lines'], $buyer + ['name' => 'Ján Novák', 'email' => 'r68-m-' . bin2hex(random_bytes(3)) . '@example.test',
        'phone' => '0905 123 456', 'country' => 'SK', 'street' => 'Hlavná 9', 'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'packeta',
        'pickup_point' => '910001', 'payment_method' => 'bank_transfer', 'locale' => 'sk'], false);
    if (!empty($created['order_id'])) $r68Orders[] = (int)$created['order_id'];
    return [!empty($created['ok']) ? 'ordered' : (string)($created['error'] ?? 'other'), (int)($created['order_id'] ?? 0)];
};
$r68Label = static fn(int $orderId): array => $pdo->query("SELECT * FROM shipping_labels WHERE order_id = {$orderId} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];

// 3. The house number of real Slovak, Czech, Hungarian, Polish and Austrian address lines.
try {
    $r68Streets = [
        'Hlavná 12' => ['Hlavná', '12'], 'Českomoravská 2408/1a' => ['Českomoravská', '2408/1a'], 'Ulica 9. mája 14b' => ['Ulica 9. mája', '14b'],
        'Bratislavská 1, byt 4' => ['Bratislavská', '1'], 'Mierová 75, č.d. 12' => ['Mierová', '75'], 'Dolná 5 / 7' => ['Dolná', '5/7'],
        'Ul. 17. listopadu 1234/5' => ['Ul. 17. listopadu', '1234/5'], 'Lhota č.p. 12' => ['Lhota', '12'], 'Hlavná 12, 3. poschodie' => ['Hlavná', '12'],
        '1. mája 15 byt 3' => ['1. mája', '15'], 'Fő u. 12. 3/4' => ['Fő u.', '12'], 'ul. Długa 5 m. 4' => ['ul. Długa', '5'],
        'Hauptstraße 12/3/4' => ['Hauptstraße', '12/3/4'], 'Hlavná 12 A' => ['Hlavná', '12A'], 'Nám. SNP 12' => ['Nám. SNP', '12'],
        'Námestie SNP' => ['Námestie SNP', ''], 'Hlavná, 5' => ['Hlavná', '5'], 'Andrássy út 1' => ['Andrássy út', '1'],
    ];
    $r68Split = [];
    foreach (array_keys($r68Streets) as $r68Street) $r68Split[$r68Street] = PacketaHomeShipping::splitStreet($r68Street);
    assert_equals($r68Streets, $r68Split, 'R68 medium 3: the house number is the number right after the street name; a flat, door or floor after it is not ("Bratislavská 1, byt 4" → 1)');
    assert_equals([['Bratislavská', '1', 'byt 4'], ['Mierová', '75', 'č.d. 12'], ['ul. Długa', '5', 'm. 4']], method_exists('PacketaHomeShipping', 'parseStreet')
        ? [PacketaHomeShipping::parseStreet('Bratislavská 1, byt 4'), PacketaHomeShipping::parseStreet('Mierová 75, č.d. 12'), PacketaHomeShipping::parseStreet('ul. Długa 5 m. 4')] : [],
        'R68 medium 3: the flat, door or floor after the house number is kept apart (it goes to the packet note)');
} catch (Throwable $e) {
    $r68Fail('house number', $e);
}

// 2 + 3. Home delivery: checkout asks for an address Packeta takes; the label never cuts one; separateHouseNumber,
// requiresPhone/requiresEmail and the phone's length are honoured.
try {
    $r68Errors = [
        $r68Home->checkoutError('SK', '0905123456', ['street' => 'Ulica Generála Milana Rastislava Štefánika 12', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
        $r68Home->checkoutError('SK', '0905123456', ['street' => 'Hlavná 1', 'city' => 'Nové Mesto nad Váhom - Mnešice a okolie', 'name' => 'Ján Novák']),
        $r68Home->checkoutError('SK', '0905123456', ['street' => 'Hlavná 1', 'city' => 'Bratislava', 'name' => 'Maximilián-Alexander Bartolomej Konštantín Novák']),
        $r68Home->checkoutError('CZ', '', ['street' => 'Lhota', 'city' => 'Lhota', 'name' => 'Jan Novák']),
        $r68Home->checkoutError('CZ', '', ['street' => 'Lhota č.p. 12', 'city' => 'Lhota', 'name' => 'Jan Novák']),
        $r68Home->checkoutError('SK', '+421 905 123 456 7890', ['street' => 'Hlavná 1', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
        $r68Home->checkoutError('SK', '', ['street' => 'Hlavná 1', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
        $r68Home->checkoutError('SK', '0905 123 456', ['street' => 'Bratislavská 1, byt 4', 'city' => 'Bratislava', 'name' => 'Ján Novák']),
    ];
    assert_equals(['checkout.error.street_too_long_home', 'checkout.error.city_too_long_home', 'checkout.error.name_too_long_home', 'checkout.error.house_number_home', null,
        'checkout.error.phone_invalid_home', 'checkout.error.phone_required_home', null], $r68Errors,
        'R68 medium 2: home delivery refuses a street (without its number), town or name longer than Packeta takes, a carrier needing the house number apart gets one, a phone has at most 15 digits; a carrier that does not require the phone takes none');
    $r68List = $r68Home->homeCarrierList();
    assert_equals([true, false, false], [$r68List['106']['requires_email'] ?? null, $r68List['106']['requires_phone'] ?? null, $r68List['131']['requires_email'] ?? null],
        'R68 low: the carrier list keeps what each carrier requires of the recipient (requiresEmail, requiresPhone)');

    [$r68LongStreet] = $r68Checkout(['street' => 'Ulica Generála Milana Rastislava Štefánika 12', 'shipping_method' => 'packeta_home']);
    [$r68Placed, $r68HomeOrder] = $r68Checkout(['street' => 'Bratislavská 1, byt 4', 'shipping_method' => 'packeta_home']);
    assert_equals(['checkout.error.street_too_long_home', 'ordered'], [$r68LongStreet, $r68Placed],
        'R68 medium 2: the checkout asks for a shorter street for home delivery (was: taken, then cut on the label); a normal one is ordered');

    // The label: street and house number apart, the flat in the note; packetCourierNumberV2 names the carrier's tracking number.
    $r68Calls = [];
    $r68Answers['createPacket'] = $r68Created('4200000001');
    $r68Answers['packetCourierNumberV2'] = '<response><status>ok</status><result><courierNumber>0293460958</courierNumber><courierTrackingNumber>SKHD0293460958</courierTrackingNumber></result></response>';
    $r68Answers['packetCourierLabelPdf'] = $r68PdfAnswer;
    ShippingService::generateLabel($r68HomeOrder, 'packeta_home');
    $r68Sent = $r68Attributes($r68Calls[0]['body'] ?? '');
    $r68Row = $r68Label($r68HomeOrder);
    assert_equals([['createPacket', 'packetCourierNumberV2', 'packetCourierLabelPdf'], 'Bratislavská', '1', 'byt 4', 'courier', '0293460958', 'SKHD0293460958'], [
        $r68Methods(), $r68Sent['street'] ?? '', $r68Sent['houseNumber'] ?? '', $r68Sent['note'] ?? '', $r68Row['label_kind'] ?? null, $r68Row['courier_number'] ?? null, $r68Row['courier_tracking'] ?? null,
    ], 'R68 medium 3 / low: "Bratislavská 1, byt 4" goes as street, house number 1 and the flat as note; the courier number (packetCourierNumberV2) and the carrier\'s tracking number are kept with the label');

    // An order placed before the check (its address too long) is refused on the label, nothing is sent to Packeta.
    [, $r68OldOrder] = $r68Checkout(['street' => 'Hlavná 3', 'shipping_method' => 'packeta_home']);
    $r68Address = json_decode((string)$pdo->query("SELECT shipping_addr FROM orders WHERE id = {$r68OldOrder}")->fetchColumn(), true) ?: [];
    $r68Address['street'] = 'Ulica Generála Milana Rastislava Štefánika 12';
    $pdo->prepare('UPDATE orders SET shipping_addr = ? WHERE id = ?')->execute([json_encode($r68Address, JSON_UNESCAPED_UNICODE), $r68OldOrder]);
    $r68Answers['createPacket'] = $r68Created('4200000099');
    $r68Calls = [];
    $r68Refused = '';
    try {
        ShippingService::generateLabel($r68OldOrder, 'packeta_home');
    } catch (PacketaApiException $e) {
        $r68Refused = $e->fault . ': ' . $e->getMessage();
    }
    assert_true(str_starts_with($r68Refused, 'AddressInvalid') && str_contains($r68Refused, 'street') && str_contains($r68Refused, 'at most 32') && $r68Calls === []
        && $r68Label($r68OldOrder) === [], 'R68 medium 2: a delivery address beyond Packeta\'s limits is refused on the label with what to correct, never cut and sent (' . $r68Refused . ')');

    // Hungary: a carrier without API labels gets Packeta's label, and a reprint asks for that kind again.
    [$r68HuPlaced, $r68HuOrder] = $r68Checkout(['country' => 'HU', 'street' => 'Andrássy út 1', 'city' => 'Budapest', 'zip' => '1061', 'phone' => '+36 30 123 4567', 'shipping_method' => 'packeta_home']);
    $r68Answers['createPacket'] = $r68Created('4200000002');
    $r68Answers['packetLabelPdf'] = $r68PdfAnswer;
    ShippingService::generateLabel($r68HuOrder, 'packeta_home');
    $r68HuRow = $r68Label($r68HuOrder);
    $pdo->exec("UPDATE shipping_labels SET label_data = '' WHERE id = " . (int)($r68HuRow['id'] ?? 0));
    $r68Calls = [];
    $r68Reprint = ShippingService::labelDocument($r68HuOrder, (int)($r68HuRow['id'] ?? 0));
    assert_equals(['ordered', 'packeta', ['packetLabelPdf'], $r68Pdf], [$r68HuPlaced, $r68HuRow['label_kind'] ?? null, $r68Methods(), $r68Reprint['body'] ?? null],
        'R68 low: the label kind is stored; a reprint of a carrier without API labels fetches Packeta\'s label again (was: always the carrier\'s)');
} catch (Throwable $e) {
    $r68Fail('home delivery', $e);
}

// 1. GDPR: a label download after the erasure prints the label but does not store the erased data again.
try {
    $r68GdprEmail = 'r68-gdpr-' . bin2hex(random_bytes(3)) . '@example.test';
    [$r68GdprPlaced, $r68GdprOrder] = $r68Manual(['email' => $r68GdprEmail]);
    $r68Answers['createPacket'] = $r68Created('4200000010');
    $r68Answers['packetLabelPdf'] = $r68PdfAnswer;
    ShippingService::generateLabel($r68GdprOrder, 'packeta');
    $r68GdprLabel = $r68Label($r68GdprOrder);
    GdprService::anonymizeGuest($r68GdprEmail, 'r68-test');
    $r68Erased = (string)$pdo->query('SELECT label_data FROM shipping_labels WHERE id = ' . (int)($r68GdprLabel['id'] ?? 0))->fetchColumn();
    $r68Calls = [];
    $r68Printed = ShippingService::labelDocument($r68GdprOrder, (int)($r68GdprLabel['id'] ?? 0));
    $r68After = (string)$pdo->query('SELECT label_data FROM shipping_labels WHERE id = ' . (int)($r68GdprLabel['id'] ?? 0))->fetchColumn();
    assert_equals(['ordered', true, '', $r68Pdf, ['packetLabelPdf'], ''], [$r68GdprPlaced, ($r68GdprLabel['label_data'] ?? '') !== '', $r68Erased, $r68Printed['body'] ?? null, $r68Methods(), $r68After],
        'R68 medium 1: after the customer\'s erasure the label is fetched and printed, but its personal data is not stored on the order again');
} catch (Throwable $e) {
    $r68Fail('GDPR label', $e);
}

// 4. Cash on delivery at widget points: no group in the answer = unknown kind; another country; an id that differs;
// a manual order to a Z-BOX; the checkout's payment methods once a Z-BOX is chosen.
try {
    $r68Rate = ['carrier' => 'packeta', 'service_type' => 'pickup', 'method_code' => 'packeta'];
    $r68Answers['widget'] = '{"isValid":true,"point":{"name":"R68 Box","address":{"street":"Mlynská 1","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk"},"errors":[]}';
    [$r68UnknownCod] = $r68Checkout(['street' => 'Hlavná 9', 'shipping_method' => 'packeta', 'pickup_point' => '920101', 'payment_method' => 'cod']);
    [$r68UnknownPrepaid] = $r68Checkout(['street' => 'Hlavná 9', 'shipping_method' => 'packeta', 'pickup_point' => '920101']);
    $r68Answers['widget'] = '{"isValid":true,"point":{"name":"R68 Branch","address":{"street":"Mlynská 2","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk","group":""},"errors":[]}';
    [$r68BranchCod] = $r68Checkout(['street' => 'Hlavná 9', 'shipping_method' => 'packeta', 'pickup_point' => '920102', 'payment_method' => 'cod']);
    $r68Answers['widget'] = '{"isValid":true,"point":{"name":"R68 Praha","address":{"street":"Na Příkopě 1","city":"Praha","zip":"110 00","country":"cz"},"country":"cz","group":""},"errors":[]}';
    $r68Foreign = ShippingService::choosePickupPoint($r68Rate, 'SK', '81101', '920103');
    $r68Answers['widget'] = '{"isValid":true,"point":{"id":"920999","name":"R68 Other"}}';
    $r68OtherId = ShippingService::choosePickupPoint($r68Rate, 'SK', '81101', '920104');
    $r68Answers['widget'] = '{"isValid":true,"point":{"id":"920105"}}';
    $r68Nameless = ShippingService::choosePickupPoint($r68Rate, 'SK', '81101', '920105', ['weight_g' => 600, 'label' => 'Shopper typed this']);
    assert_equals(['checkout.error.cod_point_unknown', 'ordered', 'ordered', 'pickup_point_invalid', 'pickup_point_invalid', 'Packeta 920105'],
        [$r68UnknownCod, $r68UnknownPrepaid, $r68BranchCod, $r68Foreign['error'], $r68OtherId['error'], $r68Nameless['point']['name'] ?? ''],
        'R68 medium 4 / low: no COD to a point of unknown kind (prepaid is fine, a named branch takes COD); a point in another country or with another id is refused; a nameless point is "Packeta <id>", never the browser\'s label');

    $r68Answers['widget'] = '{"isValid":true,"point":{"name":"R68 Z-BOX","address":{"street":"Mlynská 3","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk","group":"zbox"},"errors":[]}';
    [$r68ManualZbox] = $r68Manual(['pickup_point' => '920106', 'payment_method' => 'cod']);
    [$r68ManualZboxPrepaid] = $r68Manual(['pickup_point' => '920106']);
    assert_equals(['checkout.error.cod_zbox', 'ordered'], [$r68ManualZbox, $r68ManualZboxPrepaid], 'R68 medium 4: a manual order sends no COD to a Z-BOX either (as checkout)');

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $r68Payments = static function (array $extra): array {
        $_GET = ['country' => 'SK', 'currency' => 'eur', 'amount' => '3000', 'shipping' => '299', 'shipping_method' => 'packeta'] + $extra;
        return array_values(array_map('strval', array_column(apiPaymentMethods()['methods'] ?? [], 'code')));
    };
    $r68AllMethods = $r68Payments([]);
    $r68ZboxMethods = $r68Payments(['pickup_group' => 'zbox']);
    $r68Js = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/assets/storefront.js');
    $r68Callback = preg_match('~window\.Packeta\.Widget\.pick\((.*?)\}, options\);~s', $r68Js, $r68M) ? $r68M[1] : '';
    assert_equals([true, false, true, true], [in_array('cod', $r68AllMethods, true), in_array('cod', $r68ZboxMethods, true),
        str_contains($r68Callback, 'refreshCheckoutPayments('), str_contains($r68Js, 'params.pickup_group')],
        'R68 low: once a Z-BOX is chosen in the widget the checkout refreshes its payment methods and offers no cash on delivery there');
} catch (Throwable $e) {
    $r68Fail('COD at points', $e);
} finally {
    $_GET = $r68Get;
}

// 5. An admin edit of the lines keeps the order's point as checked: no carrier call inside the stock transaction.
try {
    $r68Answers['widget'] = '{"isValid":true,"point":{"name":"R68 Edit Box","address":{"street":"Mlynská 4","city":"Bratislava","zip":"811 09","country":"sk"},"country":"sk","group":"zbox"},"errors":[]}';
    [$r68EditPlaced, $r68EditOrder] = $r68Checkout(['street' => 'Hlavná 9', 'shipping_method' => 'packeta', 'pickup_point' => '920201']);
    $r68Calls = [];
    $r68Edit = ManualOrder::editItems($r68EditOrder, ManualOrder::parseLines('R68PK-BOOK 2')['lines']);
    $r68EditCalls = $r68Calls;
    $r68Snapshot = json_decode((string)$pdo->query("SELECT shipping_rate_snapshot FROM orders WHERE id = {$r68EditOrder}")->fetchColumn(), true) ?: [];
    $r68Guard = '';
    $pdo->beginTransaction();
    try {
        ShippingService::choosePickupPoint(['carrier' => 'packeta', 'service_type' => 'pickup', 'method_code' => 'packeta'], 'SK', '81101', '920202');
    } catch (LogicException $e) {
        $r68Guard = $e->getMessage();
    } finally {
        $pdo->rollBack();
    }
    assert_equals(['ordered', true, [], '920201', 'zbox', 2], [$r68EditPlaced, !empty($r68Edit['ok']), array_column($r68EditCalls, 'method'),
        (string)($r68Snapshot['pickup_point']['id'] ?? ''), (string)($r68Snapshot['pickup_point']['group'] ?? ''),
        (int)$pdo->query("SELECT SUM(quantity) FROM order_items WHERE order_id = {$r68EditOrder}")->fetchColumn()],
        'R68 medium 5: editing the lines keeps the point checked at order time; the widget validate endpoint is not called inside the edit\'s stock transaction');
    assert_true(str_contains($r68Guard, 'outside a transaction'), 'R68 medium 5: a point check that would call the carrier inside a transaction is refused, as labels are (' . $r68Guard . ')');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $r68Fail('edit without carrier call', $e);
}

// Low: "Download label" for a parcel that has shipped.
try {
    [, $r68ShipOrder] = $r68Manual([]);
    $pdo->exec("UPDATE orders SET status = 'paid', payment_status = 'paid' WHERE id = {$r68ShipOrder}");
    $r68Group = Fulfillment::shippable($r68ShipOrder)[0] ?? ['warehouse_id' => null, 'lines' => []];
    $r68Lines = array_map(static fn(array $l): array => ['order_item_id' => $l['order_item_id'], 'sku' => $l['sku'], 'quantity' => $l['remaining']], $r68Group['lines']);
    $r68Shipment = Fulfillment::createShipment($r68ShipOrder, $r68Group['warehouse_id'], $r68Lines, 'r68-ship-' . $r68ShipOrder);
    $r68Answers['createPacket'] = $r68Created('4200000020');
    ShippingService::generateLabel($r68ShipOrder, 'packeta', $r68Shipment);
    Fulfillment::ship($r68Shipment, 'packeta', 'Z4200000020');
    ob_start();
    renderOrderShipments(Orders::byId($r68ShipOrder) ?? []);
    $r68Html = (string)ob_get_clean();
    $r68Row = preg_match('~<tr data-shipment="' . $r68Shipment . '">(.*?)</tr>~s', $r68Html, $r68M) ? $r68M[1] : '';
    assert_true(str_contains($r68Row, 'data-label-download') && str_contains($r68Row, 'Z4200000020') && str_contains($r68Row, 'badge-shipped'),
        'R68 low: a shipped parcel still offers "Download label" (was: only while planned)');
} catch (Throwable $e) {
    if (ob_get_level() > 0 && isset($r68Html) === false) @ob_end_clean();
    $r68Fail('download of a shipped label', $e);
}

// Low: the tracking run stops after consecutive failures and when its time is up; 9 "posted back" is polled until 10.
try {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R68 Track', 'r68-track@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R68-TRACK-' . bin2hex(random_bytes(3))]);
    $r68TrackOrder = (int)$pdo->lastInsertId();
    $r68Orders[] = $r68TrackOrder;
    for ($i = 1; $i <= 7; $i++) {
        $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data) VALUES (?, 'default', 'packeta', ?, 'created', '')")
            ->execute([$r68TrackOrder, 'Z43000000' . str_pad((string)$i, 2, '0', STR_PAD_LEFT)]);
    }
    $r68Answers['packetStatus'] = new RuntimeException('connection timed out');
    $r68Calls = [];
    $r68Broken = PacketaTracking::pollStore($r68Pk);
    $r68BrokenCalls = count($r68Calls);
    $r68Run = ['deadline' => microtime(true) - 1, 'failures' => 0, 'stopped' => false];
    $r68Calls = [];
    $r68Late = PacketaTracking::pollStore($r68Pk, 100, $r68Run);
    $r68LateCalls = count($r68Calls);
    // Counted as calls to Packeta: an earlier scenario's label with a non-Packeta AWB fails before the transport, and
    // since R69 (review round 28, low) such a fault of one parcel does not count towards the 5 (it was polled, so not 'polled').
    assert_equals([5, true, 0, true], [$r68BrokenCalls, $r68Broken['stopped'] ?? null, $r68LateCalls, $r68Run['stopped']],
        'R68 low: the tracking run stops after 5 consecutive failed calls (was: every parcel waited its timeout) and once its time budget is spent');

    $r68Codes = ['4300000001' => 9];
    $r68Answers['packetStatus'] = static function (string $body) use (&$r68Codes): string {
        $id = preg_match('~<packetId>(\d+)</packetId>~', $body, $m) ? $m[1] : '';
        $code = $r68Codes[$id] ?? 999;
        return "<response><status>ok</status><result><dateTime>2026-12-01T10:00:{$code}</dateTime><statusCode>{$code}</statusCode><statusText>Status {$code}</statusText><isReturning>" . ($code === 9 ? '1' : '0') . '</isReturning></result></response>';
    };
    PacketaTracking::pollStore($r68Pk);
    $r68Status9 = [(string)$pdo->query("SELECT status FROM shipping_labels WHERE awb = 'Z4300000001'")->fetchColumn(), IncidentMonitor::reportedForOrder('shipping.packeta_parcel_returning', $r68TrackOrder),
        IncidentMonitor::reportedForOrder('shipping.packeta_parcel_returned', $r68TrackOrder)];
    $r68Codes['4300000001'] = 10;
    $r68Calls = [];
    $r68Second = PacketaTracking::pollStore($r68Pk);
    $r68Asked = in_array(true, array_map(static fn(array $c): bool => str_contains($c['body'], '<packetId>4300000001</packetId>'), $r68Calls), true);
    $r68Calls = [];
    $r68Third = PacketaTracking::pollStore($r68Pk);
    $r68AskedAgain = in_array(true, array_map(static fn(array $c): bool => str_contains($c['body'], '<packetId>4300000001</packetId>'), $r68Calls), true);
    assert_equals([['failed', true, false], true, true, 1, false], [$r68Status9, $r68Asked, IncidentMonitor::reportedForOrder('shipping.packeta_parcel_returned', $r68TrackOrder),
        $r68Second['flagged'] ?? null, $r68AskedAgain],
        'R68 low: a parcel posted back (9) is flagged and still polled; returned (10) is flagged once and then final');
} catch (Throwable $e) {
    $r68Fail('tracking run', $e);
} finally {
    unset($r68Answers['packetStatus']);
}

// R71 (review round 30, low 16): Packeta lows — a status that cannot be applied still reports its incident; the pick-up
// point refresh is a queued job, not inline in the worker; a failing feed or tracking is alerted; the pick-up block hides
// under an address delivery; every Packeta incident has a hint and the alert names the order and the parcel.
$r71Ctx = StoreContext::current();
$r71CtxProp = new ReflectionProperty(StoreContext::class, 'config');
$r71CtxBefore = $r71CtxProp->getValue($r71Ctx);
$r71Ops = OperationsSettings::raw();
try {
    $r71Number = 'R71-PK-' . bin2hex(random_bytes(3));
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R71 Track', 'r71-track@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute([$r71Number]);
    $r71Order = (int)$pdo->lastInsertId();
    $r68Orders[] = $r71Order;
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data) VALUES (?, 'default', 'packeta', 'Z4471160001', 'created', '')")->execute([$r71Order]);
    $r68Answers['packetStatus'] = static function (string $body): string {
        $code = str_contains($body, '<packetId>4471160001</packetId>') ? 11 : 999;
        return "<response><status>ok</status><result><dateTime>2026-12-03T10:00:00</dateTime><statusCode>{$code}</statusCode><statusText>Status {$code}</statusText><isReturning>0</isReturning></result></response>";
    };
    // The store may not apply shipping updates right now: applyPolledTracking throws for this parcel.
    $r71CtxProp->setValue($r71Ctx, ['permissions' => ['orders']] + $r71CtxBefore);
    $r71Threw = '';
    try {
        PacketaTracking::pollStore($r68Pk);
    } catch (Throwable $e) {
        $r71Threw = get_class($e);
    } finally {
        $r71CtxProp->setValue($r71Ctx, $r71CtxBefore);
    }
    $r71First = [IncidentMonitor::reportedForOrder('shipping.packeta_parcel_cancelled', $r71Order), (string)$pdo->query("SELECT status FROM shipping_labels WHERE awb = 'Z4471160001'")->fetchColumn()];
    PacketaTracking::pollStore($r68Pk);
    assert_equals(['', [true, 'created'], 'failed', true], [$r71Threw, $r71First, (string)$pdo->query("SELECT status FROM shipping_labels WHERE awb = 'Z4471160001'")->fetchColumn(),
        IncidentMonitor::reportedForOrder('shipping.packeta_parcel_cancelled', $r71Order)],
        'R71 low 16: a cancelled parcel whose status cannot be applied is still reported and the run goes on; the next run applies the status (was: the exception ended the run after the code was stored, so the incident was never raised)');

    $r71Context = json_decode((string)$pdo->query("SELECT context_json FROM operational_incidents WHERE code = 'shipping.packeta_parcel_cancelled' AND store_id = 'default' ORDER BY occurred_at DESC LIMIT 1")->fetchColumn(), true) ?: [];
    $r71Latest = method_exists(IncidentMonitor::class, 'latestReference')
        ? (new ReflectionMethod(IncidentMonitor::class, 'latestReference'))->invoke(null, 'default', 'shipping.packeta_parcel_cancelled') : [];
    $r71Incident = ['code' => 'shipping.packeta_parcel_cancelled', 'phase' => 'shipping', 'severity' => 'warning', 'store_id' => 'default', 'count' => 1,
        'occurred_at' => '2026-12-03T10:00:00+00:00', 'correlation_id' => 'r71', 'hint' => ''] + $r71Latest;
    $r71Mail = (string)(MailService::render('merchant_incident', 'sk', $r71Incident)['html'] ?? '');
    $r71Telegram = TelegramNotifier::incidentText($r71Incident, 'R71');
    assert_equals([$r71Number, 'Z4471160001', ['order_number' => $r71Number, 'awb' => 'Z4471160001'], true, true],
        [$r71Context['order_number'] ?? null, $r71Context['awb'] ?? null, $r71Latest,
            str_contains($r71Mail, 'Objednávka: ' . $r71Number) && str_contains($r71Mail, 'Zásielka: Z4471160001'),
            str_contains($r71Telegram, 'Order: ' . $r71Number) && str_contains($r71Telegram, 'Parcel: Z4471160001')],
        'R71 low 16: the parcel incident keeps the order and parcel number, and the alert e-mail and Telegram message name them (was: the code only)');

    $r71Missing = [];
    foreach (['en', 'sk', 'cs', 'de', 'es', 'hu', 'pl'] as $r71Lang) {
        foreach (array_merge(array_map(static fn(string $f): string => 'shipping.packeta_parcel_' . $f, array_unique(array_values(PacketaTracking::FLAGGED))),
            ['shipping.packeta_parcel_unknown', 'shipping.packeta_tracking_unavailable', 'shipping.packeta_feed_failed']) as $r71Code) {
            if (IncidentMonitor::hint($r71Code, $r71Lang) === '') $r71Missing[] = "{$r71Lang}:{$r71Code}";
        }
    }
    $r71Threshold = new ReflectionMethod(IncidentMonitor::class, 'digestThreshold');
    $r71Cfg = ['checkout_failures' => 5, 'browser_errors' => 5];
    assert_equals([[], 1, 1], [$r71Missing, $r71Threshold->invoke(null, 'shipping.packeta_tracking_unavailable', $r71Cfg), $r71Threshold->invoke(null, 'shipping.packeta_feed_failed', $r71Cfg)],
        'R71 low 16: every Packeta incident has a hint in every language, and Packeta tracking or the feed failing is alerted at once (was: dashboard only, no hint)');

    // The feed: queued once due (not downloaded in the worker run), and a failed download raises an incident.
    $r71Probe = new class implements QueueBackend {
        public array $pushed = [];
        public function name(): string { return 'r71-probe'; }
        public function push(string $type, array $payload, int $priority = 5): string { $this->pushed[] = $type; return 'r71'; }
        public function pull(int $limit = 10): array { return []; }
        public function markProcessing(array $job): string { return ''; }
        public function complete(string $claim): void {}
        public function fail(string $claim, array $job, string $error): void {}
        public function extendLease(string $claim): bool { return true; }
        public function stats(): array { return []; }
        public function failures(int $limit = 20): array { return []; }
    };
    JobQueue::useBackend($r71Probe);
    OperationsSettings::save(['packeta_synced_at' => 0]);
    $r71Queued = method_exists(OperationsTasks::class, 'enqueuePickupPointsIfDue') ? [OperationsTasks::enqueuePickupPointsIfDue(), OperationsTasks::enqueuePickupPointsIfDue()] : [];
    $r71Worker = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/cli/worker.php');
    $r71FeedBefore = (int)$pdo->query("SELECT COUNT(*) FROM operational_incidents WHERE code = 'shipping.packeta_feed_failed'")->fetchColumn();
    $r71Feed = OperationsTasks::refreshPickupPoints(true);
    $r71FeedAfter = (int)$pdo->query("SELECT COUNT(*) FROM operational_incidents WHERE code = 'shipping.packeta_feed_failed'")->fetchColumn();
    assert_equals([[true, false], ['packeta_pickup_points'], false, true, true, true],
        [$r71Queued, $r71Probe->pushed, str_contains($r71Worker, 'OperationsTasks::refreshPickupPoints('), str_contains($r71Worker, 'OperationsTasks::PACKETA_POINTS_JOB =>'),
            in_array(true, array_map('is_string', $r71Feed ?? []), true), $r71FeedAfter > $r71FeedBefore],
        'R71 low 16: the worker queues the pick-up point refresh once due (was: downloaded inline, every feed waiting its timeout before the queued jobs), and a failed feed raises an incident (was: only logged)');

    $r71Pickup = ['carrier' => 'packeta', 'service_type' => 'pickup', 'method_code' => 'packeta'];
    $r71Home = ['carrier' => 'packeta_home', 'service_type' => 'home', 'method_code' => 'packeta_home'];
    $r71Page = Template::render('storefront/checkout', CheckoutService::pickupView([$r71Pickup, $r71Home], $r71Home, 'SK', '81101', '', '', 600) + ['t' => []]);
    $r71Js = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/themes/default/assets/storefront.js');
    assert_equals([true, true], [str_contains($r71Page, 'id="pickup-point" data-pickup-methods="packeta"'),
        str_contains($r71Js, "block.hidden = !!checked && !block.dataset.pickupMethods.split(' ').includes(checked.value)")],
        'R71 low 16: the pick-up point block names the methods delivering to a point and the storefront hides it under an address delivery (was: its label and refresh button stayed)');
} catch (Throwable $e) {
    $r68Fail('R71 low 16', $e);
} finally {
    $r71CtxProp->setValue($r71Ctx, $r71CtxBefore);
    JobQueue::useBackend($r68Queue);
    OperationsSettings::save(['packeta_synced_at' => (int)($r71Ops['packeta_synced_at'] ?? 0), 'packeta_result' => $r71Ops['packeta_result'] ?? []]);
    $pdo->exec("UPDATE shipping_labels SET status = 'cancelled' WHERE awb = 'Z4471160001'");
    unset($r68Answers['packetStatus']);
}

// Lows: geolocation for the widget, the doctor and the checkout without JavaScript, the corrective migration, the docs.
try {
    $r68Geo = [method_exists('PacketaSettings', 'geolocationPolicy') ? PacketaSettings::geolocationPolicy() : 'missing'];
    $r68Settings(['widget' => '']);
    $r68Geo[] = method_exists('PacketaSettings', 'geolocationPolicy') ? PacketaSettings::geolocationPolicy() : 'missing';
    $r68Settings(['widget' => '1']);
    assert_equals(['("https://widget.packeta.com")', '()', true], [$r68Geo[0], $r68Geo[1], str_contains((string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Security.php'), 'geolocation=\' . PacketaSettings::geolocationPolicy()')],
        'R68 low: Permissions-Policy lets only Packeta\'s widget frame ask for the location, and only while the widget is on');

    rename($r68PointsDir . '/branch-SK.json', $r68PointsDir . '/branch-SK.json.r68tmp');
    try {
        $r68Doctor = Setup::pickupFeedCheck($pdo) ?? [];
        $r68Rate = ['carrier' => 'packeta', 'service_type' => 'pickup', 'method_code' => 'packeta'];
        $r68View = CheckoutService::pickupView([$r68Rate], $r68Rate, 'SK', '81101', '', '', 600);
        $r68Page = Template::render('storefront/checkout', $r68View + ['t' => []]);
    } finally {
        rename($r68PointsDir . '/branch-SK.json.r68tmp', $r68PointsDir . '/branch-SK.json');
    }
    assert_equals(['warn', true, true, true], [$r68Doctor['status'] ?? '', str_contains((string)($r68Doctor['message'] ?? ''), 'JavaScript'),
        ($r68View['pickup_widget_nojs'] ?? '') !== '', str_contains($r68Page, '<noscript>')],
        'R68 low: with the widget on and no stored point list the doctor still warns, and a checkout without JavaScript says it needs it');

    // 20261202090100: the AT/HU/PL/DE rows seeded in EUR are removed from a non-EUR default list whose method is still off.
    $r68Mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $r68Mem->exec("CREATE TABLE shipping_methods (store_id TEXT, code TEXT, active INTEGER)");
    $r68Mem->exec("CREATE TABLE shipping_rates (id INTEGER PRIMARY KEY, store_id TEXT, method_code TEXT, carrier TEXT, country TEXT, weight_from_g INTEGER, weight_to_g INTEGER, price INTEGER, cod_surcharge INTEGER, delivery_days TEXT)");
    $r68Seed = static function (PDO $db, int $active): void {
        $db->exec('DELETE FROM shipping_methods');
        $db->exec('DELETE FROM shipping_rates');
        $db->exec("INSERT INTO shipping_methods VALUES ('default', 'packeta_home', {$active})");
        foreach ([['AT', 0, 5000, 799], ['AT', 5001, 10000, 1099], ['DE', 0, 5000, 950], ['SK', 0, 2000, 299]] as [$c, $f, $t, $p]) {
            $db->prepare("INSERT INTO shipping_rates (store_id, method_code, carrier, country, weight_from_g, weight_to_g, price, cod_surcharge, delivery_days)
                VALUES ('default', 'packeta_home', 'packeta_home', ?, ?, ?, ?, 100, '2-4')")->execute([$c, $f, $t, $p]);
        }
    };
    $r68StoresProp = new ReflectionProperty(Bootstrap::class, 'stores');
    $r68StoresBefore = $r68StoresProp->getValue();
    $r68Migration = dirname(TEST_CLI_DIR) . '/migrations/20261202090100_packeta_home_near_eu_currency.php';
    $r68Left = [];
    try {
        foreach ([['czk', 0], ['eur', 0], ['czk', 1]] as [$r68Currency, $r68Active]) {
            $r68Seed($r68Mem, $r68Active);
            $r68StoresProp->setValue(null, ['default_store' => 'default', 'stores' => ['default' => ['id' => 'default', 'currency' => $r68Currency]]]);
            if (is_file($r68Migration)) (require $r68Migration)->up($r68Mem, true);
            $r68Left[] = $r68Mem->query("SELECT country || ':' || price FROM shipping_rates ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        }
    } finally {
        $r68StoresProp->setValue(null, $r68StoresBefore);
    }
    assert_equals([['DE:950', 'SK:299'], ['AT:799', 'AT:1099', 'DE:950', 'SK:299'], ['AT:799', 'AT:1099', 'DE:950', 'SK:299']], $r68Left,
        'R68 low: the EUR rates seeded into a non-EUR default list are removed while the method is off; a changed rate, an EUR list or a method turned on are left alone');

    $r68Docs = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/docs/PACKETA.md');
    assert_true(!str_contains($r68Docs, 'AEON') && !str_contains($r68Docs, '`firma`'), 'R68 low: docs/PACKETA.md names no real merchant account or sender indication');

    $r68Keys = [];
    foreach (['en', 'sk', 'cs', 'de', 'pl', 'hu', 'es'] as $r68Lang) {
        I18n::setLocale($r68Lang);
        foreach (['checkout.error.cod_point_unknown', 'checkout.error.phone_invalid_home', 'checkout.error.house_number_home', 'checkout.error.street_too_long_home',
            'checkout.error.city_too_long_home', 'checkout.error.name_too_long_home', 'pickup_point_widget_nojs', 'admin.shipment.label_courier_tracking'] as $r68Name) {
            if (I18n::t($r68Name) === $r68Name) $r68Keys[] = "{$r68Lang}:{$r68Name}";
        }
    }
    I18n::setLocale('en');
    assert_equals([], $r68Keys, 'R68: every new text exists in every language');
} catch (Throwable $e) {
    $r68Fail('lows', $e);
} finally {
    PacketaApi::setFixtureTransport(null);
    JsonHttpClient::setFixtureTransport(null);
    JobQueue::useBackend(null);
    $r68LogProp->setValue(null, $r68LogBefore);
    @unlink($r68LogFile);
    $r68AdaptersProp->setValue(null, $r68AdaptersBefore);
    foreach (['branch-SK.json', 'carriers-home.json'] as $r68File) @unlink($r68PointsDir . '/' . $r68File);
    foreach ($r68Kept as $r68File) rename($r68PointsDir . '/' . $r68File . '.r68', $r68PointsDir . '/' . $r68File);
    if ($r68Orders !== []) $pdo->exec("UPDATE orders SET status = 'cancelled' WHERE id IN (" . implode(',', array_map('intval', $r68Orders)) . ") AND status IN ('pending', 'paid')");
    $pdo->exec("UPDATE shipping_labels SET status = 'cancelled' WHERE awb LIKE 'Z43000000%'");
    if ($r68HomeActive !== false) $pdo->prepare("UPDATE shipping_methods SET active = ? WHERE store_id = 'default' AND code = 'packeta_home'")->execute([(int)$r68HomeActive]);
    foreach ($r68Env as $r68Name => [$r68Value, $r68EnvValue]) {
        putenv($r68Value === false ? $r68Name : "{$r68Name}={$r68Value}");
        if ($r68EnvValue !== null) $_ENV[$r68Name] = $r68EnvValue;
    }
    @unlink($r68Dir . '/' . PacketaSettings::FILE);
    @rmdir($r68Dir);
    DataOverrides::setDirForTesting(null);
    PacketaSettings::forget();
    $_SESSION = $r68Session;
    $_GET = $r68Get;
    if ($r68Method === null) unset($_SERVER['REQUEST_METHOD']); else $_SERVER['REQUEST_METHOD'] = $r68Method;
    I18n::setLocale($r68Locale);
    Bootstrap::initStoreContext('/', '', 'default');
}

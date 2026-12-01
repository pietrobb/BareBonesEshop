<?php
$pdo ??= test_commerce_fixture();

// R69 (review round 28, lows): Packeta tracking (a parcel turning back without a new code; the circuit breaker and faults
// of one parcel), the returned parcel on the order, backups stopped by the web worker's limit and the admin's backup,
// translations, the payment methods API's currency, deadlock retries on empty tables, the docs.
echo "\n--- R69 lows: tracking, returned parcel, backups, translations, payment methods currency, deadlocks, docs ---\n";

$r69lFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R69 lows {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

// Tracking: the parcels Packeta answers for, by AWB (a Throwable is thrown for that parcel).
$r69lAnswers = [];
$r69lAsked = [];
$r69lAdapter = new class($r69lAnswers, $r69lAsked) implements ShippingAdapter {
    public function __construct(private array &$answers, private array &$asked) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array {
        $this->asked[] = $awb;
        $answer = $this->answers[$awb] ?? new RuntimeException('connection timed out');
        if ($answer instanceof Throwable) throw $answer;
        return ['awb' => $awb, 'status' => 'in_transit', 'status_code' => $answer[0], 'status_text' => "Status {$answer[0]}", 'returning' => $answer[1],
            'events' => [['timestamp' => '2026-12-01T10:00:00', 'location' => '', 'description' => '']]];
    }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$r69lTrackOrder = static function () use ($pdo): int {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R69 Track', 'r69-track@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R69-TRACK-' . bin2hex(random_bytes(3))]);
    return (int)$pdo->lastInsertId();
};
$r69lLabel = static function (int $orderId, string $awb, string $status = 'created') use ($pdo): void {
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, updated_at) VALUES (?, 'default', 'packeta', ?, ?, '', '2000-01-01 00:00:00')")
        ->execute([$orderId, $awb, $status]);
};
// Only this scenario's labels are open while it polls.
$r69lOpen = $pdo->query("SELECT id, status FROM shipping_labels WHERE carrier IN ('packeta', 'packeta_home') AND status IN ('created', 'in_transit', 'out_for_delivery', 'ready_for_pickup', 'failed')")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($r69lOpen !== []) $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE id IN (" . implode(',', array_map('intval', array_keys($r69lOpen))) . ')');

try {
    // A parcel turning back while its code stays (5 "on the way") is reported once.
    $r69lReturnOrder = $r69lTrackOrder();
    $r69lLabel($r69lReturnOrder, 'Z4400000001');
    $r69lAnswers['Z4400000001'] = [5, false];
    PacketaTracking::pollStore($r69lAdapter);
    $r69lAnswers['Z4400000001'] = [5, true];
    $r69lFlagged = (int)(PacketaTracking::pollStore($r69lAdapter)['flagged'] ?? 0);
    $r69lAgain = (int)(PacketaTracking::pollStore($r69lAdapter)['flagged'] ?? 0);
    assert_equals([1, true, 0], [$r69lFlagged, IncidentMonitor::reportedForOrder('shipping.packeta_parcel_returning', $r69lReturnOrder), $r69lAgain],
        'R69 low: a parcel turning back (isReturning) is reported when it starts to, without a new status code, and once (was: only with a new code)');
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb = 'Z4400000001'");

    // Faults of single parcels (an AWB that is no packet id, a packet Packeta does not know) do not stop the run.
    $r69lBadOrder = $r69lTrackOrder();
    foreach (['Z4400000011', 'Z4400000012', 'Z4400000013', 'Z4400000014', 'Z4400000015', 'Z4400000016'] as $r69lAwb) {
        $r69lLabel($r69lBadOrder, $r69lAwb);
        $r69lAnswers[$r69lAwb] = new PacketaApiException('PacketIdFault', 'Packet not found');
    }
    $r69lAnswers['Z4400000014'] = new InvalidArgumentException('Not a Packeta packet id');
    $r69lLabel($r69lBadOrder, 'Z4400000017');
    $r69lAnswers['Z4400000017'] = [7, false];
    $r69lAsked = [];
    $r69lRun = PacketaTracking::pollStore($r69lAdapter);
    assert_equals([7, false, true], [$r69lRun['polled'] ?? null, $r69lRun['stopped'] ?? null, in_array('Z4400000017', $r69lAsked, true)],
        'R69 low: faults of single parcels (unknown packet, malformed AWB) do not count towards the circuit breaker: the run goes on (was: stopped with a false "Packeta unavailable" incident)');
    // Packeta itself failing still stops the run after FAILURE_LIMIT calls.
    $r69lDownOrder = $r69lTrackOrder();
    for ($i = 21; $i <= 27; $i++) $r69lLabel($r69lDownOrder, 'Z44000000' . $i);
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE order_id = {$r69lBadOrder}");
    $r69lDown = PacketaTracking::pollStore($r69lAdapter);
    assert_equals([PacketaTracking::FAILURE_LIMIT, true], [$r69lDown['polled'] ?? null, $r69lDown['stopped'] ?? null],
        'R69 low: unreachable Packeta still stops the run after ' . PacketaTracking::FAILURE_LIMIT . ' consecutive failures');
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE order_id = {$r69lDownOrder}");
} catch (Throwable $e) {
    $r69lFail('tracking', $e);
} finally {
    foreach ($r69lOpen as $r69lId => $r69lStatus) $pdo->prepare('UPDATE shipping_labels SET status = ? WHERE id = ?')->execute([$r69lStatus, (int)$r69lId]);
}

// The returned parcel on the order: the parcel's line tells what the carrier reported.
try {
    if (!function_exists('adminFieldErrors')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shared.php';
    if (!function_exists('renderOrderShipments')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/Shipments.php';
    if (!function_exists('renderShipmentLabelLinks')) require_once dirname(TEST_CLI_DIR) . '/src/Entrypoints/Admin/ShipmentLabels.php';
    $r69lParcelOrder = $r69lTrackOrder();
    $r69lStates = [];
    foreach (['Z4400000031' => [10, 0, 'failed'], 'Z4400000032' => [5, 1, 'in_transit'], 'Z4400000033' => [7, 0, 'delivered']] as $r69lAwb => [$r69lCode, $r69lBack, $r69lStatus]) {
        $pdo->prepare("INSERT INTO shipments (store_id, order_id, status, carrier, tracking_number, idempotency_key, shipped_at) VALUES ('default', ?, 'shipped', 'packeta', ?, ?, '2026-12-01 10:00:00')")
            ->execute([$r69lParcelOrder, $r69lAwb, 'r69l-' . $r69lAwb . '-' . bin2hex(random_bytes(3))]);
        $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, shipment_id, carrier_status_code, carrier_returning) VALUES (?, 'default', 'packeta', ?, ?, '', ?, ?, ?)")
            ->execute([$r69lParcelOrder, $r69lAwb, $r69lStatus, (int)$pdo->lastInsertId(), $r69lCode, $r69lBack]);
    }
    ob_start();
    renderOrderShipments(Orders::byId($r69lParcelOrder) ?? []);
    $r69lHtml = (string)ob_get_clean();
    preg_match_all('~data-shipment-label="(Z\d+)"(.*?)</p>~s', $r69lHtml, $r69lM, PREG_SET_ORDER);
    foreach ($r69lM as $r69lRow) $r69lStates[$r69lRow[1]] = preg_match('~data-label-state="(\w+)"~', $r69lRow[2], $r69lS) ? $r69lS[1] : '';
    ksort($r69lStates);
    assert_equals(['Z4400000031' => 'returned', 'Z4400000032' => 'returning', 'Z4400000033' => ''], $r69lStates,
        'R69 low: the order shows a parcel returned to the sender or on its way back (was: "shipped", told only on the dashboard)');
    assert_true(str_contains($r69lHtml, esc(I18n::t('admin.shipment.label_state.returned'))), 'R69 low: the returned parcel is told in words');
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE order_id = {$r69lParcelOrder}");
} catch (Throwable $e) {
    if (ob_get_level() > 0 && !isset($r69lHtml)) @ob_end_clean();
    $r69lFail('returned parcel', $e);
}

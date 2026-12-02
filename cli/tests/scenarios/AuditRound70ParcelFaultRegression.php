<?php
$pdo ??= test_commerce_fixture();

// R70 (review round 29, low): a parcel Packeta does not know (PacketIdFault) or whose AWB is no packet id was only logged
// (packeta.tracking_failed) and asked about again every run: nobody learnt the parcel cannot be tracked. Now the merchant
// gets an incident for that order, once.
echo "\n--- R70 low: a parcel Packeta does not know is reported to the merchant, once ---\n";
$r70pAnswers = [];
$r70pAdapter = new class($r70pAnswers) implements ShippingAdapter {
    public function __construct(private array &$answers) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array {
        $answer = $this->answers[$awb] ?? new RuntimeException('connection timed out');
        if ($answer instanceof Throwable) throw $answer;
        return ['awb' => $awb, 'status' => 'in_transit', 'status_code' => $answer, 'status_text' => "Status {$answer}", 'returning' => false, 'events' => []];
    }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$r70pOrder = static function () use ($pdo): int {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R70 Parcel', 'r70-parcel@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R70-PARCEL-' . bin2hex(random_bytes(3))]);
    return (int)$pdo->lastInsertId();
};
$r70pLabel = static function (int $orderId, string $awb) use ($pdo): void {
    $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, updated_at) VALUES (?, 'default', 'packeta', ?, 'created', '', '2000-01-01 00:00:00')")
        ->execute([$orderId, $awb]);
};
// Only this scenario's labels are open while it polls.
$r70pOpen = $pdo->query("SELECT id, status FROM shipping_labels WHERE carrier IN ('packeta', 'packeta_home') AND status IN ('created', 'in_transit', 'out_for_delivery', 'ready_for_pickup', 'failed')")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($r70pOpen !== []) $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE id IN (" . implode(',', array_map('intval', array_keys($r70pOpen))) . ')');
try {
    $r70pUnknown = $r70pOrder();
    $r70pLabel($r70pUnknown, 'Z4470000001');
    $r70pAnswers['Z4470000001'] = new PacketaApiException('PacketIdFault', 'Packet not found');
    $r70pMalformed = $r70pOrder();
    $r70pLabel($r70pMalformed, 'R70-NOT-A-PACKET');
    $r70pAnswers['R70-NOT-A-PACKET'] = new InvalidArgumentException('Not a Packeta packet id');
    $r70pKnown = $r70pOrder();
    $r70pLabel($r70pKnown, 'Z4470000003');
    $r70pAnswers['Z4470000003'] = 5;
    $r70pFirst = PacketaTracking::pollStore($r70pAdapter);
    $r70pSecond = PacketaTracking::pollStore($r70pAdapter);
    assert_equals([2, true, true, false, 0, false], [
        $r70pFirst['flagged'] ?? null,
        IncidentMonitor::reportedForOrder('shipping.packeta_parcel_unknown', $r70pUnknown),
        IncidentMonitor::reportedForOrder('shipping.packeta_parcel_unknown', $r70pMalformed),
        IncidentMonitor::reportedForOrder('shipping.packeta_parcel_unknown', $r70pKnown),
        $r70pSecond['flagged'] ?? null,
        $r70pSecond['stopped'] ?? null,
    ], 'R70 low: a parcel Packeta does not know, or an AWB that is no packet id, is reported for its order once (was: only logged, every run); the run goes on');
} catch (Throwable $e) {
    assert_true(false, 'R70 low parcel fault: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb IN ('Z4470000001', 'R70-NOT-A-PACKET', 'Z4470000003')");
    foreach ($r70pOpen as $r70pId => $r70pStatus) $pdo->prepare('UPDATE shipping_labels SET status = ? WHERE id = ?')->execute([$r70pStatus, (int)$r70pId]);
}

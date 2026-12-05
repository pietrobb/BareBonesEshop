<?php
// php packetabacklog.php <tree> <old open parcels>: R71 medium 7 — a backlog of old open Packeta parcels; is a new parcel
// asked about in the first tracking run? (fake adapter, no network)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $n = (int)$argv[2];
$db->exec("DELETE FROM shipping_labels WHERE awb LIKE 'Z73%'"); $db->exec("DELETE FROM orders WHERE order_number LIKE 'R73-PK-%'");
$db->beginTransaction();
$o = $db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id, created_at, updated_at) VALUES (?, 'shipped', 'paid', 'PK', 'pk@example.test', 'cod', 1000, 1000, 'eur', 'default', ?, ?)");
$l = $db->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, created_at, updated_at) VALUES (?, 'default', 'packeta', ?, 'in_transit', '', ?, ?)");
for ($i = 0; $i <= $n; $i++) {
    $new = $i === $n; $at = gmdate('Y-m-d H:i:s', time() - ($new ? 3600 : 86400 * (60 + $i % 300)));
    $o->execute([sprintf('R73-PK-%06d', $i), $at, $at]); $l->execute([(int)$db->lastInsertId(), sprintf('Z73%07d', $i), $at, $at]);
}
$db->commit();
$asked = [];
$fake = new class($asked) implements ShippingAdapter {
    public function __construct(public array &$asked) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array { $this->asked[] = $awb; return ['status_code' => 3, 'status_text' => 'in transit', 'returning' => false, 'events' => []]; }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$newAwb = sprintf('Z73%07d', $n);
for ($run = 1; $run <= 3; $run++) {
    $t = microtime(true); $before = count($fake->asked);
    PacketaTracking::pollStore($fake, PacketaTracking::BATCH);
    printf("run %d: %d parcels asked in %.2fs, new parcel asked: %s\n", $run, count($fake->asked) - $before, microtime(true) - $t, in_array($newAwb, array_slice($fake->asked, $before), true) ? 'yes' : 'no');
}

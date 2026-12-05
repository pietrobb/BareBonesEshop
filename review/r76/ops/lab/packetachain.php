<?php
// php packetachain.php <tree> <recent> <older> <ms per call> <budget s>: what a chain of tracking runs with one start (due_at)
// asks Packeta: runs needed, parcels asked, parcels asked twice, older parcels checked < 1 day ago asked again.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
[$nRecent, $nOlder, $ms, $budget] = [(int)$argv[2], (int)$argv[3], (int)$argv[4], (float)$argv[5]];
$db->exec("UPDATE shipping_labels SET status = 'delivered' WHERE carrier IN ('packeta', 'packeta_home')");
$db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
    VALUES (?, 'shipped', 'paid', 'R74 Parcel', 'r74-parcel@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R74-PCH-' . bin2hex(random_bytes(3))]);
$order = (int)$db->lastInsertId();
$ins = $db->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, created_at, updated_at) VALUES (?, 'default', 'packeta', ?, 'in_transit', '', ?, ?)");
$db->beginTransaction();
$hour = gmdate('Y-m-d H:i:s', time() - 3600);
for ($i = 0; $i < $nRecent; $i++) $ins->execute([$order, sprintf('R%09d', $i), $hour, $hour]);
for ($i = 0; $i < $nOlder; $i++) $ins->execute([$order, sprintf('O%09d', $i), '2025-01-01 00:00:00', gmdate('Y-m-d H:i:s', time() - ($i % 2 ? 3600 : 2 * 86400))]);
$db->commit();
$asked = [];
$adapter = new class($asked, $ms) implements ShippingAdapter {
    public function __construct(private array &$asked, private int $ms) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array { $this->asked[] = $awb; usleep($this->ms * 1000); return ['awb' => $awb, 'status' => 'in_transit', 'status_code' => 4, 'status_text' => 's', 'returning' => false, 'events' => []]; }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$dueAt = time();
$runs = 0;
do {
    $run = ['deadline' => microtime(true) + $budget, 'failures' => 0, 'stopped' => false];
    $r = PacketaTracking::pollDue($adapter, $run, $dueAt);
    $runs++;
} while ($run['stopped'] && $runs < 100); // handleJob(): a stopped run queues a follow-up with the same due_at
$counts = array_count_values($asked);
$twice = count(array_filter($counts, static fn($c) => $c > 1));
$olderAsked = count(array_filter(array_keys($counts), static fn($a) => $a[0] === 'O'));
printf("runs %d, asked %d calls / %d parcels, asked twice %d, recent asked %d of %d, older asked %d of %d (due: %d)\n",
    $runs, count($asked), count($counts), $twice, count($counts) - $olderAsked, $nRecent, $olderAsked, $nOlder, intdiv($nOlder + 1, 2));

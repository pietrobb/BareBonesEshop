<?php
// php pk.php <shopRoot> <scenario> [limit]: PacketaTracking::pollStore with a scripted adapter; prints counts, time, queries, incidents
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
require_once $root . '/adapters/contrib/PacketaShipping.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$scenario = $argv[2]; $limit = (int)($argv[3] ?? 100);
$mock = new class([]) extends PacketaShipping { public $fn; public int $calls = 0;
  public function trackShipment(string $awb): array { $this->calls++; return ($this->fn)($awb, $this->calls); } };
$st = fn(int $code, bool $ret = false) => ['awb' => '', 'status_code' => $code, 'status_text' => "code $code", 'returning' => $ret, 'events' => [['timestamp' => '2026-12-02 10:00:00']]];
$mock->fn = match ($scenario) {
  'transit' => fn($awb, $n) => $st(4),
  'down' => function ($awb, $n) { usleep(200000); throw new RuntimeException('Packeta unreachable'); },
  'unknown' => function ($awb, $n) { throw new PacketaApiException('PacketIdFault', 'no packet'); },
  'det' => fn($awb, $n) => $st([4, 9, 10, 7, 5, 9][crc32($awb) % 6], crc32($awb) % 6 === 5),
  'mixed' => fn($awb, $n) => $st([4, 9, 10, 7, 5][$n % 5], $n % 7 === 0),
};
$db = Db::get(); $inc = fn() => $db->query("SELECT code, SUM(occurrences) occ, COUNT(*) states FROM operational_alert_state WHERE code LIKE 'shipping.packeta%' GROUP BY code")->fetchAll(PDO::FETCH_ASSOC);
$t = microtime(true); $run = ['deadline' => microtime(true) + 120, 'failures' => 0, 'stopped' => false];
if (getenv('REPOLL')) $db->exec("UPDATE shipping_labels SET updated_at = '2000-01-01 00:00:00' WHERE carrier_status_code IS NOT NULL AND carrier_status_code > 0");
$c = PacketaTracking::pollStore($mock, $limit, $run);
printf("%s: %s calls=%d %.2fs (%.1f ms/label)\n", $scenario, json_encode($c), $mock->calls, microtime(true) - $t, (microtime(true) - $t) * 1000 / max(1, $c['polled']));
echo "incidents: ", json_encode($db->query("SELECT code, COUNT(*) n FROM operational_incidents GROUP BY code")->fetchAll(PDO::FETCH_KEY_PAIR)), "\n";
echo "labels: ", json_encode($db->query("SELECT status, carrier_status_code, carrier_returning, COUNT(*) n FROM shipping_labels WHERE carrier='packeta' GROUP BY 1,2,3")->fetchAll(PDO::FETCH_ASSOC)), "\n";

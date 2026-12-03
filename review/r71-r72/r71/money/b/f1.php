<?php
// R63 finding 1: failed checkout with numeric zip/street/company/phone through CheckoutService::execute (forced DB failure).
// php f1.php sqlite|mysql
require __DIR__ . '/lib50.php';
$driver = $argv[1];
$target = $driver === 'sqlite' ? __DIR__ . '/tmp/f1.db' : (basename(__DIR__) === 'n' ? 'bbe_r71_money_b_f1' : 'bbe_r71_money_b_f1');
if ($driver === 'sqlite') @unlink($target);
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]);
$log = __DIR__ . '/tmp/f1_' . $driver . '.log'; @unlink($log); ini_set('error_log', $log); ini_set('log_errors', '1');
$msg = 'boom zip 10115 street 4711 company 777888 phone 421900123456 order 9876543 amount 101150 total 2990';
if ($driver === 'sqlite') $db->exec("CREATE TRIGGER f1_fail BEFORE INSERT ON orders BEGIN SELECT RAISE(ABORT, '$msg'); END");
else $db->exec("CREATE TRIGGER f1_fail BEFORE INSERT ON orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$msg'");
$cases = [
  'zip' => ['zip' => '10115'],
  'street' => ['street' => '4711'],
  'company' => ['company' => '777888'],
  'phone' => ['phone' => '421900123456'],
  'all' => ['zip' => '10115', 'street' => '4711', 'company' => '777888', 'phone' => '421900123456', 'billing_zip' => '10115', 'notes' => '2990'],
];
foreach ($cases as $name => $over) {
  $_SESSION = []; Security::setRateDbForTesting(new PDO('sqlite::memory:')); Cart::add($A, null, 1);
  $input = $over + ['name' => 'R36 Buyer', 'email' => 'b' . bin2hex(random_bytes(4)) . '@example.test', 'phone' => '+421900000036',
      'street' => 'Str 1', 'city' => 'City', 'zip' => '81101', 'country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls'];
  $input['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', Cart::enriched()['items'] ?? []), 'key'), true);
  VatService::reset();
  $size = is_file($log) ? filesize($log) : 0;
  try { $r = CheckoutService::execute($input, require R36_ROOT . '/config.php'); $res = json_encode(['err' => $r['error'] ?? null, 'code' => $r['error_code'] ?? null, 'http' => http_response_code()], JSON_UNESCAPED_UNICODE); }
  catch (Throwable $e) { $res = 'THROWN ' . get_class($e) . ': ' . $e->getMessage(); }
  clearstatcache(); $line = is_file($log) ? trim(substr(file_get_contents($log), $size)) : '';
  echo "$name: $res\n   log: ", preg_replace('/^\[[^\]]*\] /m', '', $line), "\n";
}
echo "orders=", $db->query('SELECT COUNT(*) FROM orders')->fetchColumn(), "\n";
if ($driver === 'mysql') $db->exec('DROP TRIGGER f1_fail');

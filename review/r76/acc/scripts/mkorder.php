<?php
// php mkorder.php APPDIR email "pid:qty,pid:qty" payment state(paid|delivered|shipped|pending) [store] [country] [customer_id]
chdir($argv[1]); require $argv[1] . '/src/autoload.php'; $config = require $argv[1] . '/config.php';
[$app, $email, $lines, $payment, $state] = array_slice($argv, 1, 5); $store = $argv[6] ?? 'default'; $country = $argv[7] ?? 'SK'; $cust = (int)($argv[8] ?? 0);
Bootstrap::initStoreContext('/', '', $store);
if (!defined('BB_TEST_LOAD_API_ONLY')) define('BB_TEST_LOAD_API_ONLY', true);
require_once $app . '/src/Entrypoints/Api.php';
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['HTTP_HOST'] = '127.0.0.1'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_USER_AGENT'] = 'r74 acc fixture';
$cart = []; foreach (explode(',', $lines) as $l) { [$pid, $q] = explode(':', $l); $cart['p_' . $pid] = ['product_id' => (int)$pid, 'variant_id' => null, 'qty' => (int)$q]; }
$_SESSION = ['csrf_token' => 'r74-' . bin2hex(random_bytes(4)), 'cart' => $cart]; if ($cust) $_SESSION['customer_id'] = $cust;
$rates = ShippingService::calculateRates($country, 0, 10000, false, 0); $ship = '';
foreach ($rates as $r) if (in_array($r['method_code'], ['gls', 'standard'], true)) { $ship = $r['method_code']; break; }
$_POST = ['csrf_token' => $_SESSION['csrf_token'], 'name' => 'Zuzana Testová', 'email' => $email, 'phone' => '+421900000015', 'street' => 'Hlavná 12',
  'city' => 'Bratislava', 'zip' => $country === 'SK' ? '81101' : ($country === 'HU' ? '1051' : '12000'), 'country' => $country, 'shipping_method' => $ship ?: (string)($rates[0]['method_code'] ?? ''), 'payment_method' => $payment];
$codes = array_unique(array_merge(getenv('SHIP') ? [getenv('SHIP')] : [], ['gls', 'standard', 'express'], array_column($rates, 'method_code'))); $csrf = $_SESSION['csrf_token'];
foreach ($codes as $code) { $_SESSION['csrf_token'] = $csrf; $_SESSION['cart'] = $cart; $_POST['shipping_method'] = $code; $post = $_POST; $res = apiCheckout($config); $_POST = $post; if (!empty($res['order_id'])) break; fwrite(STDERR, "$code: " . ($res['error'] ?? '') . "\n"); }
if (empty($res['order_id'])) { echo 'ERR ', json_encode($res), "\n"; exit(1); }
$id = (int)$res['order_id'];
if ($state !== 'pending') { if ($payment !== 'invoice' && ($payment !== 'cod' || getenv('PAID'))) PaymentService::transitionPayment($id, 'paid', 'payment.captured', 0, 'r74-paid-' . $id); OrderWorkflow::transition($id, 'paid', 'r74 fixture'); }
if (in_array($state, ['shipped', 'delivered'], true)) { InvoiceService::issue($id); OrderWorkflow::transition($id, 'shipped', 'r74 fixture'); }
if ($state === 'delivered') OrderWorkflow::transition($id, 'delivered', 'r74 fixture');
$o = Orders::byId($id); echo "order $id {$o['order_number']} {$o['status']} {$o['payment_status']} total {$o['total']}\n";

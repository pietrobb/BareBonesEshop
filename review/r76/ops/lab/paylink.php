<?php
// php paylink.php <tree> <smtpport> <smtpdir>: a manual order with online payment and "notify" while the SMTP server refuses:
// the payment link is sent inline by ManualOrder::notify(); is anything queued to send it again (payment_link_send)?
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3];
$db->exec("UPDATE payment_methods SET provider = 'mock' WHERE code = 'card' AND store_id = 'default'"); // the configured MockPayment gateway
file_put_contents("$dir/mode", 'refuse');
MailSettings::save(['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => (int)$argv[2], 'encryption' => 'none',
    'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r74');
$p = $db->query("SELECT sku FROM products WHERE store_id = 'default' AND product_type = 'simple' AND status = 'active' AND COALESCE(inventory_policy, 'deny') <> 'preorder' ORDER BY id LIMIT 1")->fetchColumn();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
Warehouse::setStock($wh, $p, 50, 'count', 'test', 'r74-pl-' . bin2hex(random_bytes(3)));
$buyer = ['name' => 'Pay Link', 'email' => 'paylink@example.test', 'phone' => '+421900000000', 'country' => 'SK', 'street' => 'Main 1',
    'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'card', 'locale' => 'sk'];
$r = ManualOrder::create(ManualOrder::parseLines("$p 1")['lines'], $buyer, true);
if (!$r['ok']) die('order: ' . $r['error'] . "\n");
$id = (int)$r['order_id'];
$s = $db->prepare("SELECT template, status FROM email_log WHERE order_id = ?"); $s->execute([$id]);
echo "order $id payable=", (int)PaymentLink::payable(Orders::byId($id)), " email_log: ", json_encode($s->fetchAll(PDO::FETCH_ASSOC)), "\n";
echo "queued payment_link_send for it: ", count(array_filter(JobQueue::openJobs('payment_link_send') ?? [], static fn($pl) => (int)($pl['order_id'] ?? 0) === $id)), "\n";
file_put_contents("$dir/mode", 'ok');
for ($i = 0; $i < 3; $i++) passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
$s->execute([$id]);
echo "after SMTP is back and 3 worker runs, email_log: ", json_encode($s->fetchAll(PDO::FETCH_ASSOC)), "\n";

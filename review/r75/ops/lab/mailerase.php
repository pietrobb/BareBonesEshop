<?php
// php mailerase.php <tree> <smtpport> <smtpdir>: a withdrawal (goods not delivered, money held, IBAN typed) whose IBAN-link
// mail the SMTP server refused queues withdrawal_account_mail; the guest is then erased (GDPR Art. 17); the SMTP server
// comes back and the worker runs the queued job. Shows where the mail goes and whether the erased statement gets a token.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $port = (int)$argv[2]; $dir = $argv[3];
$settings = ['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none',
    'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''];
file_put_contents("$dir/mode", 'refuse');
MailSettings::save($settings, null, 'r74');
$p = $db->query("SELECT id, sku FROM products WHERE store_id = 'default' AND product_type = 'simple' AND status = 'active' AND COALESCE(inventory_policy, 'deny') <> 'preorder' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
Warehouse::setStock($wh, $p['sku'], 50, 'count', 'test', 'r74-er-' . bin2hex(random_bytes(3)));
$email = 'erase-me-' . bin2hex(random_bytes(3)) . '@example.test';
$buyer = ['name' => 'Erika Erased', 'email' => $email, 'phone' => '+421900000000', 'country' => 'SK', 'street' => 'Main 1',
    'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'locale' => 'sk'];
$r = ManualOrder::create(ManualOrder::parseLines($p['sku'] . ' 1')['lines'], $buyer, false);
$id = (int)$r['order_id'];
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r74');
$order = Orders::byId($id);
$w = Withdrawal::submit($order, 'Erika Erased', [(int)Orders::items($id)[0]['id']], 'r74', 'SK3112000000198742637541');
$jobs = array_filter(JobQueue::openJobs('withdrawal_account_mail') ?? [], static fn($pl) => (int)($pl['order_id'] ?? 0) === $id);
echo "order $id statement {$w['id']}; queued withdrawal_account_mail jobs: ", count($jobs), "\n";
$g = GdprService::anonymizeGuest($email, 'r74');
$st = $db->query("SELECT erased_at, iban_token IS NOT NULL AS token, refund_iban IS NOT NULL AS iban FROM withdrawal_requests WHERE id = " . (int)$w['id'])->fetch(PDO::FETCH_ASSOC);
echo "erased: ", $g['status'], " retained_refund_ibans=", $g['retained_refund_ibans'], "; statement ", json_encode($st), "; order email now ", Orders::byId($id)['customer_email'], "\n";
file_put_contents("$dir/mode", 'ok');
$seen = array_flip(glob("$dir/mail-*.eml") ?: []);
for ($i = 0; $i < 3; $i++) passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
$mails = array_values(array_filter(glob("$dir/mail-*.eml") ?: [], static fn($f) => !isset($seen[$f])));
foreach ($mails as $m) {
    $raw = (string)file_get_contents($m);
    preg_match('/^X-Rcpt: (.*)$/m', $raw, $rc); preg_match('/^Subject: (.*)$/mi', $raw, $sub);
    echo "mail after erasure: to ", trim($rc[1] ?? '?'), (str_contains($raw, 'refund-account') ? ' [IBAN link]' : ''), (preg_match('/SK31\*|\*\*\*\*/', quoted_printable_decode($raw)) ? ' [masked IBAN]' : ''), "\n";
}
$st = $db->query("SELECT erased_at, iban_token IS NOT NULL AS token FROM withdrawal_requests WHERE id = " . (int)$w['id'])->fetch(PDO::FETCH_ASSOC);
echo "statement after the job: ", json_encode($st), "\n";

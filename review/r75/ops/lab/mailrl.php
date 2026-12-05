<?php
// php mailrl.php <tree> setup <smtpport> | tick | status
// R74: a mail job requeued after SMTP refusals (WorkerJobs::requeueMailAfterError) counts its own failed attempts in the
// per-recipient rate limit (MailService::recipientWindow: 10 per template, order and hour, failed rows included). The 11th
// attempt is 'rate_limited', which payment_link_send / withdrawal_account_mail / invoice_issue treat as done.
// setup: SMTP -> mock port; a COD order paid, then a withdrawal with IBAN before delivery (IBAN link mail, refused).
// tick: make every pending/delayed DB-queue job due now (time travel), run one worker pass.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get();
$stateFile = sys_get_temp_dir() . '/mailrl-' . md5($root) . '.json';
if ($argv[2] === 'setup') {
    $err = MailSettings::save(['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => (int)$argv[3], 'encryption' => 'none',
        'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r74');
    echo "mail settings: ", var_export($err, true), "\n";
    $p = $db->query("SELECT id, sku FROM products WHERE store_id = 'default' AND product_type = 'simple' AND status = 'active' AND COALESCE(inventory_policy, 'deny') <> 'preorder' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
    Warehouse::setStock($wh, $p['sku'], 50, 'count', 'test', 'r74-rl-' . bin2hex(random_bytes(3)));
    $buyer = ['name' => 'Rl Buyer', 'email' => 'rl-buyer@example.test', 'phone' => '+421900000000', 'country' => 'SK', 'street' => 'Main 1',
        'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'locale' => 'sk'];
    $r = ManualOrder::create(ManualOrder::parseLines($p['sku'] . ' 1')['lines'], $buyer, false);
    if (!$r['ok']) die('order: ' . $r['error'] . "\n");
    $id = (int)$r['order_id'];
    PaymentService::updatePaymentStatus($id, 'paid');
    OrderWorkflow::transition($id, 'paid', 'r74');
    $db->exec("DELETE FROM queue_jobs WHERE state IN ('pending', 'processing')");
    MailSettings::save(['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => (int)$argv[3], 'encryption' => 'none',
        'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r74');
    $order = Orders::byId($id);
    $item = Orders::items($id)[0];
    $w = Withdrawal::submit($order, 'Rl Buyer', [(int)$item['id']], 'r74', 'SK3112000000198742637541');
    echo "order $id withdrawal ", json_encode(array_intersect_key($w, array_flip(['ok', 'error', 'id']))), "\n";
    // and a payment link-like case: the invoice job of the paid order (invoice_issued, same rate limit)
    JobQueue::push('invoice_issue', ['order_id' => $id], 5);
    file_put_contents($stateFile, json_encode(['order' => $id, 'statement' => (int)$w['id']]));
    exit;
}
$state = json_decode((string)@file_get_contents($stateFile), true) ?: [];
if ($argv[2] === 'tick') {
    $db->exec("UPDATE queue_jobs SET available_at = '2000-01-01 00:00:00' WHERE state IN ('pending', 'retry')");
    passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
    exit;
}
foreach ($db->query("SELECT id, type, state, attempts, SUBSTR(payload, 1, 60) p, SUBSTR(COALESCE(last_error, ''), 1, 70) e FROM queue_jobs
    WHERE type IN ('withdrawal_account_mail', 'invoice_issue') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $j) echo '  job ', json_encode($j), "\n";
$s = $db->prepare("SELECT template, status, COUNT(*) n FROM email_log WHERE order_id = ? GROUP BY template, status ORDER BY template, status");
$s->execute([(int)($state['order'] ?? 0)]);
foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) echo "  email_log {$r['template']} {$r['status']}: {$r['n']}\n";
$t = $db->prepare('SELECT iban_token IS NOT NULL t, iban_confirmed_at FROM withdrawal_requests WHERE id = ?');
$t->execute([(int)($state['statement'] ?? 0)]);
echo '  statement token: ', json_encode($t->fetch(PDO::FETCH_ASSOC)), "\n";

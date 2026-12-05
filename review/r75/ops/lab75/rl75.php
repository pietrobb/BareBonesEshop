<?php
// php rl75.php <tree> <smtpport> <smtpdir>: R74 medium 6 (rate_limited half) through the real worker: the order's budget of
// invoice_issued is spent (10 sent rows in the last hour); the invoice_issue job must be queued again after the window,
// not end as done. Then the window passes (rows aged) and the delayed job (time travel) sends it.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); r75_smtp((int)$argv[2]); r75_mode($argv[3], 'ok');
$email = 'rl75-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
r75_tick($root, 2); // the order's own mail
$ins = $db->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, payload, created_at) VALUES ('default', ?, ?, ?, 'x', 'smtp', 'sent', '{}', ?)");
foreach (['invoice_issued', 'order_paid'] as $t) for ($i = 0; $i < 10; $i++) $ins->execute([$id, $email, $t, gmdate('Y-m-d H:i:s', time() - 3000)]);
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75');
passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
echo "order $id after a worker run with the budget spent: email_log ", r75_log($id), "; open invoice_issue=", r75_open('invoice_issue', 'order_id', $id), " email_send=", r75_open('email_send', 'order_id', $id), "\n";
$db->prepare("UPDATE email_log SET created_at = ? WHERE order_id = ? AND subject = 'x'")->execute([gmdate('Y-m-d H:i:s', time() - 7200), $id]);
r75_tick($root, 2);
echo "  window passed, 2 runs: email_log ", r75_log($id), "\n";

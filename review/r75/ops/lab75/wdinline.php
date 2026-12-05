<?php
// php wdinline.php <tree> <smtpport> <smtpdir> fellback|ratelimit
// R75: Withdrawal::submit() sends the statement's IBAN link inline (statementAccountMail()) and queues
// withdrawal_account_mail only when it returned 'failed'. Logged for a misconfigured provider (fell_back) or rate_limited,
// nothing is queued: the IBAN link never goes out (2a30801 fixed only the job's handling of those results).
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $port = (int)$argv[2]; $dir = $argv[3]; $case = $argv[4];
r75_smtp($port); r75_mode($dir, 'ok');
$email = 'wdinline-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75');
$order = Orders::byId($id);
if ($case === 'fellback') putenv('MAIL_ADAPTER=smtp.');
if ($case === 'ratelimit') {
    $ins = $db->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, payload, created_at) VALUES ('default', ?, ?, 'refund_account', 'x', 'smtp', 'sent', '{}', ?)");
    for ($i = 0; $i < 10; $i++) $ins->execute([$id, $email, gmdate('Y-m-d H:i:s', time() - 3000)]);
}
$w = Withdrawal::submit($order, 'R75 Buyer', [(int)Orders::items($id)[0]['id']], 'r75', 'SK3112000000198742637541');
putenv('MAIL_ADAPTER');
echo "[$case] order $id statement {$w['id']} confirmation={$w['confirmation']}; email_log: ", r75_log($id), "\n";
echo "  queued withdrawal_account_mail=", r75_open('withdrawal_account_mail', 'statement_id', (int)$w['id']),
    " withdrawal_received_mail=", r75_open('withdrawal_received_mail', 'statement_id', (int)$w['id']), "\n";
if ($case === 'ratelimit') $db->prepare("DELETE FROM email_log WHERE order_id = ? AND subject = 'x'")->execute([$id]); // the window passed
$seen = r75_seen($dir);
r75_tick($root, 3);
echo "  after provider fixed / window passed + 3 worker runs (time travel): email_log: ", r75_log($id), "\n";
foreach (r75_mails($dir, $seen) as [$to, $tpl]) echo "  SMTP got: $tpl -> $to\n";
$st = $db->query("SELECT iban_token IS NOT NULL t, iban_confirmed_at FROM withdrawal_requests WHERE id = " . (int)$w['id'])->fetch(PDO::FETCH_ASSOC);
echo "  statement token: ", json_encode($st), "\n";

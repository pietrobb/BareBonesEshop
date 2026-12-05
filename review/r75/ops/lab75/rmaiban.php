<?php
// php rmaiban.php <tree> <smtpport> <smtpdir>
// R75: a withdrawal of DELIVERED goods on an order paid back by hand (COD) opens the statement's return
// (Withdrawal::openStatementReturn()) and mails the return's IBAN link (refundAccountMail()) inline. Refused by the mail
// server, nothing is queued and nothing sends it again (only the admin's "resend IBAN link" button); the 84cd50c source
// check lists 'Withdrawal.php refund_account' as going through WorkerJobs::retryCustomerMail(), which only the statement's
// own link (statementAccountMail, goods not delivered yet) does.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $port = (int)$argv[2]; $dir = $argv[3];
r75_smtp($port); r75_mode($dir, 'ok');
$email = 'rmaiban-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75');
$db->prepare("UPDATE orders SET status = 'delivered', delivered_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', time() - 86400), $id]);
$order = Orders::byId($id);
r75_mode($dir, 'refuse');
$w = Withdrawal::submit($order, 'R75 Buyer', [(int)Orders::items($id)[0]['id']], 'r75', 'SK3112000000198742637541');
echo "order $id statement {$w['id']} rma {$w['rma_id']} confirmation={$w['confirmation']}; email_log: ", r75_log($id), "\n";
$open = [];
foreach (['withdrawal_account_mail', 'withdrawal_received_mail', 'email_send', 'rma_received_mail'] as $t) $open[$t] = r75_open($t, 'order_id', $id);
echo "  queued jobs for the order: ", json_encode($open), "\n";
r75_mode($dir, 'ok');
$seen = r75_seen($dir);
r75_tick($root, 4);
echo "  SMTP back, 4 worker runs: email_log: ", r75_log($id), "\n";
foreach (r75_mails($dir, $seen) as [$to, $tpl]) echo "  SMTP got: $tpl -> $to\n";
$r = $db->query("SELECT iban_token IS NOT NULL t, iban_confirmed_at, refund_iban IS NOT NULL iban FROM rma_requests WHERE id = " . (int)$w['rma_id'])->fetch(PDO::FETCH_ASSOC);
echo "  return: ", json_encode($r), "\n";

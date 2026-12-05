<?php
// php wdjoblogged.php <tree> <smtpport> <smtpdir>: R74 low 19 (job half): the withdrawal_account_mail job run while the mail
// provider is misconfigured (MAIL_ADAPTER=smtp.) only logs the IBAN link; it must be queued again and sent once fixed.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]); r75_mode($dir, 'ok');
$email = 'wdjob-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75');
r75_tick($root, 2);
r75_mode($dir, 'refuse');
$w = Withdrawal::submit(Orders::byId($id), 'R75 Buyer', [(int)Orders::items($id)[0]['id']], 'r75', 'SK3112000000198742637541');
echo "order $id statement {$w['id']}: queued withdrawal_account_mail=", r75_open('withdrawal_account_mail', 'statement_id', (int)$w['id']), "\n";
r75_mode($dir, 'ok');
putenv('MAIL_ADAPTER=smtp.');
r75_tick($root, 2);
putenv('MAIL_ADAPTER');
echo "  2 runs with the provider misconfigured: email_log ", r75_log($id), "; queued withdrawal_account_mail=", r75_open('withdrawal_account_mail', 'statement_id', (int)$w['id']), "\n";
$seen = r75_seen($dir);
r75_tick($root, 2);
echo "  provider fixed, 2 runs: email_log ", r75_log($id), "\n";
foreach (r75_mails($dir, $seen) as [$to, $tpl]) echo "  SMTP got: $tpl -> $to\n";

<?php
// php dataclose.php <tree> <smtpport> <smtpdir> [ticks]: the SMTP server stores (delivers) each message but drops the connection
// instead of answering 250 after DATA (a post-DATA content scan slower than the client's timeout). Every try reads as
// 'failed'. R74 medium 6 stopped counting failed rows in the recipient budget (MailService::recipientWindow), which had
// capped such a job at 10 copies an hour; now the job retries through all its attempts (3 + 12 requeues x 3).
// Counts the copies of one invoice the customer receives.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]); r75_mode($dir, 'ok');
$email = 'dataclose-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
r75_tick($root, 2);
$seen = r75_seen($dir);
r75_mode($dir, 'dataclose');
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75'); // queues invoice_issue (and order_paid)
$ticks = (int)($argv[4] ?? 45);
for ($i = 1; $i <= $ticks; $i++) {
    r75_tick($root, 1);
    if (r75_open('invoice_issue', 'order_id', $id) === 0) break;
}
r75_mode($dir, 'ok');
$copies = count(array_filter(r75_mails($dir, $seen), static fn($m) => $m[1] === 'invoice_issued'));
echo "order $id: worker runs $i, invoice copies delivered to the customer: $copies; email_log ", r75_log($id), "; still queued ", r75_open('invoice_issue', 'order_id', $id), "\n";

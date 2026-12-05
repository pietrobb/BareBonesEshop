<?php
// php rmaiban76.php <tree> <smtpport> <smtpdir> refuse|fellback|ratelimit|erase|reject|dataclose
// R75 #2 re-check (adapted lab75/rmaiban.php): withdrawal of DELIVERED goods on a COD order opens the statement's return and
// mails the return's IBAN link (Withdrawal::refundAccountMail) inline; the fix queues rma_account_mail via retryCustomerMail.
//   refuse/fellback/ratelimit: the first send refused / only logged (misconfigured provider) / rate-limited -> job sends it
//   erase:  refused, then the guest's GDPR erasure -> the job must not mail the erased customer
//   reject: refused, then the admin rejects the return -> the job must not mail a dead link
//   dataclose: SMTP stores but drops the 250: copies of the (dead) link the customer gets in one day
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $port = (int)$argv[2]; $dir = $argv[3]; $case = $argv[4];
r75_smtp($port); r75_mode($dir, 'ok');
$email = 'rmaiban76-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r76');
r75_tick($root, 2);
$db->prepare("UPDATE orders SET status = 'delivered', delivered_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', time() - 86400), $id]);
$order = Orders::byId($id);
if ($case === 'fellback') putenv('MAIL_ADAPTER=smtp.');
if ($case === 'ratelimit') {
    $ins = $db->prepare("INSERT INTO email_log (store_id, order_id, recipient, template, subject, adapter, status, payload, created_at) VALUES ('default', ?, ?, 'refund_account', 'x', 'smtp', 'sent', '{}', ?)");
    for ($i = 0; $i < 10; $i++) $ins->execute([$id, $email, gmdate('Y-m-d H:i:s', time() - 3000)]);
}
r75_mode($dir, in_array($case, ['refuse', 'erase', 'reject'], true) ? 'refuse' : ($case === 'dataclose' ? 'dataclose' : 'ok'));
$seen = r75_seen($dir);
$w = Withdrawal::submit($order, 'R76 Buyer', [(int)Orders::items($id)[0]['id']], 'r76', 'SK3112000000198742637541');
putenv('MAIL_ADAPTER');
$rma = (int)$w['rma_id'];
echo "[$case] order $id statement {$w['id']} rma $rma; email_log: ", r75_log($id), "; queued rma_account_mail=", r75_open('rma_account_mail', 'rma_id', $rma), "\n";
if ($case === 'ratelimit') $db->prepare("DELETE FROM email_log WHERE order_id = ? AND subject = 'x'")->execute([$id]);
if ($case === 'erase') { $g = GdprService::anonymizeGuest($email, 'r76'); echo "  erased guest: ", json_encode($g['status'] ?? $g), "; rma erased_at=", $db->query("SELECT erased_at FROM rma_requests WHERE id = $rma")->fetchColumn(), "\n"; }
if ($case === 'reject') { $db->prepare("UPDATE rma_requests SET status = 'rejected' WHERE id = ?")->execute([$rma]); echo "  return rejected\n"; }
if ($case !== 'dataclose') r75_mode($dir, 'ok');
$n = $case === 'dataclose' ? 40 : 4;
for ($i = 0; $i < $n; $i++) { r75_tick($root, 1); if (r75_open('rma_account_mail', 'rma_id', $rma) === 0 && $i > 1) break; }
r75_mode($dir, 'ok');
echo "  after ", $i + 1, " worker runs: email_log: ", r75_log($id), "; open rma_account_mail=", r75_open('rma_account_mail', 'rma_id', $rma), "\n";
$got = array_count_values(array_map(static fn($m) => $m[1] . ' -> ' . $m[0], r75_mails($dir, $seen)));
echo "  SMTP got: ", json_encode($got), "\n";
$r = $db->query("SELECT status, iban_token IS NOT NULL t, iban_confirmed_at, refund_iban IS NOT NULL iban FROM rma_requests WHERE id = $rma")->fetch(PDO::FETCH_ASSOC);
echo "  return: ", json_encode($r), "\n";
if ($case === 'dataclose') {
    // which link in the delivered copies still works?
    $live = 0; $total = 0;
    foreach (r75_mails($dir, $seen) as [$to, $tpl, $raw]) {
        if ($tpl !== 'refund_account') continue;
        $total++;
        if (preg_match('/t=([a-f0-9]{56})/', quoted_printable_decode($raw), $m) && ManualRefundPayout::returnByIbanToken($m[1]) !== null) $live++;
    }
    echo "  refund_account copies delivered: $total, with a working link: $live\n";
}

<?php
// php resendlogged76.php <tree> <smtpport> <smtpdir>: the admin's "send a new IBAN link" (ManualRefundPayout::resendIbanLink)
// while the order's mail provider is misconfigured (MAIL_ADAPTER=smtp. -> written to the log, fell_back): the admin is told
// it was sent, nothing is queued, the customer never gets it. Also an erased open return: told "IBAN confirmed or not this order's".
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]); r75_mode($dir, 'ok');
$email = 'resend76-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
PaymentService::updatePaymentStatus($id, 'paid'); OrderWorkflow::transition($id, 'paid', 'r76'); r75_tick($root, 2);
$db->prepare("UPDATE orders SET status = 'delivered', delivered_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s', time() - 86400), $id]);
$w = Withdrawal::submit(Orders::byId($id), 'R76', [(int)Orders::items($id)[0]['id']], 'r76', 'SK3112000000198742637541');
r75_tick($root, 2);
$first = '';
foreach (r75_mails($dir, []) as [$to, $tpl, $raw]) if ($tpl === 'refund_account' && str_contains($to, $email) && preg_match('/t=([a-f0-9]{56})/', quoted_printable_decode($raw), $m)) $first = $m[1];
echo "link mailed at the return's opening works: ", json_encode(ManualRefundPayout::returnByIbanToken($first) !== null), "
";
$seen = r75_seen($dir);
putenv('MAIL_ADAPTER=smtp.');
$ok = ManualRefundPayout::resendIbanLink($id, (int)$w['rma_id']);
putenv('MAIL_ADAPTER');
echo "resend with a misconfigured provider: admin told ", I18n::t($ok ? 'admin.order.msg.payout_link_sent' : 'admin.order.msg.payout_link_refused'), "\n";
echo "  the customer's link from the opening still works: ", json_encode(ManualRefundPayout::returnByIbanToken($first) !== null), "
";
echo "  queued rma_account_mail=", r75_open('rma_account_mail', 'rma_id', (int)$w['rma_id']), "\n";
r75_tick($root, 3);
echo "  provider fixed, 3 worker runs: refund_account mails at SMTP: ", count(array_filter(r75_mails($dir, $seen), static fn($m) => $m[1] === 'refund_account')), "\n";

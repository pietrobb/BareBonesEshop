<?php
// usage: php maillog.php <shop> : sends the IBAN-link mails (return + withdrawal statement) and a back-in-stock confirmation
// through MailService, then searches email_log, audit_log and the structured log for the raw tokens they carried.
chdir($argv[1]);
require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$db = Db::get();
$order = Orders::byNumber('ORD-R73');
$rma = (int)$db->query("SELECT id FROM rma_requests WHERE rma_number='RMA-R73'")->fetchColumn();
$db->exec("UPDATE rma_requests SET iban_token=NULL WHERE id=$rma");
$stmtId = (int)$db->query("SELECT id FROM withdrawal_requests WHERE order_number='ORD-R73' ORDER BY id DESC LIMIT 1")->fetchColumn();
$db->exec("UPDATE withdrawal_requests SET iban_token=NULL WHERE id=$stmtId");
echo "refundAccountMail: ", Withdrawal::refundAccountMail($order, $rma), "\n";
echo "statementAccountMail: ", Withdrawal::statementAccountMail($order, $stmtId), "\n";
$tok = bin2hex(random_bytes(32));
$r = MailService::send('back_in_stock_confirm', 'bis@example.com', 'sk', ['product_name' => 'X', 'confirm_url' => 'http://127.0.0.1:18601/?page=stock-notify&confirm=' . $tok, 'valid_hours' => '48', 'shop_name' => 'S']);
echo "back_in_stock_confirm: ", $r['status'] ?? '?', "\n";
// tokens actually mailed: read them from the mails the log adapter wrote (logs/emails), the only place they may be
$dir = Security::config()['private_runtime_dir'] . '/logs';
$mailed = [];
foreach ([$dir . '/emails.log'] as $f) if (preg_match_all('#(?:[?&](?:t|confirm)=)([a-f0-9]{56,64})#', (string)file_get_contents($f), $m)) $mailed = array_merge($mailed, $m[1]);
$mailed = array_values(array_unique($mailed));
echo "tokens found in the mails: ", count($mailed), "\n";
$haystacks = [
  'email_log' => json_encode($db->query('SELECT * FROM email_log')->fetchAll(PDO::FETCH_ASSOC)),
  'audit_log' => json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC)),
  'application.jsonl' => (string)@file_get_contents($dir . '/application.jsonl'),
  'emails.log' => (string)@file_get_contents($dir . '/emails.log'),
];
foreach ($haystacks as $name => $text) {
  $hits = 0; foreach ($mailed as $t) $hits += substr_count($text, $t);
  echo str_pad($name, 20), " raw-token hits: $hits\n";
}
echo "email_log payloads: \n";
foreach ($db->query("SELECT template, payload FROM email_log ORDER BY id DESC LIMIT 3") as $row) echo '  ', $row['template'], ' ', substr($row['payload'], 0, 200), "\n";

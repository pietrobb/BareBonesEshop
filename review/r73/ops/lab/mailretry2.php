<?php
// php mailretry2.php <tree> setup|status : SMTP pointed at a closed local port (18897); queue an order confirmation
// (email_send, fixed in R72) and the siblings that also mail: merchant_notify (merchant "new order"), payment_link_send.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
if ($argv[2] === 'setup') {
    $err = MailSettings::save(['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => 18897, 'encryption' => 'none', 'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r73');
    echo "save: ", var_export($err, true), "\n";
    $id = (int)Db::get()->query("SELECT id FROM orders ORDER BY id DESC LIMIT 1")->fetchColumn();
    echo "email_send ", JobQueue::push('email_send', ['template' => 'order_confirmation', 'to' => 'x@example.test', 'order_id' => $id]), " order $id\n";
    echo "merchant_notify ", JobQueue::push('merchant_notify', ['order_id' => $id, 'event' => 'created']), "\n";
} else {
    echo json_encode(JobQueue::stats()), "\n";
    foreach (JobQueue::failures(10) as $f) echo "  FAILED ", $f['id'], ' ', $f['type'], ' attempts=', $f['attempts'], ' ', $f['last_error'], "\n";
    $dir = (require "$root/config.php")["jobs_dir"];
    foreach (['pending', 'delayed', 'processing'] as $d) foreach (glob("$dir/$d/*.json") ?: [] as $file) { $j = json_decode(file_get_contents($file), true); echo "  ", strtoupper($d), ' ', $j['type'], ' attempts=', $j['attempts'] ?? 0, ' requeues=', $j['payload']['_mail_error_requeues'] ?? 0, ' avail=', $j['available_at'] ?? $j['retry_after'] ?? '-', "\n"; }
}

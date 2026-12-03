<?php
// php mailretry.php <tree> setup|status : SMTP pointed at a closed local port; one order_confirmation job queued
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
if ($argv[2] === 'setup') {
    $err = MailSettings::save(['mode' => 'smtp', 'host' => '127.0.0.1', 'port' => 18897, 'encryption' => 'none', 'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r72');
    echo "save: ", var_export($err, true), "\n";
    $id = (int)Db::get()->query("SELECT id FROM orders WHERE order_number = 'R72-SQ-1'")->fetchColumn();
    echo "job ", JobQueue::push('email_send', ['template' => 'order_confirmation', 'to' => 'simon@example.test', 'order_id' => $id]), " order $id\n";
} else {
    echo json_encode(JobQueue::stats()), "\n";
    foreach (JobQueue::failures(3) as $f) echo $f['type'], ' attempts=', $f['attempts'], ' ', $f['last_error'], "\n";
}

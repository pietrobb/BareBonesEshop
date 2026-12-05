<?php
// R74 sec (LOW): a withdrawal_account_mail retry (165b77f) that runs after the customer's erasure issues a new IBAN token on
// the erased statement (10eee1d nulls it at erasure) and mails the refund-account mail, with the IBAN kept for the payout,
// to the erasure placeholder address. usage: php erased_statement_retry.php SHOP
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$db = Db::get();
$src = $db->query("SELECT * FROM orders WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$row = $src; unset($row['id']);
$row['order_number'] = 'R74-E-' . bin2hex(random_bytes(3)); $row['customer_email'] = 'e-' . bin2hex(random_bytes(3)) . '@example.test';
$row['status'] = 'processing'; $row['payment_status'] = 'paid'; $row['payment_id'] = null; $row['created_at'] = gmdate('Y-m-d H:i:s');
$cols = array_keys($row);
$db->prepare('INSERT INTO orders (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
$oid = (int)$db->lastInsertId();
foreach ($db->query("SELECT * FROM order_items WHERE order_id = 1")->fetchAll(PDO::FETCH_ASSOC) as $it) { unset($it['id']); $it['order_id'] = $oid; $c = array_keys($it);
    $db->prepare('INSERT INTO order_items (' . implode(',', $c) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')')->execute(array_values($it)); }
$o = Orders::byId($oid);
$items = array_column($db->query("SELECT id FROM order_items WHERE order_id = $oid")->fetchAll(PDO::FETCH_ASSOC), 'id');
$r = Withdrawal::submit($o, 'E', $items, '', 'SK31 1200 0000 1987 4263 7541'); $sid = (int)$r['id'];
// suppose the submit's mail was refused: the retry job is queued (payload as Withdrawal::submit pushes it)
GdprService::anonymizeGuest((string)$o['customer_email'], 'admin');
$show = fn() => json_encode($db->query("SELECT customer_email, refund_iban IS NOT NULL AS iban_kept, iban_token IS NOT NULL AS has_token, erased_at IS NOT NULL AS erased FROM withdrawal_requests WHERE id = $sid")->fetch(PDO::FETCH_ASSOC));
echo "after erasure: ", $show(), "\n";
$before = (int)$db->query("SELECT COALESCE(MAX(id),0) FROM email_log")->fetchColumn();
WorkerJobs::handleWithdrawalAccountMail(['order_id' => $oid, 'statement_id' => $sid], ['attempts' => 0, 'max_attempts' => 3]);
echo "after the retry job: ", $show(), "\n";
foreach ($db->query("SELECT * FROM email_log WHERE id > $before")->fetchAll(PDO::FETCH_ASSOC) as $m) echo "mail: ", json_encode(array_intersect_key($m, array_flip(['template', 'recipient', 'to_email', 'email', 'status', 'subject']))), "\n";

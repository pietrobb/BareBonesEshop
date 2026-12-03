<?php
// R73 secA (GDPR): the IBAN link of a withdrawal statement (R71 #3 fix) keeps working after the customer's erasure and after
// the order is cancelled and refunded: it writes a new IBAN into the erased statement, which nothing removes later
// (ManualRefundPayout::forgetErasedIban() covers rma_requests only). usage: php erased_statement_iban.php SHOP
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$db = Db::get();
$order = $db->query("SELECT * FROM orders WHERE store_id='default' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
// the order: paid by bank transfer, then cancelled and refunded by hand (nothing owed any more)
$db->prepare("UPDATE orders SET payment_id = NULL, status = 'cancelled', payment_status = 'refunded' WHERE id = ?")->execute([$order['id']]);
$token = bin2hex(random_bytes(24)) . sprintf('%08x', time());
$db->prepare("INSERT INTO withdrawal_requests (store_id, order_id, order_number, customer_name, customer_email, items, reason, received_at, refund_iban, iban_token, erased_at)
    VALUES ('default', ?, ?, 'x', 'x', '{}', '', ?, NULL, ?, ?)")->execute([$order['id'], $order['order_number'], gmdate('Y-m-d H:i:s'), hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
$id = (int)$db->lastInsertId();
echo "statement #$id: erased, order cancelled+refunded, IBAN NULL\n";
$r = ManualRefundPayout::confirmIbanByToken($token, 'SK31 1200 0000 1987 4263 7541');
echo 'link used after erasure: ', json_encode($r), "\n";
echo 'statement now: ', json_encode($db->query("SELECT refund_iban, iban_confirmed_at, erased_at FROM withdrawal_requests WHERE id = $id")->fetch(PDO::FETCH_ASSOC)), "\n";
$db->prepare('DELETE FROM withdrawal_requests WHERE id = ?')->execute([$id]);
$db->prepare("UPDATE orders SET payment_id = ?, status = ?, payment_status = ? WHERE id = ?")->execute([$order['payment_id'], $order['status'], $order['payment_status'], $order['id']]);

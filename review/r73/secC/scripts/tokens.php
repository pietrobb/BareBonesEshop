<?php
// usage: php tokens.php <shop>  -> prints a valid stock-notify confirm token and a refund-account (rma) token
chdir($argv[1]);
require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$db = Db::get();
$pid = (int)$db->query("SELECT id FROM products ORDER BY id LIMIT 1")->fetchColumn();
$tok = bin2hex(random_bytes(32));
$db->prepare("DELETE FROM back_in_stock_requests WHERE email='bis@example.com'")->execute();
$db->prepare("INSERT INTO back_in_stock_requests (store_id, product_id, email, locale, created_at, token_hash) VALUES ('default', ?, 'bis@example.com', 'sk', " . Db::now() . ", ?)")->execute([$pid, hash('sha256', $tok)]);
echo "confirm=", $tok, " pending=", BackInStock::pendingForToken($tok) ? 'yes' : 'no', "\n";


// minimal order + open return + withdrawal statement, to mint real refund-account tokens (rma and statement variants)
$db->exec("DELETE FROM rma_requests WHERE rma_number='RMA-R73'");
$db->exec("DELETE FROM withdrawal_requests WHERE order_number='ORD-R73'");
$db->exec("DELETE FROM orders WHERE order_number='ORD-R73'");
$db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, locale, store_id) VALUES ('ORD-R73','delivered','paid','Victim','victim@example.com','bank_transfer','',1000,1000,'eur','sk','default')")->execute();
$oid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO rma_requests (rma_number, order_id, status, store_id) VALUES ('RMA-R73', ?, 'requested', 'default')")->execute([$oid]);
$rma = (int)$db->lastInsertId();
echo "rma=$rma t=", ManualRefundPayout::issueIbanToken($rma), "\n";
$db->prepare("INSERT INTO withdrawal_requests (store_id, order_id, order_number, customer_name, customer_email, items, reason, received_at) VALUES ('default', ?, 'ORD-R73', 'Victim', 'victim@example.com', '{}', '', " . Db::now() . ")")->execute([$oid]);
echo "statement t=", ManualRefundPayout::issueStatementToken((int)$db->lastInsertId()), "\n";

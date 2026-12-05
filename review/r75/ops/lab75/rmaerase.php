<?php
// php rmaerase.php <tree> <smtpport> <smtpdir>
// R75 (84cd50c): a customer's return request whose acknowledgement the SMTP server refused queues rma_received_mail;
// the customer then erases the account (GDPR Art. 17: rma_requests.erased_at set, reason scrubbed). When SMTP is back the
// job rebuilds the receipt from the erased return and mails it to the order's retained address
// (Withdrawal::acknowledgeStatement() skips an erased statement; Rma::acknowledge() has no such check).
// Also: a complaint whose receipt was refused, then the customer erased: complaint_mail still sends.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $port = (int)$argv[2]; $dir = $argv[3];
r75_smtp($port); r75_mode($dir, 'ok');
$email = 'rmaerase-' . bin2hex(random_bytes(3)) . '@example.test';
$db->prepare("INSERT INTO customers (store_id, email, password_hash, name, status) VALUES ('default', ?, '!test!', 'Erik Erased', 'active')")->execute([$email]);
$cid = (int)$db->lastInsertId();
$p = r75_product();
$db->prepare("INSERT INTO orders (order_number, status, payment_status, customer_id, customer_name, customer_email, payment_method, payment_id, subtotal, total, currency, store_id, locale, delivered_at)
    VALUES (?, 'delivered', 'paid', ?, 'Erik Erased', ?, 'card', 'pi_r75', 2000, 2000, 'eur', 'default', 'en', ?)")
    ->execute(['R75E-' . bin2hex(random_bytes(3)), $cid, $email, gmdate('Y-m-d H:i:s', time() - 2 * 86400)]);
$oid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO order_items (order_id, product_id, sku, name, quantity, unit_price, total) VALUES (?, ?, ?, 'R75 chair', 2, 1000, 2000)")->execute([$oid, (int)$p['id'], $p['sku']]);
$line = (int)$db->lastInsertId();
r75_mode($dir, 'refuse');
[$ok, $rmaId, $err] = Rma::create($oid, $cid, 'Too small, my flat at Main 1 is tiny', [$line => 1]);
$c = Complaints::submit(Orders::byId($oid), $line, 'Erik Erased', 'cracked leg', 'repair');
echo "order $oid rma ", json_encode([$ok, $rmaId, $err]), " complaint ", json_encode([$c['ok'], $c['id'] ?? 0, $c['confirmation'] ?? '']), "; email_log: ", r75_log($oid), "\n";
echo "  queued rma_received_mail=", r75_open('rma_received_mail', 'rma_id', (int)$rmaId), " complaint_mail=", r75_open('complaint_mail', 'complaint_id', (int)$c['id']), "\n";
$g = GdprService::anonymizeCustomer($cid, 'r75');
$r = $db->query("SELECT erased_at, reason FROM rma_requests WHERE id = " . (int)$rmaId)->fetch(PDO::FETCH_ASSOC);
echo "  erased: {$g['status']}; return now ", json_encode($r), "; order email ", Orders::byId($oid)['customer_email'], "\n";
echo "  still queued after erasure: rma_received_mail=", r75_open('rma_received_mail', 'rma_id', (int)$rmaId), " complaint_mail=", r75_open('complaint_mail', 'complaint_id', (int)$c['id']), "\n";
r75_mode($dir, 'ok');
$seen = r75_seen($dir);
r75_tick($root, 3);
foreach (r75_mails($dir, $seen) as [$to, $tpl, $raw]) {
    $body = quoted_printable_decode($raw);
    echo "  SMTP got after erasure: $tpl -> $to", str_contains($body, 'erased per GDPR') || str_contains($body, '[erased') ? ' [body carries the erasure marker as the reason]' : '', str_contains($body, 'Main 1') ? ' [original reason]' : '', "\n";
}

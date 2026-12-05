<?php
// R73 #12 re-check (real services): withdrawal statement IBAN link after erasure / after refund; daily cleanup of an erased
// statement's IBAN. usage: php statement_iban.php SHOP BASEURL
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$base = $argv[2] ?? 'http://127.0.0.1:18500';
$db = Db::get();
$src = $db->query("SELECT * FROM orders WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
$srcItems = $db->query("SELECT * FROM order_items WHERE order_id = 1")->fetchAll(PDO::FETCH_ASSOC);
function cloneOrder(PDO $db, array $src, array $items, string $tag, int $qty = 1): array {
    $row = $src; unset($row['id']);
    $row['order_number'] = 'R74-' . $tag . '-' . bin2hex(random_bytes(3));
    $row['customer_email'] = strtolower($tag) . '-' . bin2hex(random_bytes(3)) . '@example.test';
    $row['status'] = 'processing'; $row['payment_status'] = 'paid'; $row['payment_id'] = null; $row['created_at'] = gmdate('Y-m-d H:i:s');
    $cols = array_keys($row);
    $db->prepare('INSERT INTO orders (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
    $oid = (int)$db->lastInsertId();
    for ($n = 0; $n < $qty; $n++) foreach ($items as $it) {
        unset($it['id']); $it['order_id'] = $oid; $c = array_keys($it);
        $db->prepare('INSERT INTO order_items (' . implode(',', $c) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')')->execute(array_values($it));
    }
    return Orders::byId($oid);
}
function page(string $base, string $token): string {
    $ctx = stream_context_create(["http" => ["ignore_errors" => true]]); $h = @file_get_contents($base . "/?page=refund-account&t=" . $token, false, $ctx); $code = (int)substr((string)($http_response_header[0] ?? ""), 9, 3);
    return $code . " " . (preg_match("/name=\"refund_iban\"/", (string)$h) ? "FORM (link works)" : "no form (link dead)");
}
function stmt(PDO $db, int $id): string { return json_encode($db->query("SELECT refund_iban, iban_token IS NOT NULL AS has_token, iban_confirmed_at, erased_at FROM withdrawal_requests WHERE id = $id")->fetch(PDO::FETCH_ASSOC)); }
$iban = 'SK31 1200 0000 1987 4263 7541';

// A: erasure
$o = cloneOrder($db, $src, $srcItems, 'A');
$items = array_column($db->query("SELECT id FROM order_items WHERE order_id = {$o['id']}")->fetchAll(PDO::FETCH_ASSOC), 'id');
$r = Withdrawal::submit($o, 'A', $items); echo "A submit: ", json_encode(['ok' => $r['ok'], 'error' => $r['error'], 'id' => $r['id']]), "\n";
$t = ManualRefundPayout::issueStatementToken((int)$r['id']);
echo "A before erasure: ", page($base, $t), "\n";
GdprService::anonymizeGuest((string)$o['customer_email'], 'admin');
echo "A after erasure: ", page($base, $t), " ", stmt($db, (int)$r['id']), "\n";
echo "A confirm after erasure: ", json_encode(ManualRefundPayout::confirmIbanByToken($t, $iban)), "\n";

// B: refunded
$o = cloneOrder($db, $src, $srcItems, 'B');
$items = array_column($db->query("SELECT id FROM order_items WHERE order_id = {$o['id']}")->fetchAll(PDO::FETCH_ASSOC), 'id');
$r = Withdrawal::submit($o, 'B', $items); $t = ManualRefundPayout::issueStatementToken((int)$r['id']);
echo "B before refund: ", page($base, $t), "\n";
$db->prepare("UPDATE orders SET status='cancelled', payment_status='refunded' WHERE id=?")->execute([$o['id']]);
echo "B after refund: ", page($base, $t), "\n";

// C: erased statement keeps the IBAN while money is owed; cleanup drops it once refunded
$o = cloneOrder($db, $src, $srcItems, 'C');
$items = array_column($db->query("SELECT id FROM order_items WHERE order_id = {$o['id']}")->fetchAll(PDO::FETCH_ASSOC), 'id');
$r = Withdrawal::submit($o, 'C', $items, '', $iban); $cid = (int)$r['id'];
GdprService::anonymizeGuest((string)$o['customer_email'], 'admin');
echo "C erased while paid: ", stmt($db, $cid), "\n";
RetentionCleanup::run([]); echo "C cleanup while owed: ", stmt($db, $cid), "\n";
$db->prepare("UPDATE orders SET status='cancelled', payment_status='refunded' WHERE id=?")->execute([$o['id']]);
$res = RetentionCleanup::run([]); echo "C cleanup after refund: ", stmt($db, $cid), " erased_statement_ibans=", $res['erased_statement_ibans'] ?? '?', "\n";

// D: partial withdrawal (one of two lines), erased, the withdrawn part refunded (partially_refunded): IBAN kept?
$o = cloneOrder($db, $src, $srcItems, 'D', 2);
$items = array_column($db->query("SELECT id FROM order_items WHERE order_id = {$o['id']}")->fetchAll(PDO::FETCH_ASSOC), 'id');
$r = Withdrawal::submit($o, 'D', [$items[0]], '', $iban); $did = (int)$r['id'];
echo "D submit: ", json_encode(['ok' => $r['ok'], 'error' => $r['error']]), "\n";
GdprService::anonymizeGuest((string)$o['customer_email'], 'admin');
$db->prepare("UPDATE orders SET payment_status='partially_refunded' WHERE id=?")->execute([$o['id']]);
RetentionCleanup::run([]); echo "D partial: withdrawn part refunded, cleanup: ", stmt($db, $did), "\n";
// D2: the rest of that order is then delivered and closed (nothing owed any more): IBAN still kept
$db->prepare("UPDATE orders SET status='delivered' WHERE id=?")->execute([$o['id']]);
RetentionCleanup::run([]); echo "D2 partial, rest delivered, cleanup: ", stmt($db, $did), " holdsPayment=", json_encode(Withdrawal::holdsPayment(Orders::byId((int)$o['id']))), "\n";

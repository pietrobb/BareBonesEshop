<?php
// R73: withdrawal (public form) checks: R71 #3/#4/#11/#13 behaviour, R72 #12 (part shipped, rest cancelled). php s3_withdrawal.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
require_once R36_ROOT . '/src/Entrypoints/Storefront/WithdrawalPages.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$IBAN = 'SK6807200002891987426353';
$bt = function (array $lines) use ($A) { $r = r36_checkout($lines, ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'pickup', 'email' => 'w' . bin2hex(random_bytes(3)) . '@example.test']); $o = Orders::byId((int)$r['order_id']);
    PaymentService::recordAdminPayment($o, 'paid', (int)$o['total'], 'transfer', 'admin'); return (int)$r['order_id']; };
$mails = fn(int $oid) => json_encode(array_column($db->query("SELECT template, status FROM email_log WHERE order_id=$oid ORDER BY id")->fetchAll(), 'status', 'template'));
$wr = fn(int $oid) => json_encode($db->query("SELECT id, items, rma_id, refund_iban IS NOT NULL AS has_iban, iban_confirmed_at IS NOT NULL AS confirmed, iban_token IS NOT NULL AS has_token FROM withdrawal_requests WHERE order_id=$oid ORDER BY id")->fetchAll());

echo "== W1 (R71 #3): bank transfer paid, withdrawal before dispatch with an IBAN typed on the public form\n";
$oid = $bt([[$A, 2]]); r50_drain($log, 200, true); $o = Orders::byId($oid);
$res = Withdrawal::submit($o, 'Jana', [(int)Orders::items($oid)[0]['id']], '', $IBAN); r50_drain($log, 200, true);
echo "submit: " . json_encode(array_intersect_key($res, array_flip(['ok', 'error', 'rma_id']))) . "\n  statements: " . $wr($oid) . "\n  mails: " . $mails($oid) . "\n";
$st = $db->query("SELECT * FROM withdrawal_requests WHERE order_id=$oid")->fetch();
echo "  statementIbanConfirmed (admin sees whole IBAN only if true): " . json_encode(ManualRefundPayout::statementIbanConfirmed($st)) . "\n";
$tok = ManualRefundPayout::issueStatementToken((int)$st['id']);
echo "  confirm with another IBAN via link: " . json_encode(ManualRefundPayout::confirmIbanByToken($tok, 'CZ6508000000192000145399')) . "\n";
$st = $db->query("SELECT * FROM withdrawal_requests WHERE order_id=$oid")->fetch();
echo "  after link: iban=" . ManualRefundPayout::maskIban((string)$st['refund_iban']) . " confirmed=" . json_encode(ManualRefundPayout::statementIbanConfirmed($st)) . "\n";
OrderWorkflow::transition($oid, 'cancelled', 'withdrawn before dispatch'); r50_drain($log, 200, true);
echo "  merchant cancels: " . r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n  awaiting payouts: " . json_encode(ManualRefundPayout::awaiting(Orders::byId($oid))) . "\n";

echo "== W2 (R71 #4): form after an IBAN error keeps the chosen lines/units (render)\n";
$oid = $bt([[$A, 2], [$B, 1]]); $o = Orders::byId($oid); $it = Orders::items($oid);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['withdrawal_step' => 'confirm', 'order_number' => $o['order_number'], 'email' => $o['customer_email'], 'name' => 'Jana', 'items' => [(string)$it[0]['id']],
    'qty' => [(string)$it[0]['id'] => '1', (string)$it[1]['id'] => '1'], 'refund_iban' => 'SK0000000000000000000000', 'csrf_token' => Security::csrfToken()];
$html = renderWithdrawal();
preg_match_all('/<input type="checkbox" name="items\[\]" value="(\d+)"( checked)?>.*?name="qty\[\d+\]" value="(\d+)"/s', $html, $m, PREG_SET_ORDER);
echo "  rendered lines after IBAN error: " . json_encode(array_map(fn($x) => ['id' => $x[1], 'checked' => $x[2] !== '', 'qty' => $x[3]], $m)) . " (expected only A checked with 1)\n";
echo "  statements recorded: " . $wr($oid) . "\n";

echo "== W3 (R71 #13): quantity 0 and per-order statement cap\n";
$oid = $bt([[$A, 9]]); $o = Orders::byId($oid); $iid = (int)Orders::items($oid)[0]['id'];
echo "  qty 0: " . json_encode(array_intersect_key(Withdrawal::submit($o, 'X', [$iid], '', null, [$iid => 0]), array_flip(['ok', 'error']))) . "\n";
echo "  qty -3: " . json_encode(array_intersect_key(Withdrawal::submit($o, 'X', [$iid], '', null, [$iid => -3]), array_flip(['ok', 'error']))) . "\n";
$out = []; for ($i = 1; $i <= 7; $i++) $out[] = Withdrawal::submit(Orders::byId($oid), 'Spam <b>text</b>', [$iid], 'visit http://evil.example', null, [$iid => 1])['error'] ?? 'ok';
echo "  7 single-unit statements: " . json_encode($out) . " mails=" . $mails($oid) . "\n";

echo "== W4 (R72 #12): bank transfer paid, A shipped+delivered, rest cancelled (refund flagged), consumer withdraws from A with IBAN\n";
$oid = $bt([[$A, 2], [$B, 2]]); r50_drain($log, 200, true);
$sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
OrderWorkflow::transition($oid, 'cancelled', 'B out of stock'); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo "  after cancel: " . r73_state($db, $oid) . " tx: " . r73_tx($db, $oid) . "\n";
echo "  refusal=" . json_encode(Withdrawal::refusal($o)) . " openItems=" . json_encode(array_map(fn($i) => [$i['sku'], $i['quantity']], Withdrawal::openItems($o))) . " asksIban=" . json_encode(Withdrawal::asksIban($o)) . " holdsPayment=" . json_encode(Withdrawal::holdsPayment($o)) . "\n";
$res = Withdrawal::submit($o, 'Jana', [(int)Orders::items($oid)[0]['id']], '', $IBAN); r50_drain($log, 200, true);
echo "  submit: " . json_encode(array_intersect_key($res, array_flip(['ok', 'error', 'rma_id']))) . "\n  statements: " . $wr($oid) . "\n  rmas: " . json_encode($db->query("SELECT id, status, refund_iban IS NOT NULL has_iban FROM rma_requests WHERE order_id=$oid")->fetchAll()) . "\n  mails: " . $mails($oid) . "\n";
echo "  awaitsReturn=" . json_encode(Withdrawal::awaitsReturn($oid)) . " awaiting payouts=" . json_encode(ManualRefundPayout::awaiting($o)) . "\n";
foreach ($log as $l) echo "LOG $l\n";

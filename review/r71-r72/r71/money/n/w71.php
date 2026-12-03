<?php
// R71 money: withdrawal / partial withdrawal / delivery refund / COD fee / manual payout scenarios. php w71.php sqlite|mysql [scenario...]
require __DIR__ . '/lib50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1] ?? 'sqlite';
$target = $driver === 'sqlite' ? __DIR__ . '/tmp/w71.db' : 'bbe_r71_money_' . basename(__DIR__) . '_w71';
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$P = ['A' => r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 100000]), 'B' => r50_product($db, 'default', 'B10', 1250, 'eur', [$wh => 100000], 'simple', 'deny', 'reduced'),
      'EB' => r50_product($db, 'default', 'EB', 990, 'eur', [], 'digital', 'deny', 'books')];
$GLOBALS['captured'] = [];
$log = [];
function drain(): void { global $log; r50_drain($log, 500, true);
    // withdrawal_return jobs (worker.php handler)
    foreach (JobQueue::pull(200) as $job) { if (($job['type'] ?? '') !== Withdrawal::RETURN_JOB) continue; $p = JobQueue::markProcessing($job); if ($p === '') continue; JobQueue::beginWork($p);
        try { Withdrawal::openWithdrawnReturn((array)$job['payload']); JobQueue::complete($p); } catch (Throwable $e) { echo "  JOBFAIL withdrawal_return ", $e->getMessage(), "\n"; JobQueue::fail($p, $job, 'x'); } finally { JobQueue::endWork(); } } }
function place(array $lines, string $pay, string $ship, array $extra = []): int {
    global $P; $r = r36_checkout(array_map(fn($k, $q) => [$P[$k], $q], array_keys($lines), $lines), ['country' => 'SK', 'payment_method' => $pay, 'shipping_method' => $ship] + $extra);
    if (empty($r['order_id'])) { echo "  CHECKOUT REFUSED ", json_encode($r), "\n"; return 0; }
    return (int)$r['order_id'];
}
function snap(int $oid): string { $o = Orders::byId($oid); $s = json_decode((string)$o['financial_snapshot'], true) ?: [];
    $c = array_map(fn($x) => ($x['type'] ?? '?') . ':' . ($x['gross'] ?? '?') . '/' . ($x['net'] ?? '?') . '@' . ($x['rate_basis_points'] ?? '?'), $s['components'] ?? []);
    $rs = json_decode((string)$o['shipping_rate_snapshot'], true) ?: [];
    return "total={$o['total']} ship={$o['shipping_cost']} fee=" . ($o['payment_fee'] ?? '?') . " std=" . json_encode($rs['standard_delivery'] ?? null) . ' comps=' . implode(' ', $c); }
function deliver(int $oid): void { foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'gls', 'T' . $sid); $o = Orders::byId($oid);
    if ($o['status'] !== 'shipped') { try { OrderWorkflow::transition($oid, 'shipped', 't'); } catch (Throwable $e) {} }
    OrderWorkflow::transition($oid, 'delivered', 't'); drain(); }
function payBank(int $oid): void { PaymentService::transitionPayment($oid, 'paid', 'admin.payment_confirmed', 0, 'bank_' . $oid); OrderWorkflow::transition($oid, 'paid', 'bank'); drain(); $o = Orders::byId($oid); if ($o['payment_status'] !== 'paid') echo "  payBank: ps={$o['payment_status']}\n"; if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid); }
function payCard(int $oid): void { $o = Orders::byId($oid); PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe'); $GLOBALS['captured'][$oid] = (int)$o['total']; drain(); if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid); }
function receiveRefund(int $rma): array { Rma::setStatus($rma, 'approved'); $dec = []; foreach (Rma::items($rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'] - (int)$ri['received_quantity'], 'disposition' => 'restock']; Rma::receive($rma, $dec, 'rc' . $rma);
    $r = Rma::byId($rma); $src = InvoiceService::byOrderId((int)$r['order_id']); $q = InvoiceService::creditableQuantities($rma);
    $c = InvoiceService::credit((int)$src['id'], $rma, $q, 'admin-credit-' . $rma . '-' . InvoiceService::creditAttempts($rma)); drain(); return $c; }
function docs(int $oid): string { global $db; $o = ''; foreach ($db->query("SELECT i.id, i.type, i.total_gross, i.total_net, i.status FROM invoices i WHERE order_id=$oid ORDER BY id")->fetchAll() as $d) {
    $o .= "\n    {$d['type']}#{$d['id']} {$d['status']} gross={$d['total_gross']} net={$d['total_net']}"; foreach ($db->query("SELECT order_item_id, rma_item_id, quantity, gross, net, rate_basis_points FROM credit_note_items WHERE credit_note_id={$d['id']}")->fetchAll() as $l) $o .= "\n       line " . json_encode($l); }
    foreach ($db->query("SELECT id, amount, status, rma_id FROM order_refunds WHERE order_id=$oid")->fetchAll() as $r) $o .= "\n    refund " . json_encode($r);
    $x = Orders::byId($oid); $o .= "\n    order status={$x['status']} pay={$x['payment_status']} refunded_ledger=" . PaymentService::refundedAmount($oid); return $o; }
function inv(int $oid, bool $final = false) { global $db; $v = cn_check($db, [$oid], $final); echo $v ? "  CN_CHECK: " . implode(' | ', array_map(fn($s) => substr($s, 0, 200), $v)) . "\n" : "  cn_check ok\n"; }
$IBAN = 'SK3112000000198742637541';
$want = array_slice($argv, 2);
$S = [];
// A: bank transfer, full withdrawal (all lines), delivered -> statement opens return -> refund awaits payout -> delivery refunded?
$S['A'] = function () use ($IBAN) { $oid = place(['A' => 1, 'B' => 2], 'bank_transfer', 'gls'); payBank($oid); deliver($oid); echo "  ", snap($oid), "\n";
    $o = Orders::byId($oid); $items = array_column(Orders::items($oid), 'id');
    $r = Withdrawal::submit($o, 'X', $items, '', $IBAN); echo "  submit ", json_encode(array_intersect_key($r, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    $c = receiveRefund((int)$r['rma_id']); echo "  credit gross=", $c['total_gross'], docs($oid), "\n";
    $aw = ManualRefundPayout::awaiting(Orders::byId($oid)); echo "  awaiting ", json_encode($aw), "\n";
    // IBAN from withdrawal form unconfirmed -> confirm must refuse
    echo "  confirm(unconfirmed iban) => ", var_export(ManualRefundPayout::confirm($oid, $aw[0]['refund_id'], 'adm', 'sent'), true), "\n";
    ManualRefundPayout::setIbanByAdmin($oid, (int)$r['rma_id'], $IBAN, 'adm');
    echo "  confirm => ", var_export(ManualRefundPayout::confirm($oid, $aw[0]['refund_id'], 'adm', 'sent ref 1'), true), " again => ", var_export(ManualRefundPayout::confirm($oid, $aw[0]['refund_id'], 'adm', 'sent ref 1'), true), "\n"; drain();
    echo "  after", docs($oid), "\n"; inv($oid, true); };
// B: partial withdrawal (one line), then the rest by a second statement
$S['B'] = function () use ($IBAN) { $oid = place(['A' => 1, 'B' => 2], 'bank_transfer', 'gls'); payBank($oid); deliver($oid); echo "  ", snap($oid), "\n";
    $items = Orders::items($oid); $o = Orders::byId($oid);
    $r1 = Withdrawal::submit($o, 'X', [(int)$items[1]['id']], '', $IBAN, [(int)$items[1]['id'] => 1]); echo "  submit1 (B x1 of 2) ", json_encode(array_intersect_key($r1, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    ManualRefundPayout::setIbanByAdmin($oid, (int)$r1['rma_id'], $IBAN, 'adm');
    $c1 = receiveRefund((int)$r1['rma_id']); echo "  credit1 gross=", $c1['total_gross'], "\n";
    $o = Orders::byId($oid);
    $r2 = Withdrawal::submit($o, 'X', [(int)$items[0]['id'], (int)$items[1]['id']], '', $IBAN); echo "  submit2 (rest) ", json_encode(array_intersect_key($r2, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    ManualRefundPayout::setIbanByAdmin($oid, (int)$r2['rma_id'], $IBAN, 'adm');
    $c2 = receiveRefund((int)$r2['rma_id']); echo "  credit2 gross=", $c2['total_gross'], docs($oid), "\n";
    foreach (ManualRefundPayout::awaiting(Orders::byId($oid)) as $a) ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent');
    drain(); echo "  after", docs($oid), "\n"; inv($oid, true); };
// C: COD, delivered (collected), full withdrawal: shipping refunded, COD surcharge not
$S['C'] = function () use ($IBAN) { $oid = place(['A' => 1], 'cod', 'gls'); echo "  ", snap($oid), "\n"; deliver($oid); if (!InvoiceService::byOrderId($oid)) InvoiceService::issue($oid); drain();
    $o = Orders::byId($oid); echo "  after delivery pay={$o['payment_status']}\n";
    $r = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); echo "  submit ", json_encode(array_intersect_key($r, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    ManualRefundPayout::setIbanByAdmin($oid, (int)$r['rma_id'], $IBAN, 'adm');
    $c = receiveRefund((int)$r['rma_id']); echo "  credit gross=", $c['total_gross'], docs($oid), "\n"; inv($oid); };
// D: COD withdrawn on its way, then refused (returned, unpaid): closure credit note, no return, no payout
$S['D'] = function () use ($IBAN) { $oid = place(['A' => 1, 'B' => 1], 'cod', 'packeta_home_x'); if (!$oid) $oid = place(['A' => 1, 'B' => 1], 'cod', 'gls'); echo "  ", snap($oid), "\n";
    foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'gls', 'T'); $o = Orders::byId($oid); if ($o['status'] !== 'shipped') OrderWorkflow::transition($oid, 'shipped', 't'); drain();
    if (!InvoiceService::byOrderId($oid)) { try { InvoiceService::issue($oid); } catch (Throwable $e) { echo "  issue: ", $e->getMessage(), "\n"; } }
    $o = Orders::byId($oid); $r = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); echo "  submit ", json_encode(array_intersect_key($r, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    OrderWorkflow::transition($oid, 'returned', 'refused'); drain(); echo "  after refused", docs($oid), "\n"; inv($oid, true);
    $y = (int)date('Y'); foreach (['SalesReport'] as $c) {} };
// E: card order full withdrawal -> delivery line refunded through provider; refunds <= paid
$S['E'] = function () { $oid = place(['A' => 1, 'B' => 1], 'card', 'gls'); payCard($oid); deliver($oid); echo "  ", snap($oid), "\n";
    $o = Orders::byId($oid); $r = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), ''); echo "  submit ", json_encode(array_intersect_key($r, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    [$ok, $rma, $err] = Rma::create($oid, null, 'withdrawal', array_column(array_map(fn($i) => ['id' => $i['id'], 'q' => $i['quantity']], Orders::items($oid)), 'q', 'id')); echo "  rma $ok $rma $err\n";
    $c = receiveRefund((int)$rma); echo "  credit gross=", $c['total_gross'], docs($oid), " provider_refunded=", R50Gateway::$refunded['o' . $oid] ?? 0, "\n"; inv($oid, true); };
// F: payout cancel then refund again then confirm
$S['F'] = function () use ($IBAN) { $oid = place(['A' => 2], 'bank_transfer', 'gls'); payBank($oid); deliver($oid);
    $o = Orders::byId($oid); $r = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); ManualRefundPayout::setIbanByAdmin($oid, (int)$r['rma_id'], $IBAN, 'adm');
    $c = receiveRefund((int)$r['rma_id']); $aw = ManualRefundPayout::awaiting(Orders::byId($oid)); echo "  credit ", $c['total_gross'], "\n";
    echo "  cancel => ", var_export(ManualRefundPayout::cancel($oid, $aw[0]['refund_id'], 'adm', 'bounced'), true), docs($oid), "\n";
    $q = InvoiceService::creditableQuantities((int)$r['rma_id']); $src = InvoiceService::byOrderId($oid);
    $c2 = InvoiceService::credit((int)$src['id'], (int)$r['rma_id'], $q, 'admin-credit-' . $r['rma_id'] . '-' . InvoiceService::creditAttempts((int)$r['rma_id'])); echo "  credit again ", $c2['total_gross'], "\n";
    foreach (ManualRefundPayout::awaiting(Orders::byId($oid)) as $a) echo "  confirm ", var_export(ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent'), true), "\n"; drain();
    echo "  after", docs($oid), "\n"; inv($oid, true); };

// G: pay-by-invoice order delivered UNPAID, full withdrawal -> return -> "Refunded" -> payout awaiting for money never received?
$S['G'] = function () use ($IBAN) { global $db; $db->exec("UPDATE payment_methods SET active=1 WHERE code='invoice'"); $oid = place(['A' => 1], 'invoice', 'gls', ['company' => '', 'ico' => '']); if (!$oid) return; echo "  ", snap($oid), "\n";
    try { InvoiceService::issue($oid); } catch (Throwable $e) { echo "  issue before delivery: ", $e->getMessage(), "\n"; }
    deliver($oid); if (!InvoiceService::byOrderId($oid)) { try { InvoiceService::issue($oid); } catch (Throwable $e) { echo "  issue: ", $e->getMessage(), "\n"; } }
    $o = Orders::byId($oid); echo "  delivered: status={$o['status']} pay={$o['payment_status']} invoice=", InvoiceService::byOrderId($oid) ? 'yes' : 'no', " asksIban=", var_export(Withdrawal::asksIban($o), true), " holdsPayment=", var_export(Withdrawal::holdsPayment($o), true), "\n";
    $r = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); echo "  submit ", json_encode(array_intersect_key($r, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    if (!$r['rma_id']) return; ManualRefundPayout::setIbanByAdmin($oid, (int)$r['rma_id'], $IBAN, 'adm');
    try { $c = receiveRefund((int)$r['rma_id']); echo "  credit gross=", $c['total_gross'], "\n"; } catch (Throwable $e) { echo "  credit: ", $e->getMessage(), "\n"; }
    echo "  awaiting=", json_encode(ManualRefundPayout::awaiting(Orders::byId($oid))), docs($oid), "\n";
    foreach (ManualRefundPayout::awaiting(Orders::byId($oid)) as $a) echo "  confirm ", var_export(ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent'), true), "\n"; drain();
    echo "  after", docs($oid), "\n"; };
// H: COD order, refused unpaid with NO withdrawal; then same with partly delivered? Check OSS/sales net
$S['H'] = function () { global $db; $oid = place(['A' => 1, 'B' => 1], 'cod', 'gls'); if (!$oid) return; echo "  ", snap($oid), "\n";
    foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'packeta', 'Z1'); $o = Orders::byId($oid); if ($o['status'] !== 'shipped') OrderWorkflow::transition($oid, 'shipped', 't'); drain();
    echo "  invoice at ship: ", InvoiceService::byOrderId($oid) ? 'yes' : 'no', "\n"; if (!InvoiceService::byOrderId($oid)) { try { InvoiceService::issue($oid); } catch (Throwable $e) { echo "  issue: ", $e->getMessage(), "\n"; } }
    OrderWorkflow::transition($oid, 'returned', 'refused'); drain(); echo "  after", docs($oid), "\n";
    $y = (int)substr(ShopTime::date('Y-m-d'), 0, 4); echo "  oss stored=", json_encode(r36_stored($db, ['default'], $y)), " oracle=", json_encode(r36_oracle($db, ['default'], $y)['sum']), "\n"; };

// G2: B2B member (approved company, invoice purchase) buys on account with the company field left empty; delivered unpaid
$S['G2'] = function () use ($IBAN) { global $db, $P;
    $db->prepare("INSERT INTO companies (store_id, code, legal_name, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('default', 'g2-co', 'G2 s.r.o.', 'approved', 0, 14, 1, 1)")->execute(); $co = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO customers (store_id, email, password_hash, name, company_id, status) VALUES ('default', 'g2@example.test', '!x!', 'G2 Buyer', ?, 'active')")->execute([$co]); $cid = (int)$db->lastInsertId();
    $_SESSION = []; Security::setRateDbForTesting(new PDO('sqlite::memory:')); Cart::add($P['A'], null, 1); $_SESSION['customer_id'] = $cid;
    $in = ['name' => 'G2 Buyer', 'email' => 'g2@example.test', 'phone' => '+421900000036', 'street' => 'Str 1', 'city' => 'City', 'zip' => '81101', 'country' => 'SK', 'payment_method' => 'invoice', 'shipping_method' => 'gls', 'company' => '', 'ico' => ''];
    $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions('SK', Cart::enriched()['items'] ?? []), 'key'), true); VatService::reset();
    $r = checkoutExecute($in, require R36_ROOT . '/config.php'); $oid = (int)($r['order_id'] ?? 0); if (!$oid) { echo "  REFUSED ", json_encode($r), "\n"; return; }
    $o = Orders::byId($oid); echo "  ", snap($oid), " pm={$o['payment_method']} businessBuyer=", var_export(Customers::isBusinessBuyer($cid), true), " businessPurchase=", var_export(Withdrawal::businessPurchase($o), true), "\n";
    deliver($oid); if (!InvoiceService::byOrderId($oid)) { try { InvoiceService::issue($oid); } catch (Throwable $e) { echo "  issue: ", $e->getMessage(), "\n"; } }
    $o = Orders::byId($oid); echo "  delivered: status={$o['status']} pay={$o['payment_status']} invoice=", InvoiceService::byOrderId($oid) ? 'yes' : 'no', " refusal=", var_export(Withdrawal::refusal($o), true), " asksIban=", var_export(Withdrawal::asksIban($o), true), " holdsPayment=", var_export(Withdrawal::holdsPayment($o), true), "\n";
    $w = Withdrawal::submit($o, 'X', array_column(Orders::items($oid), 'id'), '', $IBAN); echo "  withdrawal submit ", json_encode(array_intersect_key($w, ['ok'=>1,'error'=>1,'rma_id'=>1])), "\n";
    $rma = (int)$w['rma_id'];
    if (!$rma) { [$ok, $rma, $err] = Rma::create($oid, $cid, 'return', [ (int)Orders::items($oid)[0]['id'] => 1 ], $IBAN); echo "  account return $ok $rma $err\n"; $rma = (int)$rma; }
    if (!$rma) return; ManualRefundPayout::setIbanByAdmin($oid, $rma, $IBAN, 'adm');
    try { $c = receiveRefund($rma); echo "  credit gross=", $c['total_gross'], "\n"; } catch (Throwable $e) { echo "  credit: ", $e->getMessage(), "\n"; }
    echo "  awaiting=", json_encode(ManualRefundPayout::awaiting(Orders::byId($oid))), docs($oid), "\n";
    foreach (ManualRefundPayout::awaiting(Orders::byId($oid)) as $a) echo "  confirm ", var_export(ManualRefundPayout::confirm($oid, $a['refund_id'], 'adm', 'sent'), true), "\n"; drain();
    echo "  after", docs($oid), "\n"; $q = JobQueue::pull(100); foreach ($q as $j) if (($j['type'] ?? '') === 'email_send') echo "  mail ", $j['payload']['template'] ?? '?', "\n"; };

// I: card order, part shipped from main warehouse, unshipped rest cancelled (refunded); the consumer withdraws from the delivered goods
$S['I'] = function () { global $db, $P, $wh; $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $aux = (int)$db->lastInsertId();
    $C = r50_product($db, 'default', 'C5', 899, 'eur', [$aux => 1000], 'simple', 'deny', 'reduced2'); $P['C'] = $C;
    $oid = place(['A' => 1, 'C' => 1], 'card', 'gls'); payCard($oid); echo "  ", snap($oid), "\n";
    foreach (Fulfillment::planOrder($oid) as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=" . (int)$sid)->fetchColumn() === $wh) Fulfillment::ship((int)$sid, 'gls', 'T');
    OrderWorkflow::transition($oid, 'cancelled', 'rest out of stock'); drain(); $o = Orders::byId($oid);
    echo "  after cancel: status={$o['status']} pay={$o['payment_status']} refunded=", PaymentService::refundedAmount($oid), " withdrawal refusal=", var_export(Withdrawal::refusal($o), true), "\n";
    [$ok, $rma, $err] = Rma::create($oid, null, 'withdrawal by e-mail', [(int)Orders::items($oid)[0]['id'] => 1]); echo "  rma $ok/$rma/$err\n";
    $c = receiveRefund((int)$rma); echo "  credit ", $c['total_gross'], docs($oid), "\n  paid=", $o['total'], " back=", PaymentService::refundedAmount($oid), "\n"; };
foreach ($S as $k => $f) { if ($want && !in_array($k, $want, true)) continue; echo "== $k\n"; try { $f(); } catch (Throwable $e) { echo "  EXC ", get_class($e), ': ', $e->getMessage(), ' @', basename($e->getFile()), ':', $e->getLine(), "\n"; } }
foreach ($log as $l) echo "LOG $l\n";

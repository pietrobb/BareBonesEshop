<?php
// R73: HUF on account, 15 % coupon, part shipped, rest cancelled: the owed rest has fillér; the admin records the whole-forint
// transfer the company made. php s6_huf.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target, ['stores.hu.catalog_scope' => 'hu', 'stores.hu.provider_scope' => 'hu']);
r36_store('hu'); $log = [];
$wh = r73_wh($db, 'hu'); if (!$wh) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('w-hu', 'W', 10, 1, 'hu')")->execute(); $wh = (int)$db->lastInsertId(); }
$A = r50_product($db, 'hu', 'HA', 499900, 'huf', [$wh => 100]);
$B = r50_product($db, 'hu', 'HB', 129900, 'huf', [$wh => 100], 'simple', 'deny', 'reduced2');
$db->prepare("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order) VALUES ('hu', 'invoice', 'manual', 'Invoice', '', 'invoice', 0, 0, 0, 0, 0, 1, 25)")->execute();
$db->prepare("INSERT INTO payment_method_countries (store_id, method_code, country) VALUES ('hu', 'invoice', 'HU')")->execute();
$db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES ('hu', 'hu1', 'Kft', '12345678', 'approved', 999999999, 14, 1, 1)")->execute();
$db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES ('hu1@example.test', 'x', 'Buyer', 'active', '2026-01-01 00:00:00', 'hu', ?)")->execute([(int)$db->lastInsertId()]);
$cust = (int)$db->lastInsertId();
$r = r73_order_as($cust, [[$A, 3], [$B, 2]], 'invoice', ['country' => 'HU', 'zip' => '1011', 'coupon_code' => 'PCT15']);
$oid = (int)$r['order_id']; $o = Orders::byId($oid);
echo "order total={$o['total']} discount={$o['discount_amount']} (HUF, whole forints)\n";
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log, 200, true);
r73_ship($oid, $wh, [0 => 2]);
OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo r73_state($db, $oid) . "\n docs: " . r73_docs($db, $oid) . "\n";
$owed = PaymentService::owedAfterCancel($o);
$whole = intdiv($owed + 99, 100) * 100;
echo "owed=" . I18n::price($owed, 'huf') . " ($owed); the company transfers whole forints: $whole; Money::parseInput('" . number_format($owed / 100, 2, '.', '') . "', 'huf') = " . Money::parseInput(number_format($owed / 100, 2, '.', ''), 'huf') . "\n";
echo "shortfall for " . ($whole - 100) . ": " . PaymentService::adminPaymentShortfall($o, 'paid', $whole - 100) . "\n";
$flag = PaymentService::recordAdminPayment($o, 'paid', $whole, 'transfer', 'admin'); r50_drain($log, 200, true);
echo "recordAdminPayment($whole) -> flagged manual refund=" . json_encode($flag) . "\n tx: " . r73_tx($db, $oid) . "\n incidents: " . json_encode($db->query("SELECT code FROM operational_incidents")->fetchAll(PDO::FETCH_COLUMN)) . "\n";
foreach ($log as $l) echo "LOG $l\n";

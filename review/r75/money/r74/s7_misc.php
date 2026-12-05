<?php
// R73: R71 #11 (withdrawal from an on-account purchase without company fields), R71 #14 low part (company name only),
// R72 #12 per-customer coupon after part shipped / rest cancelled. php s7_misc.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db); $log = [];
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$c = r73_company($db, 'w11');
$oid = (int)r73_order_as($c, [[$A, 1]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'a'); OrderWorkflow::transition($oid, 'shipped', 's'); OrderWorkflow::transition($oid, 'delivered', 'd'); r50_drain($log, 200, true);
$o = Orders::byId($oid);
echo "R71#11 on-account order, billing company fields: " . json_encode(array_intersect_key(OrderAddress::billing($o), array_flip(OrderAddress::COMPANY_KEYS))) . " refusal=" . json_encode(Withdrawal::refusal($o)) . "\n";
$r = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'pickup', 'company' => 'Moja Firma']);
$o = Orders::byId((int)$r['order_id']);
echo "R71#14b consumer with a company name only: businessPurchase=" . json_encode(Withdrawal::businessPurchase($o)) . "\n";
Pricing::setConfig(['customer_groups' => ['guest' => ['name' => 'Guest', 'discount' => 0]], 'catalog_rules' => [], 'cart_rules' => [
    ['name' => 'PC1', 'type' => 'coupon', 'code' => 'PC1', 'discount_type' => 'fixed', 'discount_value' => 500, 'max_uses' => 0, 'per_customer' => 1, 'active' => true]]]);
$mail = 'pc@example.test';
$r = r36_checkout([[$A, 1], [$B, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup', 'coupon_code' => 'PC1', 'email' => $mail]);
$oid = (int)$r['order_id']; $o = Orders::byId($oid); $GLOBALS['captured'][$oid] = (int)$o['total'];
r73_pay_webhook($oid, (int)$o['total']); r50_drain($log, 200, true);
r73_ship($oid, $wh, [0 => 1]); OrderWorkflow::transition($oid, 'cancelled', 'B out of stock'); r50_drain($log, 200, true);
$r2 = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup', 'coupon_code' => 'PC1', 'email' => $mail]);
echo "R72#12 per-customer coupon after part-shipped cancel, same customer again: " . json_encode(array_intersect_key($r2, array_flip(['success', 'error_code']))) . " (expected refused)\n";
$r3 = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup', 'coupon_code' => 'PC1', 'email' => 'other@example.test']);
echo "   another customer: " . json_encode(array_intersect_key($r3, array_flip(['success', 'error_code']))) . "\n";
foreach ($log as $l) echo "LOG $l\n";

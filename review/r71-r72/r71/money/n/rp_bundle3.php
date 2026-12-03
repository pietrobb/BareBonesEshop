<?php
// Set = 1 x LAMP (list 2900, main warehouse) + 10 x BULB (list 10, aux warehouse), set price 3000. One parcel ships, the rest is cancelled.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_bundle3.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$a = r50_product($db, 'default', 'LAMP', 2900, 'eur', [$wMain => 50]);
$b = r50_product($db, 'default', 'BULB', 10, 'eur', [$wAux => 500]);
$bun = r50_product($db, 'default', 'SET', 3000, 'eur', []); $db->exec("UPDATE products SET stock = 50, product_type = 'bundle' WHERE id = $bun");
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 10, 1)")->execute([$bun, $a, $bun, $b]);
$log = [];
foreach ([['LAMP shipped, bulbs cancelled', $wMain], ['bulbs shipped, LAMP cancelled', $wAux]] as [$label, $wh]) {
    $r = r36_checkout([[$bun, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
    PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe'); r50_drain($log);
    foreach (Fulfillment::planOrder($oid) as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=$sid")->fetchColumn() === $wh) Fulfillment::ship($sid);
    OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log);
    printf("%-32s set 3000 (+shipping, total %d): refunded on cancel %d => customer pays %d for what shipped\n", $label, $o['total'], PaymentService::refundedAmount($oid), (int)$o['total'] - PaymentService::refundedAmount($oid));
}
echo "violations: ", json_encode(r50_check($db)), "\n";

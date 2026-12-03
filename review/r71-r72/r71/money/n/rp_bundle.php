<?php
// Repro: bundle split across warehouses, one parcel shipped, then the paid order is cancelled.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
$driver = $argv[1] ?? 'sqlite'; $target = $argv[2] ?? __DIR__ . '/tmp/rp_bundle.db';
$db = r50_boot($driver, $target, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$a = r50_product($db, 'default', 'COMP-A', 1000, 'eur', [$wMain => 5]);
$b = r50_product($db, 'default', 'COMP-B', 500, 'eur', [$wAux => 5]);
$bun = r50_product($db, 'default', 'BUNDLE', 3000, 'eur', []); $db->exec("UPDATE products SET stock = 50, product_type = 'bundle' WHERE id = $bun");
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 1, 1)")->execute([$bun, $a, $bun, $b]);
$r = r36_checkout([[$bun, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
if (empty($r['order_id'])) { print_r($r); exit(1); } $oid = (int)$r['order_id']; $o = Orders::byId($oid);
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'p1', 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
$log = []; r50_drain($log);
$ids = Fulfillment::planOrder($oid);
echo "planned shipments: ", count($ids), "\n";
foreach ($ids as $sid) { $sh = $db->query("SELECT warehouse_id FROM shipments WHERE id=$sid")->fetchColumn(); if ((int)$sh === $wMain) { Fulfillment::ship($sid); echo "shipped parcel from main (COMP-A)\n"; } }
echo "shippedUnits(bundle line) = ", Fulfillment::shippedUnits(Orders::items($oid)[0]), ", unshippedGross = ", Fulfillment::unshippedGross($oid), " of total ", $o['total'], "\n";
OrderWorkflow::transition($oid, 'cancelled', 'customer cancelled rest');
r50_drain($log);
$o = Orders::byId($oid);
echo "after cancel: status={$o['status']} payment={$o['payment_status']} refunded=", PaymentService::refundedAmount($oid), " provider refunds=", json_encode(R50Gateway::$calls), "\n";
[$ok, $rma, $err] = Rma::create($oid, null, 'return shipped component', [(int)Orders::items($oid)[0]['id'] => 1]);
echo "RMA for the shipped COMP-A: ", $ok ? "created #$rma" : "refused ($err)", "\n";
echo "stock rows: ", json_encode($db->query("SELECT warehouse_id, sku, qty, reserved FROM warehouse_stock ORDER BY sku")->fetchAll()), "\n";
echo "violations: ", json_encode(r50_check($db)), "\n"; echo implode("\n", $log), "\n";

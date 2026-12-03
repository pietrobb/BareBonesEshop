<?php
// A line with two reserved allocations in one warehouse (backorder filled later), one unit shipped, rest cancelled.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_rel.db', true);
r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'BO', 990, 'eur', [$wh => 1], 'simple', 'backorder');
$r = r36_checkout([[$p, 3]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod']);
$oid = (int)$r['order_id'];
$avail = Warehouse::totalAvailable('BO');
Warehouse::setAvailable('BO', $avail + 2, 'manual_adjustment', 'admin_stock', $avail);   // backorder of 2 gets reserved
$it = Orders::items($oid)[0];
echo "allocations: ", json_encode(json_decode($it['attrs'], true)['_inventory_allocations']), "\n";
$sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it['id'], 'sku' => 'BO', 'quantity' => 1]], 'p1');
Fulfillment::ship($sid);
echo "after shipping 1: ", json_encode($db->query("SELECT qty, reserved FROM warehouse_stock WHERE sku='BO'")->fetch()), "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled');
echo "after cancel:     ", json_encode($db->query("SELECT qty, reserved FROM warehouse_stock WHERE sku='BO'")->fetch()), " (expected reserved 0)\n";
echo "violations: ", json_encode(r50_check($db)), "\n";

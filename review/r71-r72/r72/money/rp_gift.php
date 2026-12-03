<?php
// R72: an automatic "gift" cart promotion: what the order records, and its effect on other cart promotions.
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv;
$db = r50_boot($driver, $target, true);
r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$G = r50_product($db, 'default', 'GIFT', 990, 'eur', [$wh => 100]);
$ins = $db->prepare('INSERT INTO promotions (store_id, code, name, scope, priority, stacking, conditions, actions, active) VALUES (?,?,?,?,?,?,?,?,1)');
$ins->execute(['default', 'tenoff', '10 % off from 50 EUR', 'cart', 20, 'stack', json_encode(['min_subtotal' => 5000]), json_encode(['type' => 'discount_percent', 'bps' => 1000])]);
$place = function () use ($A, $db) {
    $r = r36_checkout([[$A, 2]], ['country' => 'SK', 'payment_method' => 'card', 'shipping_method' => 'pickup']);
    $o = Orders::byId((int)$r['order_id']);
    $snap = json_decode((string)$o['financial_snapshot'], true);
    return "total={$o['total']} discount={$o['discount_amount']} lines=" . json_encode(array_map(fn($i) => $i['sku'] . 'x' . $i['quantity'] . '@' . $i['unit_price'], Orders::items((int)$o['id'])))
        . ' gift-in-order-row=' . (str_contains(json_encode($o), 'GIFT') || str_contains(json_encode($o), 'gift') ? 'yes' : 'no') . ' gift-in-snapshot=' . (str_contains(json_encode($snap), 'gift') ? 'yes' : 'no');
};
echo "without gift rule: " . $place() . "\n";
// The admin adds "Gift (entitlement on the order, stock unchanged)" from 50 EUR, default stacking 'exclusive', higher priority.
$ins->execute(['default', 'giftmug', 'Free mug from 50 EUR', 'cart', 10, 'exclusive', json_encode(['min_subtotal' => 5000]), json_encode(['type' => 'gift', 'product_id' => $G, 'qty' => 1])]);
echo "cartActions: " . json_encode(Promotions::cartActions([['product_id' => $A, 'qty' => 2, 'price' => 4000, 'total' => 8000]], 8000)) . "\n";
echo "with gift rule:    " . $place() . "\n";
echo "GIFT stock: " . $db->query("SELECT qty, reserved FROM warehouse_stock WHERE sku='GIFT'")->fetch(PDO::FETCH_NUM)[1] . " reserved\n";

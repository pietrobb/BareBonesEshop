<?php
// R74: the account's Returns page for the shipped part of a cancelled order (R73 #16 fix) - which lines and maxima it offers,
// and what the customer's return of them does. php acc16.php sqlite|mysql <target>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv;
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$A = r50_product($db, 'default', 'A', 4000, 'eur', [$wh => 100]);
$B = r50_product($db, 'default', 'B', 3000, 'eur', [$wh => 100]);
$log = [];
$c = r73_company($db, 'acc', 10000000);
$oid = (int)r73_order_as($c, [[$A, 3], [$B, 2]], 'invoice')['order_id'];
OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log);
$sid = r73_ship($oid, $wh, [0 => 2]); r73_deliver_parcel($db, $sid);
OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
$m = new ReflectionMethod(AccountViewModel::class, 'returns');
$view = $m->invoke(null, $c);
foreach ($view['returnable_orders'] as $ro) if ($ro['id'] === $oid) echo "Returns page offers (shipped: A 2 of 3, B 0 of 2): " . json_encode(array_map(fn($i) => [$i['name'], $i['maximum']], $ro['items'])) . " asks_iban=" . json_encode($ro['asks_iban']) . "\n";
$it = Orders::items($oid);
echo "customer returns B x2 (offered): " . json_encode(Rma::create($oid, $c, 'changed my mind', [(int)$it[1]['id'] => 2])) . "\n";
echo "customer returns A x3 (offered max 3): " . json_encode(Rma::create($oid, $c, 'changed my mind', [(int)$it[0]['id'] => 3])) . " qty stored=" . $db->query("SELECT SUM(quantity) FROM rma_items")->fetchColumn() . "\n";
$view = $m->invoke(null, $c);
$still = array_values(array_filter($view['returnable_orders'], fn($ro) => $ro['id'] === $oid));
echo "after returning both shipped A, the page still lists the order: " . json_encode($still ? array_map(fn($i) => [$i['name'], $i['maximum']], $still[0]['items']) : null) . "\n";

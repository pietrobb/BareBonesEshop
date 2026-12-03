<?php
// Split-warehouse bundle: (A) card, parcel 1 shipped, rest cancelled, RMA of the set; (B) same with COD: what is collected?
// (C) card, the cheap part (COMP-B) shipped first; (D) qty 2 sets, one set's part shipped.
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_bundle2.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wMain = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES ('aux', 'Aux', 5, 0, 'default')")->execute(); $wAux = (int)$db->lastInsertId();
$a = r50_product($db, 'default', 'COMP-A', 1000, 'eur', [$wMain => 50]);
$b = r50_product($db, 'default', 'COMP-B', 500, 'eur', [$wAux => 50]);
$bun = r50_product($db, 'default', 'BUNDLE', 3000, 'eur', []); $db->exec("UPDATE products SET stock = 50, product_type = 'bundle' WHERE id = $bun");
$db->prepare("INSERT INTO bundle_components (bundle_product_id, component_product_id, component_variant_id, quantity, sort_order) VALUES (?, ?, 0, 1, 0), (?, ?, 0, 1, 1)")->execute([$bun, $a, $bun, $b]);
$log = [];
$place = function (string $pm, int $qty = 1) use ($bun, &$log) {
    $r = r36_checkout([[$bun, $qty]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => $pm]);
    $oid = (int)$r['order_id']; $o = Orders::byId($oid);
    if ($pm === 'card') PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
    r50_drain($log); return $oid;
};
$shipFrom = function (int $oid, int $wh) use ($db) { foreach (Fulfillment::planOrder($oid) as $sid) if ((int)$db->query("SELECT warehouse_id FROM shipments WHERE id=$sid")->fetchColumn() === $wh) { $cod = ShippingService::parcelCodAmount(Orders::byId($oid), $sid); Fulfillment::ship($sid); return $cod; } return 'none'; };
foreach ([['A card, A-part (1000) shipped', 'card', 1, 'main'], ['C card, B-part (500) shipped', 'card', 1, 'aux'], ['D card, 2 sets, A-part of one set shipped', 'card', 2, 'main1']] as [$label, $pm, $qty, $which]) {
    $oid = $place($pm, $qty); $o = Orders::byId($oid);
    if ($which === 'main1') { $it = Orders::items($oid)[0]; $sid = Fulfillment::createShipment($oid, $wMain, [['order_item_id' => (int)$it['id'], 'sku' => 'COMP-A', 'quantity' => 1]], "x$oid"); Fulfillment::ship($sid); }
    else $shipFrom($oid, $which === 'main' ? $wMain : $wAux);
    $item = Orders::items($oid)[0];
    echo "$label: total={$o['total']} shippedUnits=", Fulfillment::shippedUnits($item), " unshippedGross=", json_encode(Fulfillment::unshippedGross($oid)), "\n";
    OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled'); r50_drain($log);
    $o = Orders::byId($oid);
    echo "   cancel: status={$o['status']} pay={$o['payment_status']} refunded=", PaymentService::refundedAmount($oid), "\n";
    [$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$item['id'] => $qty]);
    if (!$ok) { echo "   RMA refused: $err\n"; [$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$item['id'] => 1]); }
    if ($ok) { Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; try { Rma::receive((int)$rma, $dec, 'rc' . $rma); } catch (Throwable $e) { echo "   receive(restock) failed: ", $e->getMessage(), "\n"; foreach ($dec as &$d) $d['disposition'] = 'discard'; unset($d); try { Rma::receive((int)$rma, $dec, 'rcd' . $rma); echo "   receive(discard) ok\n"; } catch (Throwable $e2) { echo "   receive(discard) failed: ", $e2->getMessage(), "\n"; } }
        $inv = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$rma);
        try { $cn = InvoiceService::credit((int)$inv['id'], (int)$rma, $q, 'ic' . $rma, true); r50_drain($log); echo "   RMA x", array_sum($q), " credit ", $cn['total_gross'], " -> refunded total ", PaymentService::refundedAmount($oid), "\n"; } catch (Throwable $e) { echo "   credit failed: ", $e->getMessage(), "\n"; }
    } else echo "   RMA refused: $err\n";
    echo "   stock: ", json_encode($db->query("SELECT sku, qty, reserved FROM warehouse_stock ORDER BY sku")->fetchAll(PDO::FETCH_NUM)), "\n";
}
// B: COD
$oid = $place('cod'); $o = Orders::byId($oid);
$codA = $shipFrom($oid, $wMain);
echo "B cod: total={$o['total']} COD collected by the A parcel=", json_encode($codA), "\n";
OrderWorkflow::transition($oid, 'cancelled', 'rest cancelled'); r50_drain($log); $o = Orders::byId($oid);
echo "   after cancel: status={$o['status']} pay={$o['payment_status']}; merchant got ", json_encode($codA), " for a set it counts as delivered\n";
echo "violations: ", json_encode(r50_check($db)), "\n", implode("\n", $log), "\n";

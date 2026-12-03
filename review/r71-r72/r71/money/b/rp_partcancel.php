<?php
// 2 x MUG paid by card; 1 shipped, rest cancelled (refund of the unshipped unit); the shipped unit is returned.
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_pc.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'MUG', 1000, 'eur', [$wh => 50]);
$log = [];
$r = r36_checkout([[$p, 2]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe'); r50_drain($log);
InvoiceService::issue($oid);
$it = Orders::items($oid)[0]; $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it['id'], 'sku' => 'MUG', 'quantity' => 1]], 's'); Fulfillment::ship($sid);
OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log);
echo "total {$o['total']}; after cancel refunded=", PaymentService::refundedAmount($oid), " outside=", Rma::refundedOutsideReturns($oid), "\n";
[$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$it['id'] => 1]); echo "rma: ", $ok ? $rma : $err, "\n";
Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => 1, 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, 'rc');
$inv = InvoiceService::byOrderId($oid); $q = InvoiceService::creditableQuantities((int)$rma);
echo "creditable: ", json_encode($q), " rmaCreditOwed=", json_encode(InvoiceService::rmaCreditOwed((int)$inv["id"], (int)$rma, $q, 0)), " owedAfterOutside=", json_encode(Rma::owedAfterOutside((int)$rma, $oid)), "\n";
try { $cn = InvoiceService::credit((int)$inv['id'], (int)$rma, $q, 'ic', true); r50_drain($log); echo "credit ", $cn['total_gross'], "; refunded total ", PaymentService::refundedAmount($oid), "\n"; } catch (Throwable $e) { echo "credit refused: ", $e->getMessage(), "\n"; }
echo implode("\n", $log), "\n";

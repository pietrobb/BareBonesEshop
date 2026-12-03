<?php
// Repro: a fully refunded paid order stays 'paid' (shippable, stock reserved) when the refund is manual or a provider-dashboard refund.
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_manual.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'MUG', 1990, 'eur', [$wh => 5]);
$log = [];
// (a) bank transfer, paid by admin, refunded by hand in full
$r = r36_checkout([[$p, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'bank_transfer']);
$a = (int)$r['order_id'];
PaymentService::recordAdminPayment(Orders::byId($a), 'paid', (int)Orders::byId($a)['total'], 'received', 'admin'); r50_drain($log);
PaymentService::completeManualRefund($a, (int)Orders::byId($a)['total'], 'admin', 'sent back'); r50_drain($log);
$o = Orders::byId($a);
echo "(a) manual full refund: status={$o['status']} payment={$o['payment_status']} allowed=", json_encode(OrderWorkflow::allowedFor($o)), " reserved=", $db->query("SELECT reserved FROM warehouse_stock WHERE sku='MUG'")->fetchColumn(), "\n";
echo "    ship allowed: ", var_export(OrderWorkflow::adminRejection($o, 'shipped', true, true), true), "\n";
// (b) card order, refunded in full from the gateway dashboard (generic refund event)
$r = r36_checkout([[$p, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
$b = (int)$r['order_id']; $tot = (int)Orders::byId($b)['total'];
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'pb', 'data' => ['order_id' => $b, 'amount' => $tot, 'currency' => 'eur', 'payment_intent' => 'pi_' . $b]], 'stripe'); r50_drain($log);
PaymentService::applyProviderStatusEvent(['event_type' => 'refund.succeeded', 'event_id' => 'rb', 'data' => ['order_id' => $b, 'amount' => $tot, 'currency' => 'eur', 'refund_id' => 're_dash']], 'stripe'); r50_drain($log);
$o = Orders::byId($b);
echo "(b) dashboard refund (generic event): status={$o['status']} payment={$o['payment_status']}\n";
// (c) same via the shop's own refund request -> job closes it
$r = r36_checkout([[$p, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
$c = (int)$r['order_id']; $tot = (int)Orders::byId($c)['total'];
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'pc', 'data' => ['order_id' => $c, 'amount' => $tot, 'currency' => 'eur', 'payment_intent' => 'pi_' . $c]], 'stripe'); r50_drain($log);
PaymentService::requestRefundAndQueue($c, $tot, 'rc'); r50_drain($log);
$o = Orders::byId($c);
echo "(c) shop refund request: status={$o['status']} payment={$o['payment_status']}\n";
echo "reserved MUG now: ", $db->query("SELECT reserved FROM warehouse_stock WHERE sku='MUG'")->fetchColumn(), "\n", implode("\n", $log), "\n";

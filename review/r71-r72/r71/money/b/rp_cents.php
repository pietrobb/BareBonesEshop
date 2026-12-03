<?php
// Sequential: invoiced card order, N tiny dashboard refunds, then cancel (refund of the rest). Credit notes vs refunds.
require __DIR__ . '/' . ($argv[3] ?? 'lib50.php');
$db = r50_boot('sqlite', __DIR__ . '/tmp/rp_cents' . md5($argv[3] ?? '') . '.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$pa = r50_product($db, 'default', 'SA', 1990, 'eur', [$wh => 1000]);
$log = [];
$n = (int)($argv[1] ?? 10); $cent = (int)($argv[2] ?? 1);
$r = r36_checkout([[$pa, 2]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']); $oid = (int)$r['order_id']; $o = Orders::byId($oid);
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe'); r50_drain($log);
$inv = InvoiceService::byOrderId($oid) ?? InvoiceService::issue($oid);
for ($i = 0; $i < $n; $i++) { PaymentService::bookProviderRefund($oid, 'stripe', "re_$i", $cent, 'refund.succeeded', "stripe_refund_re_$i", []); r50_drain($log); }
OrderWorkflow::transition($oid, 'cancelled', 'rest'); for ($k = 0; $k < 3; $k++) r50_drain($log, 200, true);
$cn = $db->query("SELECT COUNT(*) c, COALESCE(SUM(-total_gross),0) s FROM invoices WHERE order_id=$oid AND type='credit_note' AND status='issued'")->fetch();
echo "invoice {$inv['total_gross']}; refunded ", PaymentService::refundedAmount($oid), "; credit notes {$cn['c']} summing {$cn['s']}; uncredited left ", $inv['total_gross'] - $cn['s'], "\n";
foreach (array_unique(array_map(fn($l) => substr(preg_replace('/\d+/', '#', $l), 0, 220), $log)) as $l) echo "  $l\n";

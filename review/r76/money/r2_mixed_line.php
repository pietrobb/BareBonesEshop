<?php
// R76 R2: one customer return holding both units of a line split over a delivered parcel and a refused one.
// COD, registered customer, C x(N+2): parcel 1 (C x1) refused, parcel 2 (C xN) delivered and paid at the door, rest (C x1)
// cancelled. The customer returns C x(N+1) (those received + the refused one) in ONE return; the admin clicks "Refunded" once.
// N = 1 happens to end right (keys swapped); N >= 2 leaves the refused unit uncredited.
// Expected (b94e208): two credit notes, the delivered C paid out, the refused C set against the debt.
// InvoiceService::credit() splits {C:2} into unpaid {C:1} + paid {C:1}, but the recursive call for the unpaid part runs
// unpaidQuantities() again on {C:1} alone: a customer's return takes the delivered place first, so the "unpaid" part is
// issued as a PAYOUT under key "<key>-unpaid"; the paid part's call then finds its unit unpaid, recurses into the same
// "<key>-unpaid" key, gets the existing (paid) row back by idempotency and credits nothing more. Result: one unit
// credited (paid out), the refused unit not credited, the order still owes it, the remittance is refused.
// php r2_mixed_line.php sqlite|mysql <target> [N=3]
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv; $N = (int)($argv[3] ?? 3);
$db = r73_boot($driver, $target);
$wh = r73_wh($db);
$C = r50_product($db, 'default', 'C', 1000, 'eur', [$wh => 100]);
$log = [];
$db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id) VALUES ('r2@example.test', 'x', 'Reg', 'active', '2026-01-01 00:00:00', 'default')")->execute();
$cust = (int)$db->lastInsertId();
$track = new ReflectionMethod(ShippingService::class, 'applyShipmentTracking');
$oid = (int)r73_order_as($cust, [[$C, $N + 2]], 'cod', ['shipping_method' => 'gls'])['order_id'];
$it = Orders::items($oid);
$ship = function (string $tag, int $n = 1) use ($oid, $wh, $it, &$log) {
    $sid = Fulfillment::createShipment($oid, $wh, [['order_item_id' => (int)$it[0]['id'], 'sku' => 'C', 'quantity' => $n]], $tag . '-' . $oid);
    Db::get()->beginTransaction(); Fulfillment::ship($sid, 'gls', $tag . $oid); $jobs = Fulfillment::shippedJobsWithin($oid, $sid); Db::get()->commit(); OrderWorkflow::pushDeferredJobs($jobs); r50_drain($log, 200, true);
    return $sid;
};
$trackTo = function (int $sid, string $st) use ($db, $track) { $sh = $db->query("SELECT * FROM shipments WHERE id=$sid")->fetch(); return json_encode($track->invoke(null, $sh, 'gls', $sh['tracking_number'], $st, $st . '-' . $sid)); };
$s1 = $ship('P1'); $s2 = $ship('P2', $N);
$trackTo($s1, 'failed'); OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true); $trackTo($s2, 'delivered'); r50_drain($log, 200, true);
echo "parcel 1 refused, parcel 2 delivered (door cash " . PaymentService::codCollected(Orders::byId($oid)) . "), rest cancelled; debt " . PaymentService::debt(Orders::byId($oid)) . "\n";
[$ok, $rma, $err] = Rma::create($oid, $cust, 'return', [(int)$it[0]['id'] => $N + 1], 'SK6807200002891987426353');
echo "customer returns C x" . ($N + 1) . " in one return: " . json_encode([$ok, $err]) . "\n";
Rma::setStatus((int)$rma, 'approved'); Rma::receive((int)$rma, [(int)Rma::items((int)$rma)[0]['id'] => ['quantity' => $N + 1, 'disposition' => 'restock']], 'rc' . $rma); r50_drain($log, 200, true);
$q = InvoiceService::creditableQuantities((int)$rma);
echo "unpaidQuantities of the whole return: " . json_encode(ManualRefundPayout::unpaidQuantities(Orders::byId($oid), $q)) . " of " . json_encode($q) . "\n";
// what the admin page does: one click on "Refunded" (Orders.php handleRmaStatus)
$cn = InvoiceService::credit((int)InvoiceService::byOrderId($oid)['id'], (int)$rma, $q, 'admin-credit-' . $rma . '-' . InvoiceService::creditAttempts((int)$rma), false, false); r50_drain($log, 200, true);
echo "credit returned " . (-(int)$cn['total_gross']) . "; message: " . ManualRefundPayout::rmaCreditMessage(Orders::byId($oid), (int)$rma, $cn) . "\n";
echo "order_refunds: " . json_encode($db->query("SELECT r.id, r.amount, r.status, r.payment_reference, r.idempotency_key, (SELECT SUM(quantity) FROM credit_note_items ci WHERE ci.refund_id=r.id) units FROM order_refunds r WHERE order_id=$oid")->fetchAll()) . "\n";
echo "rma: " . json_encode(Rma::byId((int)$rma)['status']) . " still creditable " . json_encode(InvoiceService::creditableQuantities((int)$rma)) . "\n";
$o = Orders::byId($oid);
$door = PaymentService::codCollected($o);
echo "debt now " . PaymentService::debt($o) . "; carrier remits the $door collected: shortfall=" . PaymentService::adminPaymentShortfall($o, 'paid', $door) . "\n";
foreach ($log as $l) if (str_starts_with($l, 'JOBFAIL')) echo "LOG " . substr($l, 0, 300) . "\n";

<?php
// Repro: refund_credit_note (InvoiceService::creditBookedRefund) keeps a SELECT cursor open (fetch() of 1 row) and then
// BEGIN IMMEDIATE in rateCredit(): any write committed by another connection in between makes the job fail with
// "database is locked" at once (WAL: a stale read snapshot cannot become a writer; busy_timeout is not applied).
require __DIR__ . '/lib50.php';
$path = __DIR__ . '/tmp/rp_snap.db';
$db = r50_boot('sqlite', $path, true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$p = r50_product($db, 'default', 'MUG', 1990, 'eur', [$wh => 5]);
$r = r36_checkout([[$p, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
$oid = (int)$r['order_id']; $tot = (int)Orders::byId($oid)['total'];
PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => 'p', 'data' => ['order_id' => $oid, 'amount' => $tot, 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
InvoiceService::issue($oid);
// a dashboard refund booked on the ledger (its credit note job is what we run by hand below)
PaymentService::bookProviderRefund($oid, 'stripe', 're_x', 500, 'refund.succeeded', 'stripe_refund_re_x', []);
// another process (web request) that writes while the job runs: simulated by a second connection committing a write
// from inside the job's first query result handling. We emulate the job's own sequence exactly:
$other = new PDO('sqlite:' . $path); $other->exec('PRAGMA busy_timeout = 5000');
// 1) the job's first read, cursor left open as in creditBookedRefund() line 1072
$stmt = $db->prepare("SELECT amount, provider_ref, raw_response FROM payment_transactions WHERE order_id = ? AND idempotency_key = ? AND amount > 0");
$stmt->execute([$oid, 'stripe_refund_re_x']); $row = $stmt->fetch();
// 2) any concurrent write (e.g. a checkout, a webhook) commits
$other->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
var_dump($other->exec("UPDATE orders SET notes = 'x' WHERE id = $oid"));
var_dump(Db::get() === $db, $db->query('PRAGMA journal_mode')->fetchColumn());
// 3) the job then opens its write transaction
$t = microtime(true);
try { InvoiceService::creditRefund($oid, 500, 'stripe_refund_re_x'); echo "credit note issued\n"; }
catch (Throwable $e) { echo "creditRefund failed after ", round(microtime(true) - $t, 3), "s: ", $e->getMessage(), "\n"; }
// with the cursor closed the same sequence succeeds
$stmt->closeCursor();
try { $cn = InvoiceService::creditRefund($oid, 500, 'stripe_refund_re_x'); echo "after closeCursor: credit note {$cn['number']} issued\n"; } catch (Throwable $e) { echo "still failed: ", $e->getMessage(), "\n"; }

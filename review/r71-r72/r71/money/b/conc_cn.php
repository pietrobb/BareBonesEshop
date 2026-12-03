<?php
// SQLite: refund_credit_note jobs drained by 4 workers while a writer commits. php conc_cn.php setup|worker|writer|check db jobdir [n|start]
require __DIR__ . '/lib50.php';
[, $mode, $path, $jd] = $argv;
putenv("R50_JOBDIR=$jd");
$db = r50_boot('sqlite', $path, $mode === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$pid = (int)$db->query("SELECT id FROM products WHERE sku='MUG'")->fetchColumn();
if ($mode === 'setup') {
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    $pid = r50_product($db, 'default', 'MUG', 1990, 'eur', [$wh => 100000]);
    $n = (int)$argv[4];
    for ($i = 0; $i < $n; $i++) {
        $r = r36_checkout([[$pid, 2]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'card']);
        $oid = (int)$r['order_id']; $tot = (int)Orders::byId($oid)['total'];
        PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => $tot, 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
        InvoiceService::issue($oid);
        PaymentService::bookProviderRefund($oid, 'stripe', "re_a$oid", 500, 'refund.succeeded', "stripe_refund_re_a$oid", []);
        PaymentService::bookProviderRefund($oid, 'stripe', "re_b$oid", 300, 'refund.succeeded', "stripe_refund_re_b$oid", []);
    }
    // keep only refund_credit_note jobs
    $k = 0; foreach (glob("$jd/pending/*.json") as $f) { $j = json_decode(file_get_contents($f), true); if (($j['type'] ?? '') !== 'refund_credit_note') unlink($f); else $k++; }
    echo "jobs: $k\n"; exit;
}
if ($mode === 'worker' || $mode === 'writer') { $start = (float)$argv[4]; while (microtime(true) < $start) usleep(200); }
if ($mode === 'worker') {
    $log = []; $n = 0; $t = microtime(true);
    while (microtime(true) - $t < 40) { $d = r50_drain($log, 500); $n += $d; if ($d === 0 && !glob("$jd/pending/*.json")) break; }
    $c = array_count_values(array_map(fn($l) => preg_replace('/\{.*?\}/', '{}', substr($l, 0, 140)), $log));
    echo json_encode(['done' => $n, 'fails' => $c]), "\n"; exit;
}
if ($mode === 'writer') {
    $t = microtime(true); $k = 0; $err = [];
    while (microtime(true) - $t < 12) {
        try { $r = r36_checkout([[$pid, 1]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => 'cod']); $k++; } catch (Throwable $e) { $err[] = substr($e->getMessage(), 0, 80); }
        try { $db->exec("UPDATE orders SET notes = 'w$k' WHERE id = 1"); } catch (Throwable $e) { $err[] = substr($e->getMessage(), 0, 80); }
    }
    echo json_encode(['writes' => $k, 'errors' => array_count_values($err)]), "\n"; exit;
}
if ($mode === 'check') {
    echo json_encode(['credit_notes' => (int)$db->query("SELECT COUNT(*) FROM invoices WHERE type='credit_note'")->fetchColumn(),
        'booked_refunds' => (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE status IN ('partially_refunded','refunded','refund_succeeded') AND amount > 0")->fetchColumn(),
        'pending' => count(glob("$jd/pending/*.json")), 'failed' => count(glob("$jd/failed/*.json") ?: []), 'dirs' => array_map('basename', glob("$jd/*"))]), "\n";
}

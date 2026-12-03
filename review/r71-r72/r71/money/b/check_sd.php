<?php
// php check_sd.php driver target [store tz]: per-day report trend(30) vs from-scratch oracle; then rebuild and again.
require __DIR__ . '/lib50.php';
[, $driver, $target] = $argv; $store = $argv[3] ?? 'default';
$db = r50_boot($driver, $target, false);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store($store);
$tz = date_default_timezone_get();
$oracle = function () use ($db, $store, $tz) {
    $ref = []; foreach ($db->query("SELECT order_id, amount FROM payment_transactions WHERE store_id = '$store' AND status IN ('partially_refunded','refunded','refund_succeeded')")->fetchAll() as $r) $ref[(int)$r['order_id']] = ($ref[(int)$r['order_id']] ?? 0) + (int)$r['amount'];
    $days = [];
    foreach ($db->query("SELECT * FROM orders WHERE store_id = '$store'")->fetchAll() as $o) {
        if ((int)$o['is_synthetic'] || in_array($o['status'], ['cancelled', 'refunded'], true) || !in_array($o['payment_status'], ['paid', 'refund_pending', 'partially_refunded', 'disputed'], true)) continue;
        $d = (new DateTimeImmutable($o['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz))->format('Y-m-d');
        $days[$d][0] = ($days[$d][0] ?? 0) + 1; $days[$d][1] = ($days[$d][1] ?? 0) + (int)$o['total'] - ($ref[(int)$o['id']] ?? 0);
    }
    return $days;
};
$cmp = function (string $label) use ($oracle, $store) {
    $t0 = microtime(true); $tr = SalesReport::trend($store, 30)['eur'] ?? []; $ms = (int)((microtime(true) - $t0) * 1000);
    $exp = $oracle(); $bad = [];
    foreach (array_unique(array_merge(array_keys($tr), array_keys($exp))) as $d) {
        if (!isset($tr[$d]) && $d < array_key_first($tr ?: ['9' => 0])) continue;
        $g = [$tr[$d]['orders'] ?? 0, $tr[$d]['revenue'] ?? 0]; $e = [$exp[$d][0] ?? 0, $exp[$d][1] ?? 0];
        if ($g !== $e) $bad[] = "$d report=" . json_encode($g) . " oracle=" . json_encode($e) . " diff=" . ($g[1] - $e[1]);
    }
    echo "$label ({$ms} ms): ", $bad ? count($bad) . " day(s) differ: " . implode('; ', $bad) : 'all days match', "\n";
};
$cmp('report vs oracle');
echo "pending change rows: ", $db->query('SELECT COUNT(*) FROM sales_daily_changes')->fetchColumn(), "\n";
SalesDaily::refreshAll(true);
$cmp('after --rebuild');

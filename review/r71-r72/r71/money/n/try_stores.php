<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/try.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.cz.timezone' => 'Asia/Kolkata', 'stores.hu.timezone' => 'America/Santiago', 'stores.hu.catalog_scope' => 'hu', 'stores.at2.timezone' => 'Australia/Lord_Howe', 'stores.cz.catalog_scope' => 'cz', 'stores.us.catalog_scope' => 'us', 'stores.us.provider_scope' => 'us', 'stores.cz.legal.iban' => 'CZ6508000000192000145399']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
foreach (['default', 'cz', 'hu', 'at2'] as $s) { r36_store($s); Adapters::set('payment.stripe', new R50Gateway()); }
r50_set_pricing();
foreach (['default' => ['eur', 'SK'], 'cz' => ['czk', 'CZ'], 'hu' => ['huf', 'HU'], 'at2' => ['eur', 'AT']] as $s => [$cur, $c]) {
    r36_store($s);
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='$s' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
    if (!$wh) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES (?, 'W', 10, 1, ?)")->execute(['w-' . $s, $s]); $wh = (int)$db->lastInsertId(); }
    $p = r50_product($db, $s, strtoupper($s) . '-A', 1990, $cur, [$wh => 1000]);
    echo "$s tz=", date_default_timezone_get(), " wh=$wh methods=", json_encode(array_column(PaymentService::availableMethods($c, $cur, 5000), 'code')), "\n";
    foreach (['card', 'cod', 'bank_transfer'] as $pm) {
        $r = r36_checkout([[$p, 1]], ['country' => $c, 'shipping_method' => $db->query("SELECT code FROM shipping_methods WHERE store_id IN ('$s','default') AND active=1 ORDER BY (store_id='$s') DESC LIMIT 1")->fetchColumn(), 'payment_method' => $pm, 'zip' => $c === 'US' ? '10001' : '81101']);
        echo "   $pm: ", json_encode(array_intersect_key($r, array_flip(['success', 'order_id', 'error', 'error_code']))), "\n";
    }
}

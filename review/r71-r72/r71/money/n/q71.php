<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/q71.db', true);
foreach (["SELECT store_id, code, provider, service_type, fixed_fee, percent_fee_bps, active, updated_at, created_at FROM payment_methods WHERE store_id IN ('default','cz')",
 "SELECT store_id, code, carrier, adapter_class, service_type, supports_cod, active, free_above FROM shipping_methods WHERE store_id IN ('default','cz')",
 "SELECT store_id, method_code, country, weight_from_g, weight_to_g, price, cod_surcharge, delivery_days, active FROM shipping_rates WHERE store_id IN ('default','cz') AND country IN ('SK','CZ','AT','DE') ORDER BY store_id, method_code, country, weight_from_g",
 "SELECT * FROM payment_method_shipping WHERE store_id IN ('default','cz') AND method_code='cod'"] as $q) { echo "== $q\n"; foreach ($db->query($q)->fetchAll() as $r) echo json_encode($r), "\n"; }

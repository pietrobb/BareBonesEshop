<?php
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/q.db', true);
print_r($db->query("SELECT store_id, code, provider, service_type, requires_online, active FROM payment_methods WHERE store_id='default'")->fetchAll());
print_r($db->query("SELECT * FROM payment_method_countries WHERE store_id='default' LIMIT 50")->fetchAll(PDO::FETCH_NUM));

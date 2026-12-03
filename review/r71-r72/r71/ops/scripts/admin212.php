<?php
// php admin212.php <2.1.2 shopRoot>: save the default store via 2.1.2's StoreSettings (admin form path), seller identity filled
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$data = StoreSettings::load(); $legal = $data['stores']['default']['legal'] ?? [];
$in = ['store_name' => 'R61 Shop', 'company_name' => 'R61 s.r.o.', 'address' => 'Hlavna 1, 81101 Bratislava', 'country' => 'SK', 'ico' => '12345678', 'dic' => '2020123456',
  'ic_dph' => 'SK2020123456', 'email' => 'shop@example.test', 'phone' => '+421900000000', 'iban' => 'SK3112000000198742637541', 'bic' => 'TATRSKBX', 'bank' => 'Tatra',
  'vat_registered' => '1', 'payment_terms_days' => '14', 'oss_enabled' => '1'];
foreach ($legal as $k => $v) if (!isset($in[$k]) && is_scalar($v)) $in[$k] = (string)$v;
$r = StoreSettings::save('default', $in); echo json_encode($r), ' -> ', StoreSettings::path(), "\n";

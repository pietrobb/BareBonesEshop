<?php
// php r63a.php <tree>: R63 a — Admin → Shipping emptied the delivery days of Standard/Express: what does checkout's rate carry?
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$cfg = Shipping::withSettings(Shipping::fileConfig(), ['methods' => ['express' => ['delivery_days' => ''], 'standard' => ['delivery_days' => '  ']]]);
Shipping::setConfig($cfg);
foreach (['standard', 'express'] as $m) echo "$m: file=", json_encode(Shipping::fileConfig()['methods'][$m]['delivery_days'] ?? null), " merged=", json_encode(Shipping::methodConfig($m)['delivery_days'] ?? null), "\n";
$rates = (new ReflectionMethod(ShippingService::class, "legacyRates"))->invoke(null, "SK", 1000, 5000, strtoupper(Shipping::currency()), []);
foreach ($rates as $r) if (in_array($r['key'], ['standard', 'express'], true)) echo "  checkout rate {$r['key']}: delivery_days=", json_encode($r['delivery_days']), "\n";

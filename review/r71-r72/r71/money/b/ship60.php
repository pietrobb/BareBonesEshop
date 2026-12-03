<?php
// R60: a zone priced empty (null) in Admin -> Shipping; whole-setting save (methodSettings) of each method.
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/ship60.db', true); r36_store('default');
$file = json_decode(file_get_contents(R36_ROOT . '/shipping.json'), true);
$zones = Shipping::editableZones($file);
$all = []; foreach (Shipping::CHECKOUT_METHODS as $k) $all[$k] = Shipping::methodSettings($file['methods'][$k], $zones);
echo "saved settings: ", json_encode($all), "\n";
$show = function (array $cfg, string $label) {
    Shipping::setConfig($cfg);
    $out = [];
    foreach (['SK', 'CZ', 'US'] as $c) foreach (['standard', 'express'] as $m) $out["$c/$m"] = Shipping::calculate($m, $c, 1000, 1000);
    echo str_pad($label, 34), json_encode($out), "\n";
};
$show($file, 'file only');
$show(Shipping::withSettings($file, ['methods' => $all]), 'whole setting saved unchanged');
$a2 = $all; $a2['standard']['rates']['domestic'] = null;
$show(Shipping::withSettings($file, ['methods' => $a2]), 'standard domestic blanked');

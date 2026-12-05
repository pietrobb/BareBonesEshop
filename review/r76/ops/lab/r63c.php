<?php
// php r63c.php <tree> before|after: R63 c — the installer switched Express off; then shipping-import of an edited shipping.json
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
if ($argv[2] === 'before') {
    DataOverrides::saveShippingMethods(['express' => ['active' => false]]);
    $f = Shipping::fileConfig(); $f['methods']['express']['active'] = true; $f['methods']['standard']['delivery_days'] = '2-3';
    foreach ($f['methods']['standard']['rates'] ?? [] as $z => $r) if (is_array($r)) $f['methods']['standard']['rates'][$z]['base'] = 250;
    file_put_contents($argv[3], json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
echo $argv[2], ": ", json_encode(DataOverrides::shippingMethods()), "\n";

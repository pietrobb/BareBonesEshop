<?php
// php bdns.php <shopRoot> <ns list comma|-> <seconds> [mode=resolve|save]: BoundedDns against a fake name server, timed
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
if ($argv[2] !== '-') BoundedDns::setNameserversForTesting(explode(',', $argv[2]));
$t = microtime(true);
if (($argv[4] ?? 'resolve') === 'resolve') {
    $r = BoundedDns::resolve('shop-de.example.com', $t + (float)$argv[3]);
    printf("resolve: %.2f s -> %s\n", microtime(true) - $t, json_encode($r));
} else {
    $cfgFile = $root . '/config.php'; $c = require $cfgFile; $c['app_url'] = 'https://shop.example.test'; file_put_contents($cfgFile, "<?php\nreturn " . var_export($c, true) . ";\n");
    Bootstrap::initStoreContext('/', '', 'default');
    $r = StoreSettings::saveDomains('de', "shop-de.example.com\nshop-cz.example.com\nshop-pl.example.com");
    printf("save: %.2f s ok=%s untested=%s warning=%s\n", microtime(true) - $t, json_encode($r['ok']), json_encode(StoreSettings::load()['stores']['de']['domains_untested'] ?? null), substr($r['warning'] ?? '', 0, 160));
}

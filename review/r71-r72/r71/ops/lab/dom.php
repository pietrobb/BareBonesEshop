<?php
// php dom.php <shopRoot> <domains, comma|-> : save store de's domains, print warning and domains_untested
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '', 'default');
$r = StoreSettings::saveDomains('de', $argv[2] === '-' ? '' : str_replace(',', "\n", $argv[2]));
printf("ok=%s untested=%s warning=%s\n", json_encode($r['ok']), json_encode(StoreSettings::load()['stores']['de']['domains_untested'] ?? null), substr($r['warning'] ?? '', 0, 200));

<?php
// R63 g: domain save warning when DNS lookups are unavailable, in the admin's language. php -d disable_functions=stream_select dnsmsg.php APP LOCALE
chdir($argv[1]); require $argv[1] . '/src/autoload.php';
$cfg = Security::config(); 
$r = new ReflectionClass('Security'); foreach (['config', 'cachedConfig'] as $p) if ($r->hasProperty($p)) { $pp = $r->getProperty($p); $pp->setAccessible(true); }
I18n::setLocale($argv[2] ?? 'sk');
// pretend app_url is https (the probe only runs then)
$m = new ReflectionMethod('StoreSettings', 'probeDomains'); $m->setAccessible(true);
echo "BoundedDns::unavailable(): ", var_export(BoundedDns::unavailable(), true), "\n";
echo "localized: ", var_export(BoundedDns::unavailableLocalized(), true), "\n";
foreach (['admin.stores.domains_no_dns', 'admin.stores.domain_no_dns'] as $k) echo $k, ' => ', I18n::t($k), "\n";

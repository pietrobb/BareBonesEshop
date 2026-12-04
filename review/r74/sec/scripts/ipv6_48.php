<?php
// R71 #18 sub-item re-check: browser-error and CSP reporters per IPv6 /48. usage: php ipv6_48.php SHOP
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1');
$db = Db::get();
$hosts = ClientErrorReports::shopHosts();
$body = json_encode(['source' => 'http://' . $hosts[0] . ':18500/themes/default/assets/storefront.js?v=1', 'line' => 42]);
$r = dechex(random_int(0x1000, 0xfff0)); $o = random_int(1, 250); // fresh prefixes each run (rate limits persist)
$count = function (array $ips) use ($body, $hosts) { $n = 0; foreach ($ips as $ip) $n += ClientErrorReports::ingest($body, $hosts, $ip) ? 1 : 0; return $n; };
echo "browser errors, 6 /64s of 2001:db8:aa::/48 recorded: ", $count(array_map(fn($i) => "2001:$r:aa:$i::1", range(1, 6))), "\n";
echo "browser errors, 6 different /48s recorded:          ", $count(array_map(fn($i) => "2001:$r:$i::1", range(101, 106))), "\n";
echo "browser errors, 3 IPv4 + the same 3 IPv4-mapped:  ", $count(array_merge(array_map(fn($i) => "198.51.$o.$i", [1,2,3]), array_map(fn($i) => "::ffff:198.51.$o.$i", [1,2,3]))), "
";
// CSP
$db->exec("DELETE FROM csp_violations");
$csp = json_encode(['csp-report' => ['document-uri' => 'http://' . $hosts[0] . '/checkout', 'violated-directive' => 'form-action', 'effective-directive' => 'form-action',
    'blocked-uri' => 'https://evil.example/collect', 'disposition' => 'enforce', 'original-policy' => "form-action 'self'"]]);
foreach (range(1, 6) as $i) CspReports::ingest($csp, $db, null, "2001:$r:bb:$i::1");
$c1 = CspReports::counts($db, 'default', time() - 3600);
foreach (range(201, 206) as $i) CspReports::ingest($csp, $db, null, "2001:$r:$i::1");
$c2 = CspReports::counts($db, 'default', time() - 3600);
echo "CSP form-action reporters after 6 /64s of one /48: ", $c1['form_action'], " (reports ", $c1['form_action_reports'], "); after +6 different /48s: ", $c2['form_action'], "\n";
echo "subjects: ", Security::rateLimitSubject('2001:db8:aa:5:1:2:3:4', 48), " | ", Security::rateLimitSubject('2001:db8:aa:5:1:2:3:4'), " | ", Security::rateLimitSubject('::ffff:1.2.3.4', 48), "\n";

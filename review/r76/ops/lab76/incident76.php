<?php
// php incident76.php <tree> <smtpport> <smtpdir>
// R75 #13 sibling: merchant_incident alerts go to the alert inbox with no order, so the new cap of 20 refused tries a day
// (MailService::recipientWindow) is shared by every incident. An SMTP outage during which the incident notifier tried 20
// times leaves every incident e-mail of the next 24 h rate_limited (IncidentMonitor::notify() treats it as a failure),
// although the server is back. 17a8ce6: the first incident after the outage is mailed.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
$cfgFile = $root . '/config.php'; $c = require $cfgFile;
if (empty($c['incident_alerts']['enabled'])) {
    $c['incident_alerts'] = ['enabled' => true, 'recipients' => ['ops-alerts@example.test'], 'cooldown_seconds' => 1, 'window_seconds' => 1];
    file_put_contents($cfgFile, "<?php\nreturn " . var_export($c, true) . ";\n");
    passthru('php ' . escapeshellarg(__FILE__) . ' ' . implode(' ', array_map('escapeshellarg', array_slice($argv, 1)))); exit;
}
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]);
$tag = bin2hex(random_bytes(2));
$failed = static fn() => (int)$db->query("SELECT COUNT(*) FROM email_log WHERE template = 'merchant_incident' AND status = 'failed' AND created_at >= '" . gmdate('Y-m-d H:i:s', time() - 86400) . "'")->fetchColumn();
r75_mode($dir, 'refuse');
for ($k = 1; $k <= 30 && $failed() < 20; $k++) {
    IncidentMonitor::report("r76.outage-$tag-$k", 'r76', 'critical');
    r75_tick($root, 3);
}
echo "outage: ", $k - 1, " critical incidents, merchant_incident failed tries in 24 h: ", $failed(), "\n";
r75_mode($dir, 'ok');
$seen = r75_seen($dir);
sleep(2);
IncidentMonitor::report("r76.after-$tag", 'r76', 'critical');
r75_tick($root, 3);
$got = array_values(array_filter(r75_mails($dir, $seen), static fn($m) => $m[1] === 'merchant_incident'));
$st = $db->prepare('SELECT notification_status FROM operational_alert_state WHERE code = ?'); $st->execute(["r76.after-$tag"]);
echo "server back: new critical incident r76.after -> alert e-mails delivered: ", count($got), "; alert state: ", $st->fetchColumn(), "\n";

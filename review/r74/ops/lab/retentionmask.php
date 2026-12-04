<?php
// php retentionmask.php <tree>: what the structured log keeps of the GDPR retention counts (gdpr.retention_applied)
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$p = json_decode(file_get_contents($root . '/config/data-retention.json'), true)['policies'];
$affected = array_fill_keys(array_map('strval', array_keys($p)), 7);
$red = Logger::redact(['affected' => $affected, 'failed' => 0]);
$masked = array_keys(array_filter($red['affected'], static fn($v) => $v !== 7));
echo count($masked), ' of ', count($affected), " policy counts masked: ", implode(', ', $masked), "\n";
// End to end: the worker's retention job writes gdpr.retention_applied to the structured log.
if (($argv[2] ?? '') === 'run') {
    Bootstrap::initStoreContext('/', '', 'default');
    $cfg = require $root . '/config.php'; $cfg['operations']['gdpr_retention_external_backup'] = true; $cfg['operations']['scheduled_gdpr_retention'] = true;
    echo 'job: ', ScheduledMaintenance::handleRetentionJob([], [], ['config' => $cfg, 'root' => $root, 'now' => time() + 30 * 86400]), "\n";
    $log = $cfg['structured_log_file'];
    foreach (array_reverse(file($log)) as $line) if (str_contains($line, 'gdpr.retention_applied')) { echo $line; break; }
}

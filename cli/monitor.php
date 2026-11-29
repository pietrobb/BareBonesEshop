<?php
require_once __DIR__ . '/cli-only.php';
require_once __DIR__ . '/../src/autoload.php';

try {
    // A critical test incident, delivered on every configured channel (alert e-mail and, when set, Telegram).
    if (array_intersect(['--probe-mail', '--probe-alerts'], $argv ?? []) !== []) IncidentMonitor::report('monitoring.delivery_probe', 'monitoring', 'critical');
    // R64: cli/live-scenarios.php found broken customer paths on this shop after an upgrade (no rollback: an alert).
    foreach ($argv ?? [] as $arg) {
        if (!preg_match('/^--scenarios-failed=([1-9]\d{0,3})$/D', $arg, $m)) continue;
        IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => (int)$m[1]]);
        // Delivered now, not by the worker; the runner trusts only this line (the exit code is the shop's status).
        $channels = IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy');
        fwrite(STDERR, 'deploy.scenarios_failed delivered=' . ($channels === [] ? 'none' : implode(',', $channels)) . "\n");
    }
    IncidentMonitor::probeLog();
    IncidentMonitor::sweep();
    IncidentMonitor::heartbeat('monitor');
    $snapshot = OperationalMetrics::report();
    echo json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    exit($snapshot['status'] === 'critical' ? 2 : 0);
} catch (Throwable $e) {
    Logger::exception('monitoring.collection_failed', $e);
    IncidentMonitor::heartbeat('monitor', 'failed');
    fwrite(STDERR, "monitoring.collection_failed\n");
    exit(2);
}

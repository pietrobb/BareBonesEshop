<?php
require_once __DIR__ . '/cli-only.php';

/**
 * BareBones Shop — queue failed worker jobs again
 *
 * R72 (review round 31, medium 7): a job that failed all its attempts (e.g. e-mails during a longer SMTP outage) waits
 * in the failed jobs. Once the cause is fixed, queue it again; the worker runs it with a fresh set of attempts.
 *
 * Usage:
 *   php cli/jobs-requeue.php                    List failed jobs (newest first, at most 100)
 *   php cli/jobs-requeue.php <job-id> ...       Queue the given failed jobs again
 *   php cli/jobs-requeue.php --all [--type=T]   Queue every listed failed job (of type T only) again
 *
 * Exit codes: 0 success, 1 invalid arguments or an ID that is not a failed job.
 */
require_once __DIR__ . '/../src/autoload.php';

$args = array_slice($argv ?? [], 1);
$type = null;
foreach ($args as $i => $arg) {
    if (str_starts_with($arg, '--type=')) {
        $type = substr($arg, 7);
        unset($args[$i]);
    }
}
$args = array_values($args);

if ($args === []) {
    $rows = JobQueue::failures(100);
    if ($type !== null) $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['type'] === $type));
    if ($rows === []) { echo "No failed jobs.\n"; exit(0); }
    foreach ($rows as $row) {
        echo "{$row['id']}  {$row['store_id']}  {$row['type']}  attempts {$row['attempts']}  {$row['updated_at']}  " . substr((string)$row['last_error'], 0, 120) . "\n";
    }
    exit(0);
}

$ids = $args === ['--all']
    ? array_column(array_filter(JobQueue::failures(100), static fn(array $row): bool => $type === null || $row['type'] === $type), 'id')
    : $args;
$failed = 0;
foreach ($ids as $id) {
    $id = (string)$id;
    if (JobQueue::requeueFailed($id)) {
        echo "Queued again: {$id}\n";
    } else {
        fwrite(STDERR, "Not a failed job: {$id}\n");
        $failed++;
    }
}
exit($failed > 0 ? 1 : 0);

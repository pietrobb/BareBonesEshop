<?php
// php dataclose76.php <tree> <smtpport> <smtpdir> [maxticks]: R75 #13 re-check with a faithful clock for the day-long wait.
// The SMTP mock stores each message and drops the connection after DATA (every try reads 'failed'). The R75 fix caps
// failed tries at 20 a day (MailService::recipientWindow) and defers the job a day (deferRateLimited). lab75/dataclose.php
// made deferred jobs due at once, so the 3 rate-limit retries were spent in the same "day" and the job dropped.
// Here a job deferred by more than 12 h is a day passing: email_log of the order is aged by the wait first, then the job runs.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]); r75_mode($dir, 'ok');
$email = 'dc76-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
r75_tick($root, 2);
$seen = r75_seen($dir);
r75_mode($dir, 'dataclose');
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r75');
/** Seconds until the latest-due open job (file or DB backend) is due. */
function dueIn(string $root): int {
    $max = 0;
    $b = JobQueue::activeBackend();
    if ($b === null) {
        $cfg = require $root . '/config.php';
        foreach (glob($cfg['jobs_dir'] . '/pending/*.json') ?: [] as $f) {
            $j = json_decode((string)file_get_contents($f), true);
            if (!empty($j['retry_after'])) { $ra = (string)$j['retry_after']; $max = max($max, strtotime($ra . (preg_match('/[+-]\d\d:\d\d$/', $ra) ? '' : ' UTC')) - time()); }
        }
    } else {
        foreach (Db::get()->query("SELECT available_at FROM queue_jobs WHERE state IN ('pending','retry')")->fetchAll(PDO::FETCH_COLUMN) as $a) $max = max($max, strtotime($a . ' UTC') - time());
    }
    return $max;
}
$days = 0; $ticks = (int)($argv[4] ?? 200);
for ($i = 1; $i <= $ticks; $i++) {
    $d = dueIn($root);
    if ($d > 43200) { // a day-long wait: let the day pass for the rate limiter
        $days++;
        $db->prepare('UPDATE email_log SET created_at = ? WHERE order_id = ? AND created_at > ?')->execute([gmdate('Y-m-d H:i:s', time() - $d - 60 - $days), $id, gmdate('Y-m-d H:i:s', time() - $d)]);
    }
    if (getenv('DBG')) echo "tick $i due $d ", r75_log($id), "
";
    r75_tick($root, 1);
    if (r75_open('invoice_issue', 'order_id', $id) === 0 && r75_open('email_send', 'order_id', $id) === 0) break;
}
r75_mode($dir, 'ok');
$m = r75_mails($dir, $seen);
$inv = count(array_filter($m, static fn($x) => $x[1] === 'invoice_issued'));
$paid = count(array_filter($m, static fn($x) => $x[1] === 'order_paid'));
echo "order $id: worker runs $i, simulated day-waits $days, copies delivered: invoice_issued $inv, order_paid $paid; email_log ", r75_log($id), "\n";

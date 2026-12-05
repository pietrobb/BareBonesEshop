<?php
// php outage76.php <tree> <smtpport> <smtpdir> [failedBeforeRecovery=20]
// R75 #13 side effect: an SMTP outage (421 at connect) long enough for 20 refused tries of one mail (~4.3 h on the
// requeue schedule 300,600,1200,2400,3600..s; the job's 39 tries span ~9.3 h) is followed by a recovered server.
// At 17a8ce6 the remaining tries deliver. With the 20-a-day cap on failed tries every later try in the same 24 h reads
// rate_limited: retryCustomerMail jobs wait a day (deferRateLimited), and jobs that treat any non-'sent' as a failure
// (digital_fulfill, merchant_notify) burn their remaining tries on rate_limited and die: the download links never go out.
// All the job's tries fall within 24 h in real time, so making each due at once (r75_tick) keeps the limiter's view.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php'; require __DIR__ . '/../lab75/common.php';
Bootstrap::initStoreContext('/', '', 'default');
$db = Db::get(); $dir = $argv[3]; r75_smtp((int)$argv[2]); r75_mode($dir, 'ok');
$k = (int)($argv[4] ?? 20);
$email = 'out76-' . bin2hex(random_bytes(3)) . '@example.test';
$id = r75_codOrder($email);
$sku = (string)Orders::items($id)[0]['sku'];
$db->prepare("DELETE FROM digital_assets WHERE sku = ?")->execute([$sku]);
$db->prepare("INSERT INTO digital_assets (sku, asset_key, storage_path, download_name) VALUES (?, 'default', 'r76/book.pdf', 'book.pdf')")->execute([$sku]);
$db->prepare("INSERT INTO order_consents (order_id, consent_key, version, consent_text, user_agent) VALUES (?, 'digital_delivery', '2026-10-22', 'r76', '')")->execute([$id]);
r75_tick($root, 2);
$seen = r75_seen($dir);
r75_mode($dir, 'refuse');
PaymentService::updatePaymentStatus($id, 'paid');
OrderWorkflow::transition($id, 'paid', 'r76');
$failed = static function () use ($db, $id): int { return (int)$db->query("SELECT COUNT(*) FROM email_log WHERE order_id = $id AND template = 'digital_delivery' AND status = 'failed'")->fetchColumn(); };
for ($i = 0; $i < 200 && $failed() < $k; $i++) r75_tick($root, 1);
echo "order $id: outage, $i worker runs; email_log ", r75_log($id), "\n";
echo "  open: digital_fulfill=", r75_open('digital_fulfill', 'order_id', $id), " email_send=", r75_open('email_send', 'order_id', $id), " invoice_issue=", r75_open('invoice_issue', 'order_id', $id), "\n";
r75_mode($dir, 'ok'); // the server is back, a few minutes after the 20th refused try
for ($j = 0; $j < 60; $j++) {
    if (r75_open('digital_fulfill', 'order_id', $id) + r75_open('email_send', 'order_id', $id) + r75_open('invoice_issue', 'order_id', $id) === 0) break;
    // only jobs due within the same day are run (a job deferred a day is left waiting)
    $b = JobQueue::activeBackend();
    if ($b === null) {
        $cfg = require $root . '/config.php';
        foreach (glob($cfg['jobs_dir'] . '/pending/*.json') ?: [] as $f) {
            $jj = json_decode((string)file_get_contents($f), true);
            if (!empty($jj['retry_after']) && strtotime($jj['retry_after'] . (preg_match('/[+-]\d\d:\d\d$/', $jj['retry_after']) ? '' : ' UTC')) - time() < 43200) { $jj['retry_after'] = '2000-01-01T00:00:00'; file_put_contents($f, json_encode($jj)); }
        }
    } else {
        $db->exec("UPDATE queue_jobs SET available_at = '2000-01-01 00:00:00' WHERE state IN ('pending','retry') AND available_at < '" . gmdate('Y-m-d H:i:s', time() + 43200) . "'");
    }
    passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
}
echo "  server back, $j more worker runs (same day): email_log ", r75_log($id), "\n";
$got = array_count_values(array_map(static fn($m) => $m[1], r75_mails($dir, $seen)));
echo "  customer got: ", json_encode($got), "\n";
echo "  still open (waiting a day): digital_fulfill=", r75_open('digital_fulfill', 'order_id', $id), " email_send=", r75_open('email_send', 'order_id', $id), " invoice_issue=", r75_open('invoice_issue', 'order_id', $id), "\n";
$ent = $db->query("SELECT status, COALESCE(revoked_reason,'') r, CASE WHEN delivered_at IS NULL THEN 0 ELSE 1 END d FROM digital_entitlements WHERE order_id = $id ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
echo "  latest download entitlement: ", json_encode($ent), "\n";
$fails = array_values(array_filter(JobQueue::failures(50), static fn($f) => ($f['type'] ?? '') === 'digital_fulfill'));
echo "  failed (dead) digital_fulfill jobs: ", count($fails), "\n";

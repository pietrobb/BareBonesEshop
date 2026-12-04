<?php
$pdo ??= test_commerce_fixture();

// R71 (review round 30, medium 5/6/7) and R72 (review round 31, medium 6/7): slow reads and lost mail.
// - The migration 20261129120000_rma_refund_iban ran a correlated EXISTS per order (141 s on a large SQLite shop).
// - The admin return list read every refund of the store per return (no index on order_refunds.rma_id).
// - Packeta tracking asked the least recently checked parcels first: behind a backlog of old open parcels a new one waited weeks.
// - Each stock increase found the backordered lines through every order of the store.
// - A mail the SMTP server refused failed for good after the queue's three attempts (~20 s); a failed job could not be queued again.
echo "\n--- R71 medium 5/6/7, R72 medium 6/7: migration and list reads by index, new parcels first, mail retried, failed jobs requeued ---\n";
$r72qRoot = dirname(TEST_CLI_DIR);
$r72qMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
// SQLite: the plan's details, on a freshly migrated database (the suite's has ANALYZE statistics of a few rows, with which
// a scan is rightly cheapest). MySQL (a few test rows may make any plan cheapest): the read order and the dependent subqueries.
$r72qPlanDb = $pdo;
if (!$r72qMysql) {
    $r72qPlanPath = test_fixture_path('r72q-plan');
    $r72qPlanDb = new PDO('sqlite:' . $r72qPlanPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    (new Migrator($r72qPlanDb, $r72qRoot . '/migrations', $r72qPlanPath . '.lock'))->apply(static fn($m) => null);
}
$r72qPlan = static function (string $sql) use ($r72qPlanDb, $r72qMysql): string {
    $sql = preg_replace('/:[a-z]+/', '?', $sql);
    $stmt = $r72qPlanDb->prepare(($r72qMysql ? 'EXPLAIN ' : 'EXPLAIN QUERY PLAN ') . $sql);
    $stmt->execute(array_fill(0, substr_count($sql, '?'), 'default'));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return implode(' | ', $r72qMysql ? array_map(static fn(array $r): string => "{$r['select_type']} {$r['table']}", $rows) : array_column($rows, 'detail'));
};
$r72qIndex = static function (string $table, string $index) use ($r72qPlanDb, $r72qMysql): bool {
    $stmt = $r72qPlanDb->prepare($r72qMysql ? 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        : "SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ?");
    $stmt->execute([$table, $index]);
    return (bool)$stmt->fetchColumn();
};

// 1. R71 medium 5: the migration's insert reads the succeeded refunds once, not once per order.
preg_match('/INSERT INTO sales_daily_changes \(store_id, created_at\)\s*(SELECT .*?)"\);/s', (string)file_get_contents($r72qRoot . '/migrations/20261129120000_rma_refund_iban.php'), $r72qMatch);
$r72qMigrationPlan = isset($r72qMatch[1]) ? $r72qPlan($r72qMatch[1]) : 'no SELECT found';
assert_true(isset($r72qMatch[1]) && !str_contains($r72qMigrationPlan, 'CORRELATED') && !str_contains($r72qMigrationPlan, 'DEPENDENT'),
    "R71 medium 5: the refund-IBAN migration reads the succeeded refunds once, not per order ({$r72qMigrationPlan})");

// 2. R71 medium 6 / R72 medium 6: a return's awaiting payouts and the waiting order lines are read by their index.
preg_match('/function awaitingForRma.*?prepare\("(.*?)"\)/s', (string)file_get_contents($r72qRoot . '/src/ManualRefundPayout.php'), $r72qMatch);
$r72qRmaPlan = isset($r72qMatch[1]) ? $r72qPlan($r72qMatch[1]) : 'no SELECT found';
assert_true($r72qIndex('order_refunds', 'idx_order_refunds_rma') && ($r72qMysql || str_contains($r72qRmaPlan, 'idx_order_refunds_rma')),
    "R71 medium 6: a return's awaiting payouts are read by (store_id, rma_id, status) ({$r72qRmaPlan})");
// R73: the worker's sweep (waitingLines(null)) still reads every waiting line of the store, by this index.
preg_match('/function waitingLines.*?prepare\("(.*?)"\)/s', (string)file_get_contents($r72qRoot . '/src/BackorderAllocation.php'), $r72qMatch);
// waitingLineJoin(): STRAIGHT_JOIN on MySQL, CROSS JOIN on SQLite; either way order_items (oi) is read first.
$r72qLinePlan = isset($r72qMatch[1]) ? $r72qPlan(str_replace(['{$join}', '{$open}'], [$r72qMysql ? 'STRAIGHT_JOIN' : 'CROSS JOIN',
    "oi.backordered_qty > 0 AND o.stock_restored = 0 AND o.status IN ('pending', 'paid', 'processing')"], $r72qMatch[1])) : 'no SELECT found';
assert_true($r72qIndex('order_items', 'idx_oi_backordered') && ($r72qMysql ? str_starts_with($r72qLinePlan, 'SIMPLE oi')
        : str_contains($r72qLinePlan, 'idx_oi_backordered') && !str_contains($r72qLinePlan, 'idx_orders_store')),
    "R72 medium 6: a stock increase finds the waiting lines by their index, not through every order of the store ({$r72qLinePlan})");

// 3. R71 medium 7: a parcel labelled today is asked about although older open parcels were checked longer ago.
$r72qAsked = [];
$r72qAdapter = new class($r72qAsked) implements ShippingAdapter {
    public function __construct(private array &$asked) {}
    public function getRates(array $params): array { return []; }
    public function generateLabel(array $order): array { return []; }
    public function trackShipment(string $awb): array {
        $this->asked[] = $awb;
        return ['awb' => $awb, 'status' => 'in_transit', 'status_code' => 4, 'status_text' => 'Status 4', 'returning' => false, 'events' => []];
    }
    public function supportsCOD(): bool { return true; }
    public function carrierId(): string { return 'packeta'; }
};
$r72qOpen = $pdo->query("SELECT id, status FROM shipping_labels WHERE carrier IN ('packeta', 'packeta_home') AND status IN ('created', 'in_transit', 'out_for_delivery', 'ready_for_pickup', 'failed')")->fetchAll(PDO::FETCH_KEY_PAIR);
if ($r72qOpen !== []) $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE id IN (" . implode(',', array_map('intval', array_keys($r72qOpen))) . ')');
$r72qAwbs = [];
try {
    $pdo->prepare("INSERT INTO orders (order_number, status, payment_status, customer_name, customer_email, payment_method, subtotal, total, currency, store_id)
        VALUES (?, 'shipped', 'paid', 'R72 Parcel', 'r72-parcel@example.test', 'bank_transfer', 1000, 1000, 'eur', 'default')")->execute(['R72-PARCEL-' . bin2hex(random_bytes(3))]);
    $r72qOrder = (int)$pdo->lastInsertId();
    $r72qLabel = $pdo->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data, created_at, updated_at) VALUES (?, 'default', 'packeta', ?, 'in_transit', '', ?, ?)");
    for ($i = 1; $i <= 4; $i++) {
        $r72qAwbs[] = $r72qAwb = 'Z72' . str_pad((string)$i, 8, '0', STR_PAD_LEFT);
        $r72qLabel->execute([$r72qOrder, $r72qAwb, '2000-01-01 00:00:00', '2000-01-0' . $i . ' 00:00:00']);
    }
    $r72qAwbs[] = $r72qNew = 'Z7299999999';
    $r72qLabel->execute([$r72qOrder, $r72qNew, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
    PacketaTracking::pollStore($r72qAdapter, 4);
    assert_equals([4, true, true], [count($r72qAsked), in_array($r72qNew, $r72qAsked, true), in_array('Z7200000001', $r72qAsked, true)],
        'R71 medium 7: a batch asks about the parcel labelled today and still about the oldest open ones (was: the 4 checked longest ago only) ' . json_encode($r72qAsked));
    $r72qAsked = [];
    $pdo->exec("UPDATE shipping_labels SET updated_at = '2000-01-01 00:00:00' WHERE awb = 'Z7200000001'");
    $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb <> 'Z7200000001' AND awb LIKE 'Z72%'");
    PacketaTracking::pollStore($r72qAdapter, 4);
    assert_equals(['Z7200000001'], $r72qAsked, 'R71 medium 7: without new parcels the batch goes to the older open ones');
} catch (Throwable $e) {
    assert_true(false, 'R71 medium 7 Packeta order: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($r72qAwbs) $pdo->exec("UPDATE shipping_labels SET status = 'delivered' WHERE awb LIKE 'Z72%'");
    foreach ($r72qOpen as $r72qId => $r72qStatus) $pdo->prepare('UPDATE shipping_labels SET status = ? WHERE id = ?')->execute([$r72qStatus, (int)$r72qId]);
}

// 4. R72 medium 7: a mail the server refuses is queued again after the queue's own attempts; a failed job can be requeued.
$r72qJobsDir = new ReflectionProperty(JobQueue::class, 'jobsDir');
$r72qForceFile = new ReflectionProperty(JobQueue::class, 'forceFile');
$r72qMailOverride = new ReflectionProperty(MailService::class, 'adapterOverride');
[$r72qOldDir, $r72qOldForce, $r72qOldMail] = [$r72qJobsDir->getValue(), $r72qForceFile->getValue(), $r72qMailOverride->getValue()];
$r72qOldFrom = getenv('MAIL_FROM');
$r72qTmp = sys_get_temp_dir() . '/r72q-' . bin2hex(random_bytes(4));
mkdir($r72qTmp . '/jobs', 0700, true);
try {
    JobQueue::setDir($r72qTmp . '/jobs');
    putenv('MAIL_FROM=noreply@r72q.example.test');
    MailService::useAdapter(new class implements MailAdapter {
        public function adapterId(): string { return 'smtp-r72q'; }
        public function send(array $msg): array { throw new RuntimeException('451 try again later'); }
    });
    $r72qMail = $pdo->query("SELECT id, customer_email FROM orders WHERE customer_email <> '' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $r72qPayload = ['template' => 'order_shipped', 'to' => (string)$r72qMail['customer_email'], 'order_id' => (int)$r72qMail['id']];
    $r72qThrown = static function (array $payload, array $job): string {
        try { WorkerJobs::handleEmailSend($payload, $job); } catch (RuntimeException $e) { return $e->getMessage(); }
        return '';
    };
    $r72qPending = static function () use ($r72qTmp): array {
        $jobs = [];
        foreach (glob($r72qTmp . '/jobs/pending/*.json') ?: [] as $file) $jobs[] = json_decode((string)file_get_contents($file), true);
        return $jobs;
    };
    $r72qFirst = $r72qThrown($r72qPayload, ['attempts' => 0, 'max_attempts' => 3, 'priority' => 5]);
    $r72qLast = $r72qThrown($r72qPayload, ['attempts' => 2, 'max_attempts' => 3, 'priority' => 5]);
    $r72qQueued = $r72qPending();
    assert_equals(['mail.delivery_failed', '', 1, 'email_send', 1, true],
        [$r72qFirst, $r72qLast, count($r72qQueued), $r72qQueued[0]['type'] ?? null, $r72qQueued[0]['payload']['_mail_error_requeues'] ?? null,
         strtotime((string)($r72qQueued[0]['retry_after'] ?? '') . ' UTC') >= time() + 290], // pushDelayed(): gmdate, no zone
        'R72 medium 7: the queue retries a refused mail itself first; on its last attempt the mail is queued again in 5 minutes (was: failed for good)');
    assert_equals('mail.delivery_failed', $r72qThrown(['_mail_error_requeues' => 12] + $r72qPayload, ['attempts' => 2, 'max_attempts' => 3]),
        'R72 medium 7: after twelve requeues (about nine hours) the mail job fails');

    $r72qCanRequeue = method_exists(JobQueue::class, 'requeueFailed');
    assert_true($r72qCanRequeue, 'R72 medium 7: a failed job can be queued again (JobQueue::requeueFailed(), cli/jobs-requeue.php)');
    if ($r72qCanRequeue) {
        $r72qId = JobQueue::push('email_send', $r72qPayload);
        $r72qFile = glob($r72qTmp . '/jobs/pending/*_' . $r72qId . '.json')[0];
        $r72qJob = json_decode((string)file_get_contents($r72qFile), true);
        $r72qJob['attempts'] = 3;
        $r72qJob['last_error'] = 'worker.job_failed (RuntimeException: mail.delivery_failed)';
        @mkdir($r72qTmp . '/jobs/failed', 0700);
        file_put_contents($r72qTmp . '/jobs/failed/' . basename($r72qFile), json_encode($r72qJob));
        unlink($r72qFile);
        $r72qListed = in_array($r72qId, array_column(JobQueue::failures(100), 'id'), true);
        $r72qOk = JobQueue::requeueFailed($r72qId);
        $r72qBack = json_decode((string)@file_get_contents($r72qTmp . '/jobs/pending/' . basename($r72qFile)), true);
        assert_equals([true, true, 0, false, false, false],
            [$r72qListed, $r72qOk, $r72qBack['attempts'] ?? null, in_array($r72qId, array_column(JobQueue::failures(100), 'id'), true),
             JobQueue::requeueFailed($r72qId), JobQueue::requeueFailed('../' . $r72qId)],
            'R72 medium 7: a failed file job is pending again with fresh attempts, once; no other name is accepted');

        $r72qDbQueue = new DatabaseQueue($pdo);
        $r72qDbId = $r72qDbQueue->push('email_send', $r72qPayload);
        $pdo->prepare("UPDATE queue_jobs SET state = 'failed', attempts = 3 WHERE id = ?")->execute([$r72qDbId]);
        $r72qDbOk = $r72qDbQueue->requeueFailed($r72qDbId);
        $r72qRow = $pdo->query('SELECT state, attempts FROM queue_jobs WHERE id = ' . $pdo->quote($r72qDbId))->fetch(PDO::FETCH_ASSOC);
        assert_equals([true, 'pending', 0, false], [$r72qDbOk, $r72qRow['state'] ?? null, (int)($r72qRow['attempts'] ?? -1), $r72qDbQueue->requeueFailed($r72qDbId)],
            'R72 medium 7: a failed database-queue job is pending again with fresh attempts, once');
        $pdo->prepare('DELETE FROM queue_jobs WHERE id = ?')->execute([$r72qDbId]);
    }
} catch (Throwable $e) {
    assert_true(false, 'R72 medium 7 mail retry: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $r72qJobsDir->setValue(null, $r72qOldDir);
    $r72qForceFile->setValue(null, $r72qOldForce);
    $r72qMailOverride->setValue(null, $r72qOldMail);
    putenv($r72qOldFrom === false ? 'MAIL_FROM' : 'MAIL_FROM=' . $r72qOldFrom);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r72qTmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $r72qEntry) {
        $r72qEntry->isDir() ? rmdir($r72qEntry->getPathname()) : unlink($r72qEntry->getPathname());
    }
    rmdir($r72qTmp);
}

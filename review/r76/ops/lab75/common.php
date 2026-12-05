<?php
// Shared helpers for the R75 ops mail repros. require after chdir($root) + autoload.
function r75_smtp(int $port): void {
    $err = MailSettings::save(['clear_password' => false, 'mode' => 'smtp', 'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none',
        'username' => '', 'password' => '', 'from' => 'shop@example.org', 'from_name' => 'Shop', 'reply_to' => ''], null, 'r75');
    if ($err) echo "mail settings: ", json_encode($err), "\n";
}
function r75_mode(string $dir, string $mode): void { file_put_contents("$dir/mode", $mode); }
/** Make every queued job due now (file, database backend), then run the worker once. */
function r75_tick(string $root, int $runs = 1): void {
    for ($r = 0; $r < $runs; $r++) {
        $b = JobQueue::activeBackend();
        if ($b === null) {
            $cfg = require $root . '/config.php';
            foreach (glob($cfg['jobs_dir'] . '/pending/*.json') ?: [] as $f) {
                $j = json_decode((string)file_get_contents($f), true);
                if (is_array($j) && !empty($j['retry_after'])) { $j['retry_after'] = '2000-01-01T00:00:00'; file_put_contents($f, json_encode($j)); }
            }
        } else {
            Db::get()->exec("UPDATE queue_jobs SET available_at = '2000-01-01 00:00:00' WHERE state IN ('pending', 'retry')");
        }
        passthru('php ' . escapeshellarg($root . '/cli/worker.php') . ' --once > /dev/null 2>&1');
    }
}
/** Open jobs of $type whose payload names $key = $value. */
function r75_open(string $type, string $key, int $value): int {
    return count(array_filter(JobQueue::openJobs($type) ?? [], static fn($p) => (int)($p[$key] ?? 0) === $value));
}
function r75_log(int $orderId): string {
    $s = Db::get()->prepare("SELECT template, status, COUNT(*) n FROM email_log WHERE order_id = ? GROUP BY template, status ORDER BY template, status");
    $s->execute([$orderId]);
    return implode(', ', array_map(static fn($r) => "{$r['template']}:{$r['status']}={$r['n']}", $s->fetchAll(PDO::FETCH_ASSOC)));
}
/** Mails the SMTP mock saved since $seen (glob snapshot): [to, subject, body]. */
function r75_mails(string $dir, array $seen): array {
    $out = [];
    foreach (glob("$dir/mail-*.eml") ?: [] as $f) {
        if (isset($seen[$f])) continue;
        $raw = (string)file_get_contents($f);
        preg_match('/^X-Rcpt: (.*)$/m', $raw, $rc); preg_match('/^X-Template: (.*)$/mi', $raw, $tp);
        $out[] = [trim($rc[1] ?? '?'), trim($tp[1] ?? '?'), $raw];
    }
    return $out;
}
function r75_seen(string $dir): array { return array_flip(glob("$dir/mail-*.eml") ?: []); }
function r75_product(): array {
    $db = Db::get();
    $p = $db->query("SELECT id, sku FROM products WHERE store_id = 'default' AND product_type = 'simple' AND status = 'active' AND COALESCE(inventory_policy, 'deny') <> 'preorder' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY is_default DESC, id LIMIT 1")->fetchColumn();
    Warehouse::setStock($wh, $p['sku'], 50, 'count', 'test', 'r75-' . bin2hex(random_bytes(3)));
    return $p;
}
function r75_codOrder(string $email, string $name = 'R75 Buyer'): int {
    $p = r75_product();
    $buyer = ['name' => $name, 'email' => $email, 'phone' => '+421900000000', 'country' => 'SK', 'street' => 'Main 1',
        'city' => 'Bratislava', 'zip' => '81101', 'shipping_method' => 'gls', 'payment_method' => 'cod', 'locale' => 'sk'];
    $r = ManualOrder::create(ManualOrder::parseLines($p['sku'] . ' 1')['lines'], $buyer, false);
    if (!$r['ok']) die('order: ' . $r['error'] . "\n");
    return (int)$r['order_id'];
}

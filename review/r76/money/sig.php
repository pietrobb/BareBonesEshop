<?php
// R76: fingerprint of the rows the upgrade migration may touch (idempotency check). php sig.php sqlite|mysql <target>
require __DIR__ . '/lib.php';
[, $driver, $target] = $argv;
$db = r36_pdo($driver, $target);
echo md5(json_encode([$db->query("SELECT id, status, payment_reference, amount FROM order_refunds ORDER BY id")->fetchAll(),
    $db->query("SELECT id, refunded_quantity FROM rma_items ORDER BY id")->fetchAll(), $db->query("SELECT id, status FROM rma_requests ORDER BY id")->fetchAll(),
    $db->query("SELECT COUNT(*) FROM sales_daily_changes")->fetchColumn()])), "\n";

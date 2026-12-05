<?php
// php writeprobe.php <tree> <seconds>: a short write transaction (BEGIN IMMEDIATE via ShopPDO, as checkout) every second
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get(); $end = time() + (int)$argv[2]; $ok = 0; $fail = 0; $maxWait = 0.0;
while (time() < $end) {
    $t = microtime(true);
    try { $db->beginTransaction(); $db->exec("UPDATE orders SET updated_at = updated_at WHERE id = 1"); $db->commit(); $ok++; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $fail++; $last = $e->getMessage(); }
    $maxWait = max($maxWait, microtime(true) - $t);
    usleep(1000000);
}
printf("probe: ok=%d failed=%d max_wait=%.1fs %s\n", $ok, $fail, $maxWait, isset($last) ? "last error: $last" : '');

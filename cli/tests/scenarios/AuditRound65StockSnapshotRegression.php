<?php

// Review round 25 (R65, M3): on MySQL/MariaDB a checkout read the stock rows it reserves from with a plain read. In a
// REPEATABLE READ transaction that read answers from the snapshot the transaction's first read fixed, before it waited
// for the stock lock, so goods received meanwhile were missing: "sold out" with stock on the shelf (2 of 2 runs). The
// rows and a variant's own stock are now read by a locking read: today's committed stock. Never more than there is.
echo "\n--- R65 stock snapshot: a checkout sees the stock received while it waited ---\n";
$r65sWarehouse = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/src/Warehouse.php');
$r65sReserve = substr($r65sWarehouse, (int)strpos($r65sWarehouse, 'public static function reserve('), 4000);
assert_true(str_contains($r65sReserve, "ORDER BY ws.id\" . (Db::isMysql() ? ' FOR UPDATE' : '')") && str_contains($r65sReserve, "WHERE id = :id\" . (Db::isMysql() ? ' FOR UPDATE' : '')"),
    'R65 stock snapshot: Warehouse::reserve reads its stock rows and re-reads a row it lost by locking reads on MySQL');

$r65sRoot = test_fixture_path('r65-stock-snapshot');
mkdir($r65sRoot);
file_put_contents($r65sRoot . '/race.php', <<<'PHP'
<?php
[, $phase, $root, $target] = $argv;
require $root . '/src/autoload.php';
$connect = static function(): PDO {
    $db = new PDO(getenv('TEST_MYSQL_DSN'), getenv('TEST_MYSQL_USER') ?: 'root', getenv('TEST_MYSQL_PASS') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $db;
};
$a = $connect();
if ($phase === 'teardown') { $a->exec("DROP DATABASE IF EXISTS `{$target}`"); exit(0); }
$a->exec("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4");
$a->exec("USE `{$target}`");
Db::init($a, 'mysql');
(new Migrator($a, $root . '/migrations', __DIR__ . '/migrate.lock'))->apply();
$b = $connect();
$b->exec("USE `{$target}`");
$warehouse = (int)$a->query('SELECT id FROM warehouses WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
$a->exec("INSERT INTO warehouse_stock (store_id, warehouse_id, sku, qty, reserved) VALUES ('default', {$warehouse}, 'R65S-X', 1, 1)");
$out = [];
// 1. The ledger: A's transaction read the stock (all 1 reserved) before B's receipt of 5 committed; A reserves 2.
$a->beginTransaction();
$a->query("SELECT qty, reserved FROM warehouse_stock WHERE sku = 'R65S-X'")->fetchAll();
$b->exec("UPDATE warehouse_stock SET qty = qty + 5 WHERE sku = 'R65S-X'");
Inventory::lockCartSkus([['product_id' => 0, 'sku' => 'R65S-X']]);
try { $out[] = array_sum(array_column(Warehouse::reserve('R65S-X', 2), 'qty')); } catch (RuntimeException $e) { $out[] = 'sold out'; }
$a->commit();
// ... and never more than there is: 3 left, 5 refused.
$a->beginTransaction();
try { Warehouse::reserve('R65S-X', 5); $out[] = 'oversold'; } catch (RuntimeException $e) { $out[] = 'refused'; }
$a->rollBack();
$out[] = (int)$a->query("SELECT reserved FROM warehouse_stock WHERE sku = 'R65S-X'")->fetchColumn();
echo json_encode($out);
PHP);
$r65sPhp = static function(array $args): array {
    $process = proc_open(array_merge([PHP_BINARY], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $out];
};
if (getenv('TEST_MYSQL_DSN')) {
    $r65sTarget = 'bbe_r65s_race_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '_test';
    try {
        [$r65sCode, $r65sOut] = $r65sPhp([$r65sRoot . '/race.php', 'run', dirname(TEST_CLI_DIR), $r65sTarget]);
        assert_equals([0, [2, 'refused', 3]], [$r65sCode, json_decode($r65sOut, true) ?? $r65sOut],
            'R65 stock snapshot (mysql): a checkout whose snapshot predates a receipt reserves from it (was: "sold out"), and still never more than there is');
    } finally {
        $r65sPhp([$r65sRoot . '/race.php', 'teardown', dirname(TEST_CLI_DIR), $r65sTarget]);
    }
} else {
    print "  [SKIP] R65 stock snapshot mysql race (set TEST_MYSQL_DSN)\n";
}
foreach (glob($r65sRoot . '/*') ?: [] as $r65sFile) unlink($r65sFile);
rmdir($r65sRoot);

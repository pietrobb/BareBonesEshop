<?php
// R76: apply pending migrations of ./shop to an existing database (the upgrade step). php mig.php sqlite|mysql <target> [rerun]
// "rerun" also runs the 20261205090000 migration's up() a second time (idempotency).
require __DIR__ . '/lib.php';
[, $driver, $target] = $argv;
$db = r36_pdo($driver, $target);
Db::init($db, $driver);
$m = new Migrator($db, R36_ROOT . '/migrations', R36_DIR . '/tmp/migrate-' . getmypid() . '.lock');
$res = $m->apply();
echo "applied: " . json_encode($res) . "\n";
if (($argv[3] ?? '') === 'rerun') {
    $mig = require R36_ROOT . '/migrations/20261205090000_cod_door_cash_returns_paid_out.php';
    if ($driver === 'sqlite') { $db->beginTransaction(); $mig->up($db, true); $db->commit(); } else $mig->up($db, false);
    echo "rerun done\n";
}

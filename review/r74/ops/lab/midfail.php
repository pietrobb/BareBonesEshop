<?php
// php midfail.php <tree>: simulate a crash mid-way through the two new migrations (first column / first index done,
// record not written), then let the Migrator apply them again; also re-run the modified rma_refund_iban backfill.
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
$db = Db::get(); $sq = Db::isSqlite();
$cols = fn() => $sq ? array_column($db->query('PRAGMA table_info(withdrawal_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name')
    : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_requests'")->fetchAll(PDO::FETCH_COLUMN);
// undo second column + second index, forget both records
if ($sq) { $db->exec('ALTER TABLE withdrawal_requests DROP COLUMN iban_confirmed_at'); $db->exec('DROP INDEX idx_oi_backordered'); }
else { $db->exec('ALTER TABLE withdrawal_requests DROP COLUMN iban_confirmed_at'); $db->exec('DROP INDEX idx_oi_backordered ON order_items'); }
$db->exec("DELETE FROM schema_migrations WHERE name LIKE '20261203%'");
Db::forgetSchema($db);
echo "before: iban_token=", in_array('iban_token', $cols(), true) ? 'y' : 'n', " iban_confirmed_at=", in_array('iban_confirmed_at', $cols(), true) ? 'y' : 'n', "\n";
$m = new Migrator($db, $root . '/migrations', sys_get_temp_dir() . '/midfail-' . getmypid() . '.lock');
$r = $m->apply();
echo "apply: ", json_encode($r), "\n";
Db::forgetSchema($db);
echo "after: iban_token=", in_array('iban_token', $cols(), true) ? 'y' : 'n', " iban_confirmed_at=", in_array('iban_confirmed_at', $cols(), true) ? 'y' : 'n', "\n";
$idx = $sq ? $db->query("SELECT name FROM sqlite_master WHERE type='index' AND name IN ('idx_oi_backordered','idx_order_refunds_rma')")->fetchAll(PDO::FETCH_COLUMN)
    : $db->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME IN ('idx_oi_backordered','idx_order_refunds_rma')")->fetchAll(PDO::FETCH_COLUMN);
echo "indexes: ", implode(',', $idx), "\n";

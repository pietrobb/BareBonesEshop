<?php
// php migcheck.php <shopRoot> [rerun]: state of the 10 new migrations; with rerun: run each up() again and diff
$root = $argv[1]; chdir($root); require $root . '/src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1', 'default');
$db = Db::get(); $sq = Db::isSqlite();
$new = ['20261129120000_rma_refund_iban','20261129130000_cod_fee_once','20261130090000_drop_redundant_wstock_wh_index','20261130100000_withdrawal_refund_iban','20261130110000_cod_fee_own_carrier','20261201090000_packeta_home_delivery','20261202090000_packeta_label_kind','20261202090000_refund_iban_confirmation','20261202090100_cod_fee_own_carrier_fix','20261202090100_packeta_home_near_eu_currency'];
$state = function() use ($db, $sq) {
  $s = [];
  foreach ($db->query("SELECT store_id, fixed_fee, updated_at = created_at AS pristine FROM payment_methods WHERE code='cod' ORDER BY store_id")->fetchAll(PDO::FETCH_ASSOC) as $r) $s['cod'][$r['store_id']] = $r['fixed_fee'] . ($r['pristine'] ? '' : '*');
  foreach ($db->query("SELECT m.store_id, m.active, (SELECT COUNT(*) FROM shipping_rates r WHERE r.store_id=m.store_id AND r.method_code='packeta_home') n, (SELECT COUNT(*) FROM payment_method_shipping l WHERE l.store_id=m.store_id AND l.shipping_method_code='packeta_home') l FROM shipping_methods m WHERE code='packeta_home' ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC) as $r) $s['ph'][$r['store_id']] = "a{$r['active']}/r{$r['n']}/l{$r['l']}";
  $s['wh_idx'] = $sq ? (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name='idx_wstock_wh'")->fetchColumn() : (int)$db->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='warehouse_stock' AND INDEX_NAME='idx_wstock_wh'")->fetchColumn();
  $s['sdc'] = (int)$db->query("SELECT COUNT(*) FROM sales_daily_changes")->fetchColumn();
  return $s;
};
$rows = $db->query("SELECT name, applied_at FROM schema_migrations ORDER BY " . ($sq ? 'rowid' : 'applied_at, name'))->fetchAll(PDO::FETCH_ASSOC);
$names = array_column($rows, 'name'); $cnt = array_count_values($names);
$order = array_values(array_filter($names, fn($n) => in_array($n, $new, true)));
echo "applied new: ", count($order), "/10 dup:", json_encode(array_filter($cnt, fn($c) => $c > 1)), " order:", implode(' ', array_map(fn($n) => substr($n, 0, 14) . substr($n, 15, 12), $order)), "\n";
echo "state: ", json_encode($state()), "\n";
if (($argv[2] ?? '') === 'rerun') {
  $before = $state(); $err = [];
  foreach ($new as $n) { $m = require $root . "/migrations/$n.php"; try { $m->up($db, $sq); } catch (Throwable $e) { $err[] = "$n: " . $e->getMessage(); } }
  $after = $state(); unset($before['sdc'], $after['sdc']);
  echo "rerun errors: ", json_encode($err), " state changed: ", json_encode($before === $after ? false : [$before, $after]), "\n";
}

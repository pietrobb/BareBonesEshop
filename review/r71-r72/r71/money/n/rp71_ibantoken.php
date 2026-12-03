<?php
// R71: ManualRefundPayout::issueIbanToken compares DATETIME iban_confirmed_at with '' -> MySQL strict error 1292.
// php rp71_ibantoken.php sqlite|mysql
require __DIR__ . '/lib50.php';
$driver = $argv[1];
$target = $driver === 'sqlite' ? __DIR__ . '/tmp/rp71_tok.db' : 'bbe_r71_money_n_tok';
$db = r50_boot($driver, $target, true);
if ($driver === 'mysql') $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ZERO_DATE'"); // as Db::get() sets it
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]);
$log = [];
$r = r36_checkout([[$A, 1]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']); $oid = (int)$r['order_id'];
PaymentService::transitionPayment($oid, 'paid', 'admin.payment_confirmed', 0, 'bank_' . $oid); OrderWorkflow::transition($oid, 'paid', 'bank'); r50_drain($log, 50, true);
foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship((int)$sid, 'gls', 'T'); OrderWorkflow::transition($oid, 'shipped', 't'); OrderWorkflow::transition($oid, 'delivered', 't'); r50_drain($log, 50, true);
$elog = __DIR__ . "/tmp/rp71_tok_$driver.log"; @unlink($elog); ini_set('error_log', $elog);
$w = Withdrawal::submit(Orders::byId($oid), 'Jana', array_column(Orders::items($oid), 'id'), '', 'SK3112000000198742637541');
echo "submit: ok=", var_export($w['ok'], true), " rma_id(returned)=", $w['rma_id'], " rma rows=", $db->query("SELECT COUNT(*) FROM rma_requests WHERE order_id=$oid")->fetchColumn(), "\n";
$rma = (int)$db->query("SELECT id FROM rma_requests WHERE order_id=$oid")->fetchColumn();
$row = Rma::byId($rma); echo "rma iban_source={$row['iban_source']} iban_token=", $row['iban_token'] === null ? 'NULL' : 'set', "\n";
$mails = 0; foreach (glob($GLOBALS['r50_jobdir'] . '/*/*.json') ?: [] as $f) if (str_contains((string)file_get_contents($f), 'refund_account')) $mails++;
echo "refund_account mails queued/logged: $mails  (MailService log provider: see mail log)\n";
try { echo "resendIbanLink: ", var_export(ManualRefundPayout::resendIbanLink($oid, $rma), true), "\n"; } catch (Throwable $e) { echo "resendIbanLink THROWS ", get_class($e), ': ', $e->getMessage(), "\n"; }
try { echo "issueIbanToken: ", ManualRefundPayout::issueIbanToken($rma) !== '' ? 'token' : "''", "\n"; } catch (Throwable $e) { echo "issueIbanToken THROWS ", $e->getMessage(), "\n"; }
clearstatcache(); echo "log: ", is_file($elog) ? trim(preg_replace('/^\[[^\]]*\] /m', '', file_get_contents($elog))) : '(none)', "\n";

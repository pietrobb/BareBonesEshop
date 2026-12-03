<?php
// vat_class through CSV import, API v1, admin product save; class change vs existing orders.
require __DIR__ . '/lib50.php';
$db = r50_boot('sqlite', __DIR__ . '/tmp/vatio.db', true);
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.default.channels' => ['storefront', 'api']]);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$cls = fn(string $sku) => $db->query("SELECT vat_class FROM products WHERE sku=" . $db->quote($sku))->fetchColumn();
// CSV
$csv = __DIR__ . '/tmp/vat.csv';
$rows = [['sku', 'name', 'price', 'vat_class'], ['C1', 'Book', '9.90', 'books'], ['C2', 'Up', '9.90', 'BOOKS'], ['C3', 'Pad', '9.90', ' Books '], ['C4', 'Lux', '9.90', 'luxury'],
    ['C5', 'Dig', '9.90', 'digital'], ['C6', 'Def', '9.90', 'default'], ['C7', 'Eb', '9.90', 'ebooks'], ['C8', 'Empty', '9.90', ''], ['C9', 'R2', '9.90', 'reduced2'], ['C10', 'Num', '9.90', '5'], ['C11', 'Zero', '9.90', 'ZERO'], ['C12', 'Med', '9.90', 'Medicines']];
$f = fopen($csv, 'w'); foreach ($rows as $r) fputcsv($f, $r, ',', '"', ''); fclose($f);
$res = Import::csv($csv);
echo "CSV import: imported={$res['imported']} errors=", json_encode($res['errors']), "\n";
foreach (array_slice($rows, 1) as $r) echo "  {$r[0]} '{$r[3]}' => ", var_export($cls($r[0]), true), "\n";
// existing product keeps class on empty cell / missing column
$f = fopen($csv, 'w'); fputcsv($f, ['sku', 'name', 'price', 'vat_class'], ',', '"', ''); fputcsv($f, ['C1', 'Book', '9.90', ''], ',', '"', ''); fclose($f); Import::csv($csv);
echo "  C1 after empty cell: ", $cls('C1'), "\n";
$f = fopen($csv, 'w'); fputcsv($f, ['sku', 'name', 'price'], ',', '"', ''); fputcsv($f, ['C1', 'Book', '9.90'], ',', '"', ''); fclose($f); Import::csv($csv);
echo "  C1 without column: ", $cls('C1'), "\n";
// semicolon CSV
file_put_contents($csv, "sku;name;price;vat_class\nC13;Semi;9,90;books\n"); $r2 = Import::csv($csv); echo "  semicolon CSV: imported={$r2['imported']} errors=", json_encode($r2['errors']), " C13=", var_export($cls('C13'), true), "\n";
// API
$client = ['id' => 1, 'store_id' => 'default', 'scopes' => ['*']];
StoreContext::activate(StoreContext::resolve($stores, '/', '', 'default', 'api'));
$call = function (string $m, string $path, array $body) use ($client) { static $k = 0; $k++;
    try { $r = ApiV1::dispatch($m, '/api/v1' . $path, [], $body, ['Idempotency-Key' => "k$k-" . getmypid()], $client); return [$r['status'], $r['body']['data']['vat_class'] ?? json_encode($r['body'])]; }
    catch (JsonException|InvalidArgumentException $e) { return [400, $e->getMessage()]; } catch (Throwable $e) { return [500, get_class($e) . ': ' . $e->getMessage()]; } };
foreach (['books', 'BOOKS', 'luxury', '', null, 5, ['books'], 'digital', 'ebooks'] as $i => $v) echo "  API POST vat_class=", json_encode($v), " => ", json_encode($call('POST', '/products', ['sku' => "A$i", 'name' => "A$i", 'price' => 990, 'vat_class' => $v])), "\n";
$pid = (int)$db->query("SELECT id FROM products WHERE sku='A0'")->fetchColumn();
foreach (['standard', 'Food', 'nope', ''] as $v) echo "  API PATCH vat_class=", json_encode($v), " => ", json_encode($call('PATCH', "/products/$pid", ['vat_class' => $v])), " db=", $cls('A0'), "\n";
echo "  API GET => ", json_encode($call('GET', "/products/$pid", [])), "\n";
r36_store('default');
// class change vs existing orders
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$bk = r50_product($db, 'default', 'BK', 1500, 'eur', [$wh => 50], 'simple', 'deny', 'books');
$log = [];
$mk = function (string $pm) use ($bk) { $r = r36_checkout([[$bk, 2]], ['country' => 'SK', 'shipping_method' => 'gls', 'payment_method' => $pm]); return (int)$r['order_id']; };
$paidLater = $mk('card'); $pendingBt = $mk('bank_transfer'); $invoiced = $mk('card');
$pay = function (int $o) { $t = (int)Orders::byId($o)['total']; PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$o", 'data' => ['order_id' => $o, 'amount' => $t, 'currency' => 'eur', 'payment_intent' => 'pi_' . $o]], 'stripe'); };
$pay($invoiced); r50_drain($log); $inv1 = InvoiceService::byOrderId($invoiced) ?? InvoiceService::issue($invoiced);
// admin changes the class: same UPDATE the admin save runs (handleProductSave) -> standard
$db->exec("UPDATE products SET vat_class='standard' WHERE id=$bk");
$pay($paidLater); r50_drain($log); $inv2 = InvoiceService::byOrderId($paidLater) ?? InvoiceService::issue($paidLater);
echo "class change books->standard: invoice before change ", $inv1['vat_breakdown'], "; invoice of an older order issued after the change ", $inv2['vat_breakdown'], "\n";
$e = ManualOrder::editItems($pendingBt, ManualOrder::parseLines('BK 3')['lines']);
echo "  edit of pending older order after the change: ", json_encode($e), " items=", json_encode(array_map(fn($i) => $i['vat_rate'] . '%', Orders::items($pendingBt))), "\n";
// refund credit note of the old (5 %) order after the change
PaymentService::bookProviderRefund($invoiced, 'stripe', 're_o', 1000, 'refund.succeeded', 'stripe_refund_re_o', []); r50_drain($log);
echo "  credit note of old order after change: ", $db->query("SELECT vat_breakdown FROM invoices WHERE order_id=$invoiced AND type='credit_note'")->fetchColumn(), "\n";
echo implode("\n", $log), "\n";

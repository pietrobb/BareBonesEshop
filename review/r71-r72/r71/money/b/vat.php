<?php
// R51 VAT classes: list, rates per country, checkout/invoice/credit notes/OSS with mixed classes.
require __DIR__ . '/lib50.php';
define('BB_TEST_LOAD_OSS_ONLY', 1);
$db = r50_boot('sqlite', __DIR__ . '/tmp/vat.db', true);
require R36_ROOT . '/cli/oss-report.php';
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.default.oss_enabled' => true]);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
echo "productClasses: ", implode(', ', VatService::productClasses()), "\n";
echo "BbfOptions vat_classes: ", json_encode(BbfOptions::forAction('bbf_vat_classes')), "\n";
foreach (['SK', 'CZ', 'AT', 'DE', 'HU', 'PL', 'FR', 'IT', 'IE', 'EE', 'FI', 'LV', 'RO', 'DK', 'NL', 'BE', 'LT'] as $c) {
    $r = [];
    foreach (['standard', 'reduced', 'reduced2', 'zero', 'books', 'ebooks', 'food', 'medicines', 'baby', 'transport'] as $cl) $r[] = "$cl=" . VatService::rate($c, $cl);
    echo "  $c ", implode(' ', $r), "\n";
}
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$P = ['MUG' => r50_product($db, 'default', 'MUG', 2000, 'eur', [$wh => 500]),
      'BOOK' => r50_product($db, 'default', 'BOOK', 1500, 'eur', [$wh => 500], 'simple', 'deny', 'books'),
      'EBOOK' => r50_product($db, 'default', 'EBOOK', 1000, 'eur', [], 'digital', 'deny', 'books'),
      'FOOD' => r50_product($db, 'default', 'FOOD', 500, 'eur', [$wh => 500], 'simple', 'deny', 'food'),
      'MED' => r50_product($db, 'default', 'MED', 800, 'eur', [$wh => 500], 'simple', 'deny', 'medicines')];
// variant of the book
$db->prepare("INSERT INTO variants (product_id, sku, name, stock, sort_order) VALUES (?, 'BOOK-HB', 'Hardback', 0, 0)")->execute([$P['BOOK']]); $hb = (int)$db->lastInsertId();
Warehouse::setStock($wh, 'BOOK-HB', 50, 'count', 'r51', 'o-hb'); Warehouse::syncProductStock(['BOOK-HB']);
$log = [];
$orders = [];
foreach (['SK', 'AT', 'DE', 'HU', 'CZ', 'IE', 'FR'] as $c) {
    $_SESSION = []; Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    foreach (['MUG', 'BOOK', 'EBOOK', 'FOOD', 'MED'] as $s) Cart::add($P[$s], null, 1);
    Cart::add($P['BOOK'], $hb, 1);
    $in = ['country' => $c, 'shipping_method' => 'gls', 'payment_method' => 'card', 'name' => 'B', 'email' => "v$c@example.test", 'phone' => '+421900000000', 'street' => 'S 1', 'city' => 'C', 'zip' => '1010', 'residence_country' => $c];
    $cart = Cart::enriched();
    $in['consents'] = array_fill_keys(array_column(CheckoutService::consentDefinitions($c, $cart['items'] ?? []), 'key'), true);
    VatService::reset();
    $r = checkoutExecute($in, require R36_ROOT . '/config.php');
    if (empty($r['order_id'])) { echo "$c checkout failed: ", json_encode($r), "\n"; continue; }
    $oid = (int)$r['order_id']; $o = Orders::byId($oid);
    PaymentService::applyProviderStatusEvent(['event_type' => 'payment.paid', 'event_id' => "p$oid", 'data' => ['order_id' => $oid, 'amount' => (int)$o['total'], 'currency' => 'eur', 'payment_intent' => 'pi_' . $oid]], 'stripe');
    r50_drain($log);
    $inv = InvoiceService::byOrderId($oid) ?? InvoiceService::issue($oid);
    $lines = array_map(fn($it) => "{$it['sku']}:{$it['vat_class']}@{$it['vat_rate']}", Orders::items($oid));
    $snap = json_decode((string)$o['financial_snapshot'], true);
    $comp = array_map(fn($x) => ($x['sku'] ?? $x['type']) . ':' . ($x['rate_basis_points'] / 100) . (isset($x['rate_country']) ? $x['rate_country'] : ''), $snap['components'] ?? []);
    echo "$c scenario={$o['vat_scenario']} total={$o['total']} items=", implode(' ', $lines), "\n    snapshot=", implode(' ', $comp), "\n    invoice {$inv['number']} breakdown=", $inv['vat_breakdown'], "\n";
    $orders[$c] = [$oid, $inv];
}
// credit notes: RMA of the book (CZ) and a partial outside refund (AT)
[$oid, $inv] = $orders['AT'];
PaymentService::bookProviderRefund($oid, 'stripe', 're_part', 1234, 'refund.succeeded', 'stripe_refund_re_part', []); r50_drain($log);
$cn = $db->query("SELECT number, total_gross, vat_breakdown FROM invoices WHERE order_id=$oid AND type='credit_note'")->fetchAll();
echo "AT partial refund 12.34 credit note: ", json_encode($cn), "\n";
[$oid, $inv] = $orders['DE'];
foreach (Fulfillment::planOrder($oid) as $sid) Fulfillment::ship($sid);
OrderWorkflow::transition($oid, 'shipped', 'x'); OrderWorkflow::transition($oid, 'delivered', 'x');
$bookItem = array_values(array_filter(Orders::items($oid), fn($i) => $i['sku'] === 'BOOK'))[0];
[$ok, $rma, $err] = Rma::create($oid, null, 'return', [(int)$bookItem['id'] => 1]);
if ($ok) { Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => 1, 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, 'rc');
  $c2 = InvoiceService::credit((int)$inv['id'], (int)$rma, InvoiceService::creditableQuantities((int)$rma), 'ic', false); r50_drain($log);
  echo "DE book return credit note: {$c2['number']} {$c2['total_gross']} ", $c2['vat_breakdown'], "\n"; } else echo "DE RMA: $err\n";
$from = ShopTime::date('Y-m-01'); $to = ShopTime::date('Y-m-t');
echo "OSS report rows:\n"; foreach (collect($from, $to, null) as $row) echo "  ", json_encode($row), "\n";
echo implode("\n", $log), "\n";

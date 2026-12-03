<?php
// R72 fzp: checkout pricing fuzzer. Page total (renderCheckout quoted_total) vs checkoutExecute; whole-unit currencies;
// snapshot/order/invoice consistency. php fzp.php driver target seed n [verbose]
require __DIR__ . '/pv.php';
[, $driver, $target] = $argv; $seed = (int)($argv[3] ?? 1); $N = (int)($argv[4] ?? 60); $verbose = !empty($argv[5]);
mt_srand($seed);
$r = fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$ossOn = mt_rand(0, 2) === 0; $gross = mt_rand(0, 1) === 1;
$patch = ['stores.default.legal.iban' => 'SK3112000000198742637541', 'stores.default.oss_enabled' => $ossOn, 'stores.default.cross_border_pricing' => $gross ? 'gross' : 'net',
    'stores.hu.legal.iban' => 'HU42117730161111101800000000', 'stores.cz.legal.iban' => 'CZ6508000000192000145399'];
$db = r50_boot($driver, $target, true);
$stores = r36_stores($patch);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores);
r36_store('default'); r50_set_pricing();
$year = (int)ShopTime::date('Y');
$thr = mt_rand(0, 2) === 0 ? 1000000 - mt_rand(0, 30000) : 0;
if ($thr > 0) $db->prepare('INSERT INTO oss_threshold_totals (store_id, year, currency, net) VALUES (?, ?, ?, ?)')->execute(['default', $year, 'eur', $thr]);
$wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
$P = [];
foreach ([['A23', 2990, 'standard'], ['B10', 1250, 'reduced'], ['C5', 899, 'reduced2'], ['BK', 1590, 'books'], ['D1', 333, 'standard'], ['E7', 7, 'standard'], ['H', 12345, 'standard']] as [$sku, $pr, $cl])
    $P[$sku] = r50_product($db, 'default', $sku, $pr, 'eur', [$wh => 100000], 'simple', 'deny', $cl);
$P['EB'] = r50_product($db, 'default', 'EB', 990, 'eur', [], 'digital', 'deny', 'books');
// variants
$VV = r50_product($db, 'default', 'VV', 2990, 'eur', [$wh => 0]);
$db->prepare("INSERT INTO variants (product_id, sku, name, stock, price_delta, price_absolute) VALUES (?, 'A23-L', 'L', 0, 151, NULL)")->execute([$VV]);
$vL = (int)$db->lastInsertId(); Warehouse::setStock($wh, 'A23-L', 100000, 'count', 'r72', 'open-A23-L'); Warehouse::syncProductStock(['A23-L']);
// price lists HUF / CZK (some with sub-unit cents), qty tiers
foreach (['hu' => 'huf', 'cz' => 'czk'] as $st => $cur) {
    $db->prepare("INSERT INTO price_lists (store_id, code, name, currency, priority) VALUES (?, ?, ?, ?, 0)")->execute([$st, 'pl-' . $st, 'PL ' . $st, $cur]); $pl = (int)$db->lastInsertId();
    $k = $cur === 'huf' ? 400 : 25;
    foreach ($P as $sku => $pid) {
        $base = (int)round(['A23' => 2990, 'B10' => 1250, 'C5' => 899, 'BK' => 1590, 'D1' => 333, 'E7' => 7, 'H' => 12345, 'EB' => 990][$sku] * $k);
        if (mt_rand(0, 1)) $base = intdiv($base, 100) * 100;
        $db->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, ?, NULL, 1, ?)')->execute([$pl, $pid, $base]);
        if (mt_rand(0, 2) === 0) $db->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, ?, NULL, ?, ?)')->execute([$pl, $pid, mt_rand(2, 5), (int)($base * 0.9) + mt_rand(0, 99)]);
    }
    $db->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, ?, ?, 1, ?)')->execute([$pl, $VV, $vL, 3141 * $k + mt_rand(0, 99)]);
    $db->prepare('INSERT INTO price_list_prices (price_list_id, product_id, variant_id, min_qty, price) VALUES (?, ?, NULL, 1, ?)')->execute([$pl, $VV, 2990 * $k]);
}
// promotions
$promo = function (string $st, string $code, string $scope, array $cond, array $act, string $stack = 'exclusive', int $prio = 100, ?string $coupon = null) use ($db) {
    $db->prepare('INSERT INTO promotions (store_id, code, name, scope, coupon_code, priority, stacking, conditions, actions, active) VALUES (?,?,?,?,?,?,?,?,?,1)')
        ->execute([$st, $code, 'Promo ' . $code, $scope, $coupon, $prio, $stack, json_encode($cond ?: new stdClass()), json_encode($act)]);
};
$coupons = [];
foreach (['default' => 1, 'hu' => 400, 'cz' => 25] as $st => $k) {
    $unit = $k === 1 ? 1 : 100;
    $n = mt_rand(0, 4);
    for ($i = 0; $i < $n; $i++) {
        $ty = $r(['cat_pct', 'cat_fix', 'cart_pct', 'cart_fix', 'bxgy', 'bxgy_same', 'freeship']);
        $stack = $r(['exclusive', 'stack']); $prio = mt_rand(1, 200);
        match ($ty) {
            'cat_pct' => $promo($st, "$st-$i", 'catalog', mt_rand(0, 1) ? ['product_ids' => [$P[$r(array_keys($P))]]] : [], ['type' => 'discount_percent', 'bps' => $r([500, 1000, 1250, 3333])], $stack, $prio),
            'cat_fix' => $promo($st, "$st-$i", 'catalog', ['product_ids' => [$P[$r(['A23', 'H', 'BK'])]]], ['type' => 'discount_fixed', 'amount' => mt_rand(1, 300) * $k], $stack, $prio),
            'cart_pct' => $promo($st, "$st-$i", 'cart', mt_rand(0, 1) ? ['min_subtotal' => mt_rand(10, 80) * 100 * $k] : [], ['type' => 'discount_percent', 'bps' => $r([500, 750, 1000, 1500])], $stack, $prio),
            'cart_fix' => $promo($st, "$st-$i", 'cart', [], ['type' => 'discount_fixed', 'amount' => $r([150, 500, 999]) * $k], $stack, $prio),
            'bxgy' => $promo($st, "$st-$i", 'cart', ['buy_product_id' => $P['A23'], 'buy_qty' => 2], ['type' => 'buy_x_get_y', 'product_id' => $P['D1'], 'qty' => 1], $stack, $prio),
            'bxgy_same' => $promo($st, "$st-$i", 'cart', ['buy_product_id' => $P['C5'], 'buy_qty' => 2], ['type' => 'buy_x_get_y', 'product_id' => $P['C5'], 'qty' => 1], $stack, $prio),
            'freeship' => $promo($st, "$st-$i", 'cart', ['min_subtotal' => mt_rand(20, 60) * 100 * $k], ['type' => 'free_shipping'], $stack, $prio),
        };
    }
    foreach ([['pct', ['type' => 'discount_percent', 'bps' => $r([1000, 1500, 333])]], ['fix', ['type' => 'discount_fixed', 'amount' => $r([500, 1000]) * $k]], ['fs', ['type' => 'free_shipping']]] as [$c, $act]) {
        $code = strtoupper("$st$c$seed");
        $promo($st, "$st-c-$c", 'cart', mt_rand(0, 1) ? ['min_subtotal' => mt_rand(10, 40) * 100 * $k] : [], $act, $r(['exclusive', 'stack']), mt_rand(1, 200), $code);
        $coupons[$st][] = $code;
    }
    $coupons[$st][] = 'PCT15'; $coupons[$st][] = 'SHIPFREE';
    if ($st === 'default') $coupons[$st][] = 'BIG';
    // fees and free thresholds
    foreach (['card', 'bank_transfer', 'cod'] as $m) $db->prepare('UPDATE payment_methods SET fixed_fee = ?, percent_fee_bps = ?, free_above = ? WHERE store_id = ? AND code = ?')
        ->execute([$r([0, 0, 99, 150, 199]) * $k, $r([0, 0, 150, 275]), mt_rand(0, 3) === 0 ? mt_rand(30, 120) * 100 * $k : null, $st, $m]);
    $db->prepare('UPDATE shipping_methods SET free_above = ? WHERE store_id = ?')->execute([mt_rand(0, 2) === 0 ? mt_rand(20, 100) * 100 * $k : null, $st]);
}
Pricing::setConfig(['customer_groups' => ['guest' => ['name' => 'Guest', 'discount' => 0]], 'catalog_rules' => [], 'cart_rules' => [
    ['name' => 'PCT15', 'type' => 'coupon', 'code' => 'PCT15', 'discount_type' => 'percent', 'discount_value' => 15, 'active' => true, 'stacking' => $r(['stack', 'exclusive'])],
    ['name' => 'SHIPFREE', 'type' => 'coupon', 'code' => 'SHIPFREE', 'discount_type' => 'free_shipping', 'active' => true],
    ['name' => 'BIG', 'type' => 'coupon', 'code' => 'BIG', 'discount_type' => 'fixed', 'discount_value' => 2345, 'active' => true],
    ['name' => 'AUTOFS', 'type' => 'automatic', 'action' => 'free_shipping', 'conditions' => ['min_subtotal' => 9000], 'active' => mt_rand(0, 1) === 1],
]]);
$countries = ['default' => ['SK', 'SK', 'CZ', 'AT', 'DE', 'HU', 'PL'], 'hu' => ['HU', 'HU', 'AT', 'SK'], 'cz' => ['CZ', 'CZ', 'SK', 'AT', 'PL']];
$zips = ['SK' => '81101', 'CZ' => '11000', 'HU' => '1011', 'PL' => '00-950', 'DE' => '10115', 'AT' => '1010'];
$stats = []; $viol = [];
$whole = fn(string $cur) => in_array($cur, ['huf', 'czk'], true);
for ($i = 1; $i <= $N; $i++) {
    $st = $r(['default', 'default', 'hu', 'cz']); r36_store($st);
    $_SESSION = []; Security::setRateDbForTesting(new PDO('sqlite::memory:'));
    $keys = array_keys($P); $lines = [];
    for ($k = mt_rand(1, 4); $k > 0; $k--) { $sku = $r($keys); $lines[] = [$P[$sku], $sku === 'EB' ? 1 : mt_rand(1, 6), null]; }
    if (mt_rand(0, 3) === 0) $lines[] = [$VV, mt_rand(1, 3), $vL];
    foreach ($lines as $l) Cart::add($l[0], $l[2], $l[1]);
    $country = $r($countries[$st]);
    $post = ['name' => 'Fz Buyer', 'email' => 'fz' . mt_rand(1, 5) . '@example.test', 'phone' => '+421900000072', 'street' => 'Str 1', 'city' => 'City', 'zip' => $zips[$country],
        'country' => $country, 'shipping_method' => $r(['gls', 'gls', 'pickup']), 'payment' => $r(['card', 'bank_transfer', 'cod'])];
    if (mt_rand(0, 2) === 0) $post['coupon_code'] = $r($coupons[$st]);
    if (mt_rand(0, 3) === 0) { $post['company'] = 'Fz GmbH'; $post['vat_id'] = ($country === 'GR' ? 'EL' : $country) . '12345678' . mt_rand(0, 9); }
    $cart = Cart::enriched();
    $consents = array_fill_keys(array_column(CheckoutService::consentDefinitions($country, $cart['items'] ?? []), 'key'), '1');
    $post['consents'] = $consents;
    try { [$quoted, $html] = r72_preview($post); } catch (Throwable $e) { $viol[] = "PREVIEW_EXC #$i " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(); continue; }
    $in = $post; unset($in['payment']); $in['payment_method'] = $post['payment']; $in['consents'] = array_map(fn($v) => true, $consents);
    if ($quoted !== null) $in['quoted_total'] = (string)$quoted;
    $desc = "#$i st=$st c=$country ship={$post['shipping_method']} pay={$post['payment']} cpn=" . ($post['coupon_code'] ?? '-') . ' vat=' . ($post['vat_id'] ?? '-') . ' lines=' . json_encode(array_map(fn($l) => ($l[2] ? 'VV' : array_search($l[0], $P)) . 'x' . $l[1], $lines));
    VatService::reset();
    try { $res = checkoutExecute($in, require R36_ROOT . '/config.php'); } catch (Throwable $e) { $viol[] = "EXEC_EXC $desc " . get_class($e) . ': ' . $e->getMessage(); continue; }
    $code = $res['error_code'] ?? ($res['success'] ?? false ? 'ok' : 'err');
    $stats[$code] = ($stats[$code] ?? 0) + 1;
    if ($code === 'checkout.error.total_changed') {
        unset($in['quoted_total']); $_SESSION['cart'] = $_SESSION['cart'] ?? [];
        foreach ($lines as $l) if (!$_SESSION['cart']) Cart::add($l[0], $l[2], $l[1]);
        VatService::reset();
        $res2 = checkoutExecute($in, require R36_ROOT . '/config.php');
        $viol[] = "PAGE_NE_EXEC $desc page=$quoted exec=" . ($res2['total'] ?? json_encode($res2));
        if (!empty($res2['success'])) $res = $res2; else continue;
    }
    if (empty($res['success'])) { if ($verbose) echo "REFUSED $desc $code\n"; continue; }
    $o = Orders::byId((int)$res['order_id']); $cur = strtolower($o['currency']);
    $snap = json_decode((string)$o['financial_snapshot'], true);
    $tot = $snap['totals'];
    if ((int)$o['total'] !== (int)$tot['gross'] || (int)$tot['gross'] !== (int)$tot['subtotal'] - (int)$tot['discount'] + (int)$tot['shipping'] + (int)$tot['payment_fee'])
        $viol[] = "TOTALS $desc " . json_encode($tot) . " order={$o['total']}";
    if ((int)$tot['net'] + (int)$tot['vat'] !== (int)$tot['gross']) $viol[] = "NETVAT $desc " . json_encode($tot);
    if ($whole($cur)) foreach (['gross', 'subtotal', 'discount', 'shipping', 'payment_fee'] as $f) if ((int)$tot[$f] % 100 !== 0) $viol[] = "WHOLE_$f $desc " . json_encode($tot);
    if ($whole($cur)) foreach (Orders::items((int)$o['id']) as $it) if ((int)$it['unit_price'] % 100 !== 0) $viol[] = "WHOLE_unit $desc {$it['sku']} {$it['unit_price']}";
    foreach (($snap['components'] ?? []) as $c) {
        if (($c['type'] ?? '') !== 'product') continue;
        $d = (int)($c['discount'] ?? 0);
        if ($d < 0 || $d > (int)($c['gross_before_discount'] ?? 0)) $viol[] = "LINEDISC $desc " . json_encode($c);
    }
    if ($verbose) echo "OK $desc total={$o['total']} {$cur} disc={$o['discount_amount']} ship={$o['shipping_cost']} fee={$o['payment_fee']} scen={$o['vat_scenario']}\n";
    // R72: an admin edit that keeps the lines re-prices the order as checkout did (same total).
    if (empty($post['coupon_code']) && $post['payment'] !== 'card' && mt_rand(0, 1)) {
        $before = Orders::byId((int)$o['id']);
        $linesNow = array_map(fn($it) => ['product_id' => (int)$it['product_id'], 'variant_id' => $it['variant_id'] === null ? null : (int)$it['variant_id'], 'qty' => (int)$it['quantity'], 'sku' => (string)$it['sku']], Orders::items((int)$o['id']));
        $sess = $_SESSION;
        try { $er = ManualOrder::editItems((int)$o['id'], $linesNow); } catch (Throwable $e) { $er = ['ok' => false, 'error' => 'EXC ' . $e->getMessage()]; }
        $_SESSION = $sess;
        $after = Orders::byId((int)$o['id']);
        if (!$er["ok"]) $viol[] = "EDIT_REFUSED $desc " . json_encode($er);
        $stats['edit_' . ($er['ok'] ? 'ok' : $er['error'])] = ($stats['edit_' . ($er['ok'] ? 'ok' : $er['error'])] ?? 0) + 1;
        if ($er['ok'] && ((int)$after['total'] !== (int)$before['total'] || (int)$after['vat_total'] !== (int)$before['vat_total'] || (int)$after['discount_amount'] !== (int)$before['discount_amount']))
            $viol[] = "EDIT_REPRICE $desc before=" . json_encode(array_intersect_key($before, array_flip(['total', 'subtotal', 'discount_amount', 'shipping_cost', 'payment_fee', 'vat_total', 'vat_scenario']))) . ' after=' . json_encode(array_intersect_key($after, array_flip(['total', 'subtotal', 'discount_amount', 'shipping_cost', 'payment_fee', 'vat_total', 'vat_scenario'])));
        $o = $after; $snap = json_decode((string)$o['financial_snapshot'], true); $tot = $snap['totals'];
    }
    // pay + invoice
    if (mt_rand(0, 1)) {
        try {
            $db->prepare("UPDATE orders SET payment_status = 'paid', status = 'paid' WHERE id = ?")->execute([(int)$o['id']]);
            $inv = InvoiceService::issue((int)$o['id']);
            $bd = json_decode((string)$inv['vat_breakdown'], true) ?: [];
            $sv = 0; $sn = 0; foreach ($bd as $b) { $sv += (int)($b['vat'] ?? 0); $sn += (int)($b['net'] ?? 0); }
            if ((int)$inv['total_gross'] !== (int)$o['total'] || $sv !== (int)$inv['total_vat'] || $sn + $sv !== (int)$inv['total_gross'] || (int)$inv['total_vat'] !== (int)$tot['vat'])
                $viol[] = "INVOICE $desc inv=" . json_encode(array_intersect_key($inv, array_flip(['total_gross', 'total_net', 'total_vat']))) . " bd=" . json_encode($bd) . ' snap=' . json_encode($tot);
        } catch (Throwable $e) { $viol[] = "INV_EXC $desc " . $e->getMessage(); }
    }
}
echo "seed=$seed oss=" . ($ossOn ? 1 : 0) . " gross=" . ($gross ? 1 : 0) . " thr=$thr " . json_encode($stats) . "\n";
foreach (array_slice($viol, 0, 30) as $v) echo "VIOL $v\n";
echo 'violations=' . count($viol) . "\n";

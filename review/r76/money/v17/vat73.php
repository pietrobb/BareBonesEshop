<?php
// R73: part shipped, rest cancelled on account (unpaid invoice) — VAT to the cent / whole unit. Random orders in EUR (SK, and a
// reverse-charge AT company), CZK and HUF stores with several VAT rates, quantities and a percent coupon; random units shipped,
// the rest cancelled. Checks: owed (chargedTotal) = invoice + closure credit note; closure note per rate within the invoice's
// rate (net and VAT), net + VAT = gross; in CZK/HUF the owed amount and the note are whole units.
// php vat73.php sqlite|mysql <target> <seed> <orders per store>
require __DIR__ . '/lib73.php';
[, $driver, $target] = $argv; $seed = (int)($argv[3] ?? 1); $n = (int)($argv[4] ?? 25);
mt_srand($seed);
$db = r73_boot($driver, $target, ['stores.cz.catalog_scope' => 'cz', 'stores.hu.catalog_scope' => 'hu', 'stores.cz.provider_scope' => 'cz', 'stores.hu.provider_scope' => 'hu']);
$cfg = require R36_ROOT . '/config.php';
$log = []; $viol = []; $cnt = ['orders' => 0];
$setups = ['default' => ['eur', 'SK', '81101'], 'cz' => ['czk', 'CZ', '11000'], 'hu' => ['huf', 'HU', '1011']];
$prod = []; $cust = [];
foreach ($setups as $store => [$cur, $country, $zip]) {
    r36_store($store);
    $wh = r73_wh($db, $store);
    if (!$wh) { $db->prepare("INSERT INTO warehouses (code, name, priority, is_default, store_id) VALUES (?, 'W', 10, 1, ?)")->execute(["w-$store", $store]); $wh = (int)$db->lastInsertId(); }
    $mult = $cur === 'eur' ? 1 : ($cur === 'czk' ? 25 : 400);
    foreach (['standard' => 1999, 'reduced' => 1249, 'reduced2' => 899, 'books' => 333] as $cls => $p) {
        $price = $cur === 'eur' ? $p : (int)round($p * $mult / 100) * 100;
        $prod[$store][] = r50_product($db, $store, strtoupper($store) . $cls, $price, $cur, [$wh => 100000], 'simple', 'deny', $cls);
    }
    if ($store !== 'default') {
        $db->prepare("INSERT INTO payment_methods (store_id, code, provider, name, description, service_type, min_amount, max_amount, fixed_fee, percent_fee_bps, requires_online, active, sort_order) VALUES (?, 'invoice', 'manual', 'Invoice', '', 'invoice', 0, 0, 0, 0, 0, 1, 25)")->execute([$store]);
        $db->prepare("INSERT INTO payment_method_countries (store_id, method_code, country) VALUES (?, 'invoice', ?)")->execute([$store, $country]);
    }
    $db->prepare("INSERT INTO companies (store_id, code, legal_name, registration_number, vat_id, vat_country, approval_status, credit_limit, payment_terms_days, invoice_purchase, active) VALUES (?, ?, ?, '12345678', NULL, NULL, 'approved', 999999999, 14, 1, 1)")->execute([$store, "v$store", "Firma $store"]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO customers (email, password_hash, name, status, email_verified_at, store_id, company_id) VALUES (?, 'x', 'Buyer', 'active', '2026-01-01 00:00:00', ?, ?)")->execute(["v$store@example.test", $store, $cid]);
    $cust[$store] = (int)$db->lastInsertId();
    $wht[$store] = $wh;
}
$sum = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
foreach ($setups as $store => [$cur, $country, $zip]) {
    r36_store($store);
    for ($k = 0; $k < $n; $k++) {
        $lines = [];
        foreach ($prod[$store] as $pid) if (mt_rand(0, 2)) $lines[] = [$pid, mt_rand(1, 5)];
        if (!$lines) $lines[] = [$prod[$store][0], 3];
        $extra = ['country' => $country, 'zip' => $zip, 'shipping_method' => ['gls', 'pickup'][mt_rand(0, 1)]];
        if (mt_rand(0, 1)) $extra['coupon_code'] = 'PCT15';
        $r = r73_order_as($cust[$store], $lines, 'invoice', $extra);
        if (empty($r['order_id'])) { $viol[] = "checkout refused $store " . json_encode(array_diff_key($r, ['html' => 1])); continue; }
        $oid = (int)$r['order_id']; $cnt['orders']++;
        OrderWorkflow::transition($oid, 'processing', 'accepted'); r50_drain($log, 200, true);
        $items = Orders::items($oid); $ship = [];
        foreach ($items as $i => $it) { $q = mt_rand(0, (int)$it['quantity']); if ($q > 0) $ship[$i] = $q; }
        $total = array_sum(array_column($items, 'quantity'));
        if (!$ship) $ship[0] = 1;
        if (array_sum($ship) >= $total) { $first = array_key_first($ship); $ship[$first]--; if ($ship[$first] <= 0) unset($ship[$first]); if (!$ship) continue; }
        r73_ship($oid, $wht[$store], $ship);
        OrderWorkflow::transition($oid, 'cancelled', 'rest'); r50_drain($log, 200, true);
        $o = Orders::byId($oid);
        $charged = PaymentService::chargedTotal($o); $owed = PaymentService::owedAfterCancel($o);
        $docs = $db->query("SELECT type, total_gross, total_net, total_vat, vat_breakdown FROM invoices WHERE order_id=$oid AND status='issued' ORDER BY id")->fetchAll();
        $dsum = array_sum(array_map(fn($d) => (int)$d['total_gross'], $docs));
        $tag = "$store o$oid total={$o['total']} ship=" . json_encode($ship); if (getenv("VDBG")) echo "DBG $tag cur=$cur owed=$owed charged=$charged\n";
        if ($dsum !== $charged) $viol[] = "OWED_NE_DOCS $tag charged=$charged docs=$dsum uncharged=" . ($o['total'] - $charged);
        if ($owed !== $charged) $viol[] = "OWED_AFTER_CANCEL $tag owed=$owed charged=$charged";
        if ($cur !== 'eur' && $owed % 100 !== 0) $viol[] = "OWED_FRACTION $tag owed=$owed ($cur)";
        $inv = null; $cn = null; foreach ($docs as $d) { if ($d['type'] === 'invoice') $inv = $d; else $cn = $d; }
        if ($cn) {
            if ((int)$cn['total_net'] + (int)$cn['total_vat'] !== (int)$cn['total_gross']) $viol[] = "CN_SUM $tag";
            if ($cur !== 'eur' && (int)$cn['total_gross'] % 100 !== 0) $viol[] = "CN_FRACTION $tag cn={$cn['total_gross']}";
            $ib = json_decode((string)$inv['vat_breakdown'], true) ?: []; $cb = json_decode((string)$cn['vat_breakdown'], true) ?: [];
            foreach ($cb as $key => $v) {
                $iv = $ib[$key] ?? null;
                if (!$iv) { $viol[] = "CN_RATE_UNKNOWN $tag $key"; continue; }
                if (abs((int)$v['net']) > (int)$iv['net'] || abs((int)$v['vat']) > (int)$iv['vat']) $viol[] = "CN_RATE_OVER $tag $key cn=" . json_encode($v) . " inv=" . json_encode($iv);
                // VAT of what stays invoiced at this rate vs its net: within 1 cent of the rate (per-rate rounding)
                $restNet = (int)$iv['net'] + (int)$v['net']; $restVat = (int)$iv['vat'] + (int)$v['vat']; $rate = (float)explode(' ', (string)$key)[0];
                $cnDev = abs(abs((int)$v['vat']) - abs((int)$v['net']) * $rate / 100); $invDev = abs((int)$iv['vat'] - (int)$iv['net'] * $rate / 100);
                $unit = $cur === 'eur' ? 1 : 100; // a whole-unit currency rounds the gross to whole units, the net/VAT split to cents
                if ($cnDev > 0.5 * 1 + 0.01 + ($unit > 1 ? 0 : 0)) $viol[] = "CN_VAT_OFF $tag $key cn net={$v['net']} vat={$v['vat']} dev=" . round($cnDev, 2) . " inv dev=" . round($invDev, 2);
                if ($restNet > 0 && abs($restVat - $restNet * $rate / 100) > 1.51) $viol[] = "REST_VAT_OFF $tag $key rest net=$restNet vat=$restVat rate=$rate";
            }
        } elseif ($charged < (int)$o['total']) $viol[] = "NO_CLOSURE_CN $tag";
        // pay exactly what the documents say is owed: must not flag anything
        $flag = PaymentService::recordAdminPayment($o, 'paid', $dsum, 'statement', 'admin'); r50_drain($log, 200, true);
        $man = $sum("SELECT COUNT(*) FROM payment_transactions WHERE order_id=$oid AND status='refund_manual_required'");
        if ($flag || $man) $viol[] = "PAY_DOCS_FLAGGED $tag paid=$dsum owed=$owed";
    }
}
$jf = array_filter($log, fn($l) => str_starts_with($l, 'JOBFAIL'));
$bt = []; foreach ($viol as $x) { $t = strtok($x, ' '); $bt[$t] = ($bt[$t] ?? 0) + 1; }
echo json_encode(['driver' => $driver, 'seed' => $seed] + $cnt + ['violations' => count($viol), 'by_type' => $bt, 'jobfails' => count($jf)]), "\n";
foreach (array_slice($viol, 0, 20) as $x) echo "VIOL " . substr($x, 0, 400) . "\n";
foreach (array_slice($jf, 0, 5) as $l) echo "  " . substr($l, 0, 300) . "\n";

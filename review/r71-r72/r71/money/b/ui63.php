<?php
// R62 findings 13 + 5 through the real admin code: pageRma() rendering and handleRmaStatus() POSTs.
// php ui62.php driver phase   (phases: setup | rma | post <rmaId> <choice> | invoice <orderId> | order <orderId>)
require __DIR__ . '/lib50.php';
require __DIR__ . '/check50.php';
require __DIR__ . '/cn_check.php';
$driver = $argv[1]; $phase = $argv[2];
$target = $driver === 'sqlite' ? __DIR__ . '/tmp/ui63.db' : 'bbe_r71_money_b_ui63';
putenv('R50_JOBDIR=' . __DIR__ . '/tmp/ui63_jobs');
$db = r50_boot($driver, $target, $phase === 'setup');
$stores = r36_stores(['stores.default.legal.iban' => 'SK3112000000198742637541']);
(new ReflectionProperty(Bootstrap::class, 'stores'))->setValue(null, $stores); InvoiceService::setStoresConfigForTesting($stores); r36_store('default'); r50_set_pricing();
$_SESSION['admin_user'] = 'eva.admin'; $_SESSION['admin_role'] = 'owner';
foreach (['Shared', 'LayoutScript', 'Request', 'StoreScope', 'Reports', 'Shipments', 'Orders', 'OrderOperations', 'ManualOrders'] as $m) require_once R36_ROOT . '/src/Entrypoints/Admin/' . $m . '.php';
$log = [];
if ($phase === 'setup') {
    $wh = (int)$db->query("SELECT id FROM warehouses WHERE store_id='default' AND is_default=1")->fetchColumn();
    $A = r50_product($db, 'default', 'A23', 2990, 'eur', [$wh => 1000]);
    $C = r50_product($db, 'default', 'C5', 899, 'eur', [$wh => 1000], 'simple', 'deny', 'reduced2');
    $out = [];
    foreach (array_slice($argv, 3) as $name => $outside) { $outside = (int)$outside;
        $r = r36_checkout([[$A, 1], [$C, 2]], ['country' => 'SK', 'payment_method' => 'bank_transfer', 'shipping_method' => 'gls']);
        $o = (int)$r['order_id'];
        OfflinePaymentQueue::confirm($o, 'admin', 'paid');   // invoice_issue job queued, NOT drained: no invoice yet
        OrderWorkflow::transition($o, 'shipped', 'x'); OrderWorkflow::transition($o, 'delivered', 'x');
        if ($outside) { try { PaymentService::completeManualRefund($o, $outside, 'admin', 'discount'); $out[$name . '_outside'] = 'ok'; } catch (Throwable $e) { $out[$name . '_outside'] = 'REFUSED ' . $e->getMessage(); } }
        $rma = 0; InvoiceService::issue($o);
        $out[$name] = ['order' => $o, 'rma' => (int)$rma, 'invoice' => (bool)InvoiceService::byOrderId($o), 'total' => (int)Orders::byId($o)['total']];
    }
    echo json_encode($out), "\n"; exit;
}
if ($phase === 'rma') {
    $_GET = ['p' => 'rma']; ob_start(); pageRma(); $html = ob_get_clean();
    foreach (Rma::all(200, null) as $r) {
        $id = (int)$r['id'];
        // the row of this RMA: from its number to the next </tr>
        $pos = strpos($html, (string)$r['rma_number']); $row = substr($html, $pos, strpos($html, '</tr>', $pos) - $pos);
        preg_match_all('/name="status" value="([a-z_]+)"/', $row, $m);
        preg_match_all('/name="outside_refund" value="([a-z]+)"/', $row, $m2);
        echo "rma $id status={$r['status']} invoice=" . (InvoiceService::byOrderId((int)$r['order_id']) ? 'yes' : 'no') . " pending-note=" . (str_contains($row, 'data-rma-invoice-pending') ? 'yes' : 'no')
            . " forms=" . json_encode($m[1]) . " outside_forms=" . json_encode($m2[1]) . " outside-hint=" . (str_contains($row, 'data-rma-refunded-outside') ? 'yes' : 'no') . "\n";
        if (preg_match('/<p class="muted" data-rma-invoice-pending[^>]*>([^<]*)</', $row, $mm)) echo "   note: ", html_entity_decode($mm[1]), "\n";
        if (preg_match('/data-rma-keep-amount="(\d+)">([^<]*)</', $row, $mm)) echo "   keep button: {$mm[1]} ", html_entity_decode($mm[2]), "\n";
    }
    exit;
}
if ($phase === 'post') {
    $rmaId = (int)$argv[3]; $choice = $argv[4] ?? '';
    $_POST = ['rma_id' => (string)$rmaId, 'status' => 'refunded'] + ($choice !== '' ? ['outside_refund' => $choice] : []);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    register_shutdown_function(function () use ($db, $rmaId, &$log) {
        $rma = Rma::byId($rmaId); $o = (int)$rma['order_id'];
        if (getenv('UI_DRAIN')) r50_drain($log, 100, true);
        $cn = $db->query("SELECT number, total_gross FROM invoices WHERE order_id=$o AND type='credit_note'")->fetchAll(PDO::FETCH_ASSOC);
        $ref = $db->query("SELECT id, amount, status FROM order_refunds WHERE order_id=$o")->fetchAll(PDO::FETCH_ASSOC);
        $ord = Orders::byId($o);
        echo "flash: ", json_encode($_SESSION['flash'] ?? null, JSON_UNESCAPED_UNICODE), "\n rma status={$rma['status']} order st={$ord['status']} ps={$ord['payment_status']} cn=", json_encode($cn), " item refunds=", json_encode($ref), "\n";
        foreach ($db->query("SELECT status, amount, idempotency_key, raw_response FROM payment_transactions WHERE order_id=$o ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) echo "   tx {$t['status']} {$t['amount']} {$t['idempotency_key']} {$t['raw_response']}\n";
        echo " cn_check ", json_encode(cn_check($db, [$o])), " r50_check ", json_encode(array_values(array_filter(r50_check($db, false), fn($x) => !str_starts_with($x, 'ENTITLEMENT')))), "\n";
    });
    handleRmaStatus();
}
if ($phase === 'ret') {
    $o = (int)$argv[3]; $sku = $argv[4]; $q = (int)($argv[5] ?? 1);
    [$ok, $rma, $err] = Rma::create($o, null, 'return', [(int)array_column(Orders::items($o), 'id', 'sku')[$sku] => $q]); if (!$ok) die("rma $err\n");
    Rma::setStatus((int)$rma, 'approved'); $dec = []; foreach (Rma::items((int)$rma) as $ri) $dec[(int)$ri['id']] = ['quantity' => (int)$ri['quantity'], 'disposition' => 'restock']; Rma::receive((int)$rma, $dec, "rc$rma");
    echo "rma $rma\n"; exit;
}
if ($phase === 'invoice') {
    $o = (int)$argv[3]; if (!InvoiceService::byOrderId($o)) InvoiceService::issue($o);
    echo "invoice ", json_encode(InvoiceService::byOrderId($o)['number'] ?? null), "\n"; exit;
}
if ($phase === 'state') { $o = (int)$argv[3]; $ord = Orders::byId($o); $hand = (int)$db->query("SELECT COALESCE(SUM(amount),0) FROM order_refunds WHERE order_id=$o AND status='succeeded'")->fetchColumn();
  $row = $db->query("SELECT amount, raw_response FROM payment_transactions WHERE idempotency_key='manual_item_refunded_$o'")->fetch();
  echo "o$o total={$ord['total']} ps={$ord['payment_status']} st={$ord['status']} ledgerRefunded=", PaymentService::refundedAmount($o), " refundable=", PaymentService::refundableBalance($o), " handSum=$hand row=", json_encode($row ? [$row['amount'], json_decode($row['raw_response'], true)['refunded_by_hand'] ?? null] : null), "\n"; exit; }
if ($phase === 'order') {
    $o = (int)$argv[3]; $_GET = ['p' => 'order', 'id' => (string)$o]; ob_start(); pageOrder(); $html = ob_get_clean();
    $p = strpos($html, 'Payment');
    if (preg_match_all('#<tr>\s*<td><span class="badge badge-([a-z_]+)">.*?</tr>#s', $html, $m)) foreach ($m[0] as $row) echo "  ", trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($row)))), "\n";
    exit;
}

<?php

// Review round 25 (R65, M4): two returns of one order after money refunded outside them (5 € for a late delivery on
// A 20 € at 23 % and B 10 € at 5 %), one "Refunded in full" (the money stays with the goods kept), the other "Refunded
// (count the refunded money)". The kept return moved that money's credit to the rate of the goods kept, but the other
// return still took it off at its old rates and reversed it there: 26.67 € of 30 € paid back, 3.33 € at 23 % uncredited
// for good. Either order: 30 € paid back in all, nothing left uncredited at any rate.
echo "\n--- R65 refunds: \"Refunded in full\" and \"count the refunded money\" on two returns of one order ---\n";
$pdo ??= test_commerce_fixture();
Bootstrap::initStoreContext('/', '', 'default');
try {
    $r65rCategory = (int)$pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    $r65rWarehouse = (int)$pdo->query("SELECT id FROM warehouses WHERE store_id = 'default' ORDER BY id LIMIT 1")->fetchColumn();
    $r65rProducts = ['R65R-STD' => [96571, 'standard'], 'R65R-BOOK' => [96572, 'books'], 'R65R-BOOK2' => [96573, 'books']];
    foreach ($r65rProducts as $r65rSku => [$r65rPid, $r65rClass]) {
        $pdo->prepare("INSERT INTO products (id, store_id, category_id, sku, slug, product_type, name, price, currency, stock, status, inventory_policy, vat_class)
            VALUES (?, 'default', ?, ?, ?, 'simple', ?, 1000, 'eur', 900, 'active', 'deny', ?)")->execute([$r65rPid, $r65rCategory, $r65rSku, strtolower($r65rSku), $r65rSku, $r65rClass]);
        Warehouse::setStock($r65rWarehouse, $r65rSku, 900, 'count', 'test', 'r65r-opening-' . $r65rSku);
    }
    $r65rOrder = static function (string $tag, array $lines = ['A' => ['R65R-STD', 2000], 'B' => ['R65R-BOOK', 1000]], bool $outsideCredited = true) use ($pdo, $r65rProducts): array {
        $order = $snap = [];
        foreach ($lines as $name => [$sku, $price]) {
            $order[] = ['product_id' => $r65rProducts[$sku][0], 'variant_id' => null, 'sku' => $sku, 'name' => $name, 'qty' => 1, 'price' => $price, 'attrs' => []];
            $snap[] = ['product_id' => $r65rProducts[$sku][0], 'sku' => $sku, 'qty' => 1, 'price' => $price, 'product_type' => 'simple', 'vat_class' => $r65rProducts[$sku][1]];
        }
        $orderId = Orders::create($order, ['name' => 'R65R Buyer', 'email' => $tag . '@example.test', 'phone' => '', 'address' => ['country' => 'SK'],
            'shipping_cost' => 0, 'tax_amount' => 0, 'coupon_discount' => 0, 'currency' => 'eur'], 'bank_transfer');
        $pdo->prepare("UPDATE orders SET status = 'paid', payment_status = 'paid', payment_id = '', vat_scenario = 'domestic', shipping_addr = '{\"country\":\"SK\"}', financial_snapshot = ? WHERE id = ?")
            ->execute([json_encode(VatService::buildSnapshot($snap, ['seller_country' => 'SK', 'customer_country' => 'SK'], ['currency' => 'eur'])), $orderId]);
        $invoice = InvoiceService::issue($orderId);
        $pdo->exec("UPDATE orders SET status = 'delivered' WHERE id = " . (int)$orderId);
        $items = [];
        foreach (Orders::items($orderId) as $item) $items[(string)$item['name']] = (int)$item['id'];
        $pdo->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, currency, idempotency_key, store_id) VALUES (?, 'manual', 'partially_refunded', 500, 'eur', ?, 'default')")
            ->execute([$orderId, $tag . '-late']);
        if ($outsideCredited) InvoiceService::creditRefund($orderId, 500, $tag . '-late');
        return [$orderId, (int)$invoice['id'], $items];
    };
    // "Refunded" on the return as handleRmaStatus() does it: 'keep' credits in full, 'deduct' less the outside money.
    $r65rReturn = static function (int $orderId, int $sourceId, array $items, string $name, string $choice, string $key): int {
        [, $rmaId] = Rma::create($orderId, null, 'R65R return', array_fill_keys(array_map(static fn(string $one): int => $items[$one], explode('+', $name)), 1));
        Rma::setStatus((int)$rmaId, 'approved');
        $decisions = [];
        foreach (Rma::items((int)$rmaId) as $rmaItem) $decisions[(int)$rmaItem['id']] = ['quantity' => 1, 'disposition' => 'restock'];
        Rma::receive((int)$rmaId, $decisions, $key . '-receipt');
        $outside = Rma::refundedOutsideReturns($orderId);
        $keep = $outside > 0 && $choice === 'keep';
        $quantities = InvoiceService::creditableQuantities((int)$rmaId);
        $owed = $keep ? InvoiceService::rmaCreditKeepingOutside($sourceId, (int)$rmaId, $quantities)
            : InvoiceService::rmaCreditOwed($sourceId, (int)$rmaId, $quantities, $outside)[1];
        $credit = InvoiceService::credit($sourceId, (int)$rmaId, $quantities, $key . '-credit', $outside > 0 && !$keep, $keep);
        assert_equals($owed, -(int)$credit['total_gross'], "R65 refunds: the amount the return page announces is what $name's credit note pays ($choice)");
        return -(int)$credit['total_gross'];
    };
    $r65rUncredited = static function (int $sourceId) use ($pdo): array {
        $left = [];
        foreach ($pdo->query("SELECT vat_breakdown FROM invoices WHERE (id = {$sourceId} OR refers_to_invoice_id = {$sourceId}) AND status <> 'cancelled'")->fetchAll(PDO::FETCH_COLUMN) as $breakdown) {
            foreach (json_decode((string)$breakdown, true) ?: [] as $rate => $info) {
                if (!is_array($info)) continue;
                $left[(string)(int)$rate]['gross'] = ($left[(string)(int)$rate]['gross'] ?? 0) + (int)$info['net'] + (int)$info['vat'];
                $left[(string)(int)$rate]['vat'] = ($left[(string)(int)$rate]['vat'] ?? 0) + (int)$info['vat'];
            }
        }
        krsort($left, SORT_NUMERIC);
        return $left;
    };
    $r65rNothingLeft = ['23' => ['gross' => 0, 'vat' => 0], '5' => ['gross' => 0, 'vat' => 0]];

    // A in full first (the discount stays with B), then B less the discount: 20 € + 5 € (was 1.67 €: 26.67 € of 30 €).
    [$r65rId, $r65rSource, $r65rItems] = $r65rOrder('r65r-keep-a');
    $r65rA = $r65rReturn($r65rId, $r65rSource, $r65rItems, 'A', 'keep', 'r65r-keep-a-a');
    $r65rB = $r65rReturn($r65rId, $r65rSource, $r65rItems, 'B', 'deduct', 'r65r-keep-a-b');
    assert_equals([2000, 500, 3000, $r65rNothingLeft], [$r65rA, $r65rB, PaymentService::refundedAmount($r65rId) + $r65rA + $r65rB, $r65rUncredited($r65rSource)],
        'R65 refunds: A refunded in full then B less the discount pays 20 € + 5 €, 30 € in all and nothing uncredited (was: B 1.67 €, 3.33 € at 23 % for good)');

    // B in full first (the discount stays with A), then A less the discount: 10 € + 15 €.
    [$r65rId, $r65rSource, $r65rItems] = $r65rOrder('r65r-keep-b');
    $r65rB = $r65rReturn($r65rId, $r65rSource, $r65rItems, 'B', 'keep', 'r65r-keep-b-b');
    $r65rA = $r65rReturn($r65rId, $r65rSource, $r65rItems, 'A', 'deduct', 'r65r-keep-b-a');
    assert_equals([1000, 1500, 3000, $r65rNothingLeft], [$r65rB, $r65rA, PaymentService::refundedAmount($r65rId) + $r65rA + $r65rB, $r65rUncredited($r65rSource)],
        'R65 refunds: B refunded in full then A less the discount pays 10 € + 15 €, 30 € in all and nothing uncredited');

    // Low: the credit note names its reason for the correction (CZ § 45) and how the money goes back, not "Payment
    // method: <the order's>" (bank transfer order without a payment id: by bank transfer).
    $r65rLabels = (new ReflectionMethod(InvoiceService::class, 'loadInvoiceLabels'))->invoke(null, 'en');
    $r65rNote = $pdo->query("SELECT * FROM invoices WHERE order_id = {$r65rId} AND type = 'credit_note' AND credit_snapshot NOT LIKE '%\"kind\"%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $r65rPdf = (new ReflectionMethod(InvoiceService::class, 'renderPdf'))->invoke(null, ['locale' => 'en'] + $r65rNote, [], [], [], ['rates' => []]);
    preg_match_all('/Td \(([^)]*)\) Tj/', $r65rPdf, $r65rTexts);
    assert_equals([true, true, false], [in_array($r65rLabels['correction_reason'] . ': ' . $r65rLabels['reason_return'], $r65rTexts[1], true),
        in_array($r65rLabels['refund_method'] . ': ' . $r65rLabels['refund_transfer'], $r65rTexts[1], true),
        preg_grep('/^' . preg_quote($r65rLabels['payment_method'], '/') . ': /', $r65rTexts[1]) !== []],
        'R65 refunds: a return\'s credit note reads "Reason for correction: Return of goods" and "Refund method: by bank transfer", no payment method');

    // Low: what the caps cut off two returned books (5 % has 17.50 € left of their 20 €) is credited at 23 % on each book,
    // never more than its value on either. Was: all 2.50 € on the first book (12.50 € for a 10 € book, 7.50 € for the other).
    [$r65rId, $r65rSource, $r65rItems] = $r65rOrder('r65r-spill', ['A' => ['R65R-STD', 2000], 'B' => ['R65R-BOOK', 1000], 'C' => ['R65R-BOOK2', 1000]]);
    assert_equals(2000, $r65rReturn($r65rId, $r65rSource, $r65rItems, 'B+C', 'keep', 'r65r-spill-bc'), 'R65 refunds: both books refunded in full pay 20 €');
    $r65rPerItem = $pdo->query("SELECT cni.order_item_id, SUM(cni.gross) FROM credit_note_items cni JOIN invoices i ON i.id = cni.credit_note_id
        WHERE i.order_id = {$r65rId} AND cni.rma_item_id <> 0 GROUP BY cni.order_item_id ORDER BY cni.order_item_id")->fetchAll(PDO::FETCH_KEY_PAIR);
    assert_equals([$r65rItems['B'] => 1000, $r65rItems['C'] => 1000], array_map('intval', $r65rPerItem),
        'R65 refunds: each returned book is credited its own 10 €, the 23 % share split between them (was: 12.50 € + 7.50 €)');

    // Low: the refund's credit note still queued (the invoice shows the 5 € uncredited): "Refunded in full" of all goods
    // pays what the order has left, 25 €, and the queued note then credits the rest. Was: 30 € announced, the click refused.
    [$r65rId, $r65rSource, $r65rItems] = $r65rOrder('r65r-queued', ['A' => ['R65R-STD', 2000], 'B' => ['R65R-BOOK', 1000]], false);
    $r65rAll = $r65rReturn($r65rId, $r65rSource, $r65rItems, 'A+B', 'keep', 'r65r-queued-ab');
    InvoiceService::creditRefund($r65rId, 500, 'r65r-queued-late');
    assert_equals([2500, $r65rNothingLeft], [$r65rAll, $r65rUncredited($r65rSource)],
        'R65 refunds: with the refund\'s credit note queued, "Refunded in full" pays the 25 € left and the invoice ends fully credited (was: 30 €, refused)');

    // Low: nothing left to pay in full (5 € for the late delivery and 20 € goodwill refunded the whole 25 € order) —
    // the page offers no "Refunded in full: 0.00 €" and the return closes without payout.
    [$r65rId, $r65rSource, $r65rItems] = $r65rOrder('r65r-zero', ['A' => ['R65R-STD', 2000], 'B' => ['R65R-BOOK', 500]]);
    $pdo->prepare("INSERT INTO payment_transactions (order_id, provider, status, amount, currency, idempotency_key, store_id) VALUES (?, 'manual', 'partially_refunded', 2000, 'eur', 'r65r-zero-goodwill', 'default')")
        ->execute([$r65rId]);
    InvoiceService::creditRefund($r65rId, 2000, 'r65r-zero-goodwill');
    [, $r65rZeroRma] = Rma::create($r65rId, null, 'R65R zero', [$r65rItems['B'] => 1]);
    Rma::setStatus((int)$r65rZeroRma, 'approved');
    Rma::receive((int)$r65rZeroRma, [(int)Rma::items((int)$r65rZeroRma)[0]['id'] => ['quantity' => 1, 'disposition' => 'restock']], 'r65r-zero-receipt');
    assert_equals([0, 0, true], [Rma::owedKeepingOutside((int)$r65rZeroRma, $r65rId), Rma::owedAfterOutside((int)$r65rZeroRma, $r65rId)[1], Rma::closeWithoutPayout((int)$r65rZeroRma)],
        'R65 refunds: a return with nothing left to pay offers no "Refunded in full" and closes without payout');
} catch (Throwable $e) {
    assert_true(false, 'R65 refunds (' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

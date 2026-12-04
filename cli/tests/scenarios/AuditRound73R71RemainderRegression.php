<?php

// R73 (review round 31, R71 #18 remainder), the admin's view of a settled withdrawal and of a reversed credit note:
// - the withdrawal panel on the order kept saying "already sent, wait for the return; refund within 14 days" after the
//   return was refunded (or the order closed);
// - the order's document list showed the reversal of a credit note (a cancelled payout, a failed refund) as a plain
//   credit note and the reversed credit note as "Issued".
// (The GDPR retention log counts are in AuditRound68OpsRegression, the IPv6 /48 reporters in AuditRound66IncidentEndpoint-
// and AuditRound23SecurityRegression.)
echo "\n--- R73: R71 #18 remainder (settled withdrawal panel, reversal in the document list) ---\n";
require_once TEST_CLI_DIR . '/../src/Entrypoints/Admin/Shared.php';
require_once TEST_CLI_DIR . '/../src/Entrypoints/Admin/Shipments.php';
$r73rDb = Db::get();
$r73rFail = static function (string $what, Throwable $e): void {
    assert_true(false, "R73 R71#18 {$what} (" . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
};

// 1. The withdrawal panel: settled once the return is refunded or the order closed before anything left.
try {
    $r73rOrderId = 973001;
    $r73rRma = static function (string $status) use ($r73rDb, $r73rOrderId): int {
        $r73rDb->prepare("INSERT INTO rma_requests (rma_number, order_id, status, store_id) VALUES (?, ?, ?, ?)")
            ->execute(['R73R-' . bin2hex(random_bytes(4)), $r73rOrderId, $status, StoreContext::current()->id()]);
        return (int)$r73rDb->lastInsertId();
    };
    $r73rWithdrawal = static fn(?int $rmaId): array => ['id' => 1, 'items' => '{"1":1}', 'received_at' => '2026-12-01 10:00:00', 'reason' => '',
        'refund_iban' => '', 'confirmation_status' => '', 'rma_id' => $rmaId];
    $r73rPanel = static function (array $order, array $withdrawals): string {
        ob_start();
        renderOrderWithdrawals($order, $withdrawals);
        return (string)ob_get_clean();
    };
    $r73rDelivered = ['id' => $r73rOrderId, 'status' => 'delivered', 'delivered_at' => '2026-11-30 12:00:00', 'payment_status' => 'partially_refunded'];
    $r73rRefunded = $r73rPanel($r73rDelivered, [$r73rWithdrawal($r73rRma('refunded'))]);
    $r73rReceived = $r73rRma('received');
    $r73rOpen = $r73rPanel($r73rDelivered, [$r73rWithdrawal($r73rRma('refunded')), $r73rWithdrawal($r73rReceived)]);
    $r73rSettledText = esc(I18n::t('admin.withdrawal.notice_settled'));
    $r73rSentText = esc(I18n::t('admin.withdrawal.notice_sent'));
    assert_true(str_contains($r73rRefunded, 'data-withdrawals-settled') && str_contains($r73rRefunded, $r73rSettledText) && !str_contains($r73rRefunded, $r73rSentText)
        && str_contains($r73rRefunded, esc(I18n::t('admin.withdrawal.line_settled'))) && !str_contains($r73rRefunded, esc(I18n::t('admin.withdrawal.line_sent'))),
        'R73 (R71 #18): a withdrawal whose return was refunded reads settled (was: "already sent, wait for the return; refund within 14 days")');
    // R74 (review round 32, low 15): the return received says the goods came back, refund the payment (was: wait for it).
    assert_true(!str_contains($r73rOpen, 'data-withdrawals-settled') && str_contains($r73rOpen, esc(I18n::t('admin.withdrawal.notice_returned'))) && !str_contains($r73rOpen, $r73rSettledText)
        && str_contains($r73rOpen, esc(I18n::format('admin.withdrawal.return_status', ['id' => (string)$r73rReceived, 'status' => adminCodeLabel('admin.rma.status.', 'received')]))),
        'R73 (R71 #18): with another withdrawal\'s return still to be refunded the panel is open and names the return\'s state');
    $r73rCancelled = $r73rPanel(['id' => $r73rOrderId, 'status' => 'cancelled', 'delivered_at' => null, 'payment_status' => 'cancelled'], [$r73rWithdrawal(null)]);
    $r73rUnsent = $r73rPanel(['id' => $r73rOrderId, 'status' => 'processing', 'delivered_at' => null, 'payment_status' => 'paid'], [$r73rWithdrawal(null)]);
    assert_true(str_contains($r73rCancelled, 'data-withdrawals-settled') && !str_contains($r73rUnsent, 'data-withdrawals-settled')
        && str_contains($r73rUnsent, esc(I18n::t('admin.withdrawal.notice'))),
        'R73 (R71 #18): a withdrawal of goods never sent is settled once the order is cancelled, and open while it is still to be refunded');
    $r73rDb->prepare('DELETE FROM rma_requests WHERE order_id = ?')->execute([$r73rOrderId]);
} catch (Throwable $e) { $r73rFail('withdrawal panel', $e); }

// 2. The order's document list: "Reversal of credit note No. X" and "Reversed" for the credit note it reverses.
try {
    $r73rCredit = ['id' => 7301, 'number' => 'R73-D1', 'type' => 'credit_note', 'status' => 'issued', 'total_gross' => -1990, 'credit_snapshot' => '{"kind":"refund"}'];
    $r73rReversal = ['id' => 7302, 'number' => 'R73-D2', 'type' => 'credit_note', 'status' => 'issued', 'total_gross' => 1990,
        'credit_snapshot' => '{"kind":"reversal","reverses_credit_note_id":7301,"reverses_number":"R73-D1"}'];
    $r73rOther = ['id' => 7303, 'number' => 'R73-D3', 'type' => 'credit_note', 'status' => 'issued', 'total_gross' => -500, 'credit_snapshot' => '{"kind":"refund"}'];
    $r73rAll = [$r73rReversal, $r73rOther, $r73rCredit];
    $r73rLabels = method_exists(InvoiceService::class, 'adminLabels')
        ? array_map(static fn(array $row): array => InvoiceService::adminLabels($row, $r73rAll), $r73rAll) : [];
    assert_equals([
        ['type' => I18n::format('admin.invoice.type.credit_reversal', ['number' => 'R73-D1']), 'status' => 'issued'],
        ['type' => I18n::t('admin.invoice.type.credit_note'), 'status' => 'issued'],
        ['type' => I18n::t('admin.invoice.type.credit_note'), 'status' => 'reversed'],
    ], $r73rLabels, 'R73 (R71 #18): the reversal reads "Reversal of credit note No. R73-D1" and the reversed credit note "Reversed" (was: two plain credit notes, "Issued")');
    $r73rOrders = (string)file_get_contents(TEST_CLI_DIR . '/../src/Entrypoints/Admin/Orders.php');
    assert_true(str_contains($r73rOrders, 'InvoiceService::adminLabels($inv, $invoices)') && str_contains($r73rOrders, 'vat_breakdown, credit_snapshot'),
        'R73 (R71 #18): the order page\'s document list reads its labels from InvoiceService::adminLabels() with every document\'s credit_snapshot');
    assert_true(I18n::t('admin.invoice.status.reversed') !== 'admin.invoice.status.reversed', 'R73 (R71 #18): the "Reversed" status has a label');
} catch (Throwable $e) { $r73rFail('document list', $e); }

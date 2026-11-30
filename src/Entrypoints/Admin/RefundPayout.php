<?php
/** Returns' item refunds paid back by hand: awaiting their payout until the admin confirms it (R65, ManualRefundPayout). */

/** The order detail's refunds awaiting payout: amount, return, the customer's IBAN, and "Payout sent" with a note. */
function renderOrderRefundPayouts(array $order): void {
    $awaiting = ManualRefundPayout::awaiting($order);
    if (!$awaiting) return;
    $id = (int)$order['id'];
    $canRefund = Security::adminCan('orders.refund');
    ?>
    <div class="card" data-refund-payouts>
        <h3><?= esc(I18n::t('admin.order.payouts')) ?></h3>
        <p class="muted"><?= esc(I18n::t('admin.order.payouts_hint')) ?></p>
        <table>
            <tr><th>RMA</th><th><?= esc(I18n::t('admin.th.total')) ?></th><th>IBAN</th><th><?= esc(I18n::t('admin.common.action')) ?></th></tr>
            <?php foreach ($awaiting as $payout): ?>
            <tr data-refund-payout="<?= (int)$payout['refund_id'] ?>">
                <td><?= esc($payout['rma_number'] !== '' ? $payout['rma_number'] : '—') ?><br><span class="muted"><?= esc(I18n::dateTime($payout['created_at'])) ?></span></td>
                <td><strong><?= I18n::price($payout['amount'], (string)$order['currency']) ?></strong></td>
                <?php /* The account the money goes to, whole only for whoever may refund it. */ ?>
                <td><?php if ($payout['iban'] === ''): ?><span class="muted"><?= esc(I18n::t('admin.order.payout_no_iban')) ?></span><?php else: ?><code><?= esc($canRefund ? ManualRefundPayout::formatIban($payout['iban']) : ManualRefundPayout::maskIban($payout['iban'])) ?></code><?php endif; ?></td>
                <td>
                    <?php if ($canRefund): ?>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_payout" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="refund_id" value="<?= (int)$payout['refund_id'] ?>">
                        <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.payout_note')) ?>" required>
                        <button class="btn btn-sm btn-primary" type="submit"><?= esc(I18n::t('admin.order.payout_confirm')) ?></button>
                    </form>
                    <?php /* R66: or not sent at all (wrong click, the transfer came back): the refund is reversed, no e-mail. */ ?>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_payout_cancel" style="display:inline" data-refund-payout-cancel data-confirm="<?= esc(I18n::t('admin.order.payout_cancel_confirm')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="refund_id" value="<?= (int)$payout['refund_id'] ?>">
                        <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.payout_cancel_note')) ?>" required>
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.payout_cancel')) ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php
}

/** The return list's note on a return whose refund awaits its payout (its "Refunded" is done, the payout is on the order page). */
function renderRmaAwaitingPayout(array $rma): void {
    $amount = ManualRefundPayout::awaitingForRma((int)$rma['id']);
    if ($amount <= 0) return;
    $currency = (string)(Orders::byId((int)$rma['order_id'])['currency'] ?? 'eur');
    ?>
    <p class="muted" data-rma-awaiting-payout style="white-space:normal;margin:0 0 4px"><span class="badge badge-refund_pending"><?= esc(I18n::t('admin.rma.awaiting_payout')) ?></span>
        <?= I18n::price($amount, $currency) ?> — <a href="admin.php?p=order&id=<?= (int)$rma['order_id'] ?>"><?= esc(I18n::t('admin.rma.payout_on_order')) ?></a></p>
    <?php
}

/** POST ?p=order&id=N&action=refund_payout — the admin sent a return's refund by hand (ManualRefundPayout::confirm()). */
function handleOrderRefundPayout(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $note = trim(Security::str($_POST['note'] ?? ''));
    try {
        $confirmed = ManualRefundPayout::confirm($orderId, Security::int($_POST['refund_id'] ?? 0), Security::adminUser(), $note);
        setFlash($confirmed ? 'ok' : 'err', I18n::t($confirmed ? 'admin.order.msg.payout_confirmed' : 'admin.order.msg.payout_refused'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund payout error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

/** POST ?p=order&id=N&action=refund_payout_cancel — the admin will not send it (ManualRefundPayout::cancel()). */
function handleOrderRefundPayoutCancel(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $note = trim(Security::str($_POST['note'] ?? ''));
    try {
        $cancelled = ManualRefundPayout::cancel($orderId, Security::int($_POST['refund_id'] ?? 0), Security::adminUser(), $note);
        setFlash($cancelled ? 'ok' : 'err', I18n::t($cancelled ? 'admin.order.msg.payout_cancelled' : 'admin.order.msg.payout_refused'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund payout cancel error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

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
                <td><?php renderPayoutIbanCell($payout, $id, $canRefund); ?></td>
                <td>
                    <?php if ($canRefund): ?>
                    <?php if ($payout['iban'] === '' || $payout['iban_usable']): // R68 (L6): not to an IBAN the customer has not confirmed ?>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_payout" style="display:inline" data-refund-payout-sent>
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="refund_id" value="<?= (int)$payout['refund_id'] ?>">
                        <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.payout_note')) ?>" required>
                        <button class="btn btn-sm btn-primary" type="submit"><?= esc(I18n::t('admin.order.payout_confirm')) ?></button>
                    </form>
                    <?php endif; ?>
                    <?php /* R66: or not sent at all (wrong click, the transfer came back): the refund is reversed, no e-mail. */ ?>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_payout_cancel" style="display:inline" data-refund-payout-cancel data-confirm="<?= esc(I18n::t('admin.order.payout_cancel_confirm')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="refund_id" value="<?= (int)$payout['refund_id'] ?>">
                        <input name="note" aria-label="<?= esc(I18n::t('admin.order.payout_cancel_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.payout_cancel_note')) ?>" required>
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

/**
 * The IBAN a payout goes to, whole only for whoever may refund it. R68 (review round 27, low L6): where it came from; one
 * typed on the public withdrawal form waits for the customer's confirmation through the e-mailed link, and the admin may
 * enter one the customer gave another way.
 */
function renderPayoutIbanCell(array $payout, int $orderId, bool $canRefund): void {
    if ($payout['iban'] === ''): ?><span class="muted"><?= esc(I18n::t('admin.order.payout_no_iban')) ?></span><?php else: ?><code><?= esc($canRefund ? ManualRefundPayout::formatIban($payout['iban']) : ManualRefundPayout::maskIban($payout['iban'])) ?></code><?php endif; ?>
    <?php if ($payout['iban'] !== '' && $payout['iban_source'] !== ''): ?><br><span class="muted" data-payout-iban-source="<?= esc($payout['iban_source']) ?>"><?= esc(I18n::t('admin.order.payout_iban_source.' . $payout['iban_source'])) ?></span><?php endif; ?>
    <?php if ($payout['iban'] !== '' && !$payout['iban_usable']): ?><br><span class="badge badge-pending" data-payout-iban-unconfirmed><?= esc(I18n::t('admin.order.payout_iban_unconfirmed')) ?></span><?php endif; ?>
    <?php if ($canRefund && !$payout['iban_usable'] && $payout['rma_id'] > 0): ?>
    <form method="post" action="admin.php?p=order&id=<?= $orderId ?>&action=refund_payout_iban" data-refund-payout-iban>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <input type="hidden" name="rma_id" value="<?= (int)$payout['rma_id'] ?>">
        <input name="refund_iban" maxlength="42" autocomplete="off" spellcheck="false" aria-label="<?= esc(I18n::t('admin.order.payout_set_iban')) ?>" placeholder="IBAN" required>
        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.payout_set_iban')) ?></button>
    </form>
    <?php /* R69: a lost or expired link — a new one. R76 (low 13): an erased customer gets none; the admin enters the IBAN. */ ?>
    <?php if ($payout['erased']): ?><br><span class="muted" data-refund-payout-erased><?= esc(I18n::t('admin.order.payout_erased_no_link')) ?></span><?php else: ?>
    <form method="post" action="admin.php?p=order&id=<?= $orderId ?>&action=refund_payout_link" data-refund-payout-link>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <input type="hidden" name="rma_id" value="<?= (int)$payout['rma_id'] ?>">
        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.payout_resend_link')) ?></button>
    </form>
    <?php endif; endif;
}

/** POST ?p=order&id=N&action=refund_payout_link — R69: e-mails the customer a new IBAN link (ManualRefundPayout::resendIbanLink()). */
function handleOrderRefundPayoutLink(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    try {
        $outcome = ManualRefundPayout::resendIbanLink($orderId, Security::int($_POST['rma_id'] ?? 0));
        setFlash(in_array($outcome, ['sent', 'queued'], true) ? 'ok' : 'err', I18n::t('admin.order.msg.payout_link_' . $outcome));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund payout IBAN link error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

/** The return list's note on a return whose refund awaits its payout (its "Refunded" is done, the payout is on the order page). */
function renderRmaAwaitingPayout(array $rma, int $amount): void {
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

/**
 * POST ?p=order&id=N&action=refund_payout_iban — R68 (review round 27, M7b + L6): the admin enters the IBAN of a return's
 * refund the customer gave another way (ManualRefundPayout::setIbanByAdmin(); it may be paid to at once).
 */
function handleOrderRefundPayoutIban(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    try {
        $saved = ManualRefundPayout::setIbanByAdmin($orderId, Security::int($_POST['rma_id'] ?? 0), mb_substr(Security::str($_POST['refund_iban'] ?? ''), 0, 64), Security::adminUser());
        setFlash($saved ? 'ok' : 'err', I18n::t($saved ? 'admin.order.msg.payout_iban_saved' : 'account.return_iban_invalid'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund payout IBAN error [{$orderId}]: " . $e->getMessage());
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

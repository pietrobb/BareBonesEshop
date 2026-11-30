<?php
/** Order detail: the e-book downloads (entitlements) and their delivery by hand (R65). */

/** The downloads card of the order detail, with "Deliver e-book" when the payment flow has not delivered it. */
function renderOrderDigitalDelivery(array $order): void {
    $id = (int)$order['id'];
    $entitlements = DigitalDelivery::forOrder($id);
    $canDeliver = Security::adminCan('orders.edit') && DigitalDelivery::manualDeliveryAllowed($order);
    if (!$entitlements && !$canDeliver) return;
    ?>
    <div class="card">
        <h3><?= esc(I18n::t('admin.order.entitlements')) ?></h3>
        <?php if ($canDeliver): ?>
        <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=digital_deliver" style="margin-bottom:.5rem" data-digital-deliver>
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <span class="muted"><?= esc(I18n::t('admin.order.digital_deliver_hint')) ?></span>
            <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.digital_deliver')) ?></button>
        </form>
        <?php endif; ?>
        <?php if ($entitlements): ?>
        <table>
            <tr><th><?= esc(I18n::t('admin.th.sku')) ?></th><th><?= esc(I18n::t('admin.order.file')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.order.downloads')) ?></th><th><?= esc(I18n::t('admin.order.expires')) ?></th><th><?= esc(I18n::t('admin.order.delivered')) ?></th></tr>
            <?php foreach ($entitlements as $entitlement): ?>
            <tr>
                <td><?= esc($entitlement['sku']) ?></td>
                <td><?= esc($entitlement['label'] ?: $entitlement['download_name']) ?></td>
                <td><?php $entitlementStatus = $entitlement['download_blocked'] ? 'blocked' : (string)$entitlement['status']; ?><span class="badge badge-<?= esc($entitlement['download_blocked'] ? 'revoked' : $entitlementStatus) ?>"><?= esc(adminCodeLabel('admin.entitlement.status.', $entitlementStatus)) ?></span></td>
                <td><?= (int)$entitlement['download_count'] ?> / <?= $entitlement['download_limit'] === null ? '∞' : (int)$entitlement['download_limit'] ?></td>
                <td><?= $entitlement['expires_at'] === null ? '—' : esc(I18n::dateTime(gmdate('Y-m-d H:i:s', (int)$entitlement['expires_at']))) ?></td>
                <td><?= esc(I18n::dateTime((string)($entitlement['delivered_at'] ?? '')) ?: '—') ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
    <?php
}

/** POST ?p=order&id=N&action=digital_deliver — deliver the paid order's e-book by hand (the delivery job mails it). */
function handleOrderDigitalDeliver(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($orderId);
    $outcome = $order !== null && Security::rateLimit('admin_digital_deliver_' . $orderId, 5, 3600, false)
        ? DigitalDelivery::queueManualDelivery($order, Security::adminUser()) : 'refused';
    $until = $outcome === 'held' ? DigitalDelivery::holdUntil($order) : null;
    setFlash($outcome === 'queued' ? 'ok' : 'err', I18n::format('admin.order.msg.digital_delivery_' . $outcome, ['date' => $until !== null ? I18n::dateTime(gmdate('Y-m-d H:i:s', $until)) : '']));
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

<?php
/**
 * R76 (review round 34, medium 2 and its note): a refused parcel whose goods came back to the shop. The admin opens the
 * return of exactly that parcel's units (Rma::openRefusedParcel()); credited, it lowers what the order owes. Was: the admin
 * could not open a return at all, so a guest's refused cash-on-delivery parcel never lowered the debt.
 */

/** On a shipped parcel whose delivery failed: "refused parcel came back", or the return already opened for it. */
function renderRefusedParcelBack(array $shipment, string $action): void {
    if ($shipment['status'] !== 'shipped' || ($shipment['tracking_status'] ?? '') !== 'failed' || !Security::adminCan('rma.manage')) return;
    $parcelReturn = Rma::refusedParcelReturn((int)$shipment['id']);
    if ($parcelReturn !== null): ?>
    <p class="muted" data-refused-back-rma><?= esc(I18n::format('admin.shipment.refused_back_rma', ['id' => (string)$parcelReturn])) ?></p>
    <?php return; endif; ?>
    <form method="post" action="<?= $action ?>" style="margin-top:.25rem" data-refused-back>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <input type="hidden" name="shipment_id" value="<?= (int)$shipment['id'] ?>">
        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.refused_back')) ?></button>
    </form>
    <?php
}

function handleOrderShipmentRefusedBack(): void {
    Security::adminRequire('rma.manage');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = $orderId > 0 ? Orders::byId($orderId) : null;
    $reason = I18n::tIn('admin.shipment.refused_back_reason', (string)($order['locale'] ?? '') ?: StoreContext::current()->defaultLocale());
    try {
        [$ok, $rmaId, $error] = $order === null ? [false, null, 'not_found'] : Rma::openRefusedParcel($orderId, Security::int($_POST['shipment_id'] ?? 0), $reason);
        if ($ok) setFlash('ok', I18n::format('admin.shipment.msg.refused_back_opened', ['id' => (string)$rmaId]));
        else setFlash('err', I18n::t(in_array($error, ['rma_exists', 'not_refused'], true) ? 'admin.shipment.msg.refused_back_' . $error : 'admin.shipment.msg.not_found'));
    } catch (Throwable $e) {
        Logger::phpLog("Refused parcel return [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.shipment.msg.failed'));
    }
    header("Location: admin.php?p=order&id={$orderId}#shipments");
    exit;
}

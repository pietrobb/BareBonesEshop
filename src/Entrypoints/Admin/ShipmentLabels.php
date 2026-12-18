<?php
/** R11 H9: carrier labels of the parcels in the admin order detail (ShippingService::generateLabel per shipment). */

/**
 * Carriers able to create labels (carrier id => why unavailable, null = ready; only for an order that can ship) and the
 * active labels of the order by parcel.
 * @return array{0: array<string,?string>, 1: array<int, list<array>>}
 */
function adminShipmentLabelState(int $orderId, bool $open): array {
    $labels = [];
    foreach (ShippingService::labels($orderId) as $label) {
        if (($label['shipment_id'] ?? null) !== null && $label['status'] !== 'cancelled') $labels[(int)$label['shipment_id']][] = $label;
    }
    return [$open ? ShippingService::labelCarriers() : [], $labels];
}

/**
 * Label carriers for one order: only the carrier the customer chose (R15: a Packeta COD order was offered just the
 * in-store pickup label, the only connected one). A chosen carrier without a label API is listed as not connected.
 * No rate snapshot: every carrier. R16: a shipping.json delivery method ("standard") names none: all but in-store pickup.
 * @param array<string,?string> $carriers ShippingService::labelCarriers()
 * @return array<string,?string>
 */
function adminOrderLabelCarriers(array $order, array $carriers): array {
    $own = ShippingService::orderCarrier($order);
    if ($own === null) return ShippingService::isLegacyDeliveryOrder($order) ? array_diff_key($carriers, ['pickup' => true]) : $carriers;
    return [$own => array_key_exists($own, $carriers) ? $carriers[$own] : 'no label API'];
}

/** R23: labels the carrier did not cancel with their parcel or the order (ShippingService::strandedLabels) stay visible until handled. */
function renderStrandedLabels(int $orderId): void {
    foreach (ShippingService::strandedLabels($orderId) as $label): ?>
    <p class="flash flash-err" role="alert" data-stranded-label="<?= esc((string)$label['awb']) ?>"><?= esc(I18n::format('admin.shipment.label_still_active', ['label' => MethodLabels::carrier((string)$label['carrier']) . ' ' . (string)$label['awb']])) ?></p>
    <?php endforeach;
}

/**
 * Cash on delivery of one parcel, shown whether or not a carrier API is connected: the amount to enter in the carrier's
 * portal for what that parcel collects (its goods, the rest on the last one), else "prepaid" (ShippingService::parcelCodAmount).
 */
function renderShipmentCod(array $order, int $shipmentId): void {
    $cod = ShippingService::parcelCodAmount($order, $shipmentId);
    if ($cod === null) return; ?>
    <br><span class="muted" data-shipment-cod="<?= $cod ?>"><?= $cod > 0
        ? esc(I18n::format('admin.shipment.label_cod', ['amount' => I18n::price($cod, (string)$order['currency'])]))
        : esc(I18n::t('admin.shipment.label_prepaid')) ?></span>
    <?php
}

/**
 * Carrier label of a planned parcel: the labels created for it (tracking number, cash on delivery the carrier
 * collects, taken from the order) or a form creating one. A carrier whose API is not connected is listed as such and
 * cannot be picked: no tracking number is invented, the parcel is booked in the carrier's portal instead.
 * @param array<string,?string> $carriers carrier id => why labels are unavailable (null = ready)
 */
/**
 * The active carrier labels of one parcel: tracking number, the carrier's own tracking number (Packeta home delivery),
 * the cash on delivery the carrier collects and "Download label". R68 (review round 27, low): also for a parcel already
 * shipped or delivered (renderOrderShipments()), so its label can be printed again (was: only while planned).
 */
function renderShipmentLabelLinks(array $order, array $labels): void {
    foreach ($labels as $label): ?>
    <p class="muted" data-shipment-label="<?= esc((string)$label['awb']) ?>"><?= esc(I18n::t('admin.shipment.label')) ?>: <?= esc(MethodLabels::carrier((string)$label['carrier']) . ' ' . (string)$label['awb']) ?><?php if ((string)($label['courier_tracking'] ?? '') !== ''): ?> (<?= esc(I18n::format('admin.shipment.label_courier_tracking', ['number' => (string)$label['courier_tracking']])) ?>)<?php endif; ?> —
        <?= (int)($label['cod_amount'] ?? 0) > 0
            ? esc(I18n::format('admin.shipment.label_cod', ['amount' => I18n::price((int)$label['cod_amount'], (string)$order['currency'])]))
            : esc(I18n::t('admin.shipment.label_prepaid')) ?>
        <?php if (!empty($label['id']) && Security::adminCan('orders.print')): ?> · <a href="admin.php?p=shipping_label&amp;id=<?= (int)$order['id'] ?>&amp;label=<?= (int)$label['id'] ?>" target="_blank" rel="noopener" data-label-download><?= esc(I18n::t('admin.shipment.label_download')) ?></a><?php endif; ?>
        <?php if (($state = ShippingService::labelCarrierState($label)) !== null): ?><br><strong class="form-error" data-label-state="<?= esc($state) ?>"><?= esc(I18n::t('admin.shipment.label_state.' . $state)) ?></strong><?php endif; ?></p>
    <?php endforeach;
}

function renderShipmentLabelForm(array $order, array $shipment, array $labels, array $carriers, string $action): void {
    renderShipmentLabelLinks($order, $labels);
    if ($labels || !$carriers) return;
    $carriers = adminOrderLabelCarriers($order, $carriers);
    $ready = array_keys(array_filter($carriers, static fn(?string $reason): bool => $reason === null));
    ?>
    <?php foreach (array_diff_key($carriers, array_flip($ready)) as $carrier => $reason): ?>
    <p class="muted" data-label-unavailable="<?= esc((string)$carrier) ?>"><?= esc(I18n::format('admin.shipment.label_not_connected', ['carrier' => MethodLabels::carrier((string)$carrier)])) ?></p>
    <?php endforeach; ?>
    <?php if ($ready): $cod = ShippingService::parcelCodAmount($order, (int)$shipment['id']) ?? 0; ?>
    <form method="post" action="<?= $action ?>" style="margin-top:.25rem" data-shipment-label-form>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <input type="hidden" name="shipment_id" value="<?= (int)$shipment['id'] ?>">
        <select name="label_carrier" aria-label="<?= esc(I18n::t('admin.shipment.carrier')) ?>">
            <?php foreach ($ready as $carrier): ?><option value="<?= esc((string)$carrier) ?>"><?= esc(MethodLabels::carrier((string)$carrier)) ?></option><?php endforeach; ?>
        </select>
        <span class="muted"><?= $cod > 0 ? esc(I18n::format('admin.shipment.label_cod', ['amount' => I18n::price($cod, (string)$order['currency'])])) : esc(I18n::t('admin.shipment.label_prepaid')) ?></span>
        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.label_create')) ?></button>
    </form>
    <?php if (array_intersect(['packeta', 'packeta_home'], $ready) && function_exists('renderPacketaValidateForm')) renderPacketaValidateForm($order, $shipment); ?>
    <?php endif;
}

/** "Create label" at a parcel marked shipped without a label, when the order's carrier has a connected label API. */
function renderShippedLabelForm(array $order, array $shipment, string $action): void {
    if ((string)$order['status'] === 'cancelled') return;
    $ready = array_filter(adminOrderLabelCarriers($order, ShippingService::labelCarriers()), static fn(?string $reason): bool => $reason === null);
    if (!$ready) return; ?>
    <p class="form-error" style="margin-top:.25rem" data-shipped-without-label><?= esc(I18n::t('admin.shipment.shipped_without_label')) ?></p>
    <?php renderShipmentLabelForm($order, $shipment, [], $ready, $action);
}

/** The PDF (or mock text) of one active carrier label of an order, as a download (admin.php?p=shipping_label&id=&label=). */
function pageShippingLabel(): void {
    try {
        $document = ShippingService::labelDocument(Security::int($_GET['id'] ?? 0), Security::int($_GET['label'] ?? 0));
    } catch (Throwable $e) {
        Logger::warning('admin.shipping_label_failed', ['exception_type' => get_class($e), 'fault' => $e instanceof PacketaApiException ? $e->fault : '']);
        $document = null;
    }
    if ($document === null) {
        http_response_code(404);
        exit(esc(I18n::t('admin.shipment.label_missing')));
    }
    header('Content-Type: ' . $document['type']);
    header('Content-Disposition: inline; filename="' . $document['filename'] . '"');
    header('Cache-Control: no-store');
    echo $document['body'];
}

/**
 * Create the carrier label of a planned parcel (ShippingService::generateLabel; idempotent per parcel and carrier).
 * Operator 2026-12-18: also of a parcel already marked shipped without one ("Ship" clicked before the label), on an order
 * no longer open for shipping; its stock and e-mails are done, only the label and tracking number are added.
 */
function handleOrderShipmentLabel(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    adminShipmentAction($orderId, static function(array $order) use ($orderId): string {
        $posted = Security::int($_POST['shipment_id'] ?? 0);
        $shipped = in_array($posted, array_map('intval', array_column(adminShippedUnlabelled($orderId), 'id')), true);
        if (!$shipped && !Fulfillment::orderShippable($order)) throw new DomainException('admin.shipment.not_shippable');
        $shipment = adminOrderShipment($orderId, $shipped ? 'shipped' : 'planned');
        $carrier = (string)($_POST['label_carrier'] ?? '');
        $carriers = adminOrderLabelCarriers($order, ShippingService::labelCarriers());
        if (!array_key_exists($carrier, $carriers)) throw new DomainException('admin.shipment.msg.invalid_form');
        if ($carriers[$carrier] !== null) throw new DomainException('admin.shipment.msg.label_unavailable');
        adminCreateShipmentLabel($orderId, $carrier, (int)$shipment['id']);
        return 'admin.shipment.msg.label_created';
    }, false, false);
}

/** Parcels of the order marked shipped that have no active carrier label (not of a cancelled order). */
function adminShippedUnlabelled(int $orderId): array {
    $order = Orders::byId($orderId);
    if (!$order || (string)$order['status'] === 'cancelled') return [];
    $labelled = array_keys(adminShipmentLabelState($orderId, false)[1]);
    return array_values(array_filter(Fulfillment::shipments($orderId),
        static fn(array $s): bool => $s['status'] === 'shipped' && !in_array((int)$s['id'], $labelled, true)));
}

function adminCreateShipmentLabel(int $orderId, string $carrier, int $shipmentId): void {
    try {
        $label = ShippingService::generateLabel($orderId, $carrier, $shipmentId);
    } catch (PacketaApiException $e) { // Packeta's own reasons (refused attributes) reach the admin, not only the log
        throw new DomainException(I18n::format('admin.packeta.refused', ['error' => $e->getMessage()]), 0, $e);
    }
    AuditLog::log('shipment', $shipmentId, null, ['label_carrier' => $carrier, 'awb' => $label['awb'], 'cod_amount' => (int)($label['cod_amount'] ?? 0)], 'Admin shipment label');
}

/**
 * The carrier of the one-click "Create parcel and label": the customer's own carrier when its label API is ready
 * (adminOrderLabelCarriers()), else null and the parcel is planned and labelled in two steps.
 * @param array<string,?string> $carriers ShippingService::labelCarriers()
 */
function adminQuickLabelCarrier(array $order, array $carriers): ?string {
    if (ShippingService::orderCarrier($order) === null) return null;
    $ready = array_keys(array_filter(adminOrderLabelCarriers($order, $carriers), static fn(?string $reason): bool => $reason === null));
    return count($ready) === 1 ? (string)$ready[0] : null;
}

/** The label of the parcel "Create parcel and label" just committed; when it fails the parcel stays planned and the message says so. */
function adminQuickLabel(int $orderId, string $carrier, int $shipmentId): string {
    $order = Orders::byId($orderId);
    if (!$order || adminQuickLabelCarrier($order, ShippingService::labelCarriers()) !== $carrier) throw new DomainException('admin.shipment.msg.label_failed');
    try {
        adminCreateShipmentLabel($orderId, $carrier, $shipmentId);
    } catch (DomainException $e) {
        throw $e;
    } catch (Throwable $e) {
        Logger::phpLog("Admin shipment label [{$orderId}]: " . $e->getMessage());
        throw new DomainException('admin.shipment.msg.label_failed', 0, $e);
    }
    return 'admin.shipment.msg.created_with_label';
}

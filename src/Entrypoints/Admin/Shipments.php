<?php
/** A12.8: shipments and tracking in the admin order detail (partial shipments through Fulfillment). */
require_once __DIR__ . '/ShipmentLabels.php';
require_once __DIR__ . '/RefusedParcel.php';

/** The consumer's withdrawal statements (storefront withdrawal form): received when, for which lines, why. */
function renderOrderWithdrawals(array $order, array $withdrawals): void {
    if (!$withdrawals) return;
    $lines = array_column(Orders::items((int)$order['id']), null, 'id');
    // R18: "do not ship" only while the goods are still here; once sent, the customer returns them.
    $orderSent = (string)($order['delivered_at'] ?? '') !== '' || in_array((string)($order['status'] ?? ''), ['shipped', 'delivered', 'returned'], true);
    // R19: on a partly shipped order each withdrawn line says whether it already left (wait for the return) or not (do not ship).
    // R20: units of the line that left; a line partly shipped (1 of 3) is neither "already sent" nor "not sent yet".
    $sentUnits = static fn(int $itemId): int => !isset($lines[$itemId]) ? ($orderSent ? PHP_INT_MAX : 0)
        : ($orderSent ? (int)$lines[$itemId]['quantity'] : Fulfillment::shippedUnits($lines[$itemId]));
    $lineState = static function (int $itemId) use ($lines, $sentUnits): string {
        $sent = $sentUnits($itemId);
        return $sent <= 0 ? 'not_sent' : (isset($lines[$itemId]) && $sent < (int)$lines[$itemId]['quantity'] ? 'partly_sent' : 'sent');
    };
    $lineText = static function (int $itemId) use ($lines, $sentUnits, $lineState): string {
        $state = $lineState($itemId);
        if ($state !== 'partly_sent') return I18n::t('admin.withdrawal.line_' . $state);
        return strtr(I18n::t('admin.withdrawal.line_partly_sent'), ['{sent}' => (string)$sentUnits($itemId), '{qty}' => (string)(int)$lines[$itemId]['quantity']]);
    };
    // R73 (R71 #18), R74 (low 15): settled withdrawals and those whose return came back say so (was: "wait for the return").
    $settlements = array_map(static fn(array $withdrawal): array => Withdrawal::settlement($withdrawal, $order), $withdrawals);
    $notices = ($allSettled = !in_array(false, array_column($settlements, 'settled'), true)) ? ['admin.withdrawal.notice_settled' => true] : [];
    $returned = array_map(static fn(array $s): bool => !$s['settled'] && in_array((string)$s['return_status'], ['received', 'refunded'], true), $settlements);
    if (in_array(true, $returned, true)) $notices['admin.withdrawal.notice_returned'] = true;
    foreach ($withdrawals as $i => $withdrawal) {
        if ($settlements[$i]['settled'] || $returned[$i]) continue;
        foreach (array_keys((array)(json_decode((string)$withdrawal['items'], true) ?: [])) as $itemId) {
            $state = $lineState((int)$itemId);
            if ($state !== 'not_sent') $notices['admin.withdrawal.notice_sent'] = true;
            if ($state !== 'sent') $notices['admin.withdrawal.notice'] = true;
        }
    }
    if (!$notices) $notices[$orderSent ? 'admin.withdrawal.notice_sent' : 'admin.withdrawal.notice'] = true;
    ?>
    <div class="card" id="withdrawals" data-withdrawals<?= $allSettled ? ' data-withdrawals-settled' : '' ?> style="border-left:4px solid <?= $allSettled ? '#2e7d32' : '#c62828' ?>">
        <h3><?= esc(I18n::t('admin.withdrawal.heading')) ?></h3>
        <?php foreach (['admin.withdrawal.notice', 'admin.withdrawal.notice_sent', 'admin.withdrawal.notice_returned', 'admin.withdrawal.notice_settled'] as $notice): if (isset($notices[$notice])): ?>
        <p><?= esc(I18n::t($notice)) ?></p>
        <?php endif; endforeach; ?>
        <table>
            <tr><th><?= esc(I18n::t('admin.withdrawal.received_at')) ?></th><th><?= esc(I18n::t('admin.sales.items')) ?></th><th><?= esc(I18n::t('admin.withdrawal.reason')) ?></th><th><?= esc(I18n::t('admin.withdrawal.confirmation')) ?></th></tr>
            <?php foreach ($withdrawals as $i => $withdrawal): $settled = $settlements[$i]['settled']; $returnStatus = (string)$settlements[$i]['return_status']; ?>
            <tr>
                <td><?= esc(I18n::dateTime((string)$withdrawal['received_at'])) ?></td>
                <td><ul class="muted" style="margin:0;padding-left:16px">
                    <?php foreach ((array)(json_decode((string)$withdrawal['items'], true) ?: []) as $itemId => $qty): ?>
                    <li><?= esc((string)($lines[(int)$itemId]['name'] ?? ('#' . (int)$itemId))) ?> (<?= (int)$qty ?>×)
                        — <?= esc($settled ? I18n::t('admin.withdrawal.line_settled') : ($returned[$i] ? I18n::t('admin.withdrawal.line_returned') : $lineText((int)$itemId))) ?></li>
                    <?php endforeach; ?>
                </ul><?php if ($returnStatus !== ''): ?><span class="muted" data-withdrawal-return><?= esc(I18n::format('admin.withdrawal.return_status', ['id' => (string)(int)$withdrawal['rma_id'], 'status' => adminCodeLabel('admin.rma.status.', $returnStatus)])) ?></span><?php endif; ?></td>
                <td><?= esc((string)($withdrawal['reason'] ?? '')) ?: '—' ?>
                    <?php /* R66: the refund's IBAN until a return takes it over, whole only for whoever may refund it.
                       R71 (review round 30, medium 3): and only once the customer confirmed it through the e-mailed link —
                       anyone knowing the order number and e-mail can type one on the public form; until then masked and
                       marked unconfirmed (was: shown whole as the account to refund to). */
                    if (BankTransferInstructions::validIban((string)($withdrawal['refund_iban'] ?? ''))):
                        $ibanConfirmed = ManualRefundPayout::statementIbanConfirmed($withdrawal); ?>
                    <br><span class="muted"><?= esc(I18n::t('account.refund_iban')) ?>:</span> <code data-withdrawal-iban><?= esc($ibanConfirmed && Security::adminCan('orders.refund') ? ManualRefundPayout::formatIban((string)$withdrawal['refund_iban']) : ManualRefundPayout::maskIban((string)$withdrawal['refund_iban'])) ?></code>
                    <?php if (!$ibanConfirmed): ?><br><span class="muted" data-withdrawal-iban-unconfirmed style="color:#c62828"><?= esc(I18n::t('admin.withdrawal.iban_unconfirmed')) ?></span><?php endif; ?>
                    <?php endif; ?></td>
                <td class="muted"><?= ($withdrawal['confirmation_status'] ?? '') !== '' ? esc(adminCodeLabel('admin.email.status.', (string)$withdrawal['confirmation_status'])) : '—' ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php
}

/** Shipping goods the consumer withdrew from needs an explicit acknowledgement on the form. */
function adminShipmentWithdrawalCheck(int $orderId): void {
    if (($_POST['withdrawal_ack'] ?? '') !== '1' && Withdrawal::forOrder($orderId)) throw new DomainException('admin.shipment.msg.withdrawal_ack');
}

function renderOrderShipments(array $order): void {
    $orderId = (int)$order['id'];
    $withdrawals = Withdrawal::forOrder($orderId);
    $withdrawalAck = $withdrawals ? '<label style="display:block;margin:.25rem 0;color:#c62828"><input type="checkbox" name="withdrawal_ack" value="1" data-withdrawal-ack> ' . esc(I18n::t('admin.shipment.withdrawal_ack')) . '</label>' : '';
    renderOrderWithdrawals($order, $withdrawals);
    $shipments = Fulfillment::shipments($orderId);
    $shipmentItems = Fulfillment::shipmentItems(array_column($shipments, 'id'));
    $names = array_column(Orders::items($orderId), 'name', 'id');
    $canShip = Security::adminCan('orders.ship');
    $open = $canShip && Fulfillment::orderShippable($order);
    $groups = $open ? array_values(array_filter(Fulfillment::shippable($orderId),
        static fn(array $g): bool => array_sum(array_column($g['lines'], 'remaining')) > 0)) : [];
    [$labelCarriers, $labels] = adminShipmentLabelState($orderId, $open);
    $quickLabel = $labelCarriers ? adminQuickLabelCarrier($order, $labelCarriers) : null;
    $warehouses = adminShipmentWarehouseNames();
    // R19: shipping now fills in the carrier the customer chose (the shipment was saved without one).
    $orderCarrier = (string)(ShippingService::orderCarrier($order) ?? '');
    $warehouseLabel = static fn(?int $id): string => $id === null ? I18n::t('admin.shipment.no_warehouse') : ($warehouses[$id] ?? ('#' . $id));
    $action = static fn(string $name): string => 'admin.php?p=order&amp;id=' . $orderId . '&amp;action=' . $name;
    $trackingFields = static function(array $shipment = []): void { ?>
        <input name="carrier" maxlength="100" value="<?= esc((string)($shipment['carrier'] ?? '')) ?>" placeholder="<?= esc(I18n::t('admin.shipment.carrier')) ?>" aria-label="<?= esc(I18n::t('admin.shipment.carrier')) ?>">
        <input name="tracking_number" maxlength="100" value="<?= esc((string)($shipment['tracking_number'] ?? '')) ?>" placeholder="<?= esc(I18n::t('admin.shipment.tracking_number')) ?>" aria-label="<?= esc(I18n::t('admin.shipment.tracking_number')) ?>">
        <input name="tracking_url" type="url" maxlength="500" value="<?= esc((string)($shipment['tracking_url'] ?? '')) ?>" aria-label="<?= esc(I18n::t('admin.shipment.tracking_url')) ?>">
    <?php };
    ?>
    <div class="card" id="shipments">
        <h3><?= esc(I18n::t('admin.shipment.heading')) ?></h3><?php renderStrandedLabels($orderId); ?>
        <?php if ($shipments): ?>
        <table>
            <tr><th>#</th><th><?= esc(I18n::t('admin.shipment.warehouse')) ?></th><th><?= esc(I18n::t('admin.sales.items')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.shipment.tracking')) ?></th><th><?= esc(I18n::t('admin.shipment.shipped_at')) ?></th><?php if ($canShip): ?><th><?= esc(I18n::t('admin.th.actions')) ?></th><?php endif; ?></tr>
            <?php foreach ($shipments as $shipment): $shipmentId = (int)$shipment['id']; ?>
            <tr data-shipment="<?= $shipmentId ?>">
                <td><?= $shipmentId ?></td>
                <td><?= esc($warehouseLabel($shipment['warehouse_id'] === null ? null : (int)$shipment['warehouse_id'])) ?></td>
                <td><ul class="muted" style="margin:0;padding-left:16px">
                    <?php foreach ($shipmentItems[$shipmentId] ?? [] as $item): ?>
                    <li><?= esc((string)$item['sku']) ?> — <?= esc((string)($names[(int)$item['order_item_id']] ?? '')) ?> (<?= (int)$item['quantity'] ?>×)</li>
                    <?php endforeach; ?>
                </ul></td>
                <td><span class="badge badge-<?= esc((string)$shipment['status']) ?>"><?= esc(I18n::t('admin.shipment.status.' . $shipment['status'])) ?></span></td>
                <td><?= esc(trim(MethodLabels::carrier((string)$shipment['carrier']) . ' ' . (string)$shipment['tracking_number'])) ?>
                    <?php if (!empty($shipment['tracking_url'])): ?><br><a href="<?= esc((string)$shipment['tracking_url']) ?>" target="_blank" rel="noopener noreferrer"><?= esc(I18n::t('admin.shipment.track')) ?></a><?php endif; ?>
                    <?php renderShipmentCod($order, $shipmentId); if (!in_array($shipment['status'], ['planned', 'cancelled'], true)) renderShipmentLabelLinks($order, $labels[$shipmentId] ?? []); /* R68: printable once shipped */ ?></td>
                <td class="muted"><?= esc($shipment['shipped_at'] ? I18n::dateTime((string)$shipment['shipped_at']) : '—') ?></td>
                <?php if ($canShip): ?>
                <td>
                    <?php if ($shipment['status'] === 'planned' && $open): ?>
                    <form method="post" action="<?= $action('shipment_ship') ?>">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="shipment_id" value="<?= $shipmentId ?>">
                        <?php $trackingFields(['carrier' => (string)($shipment['carrier'] ?? '') ?: $orderCarrier] + $shipment); ?>
                        <?= $withdrawalAck ?>
                        <button class="btn btn-primary btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.ship')) ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if ($shipment['status'] === 'planned' && $open) renderShipmentLabelForm($order, $shipment, $labels[$shipmentId] ?? [], $labelCarriers, $action('shipment_label')); ?>
                    <?php if ($shipment['status'] === 'planned'): ?>
                    <form method="post" action="<?= $action('shipment_cancel') ?>" style="margin-top:.25rem">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="shipment_id" value="<?= $shipmentId ?>">
                        <button class="btn btn-danger btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.cancel')) ?></button>
                    </form>
                    <?php elseif ($shipment['status'] === 'shipped'): ?>
                    <form method="post" action="<?= $action('shipment_tracking') ?>">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="shipment_id" value="<?= $shipmentId ?>">
                        <?php $trackingFields($shipment); ?>
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.save_tracking')) ?></button>
                    </form>
                    <?php if (empty($labels[$shipmentId])) renderShippedLabelForm($order, $shipment, $action('shipment_label')); ?>
                    <?php endif; ?>
                    <?php renderRefusedParcelBack($shipment, $action('shipment_refused_back')); ?>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php else: ?>
        <p class="muted"><?= esc(I18n::t('admin.shipment.none')) ?></p>
        <?php endif; ?>

        <?php foreach ($groups as $group): ?>
        <form method="post" action="<?= $action('shipment_create') ?>" style="margin-top:.75rem" data-shipment-create>
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <input type="hidden" name="shipment_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <input type="hidden" name="warehouse" value="<?= $group['warehouse_id'] === null ? 'none' : (int)$group['warehouse_id'] ?>">
            <h4><?= esc(I18n::format('admin.shipment.new_from', ['warehouse' => $warehouseLabel($group['warehouse_id'])])) ?></h4>
            <table>
                <tr><th><?= esc(I18n::t('admin.th.sku')) ?></th><th><?= esc(I18n::t('admin.th.name')) ?></th><th><?= esc(I18n::t('admin.shipment.remaining')) ?></th><th><?= esc(I18n::t('admin.shipment.quantity')) ?></th></tr>
                <?php foreach ($group['lines'] as $line): if ($line['remaining'] <= 0) continue; $field = 'qty[' . $line['order_item_id'] . ':' . $line['sku'] . ']'; ?>
                <tr>
                    <td><?= esc($line['sku']) ?></td>
                    <td><?= esc($line['name']) ?></td>
                    <td><?= (int)$line['remaining'] ?> / <?= (int)$line['allocated'] ?></td>
                    <td><input name="<?= esc($field) ?>" type="number" min="0" max="<?= (int)$line['remaining'] ?>" step="1" value="<?= (int)$line['remaining'] ?>" aria-label="<?= esc(I18n::t('admin.shipment.quantity') . ' ' . $line['sku']) ?>" style="width:5rem"></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <p style="margin-top:.5rem"><?php $trackingFields(['carrier' => $orderCarrier]); ?></p>
            <?= $withdrawalAck ?>
            <?php if ($quickLabel !== null): ?><button class="btn btn-primary btn-sm" type="submit" name="with_label" value="<?= esc($quickLabel) ?>" data-shipment-quick-label><?= esc(I18n::format('admin.shipment.create_with_label', ['carrier' => MethodLabels::carrier($quickLabel)])) ?></button><?php endif; ?>
            <button class="btn <?= $quickLabel === null ? 'btn-primary ' : '' ?>btn-sm" type="submit" name="ship_now" value="1"><?= esc(I18n::t('admin.shipment.create_and_ship')) ?></button>
            <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.shipment.create_planned')) ?></button>
        </form>
        <?php endforeach; ?>
        <?php if ($canShip && !$open && $order['status'] !== 'shipped'): ?>
        <p class="muted" data-shipment-blocked><?= esc(I18n::t(OfflinePaymentQueue::confirmableAmount($order) > 0 ? 'admin.shipment.awaiting_transfer' : 'admin.shipment.not_shippable')) ?></p>
        <?php endif; ?>
    </div>
    <?php
}

/** @return array<int,string> warehouse id => name of the active store's catalog */
function adminShipmentWarehouseNames(): array {
    $stmt = Db::get()->prepare('SELECT id, name FROM warehouses WHERE store_id = :store');
    $stmt->execute([':store' => StoreContext::current()->catalogId()]);
    return array_map('strval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'name', 'id'));
}

function handleOrderShipmentCreate(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    $withLabel = is_string($_POST['with_label'] ?? null) && ($_POST['ship_now'] ?? '') !== '1' ? (string)$_POST['with_label'] : '';
    /** @var int|null $createdId set by reference in the action closure */ $createdId = null;
    // "Create parcel and label": the label (a carrier-API call) follows the committed parcel (adminQuickLabel()).
    $labelAfter = $withLabel === '' ? null : static function(string $message) use ($orderId, $withLabel, &$createdId): string {
        return $createdId === null ? $message : adminQuickLabel($orderId, $withLabel, $createdId);
    };
    adminShipmentAction($orderId, static function(array $order) use ($orderId, &$createdId): string|array {
        $key = (string)($_POST['shipment_key'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) throw new DomainException('admin.shipment.msg.invalid_form');
        $coreKey = "admin:{$orderId}:{$key}";
        $stmt = Db::get()->prepare('SELECT id FROM shipments WHERE store_id = :store AND idempotency_key = :key');
        $stmt->execute([':store' => StoreContext::current()->id(), ':key' => $coreKey]);
        if ($stmt->fetchColumn() !== false) return 'admin.shipment.msg.already_done';

        $warehouseInput = (string)($_POST['warehouse'] ?? '');
        $group = null;
        foreach (Fulfillment::shippable($orderId) as $candidate) {
            if (($candidate['warehouse_id'] === null ? 'none' : (string)$candidate['warehouse_id']) === $warehouseInput) $group = $candidate;
        }
        $posted = $_POST['qty'] ?? null;
        if ($group === null || !is_array($posted)) throw new DomainException('admin.shipment.msg.invalid_form');
        $lines = [];
        foreach ($group['lines'] as $line) $lines[$line['order_item_id'] . ':' . $line['sku']] = $line;
        $items = [];
        foreach ($posted as $field => $value) {
            $line = $lines[(string)$field] ?? null;
            if ($line === null || !is_string($value) || !preg_match('/^\d{1,6}$/', trim($value))) throw new DomainException('admin.shipment.msg.invalid_form');
            $quantity = (int)trim($value);
            if ($quantity > $line['remaining']) throw new DomainException('admin.shipment.msg.exceeds');
            if ($quantity > 0) $items[] = ['order_item_id' => $line['order_item_id'], 'sku' => $line['sku'], 'quantity' => $quantity];
        }
        if (!$items) throw new DomainException('admin.shipment.msg.empty');

        $shipNow = ($_POST['ship_now'] ?? '') === '1';
        if ($shipNow) adminShipmentWithdrawalCheck($orderId);
        $tracking = adminShipmentTrackingInput();
        $shipmentId = Fulfillment::createShipment($orderId, $group['warehouse_id'], $items, $coreKey);
        $createdId = $shipmentId;
        if ($shipNow) Fulfillment::ship($shipmentId, ...$tracking);
        AuditLog::log('shipment', $shipmentId, null, [
            'order_id' => $orderId, 'warehouse_id' => $group['warehouse_id'], 'items' => $items,
            'status' => $shipNow ? 'shipped' : 'planned',
        ] + ($shipNow ? array_combine(['carrier', 'tracking_number', 'tracking_url'], $tracking) : []), 'Admin shipment');
        return $shipNow ? ['admin.shipment.msg.shipped', Fulfillment::shippedJobsWithin($orderId, $shipmentId)] : 'admin.shipment.msg.created';
    }, afterCommit: $labelAfter);
}

function handleOrderShipmentShip(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    adminShipmentAction($orderId, static function() use ($orderId): string|array {
        $shipment = adminOrderShipment($orderId, 'planned');
        adminShipmentWithdrawalCheck($orderId);
        $tracking = adminShipmentTrackingInput();
        if (!Fulfillment::ship((int)$shipment['id'], ...$tracking)) return 'admin.shipment.msg.already_done';
        AuditLog::log('shipment', (int)$shipment['id'], ['status' => 'planned'],
            ['status' => 'shipped'] + array_combine(['carrier', 'tracking_number', 'tracking_url'], $tracking), 'Admin shipment shipped');
        return ['admin.shipment.msg.shipped', Fulfillment::shippedJobsWithin($orderId, (int)$shipment['id'])];
    });
}

function handleOrderShipmentTracking(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    adminShipmentAction($orderId, static function() use ($orderId): string {
        $shipment = adminOrderShipment($orderId, 'shipped');
        $tracking = adminShipmentTrackingInput();
        $old = ['carrier' => $shipment['carrier'], 'tracking_number' => $shipment['tracking_number'], 'tracking_url' => $shipment['tracking_url'] ?? null];
        $new = array_combine(['carrier', 'tracking_number', 'tracking_url'], $tracking);
        if ($old === $new) return 'admin.shipment.msg.unchanged';
        Fulfillment::updateTracking((int)$shipment['id'], ...$tracking);
        AuditLog::log('shipment', (int)$shipment['id'], $old, $new, 'Admin shipment tracking');
        return 'admin.shipment.msg.tracking_saved';
    }, false);
}

function handleOrderShipmentCancel(): void {
    Security::adminRequire('orders.ship');
    $orderId = Security::int($_GET['id'] ?? 0);
    adminShipmentAction($orderId, static function() use ($orderId): string {
        $shipment = adminOrderShipment($orderId, 'planned');
        if (($left = Fulfillment::cancelWithLabels($orderId, (int)$shipment['id'])) === null) return 'admin.shipment.msg.already_done';
        AuditLog::log('shipment', (int)$shipment['id'], ['status' => 'planned'], ['status' => 'cancelled'], 'Admin shipment cancelled');
        return $left === [] ? 'admin.shipment.msg.cancelled' : 'admin.shipment.msg.cancelled_label_active';
    }, false, false);
}

/**
 * Run one shipment change in a transaction (false: carrier-API changes take their own short one); DomainException
 * messages are admin i18n keys. $change returns the message key, or [key, deferred jobs] pushed after the commit.
 * $afterCommit (a carrier-API step on the committed change) takes that key and returns the one shown; when it throws,
 * the committed change stays and its error is shown.
 */
function adminShipmentAction(int $orderId, Closure $change, bool $requireOpenOrder = true, bool $transaction = true, ?Closure $afterCommit = null): void {
    $db = Db::get();
    $run = static function () use ($orderId, $change, $requireOpenOrder, $transaction): array {
        // Lock before the first read: on MySQL that read fixes the transaction's snapshot.
        if ($transaction) Orders::lockWithin($orderId);
        $order = Orders::byId($orderId);
        if (!$order) throw new DomainException('admin.order.msg.not_found');
        if ($requireOpenOrder && !Fulfillment::orderShippable($order)) throw new DomainException('admin.shipment.not_shippable');
        return (array)$change($order) + [1 => []];
    };
    try {
        // R65 (review round 25, M2): a change MySQL picked as a deadlock victim runs again (was: "shipment failed").
        [$message, $jobs] = $transaction ? Db::retryDeadlocks($run, $db) : $run();
        OrderWorkflow::pushDeferredJobs($jobs);
        if ($afterCommit !== null) $message = $afterCommit($message);
        setFlash('ok', I18n::t($message));
    } catch (Throwable $e) {
        // Db::retryDeadlocks() rolled its transaction back; one the caller opened is the caller's to end.
        $key = match (true) {
            $e instanceof DomainException => $e->getMessage(),
            $e instanceof InvalidArgumentException => 'admin.shipment.msg.invalid_tracking',
            str_contains($e->getMessage(), 'exceeds reserved allocation') => 'admin.shipment.msg.exceeds',
            default => 'admin.shipment.msg.failed',
        };
        if ($key === 'admin.shipment.msg.failed') Logger::phpLog("Admin shipment [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t($key));
    }
    header("Location: admin.php?p=order&id={$orderId}#shipments");
    exit;
}

/** Shipment of the order in the active store with the expected status, from the posted shipment_id. */
function adminOrderShipment(int $orderId, string $status): array {
    $shipmentId = Security::int($_POST['shipment_id'] ?? 0);
    foreach (Fulfillment::shipments($orderId) as $shipment) {
        if ((int)$shipment['id'] !== $shipmentId) continue;
        if ($shipment['status'] !== $status) throw new DomainException('admin.shipment.msg.already_done');
        return $shipment;
    }
    throw new DomainException('admin.shipment.msg.not_found');
}

/** @return array{0:?string,1:?string,2:?string} */
function adminShipmentTrackingInput(): array {
    $values = [];
    foreach (['carrier', 'tracking_number', 'tracking_url'] as $field) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value)) throw new InvalidArgumentException('Invalid tracking field');
        $values[] = trim($value) === '' ? null : trim($value);
    }
    return $values;
}

<?php
/** Sales, orders, invoices, refunds and RMA administration. */
require_once __DIR__ . '/Shipments.php';
require_once __DIR__ . '/ManualOrders.php';
require_once __DIR__ . '/OrderDigital.php';
require_once __DIR__ . '/RefundPayout.php';

function pageSalesOverview(): void {
    Security::adminRequire('orders.view');
    $db = Db::get();
    $storeId = StoreContext::current()->id();
    // Shop-local midnight as UTC, the zone created_at is stored in.
    $today = SalesReport::sinceUtc(1);

    $stmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE created_at >= :today AND store_id = :store AND is_synthetic = 0");
    $stmt->execute([':today' => $today, ':store' => $storeId]);
    $ordersToday = (int)$stmt->fetchColumn();

    $stmt = $db->prepare("SELECT COUNT(*) FROM orders WHERE store_id = :store AND payment_status IN ('pending', 'authorized')");
    $stmt->execute([':store' => $storeId]);
    $pendingPayments = (int)$stmt->fetchColumn();
    $stmt = $db->prepare("SELECT COALESCE(SUM(de.download_count), 0) FROM digital_entitlements de JOIN orders o ON o.id = de.order_id WHERE o.store_id = :store");
    $stmt->execute([':store' => $storeId]);
    $downloadCount = (int)$stmt->fetchColumn();
    $stmt = $db->prepare("SELECT COUNT(*) FROM email_log el JOIN orders o ON o.id = el.order_id WHERE o.store_id = :store AND el.status = 'failed'");
    $stmt->execute([':store' => $storeId]);
    $failedEmails = (int)$stmt->fetchColumn();
    $stmt = $db->prepare("SELECT COUNT(*) FROM merchant_notifications mn JOIN orders o ON o.id = mn.order_id WHERE o.store_id = :store AND mn.status = 'failed'");
    $stmt->execute([':store' => $storeId]);
    $failedNotifications = (int)$stmt->fetchColumn();

    $filters = OrderExport::filters($_GET);
    [$search, $period, $statusFilter, $paymentStatusFilter] = [$filters['q'], $filters['period'], $filters['status'], $filters['payment_status']];
    [$whereSql, $params] = [$filters['where'], $filters['params']];

    $pageNumber = max(1, Security::int($_GET['page'] ?? 1));
    $perPage = 30;
    $offset = ($pageNumber - 1) * $perPage;
    $stmt = $db->prepare("SELECT COUNT(*) FROM orders o{$filters['index']} WHERE {$whereSql}");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare("SELECT o.*,
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
            (SELECT COUNT(*) FROM digital_entitlements de WHERE de.order_id = o.id) AS entitlement_count,
            (SELECT COALESCE(SUM(de.download_count), 0) FROM digital_entitlements de WHERE de.order_id = o.id) AS order_download_count,
            (SELECT CASE WHEN el.status = 'sent' AND el.adapter = 'log' THEN 'logged' ELSE el.status END FROM email_log el WHERE el.order_id = o.id ORDER BY el.id DESC LIMIT 1) AS email_status
        FROM orders o{$filters['index']}
        WHERE {$whereSql}
        ORDER BY o.created_at DESC
        LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $orders = $stmt->fetchAll();

    $periodLabels = [
        'today' => I18n::t('admin.sales.period.today'),
        '7' => I18n::t('admin.sales.period.7_days'),
        '30' => I18n::t('admin.sales.period.30_days'),
        'all' => I18n::t('admin.sales.period.all'),
    ];
    ?>
    <div style="display:flex;justify-content:space-between;align-items:start;gap:1rem;flex-wrap:wrap">
        <div>
            <h1 style="margin-bottom:.25rem"><?= esc(I18n::t('admin.title.sales')) ?></h1>
            <p class="muted"><?= esc(I18n::t('admin.sales.live_data')) ?> · <?= esc(I18n::t('admin.sales.updated')) ?> <?= esc(I18n::dateTime(gmdate('Y-m-d H:i:s'))) ?></p>
        </div>
        <a class="btn" href="admin.php?p=sales"><?= esc(I18n::t('admin.sales.refresh')) ?></a>
    </div>

    <div class="grid grid-4" style="margin-top:1rem">
        <div class="card stat"><div class="num"><?= $ordersToday ?></div><div class="label"><?= esc(I18n::t('admin.stat.orders_today')) ?></div></div>
        <div class="card stat"><div class="num"><?= adminRevenueToday() ?></div><div class="label"><?= esc(I18n::t('admin.stat.revenue_today')) ?></div></div>
        <div class="card stat"><div class="num"><?= $pendingPayments ?></div><div class="label"><?= esc(I18n::t('admin.sales.pending_payments')) ?></div></div>
        <div class="card stat"><div class="num"><?= $downloadCount ?></div><div class="label"><?= esc(I18n::t('admin.sales.total_downloads')) ?></div></div>
    </div>

    <?php if ($failedEmails || $failedNotifications): ?>
    <div class="flash flash-err">
        <?= esc(I18n::t('admin.sales.attention')) ?>: <?= $failedEmails ?> <?= esc(I18n::t('admin.sales.failed_emails')) ?>, <?= $failedNotifications ?> <?= esc(I18n::t('admin.sales.failed_notifications')) ?>.
    </div>
    <?php endif; ?>

    <div class="card">
        <form method="get" class="sales-toolbar">
            <input type="hidden" name="p" value="sales">
            <div class="form-row"><label for="sales-q"><?= esc(I18n::t('admin.sales.order_or_customer')) ?></label><input id="sales-q" name="q" value="<?= esc($search) ?>" placeholder="<?= esc(I18n::t('admin.sales.search_placeholder')) ?>"></div>
            <div class="form-row"><label for="sales-period"><?= esc(I18n::t('admin.sales.period')) ?></label><select id="sales-period" name="period">
                <?php foreach ($periodLabels as $value => $label): ?><option value="<?= esc($value) ?>" <?= $period === $value ? 'selected' : '' ?>><?= esc($label) ?></option><?php endforeach; ?>
            </select></div>
            <div class="form-row"><label for="sales-status"><?= esc(I18n::t('admin.sales.order_status')) ?></label><select id="sales-status" name="status">
                <option value=""><?= esc(I18n::t('admin.sales.all_statuses')) ?></option>
                <?php foreach (OrderWorkflow::statuses() as $value): ?><option value="<?= esc($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= esc(OrderStatusLabels::order($value)) ?></option><?php endforeach; ?>
            </select></div>
            <div class="form-row"><label for="sales-payment"><?= esc(I18n::t('admin.sales.payment_status')) ?></label><select id="sales-payment" name="payment_status">
                <option value=""><?= esc(I18n::t('admin.sales.all_statuses')) ?></option>
                <?php foreach (PaymentService::paymentStatuses() as $value): ?><option value="<?= esc($value) ?>" <?= $paymentStatusFilter === $value ? 'selected' : '' ?>><?= esc(OrderStatusLabels::payment($value)) ?></option><?php endforeach; ?>
            </select></div>
            <button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.sales.show')) ?></button>
        </form>
    </div>

    <div class="card">
        <h3 style="margin-bottom:.75rem"><?= esc(I18n::t('admin.title.orders')) ?> <span class="muted">(<?= $total ?>)</span></h3>
        <div class="table-scroll"><table>
            <tr><th><?= esc(I18n::t('admin.order.label')) ?></th><th><?= esc(I18n::t('admin.th.customer')) ?></th><th><?= esc(I18n::t('admin.sales.items')) ?></th><th><?= esc(I18n::t('admin.th.amount')) ?></th><th><?= esc(I18n::t('admin.sales.order_status')) ?></th><th><?= esc(I18n::t('admin.sales.payment_status')) ?></th><th><?= esc(I18n::t('admin.sales.digital')) ?></th><th><?= esc(I18n::t('admin.th.email')) ?></th><th></th></tr>
            <?php foreach ($orders as $order): ?>
            <tr>
                <td><strong><?= esc($order['order_number']) ?></strong><br><span class="muted"><?= esc(I18n::dateTime((string)$order['created_at'])) ?></span></td>
                <td><?= esc($order['customer_name']) ?><br><span class="muted"><?= esc($order['customer_email']) ?></span></td>
                <td><?= (int)$order['item_count'] ?> <?= esc(I18n::t('admin.sales.items_short')) ?></td>
                <td><strong><?= I18n::price((int)$order['total'], $order['currency']) ?></strong></td>
                <td><span class="badge badge-<?= esc($order['status']) ?>"><?= esc(OrderStatusLabels::order((string)$order['status'])) ?></span></td>
                <td><span class="badge badge-<?= esc($order['payment_status'] ?? 'pending') ?>"><?= esc(OrderStatusLabels::paymentOf($order)) ?></span><br><span class="muted" title="<?= esc((string)($order['payment_method'] ?? '')) ?>"><?= esc(PaymentService::adminLabel($order)) ?></span></td>
                <td><?php if ((int)$order['entitlement_count'] > 0): ?><?= (int)$order['order_download_count'] ?> <?= esc(I18n::t('admin.sales.downloads')) ?><br><span class="muted"><?= (int)$order['entitlement_count'] ?> <?= esc(I18n::t('admin.sales.entitlements')) ?></span><?php else: ?>—<?php endif; ?></td>
                <td><?php if ($order['email_status']): ?><span class="<?= $order['email_status'] === 'failed' ? 'status-error' : ($order['email_status'] === 'sent' ? 'status-ok' : 'status-warn') ?>"><?= esc(adminCodeLabel('admin.email.status.', (string)$order['email_status'])) ?></span><?php else: ?>—<?php endif; ?></td>
                <td><a class="btn btn-sm" href="admin.php?p=order&id=<?= (int)$order['id'] ?>"><?= esc(I18n::t('admin.sales.detail')) ?></a></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$orders): ?><tr><td colspan="9" class="muted" style="text-align:center;padding:2rem"><?= esc(I18n::t('admin.sales.no_orders')) ?></td></tr><?php endif; ?>
        </table></div>
        <?php
        $baseQuery = http_build_query(['p' => 'sales', 'q' => $search, 'period' => $period, 'status' => $statusFilter, 'payment_status' => $paymentStatusFilter]);
        pagination($pageNumber, $pages, 'admin.php?' . $baseQuery);
        ?>
    </div>
    <?php
}
function pageOrders(): void {
    Security::adminRequire('orders.view');
    $db = Db::get();
    $page = max(1, Security::int($_GET['page'] ?? 1));
    $perPage = 25;
    $offset = ($page - 1) * $perPage;
    $statusFilter = $_GET['status'] ?? '';
    $paymentStatusFilter = $_GET['payment_status'] ?? '';

    $where = 'store_id = :store';
    $params = [':store' => StoreContext::current()->id()];
    if ($statusFilter) {
        $where .= " AND status = :status";
        $params[':status'] = $statusFilter;
    }
    if ($paymentStatusFilter) {
        $where .= " AND payment_status = :payment_status";
        $params[':payment_status'] = $paymentStatusFilter;
    }

    $stmt = $db->prepare('SELECT COUNT(*) FROM orders' . ($index = OrderExport::listIndex(is_string($statusFilter) ? $statusFilter : '', is_string($paymentStatusFilter) ? $paymentStatusFilter : '')) . " WHERE {$where}");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));

    $stmt = $db->prepare("SELECT * FROM orders{$index} WHERE {$where} ORDER BY created_at DESC LIMIT :limit OFFSET :offset");
    foreach ($params as $key => $value) $stmt->bindValue($key, $value, PDO::PARAM_STR);
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $orders = $stmt->fetchAll();
    $parcelStates = ShippingService::ordersCarrierStates(array_column($orders, 'id')); // R70: a parcel gone wrong
    ?>
    <h1><?= esc(I18n::t('admin.title.orders')) ?> <span class="muted">(<?= $total ?>)</span></h1>
    <?php if (Security::adminCan('orders.edit')): ?><p><a class="btn btn-primary btn-sm" href="admin.php?p=order_new" data-order-new><?= esc(I18n::t('admin.title.order_new')) ?></a></p><?php endif; ?>
    <div class="card">
        <form method="get" style="display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:1rem">
            <input type="hidden" name="p" value="orders">
            <select name="status" aria-label="<?= esc(I18n::t('admin.sales.order_status')) ?>">
                <option value="">— <?= esc(I18n::t('admin.th.status')) ?> —</option>
                <?php foreach (OrderWorkflow::statuses() as $s): ?>
                <option value="<?= esc($s) ?>" <?= $statusFilter===$s?'selected':'' ?>><?= esc(OrderStatusLabels::order($s)) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="payment_status" aria-label="<?= esc(I18n::t('admin.sales.payment_status')) ?>">
                <option value="">— <?= esc(I18n::t('admin.order.payment')) ?> —</option>
                <?php foreach (PaymentService::paymentStatuses() as $s): ?>
                <option value="<?= esc($s) ?>" <?= $paymentStatusFilter===$s?'selected':'' ?>><?= esc(OrderStatusLabels::payment($s)) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn" type="submit"><?= esc(I18n::t('admin.btn.apply')) ?></button>
        </form>
        <?php $filterFields = '<input type="hidden" name="csrf_token" value="' . esc(Security::csrfToken()) . '"><input type="hidden" name="status" value="' . esc(Security::str($statusFilter)) . '"><input type="hidden" name="payment_status" value="' . esc(Security::str($paymentStatusFilter)) . '">'; ?>
        <?php if (Security::adminCan('orders.export')): ?><form method="post" action="admin.php?p=orders&amp;action=export" style="margin-bottom:1rem"><?= $filterFields ?><button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.orders.export_csv')) ?></button></form><?php endif; ?>
        <form method="post" action="admin.php?p=orders&amp;action=bulk_status" id="orders-bulk">
        <?= $filterFields ?>
        <div class="sales-toolbar" style="margin-bottom:1rem">
            <div class="form-row"><label for="bulk-status"><?= esc(I18n::t('admin.orders.bulk_status')) ?></label><select id="bulk-status" name="new_status" required><option value="">— <?= esc(I18n::t('admin.orders.bulk.choose_status')) ?> —</option><?php foreach (OrderWorkflow::statuses() as $s): if (!Security::adminCan(Security::orderStatusPermission($s)) || ($s === 'refunded' && !Security::adminCan('orders.refund'))) continue; ?><option value="<?= esc($s) ?>"><?= esc(OrderStatusLabels::order($s)) ?></option><?php endforeach; ?></select></div>
            <div class="form-row"><label for="bulk-note"><?= esc(I18n::t('admin.order.note')) ?></label><input id="bulk-note" name="note"></div>
            <button class="btn btn-primary btn-sm" type="submit" data-confirm="<?= esc(I18n::t('admin.orders.bulk.confirm')) ?>"><?= esc(I18n::t('admin.orders.bulk_apply')) ?></button>
            <button class="btn btn-sm" type="submit" formaction="admin.php?p=delivery_note" formtarget="_blank" formnovalidate name="format" value="html"><?= esc(I18n::t('admin.delivery_note.html')) ?></button>
            <button class="btn btn-sm" type="submit" formaction="admin.php?p=delivery_note" formtarget="_blank" formnovalidate name="format" value="pdf"><?= esc(I18n::t('admin.delivery_note.pdf')) ?></button>
        </div>
        <table>
            <tr><th><span class="sr-only"><?= esc(I18n::t('admin.orders.select')) ?></span></th><th><?= esc(I18n::t('admin.th.number')) ?></th><th><?= esc(I18n::t('admin.th.customer')) ?></th><th><?= esc(I18n::t('admin.th.email')) ?></th><th><?= esc(I18n::t('admin.th.amount')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.order.payment')) ?></th><th><?= esc(I18n::t('admin.delivery_note.shipping_method')) ?></th><th><?= esc(I18n::t('admin.th.date')) ?></th><th></th></tr>
            <?php foreach ($orders as $o): ?>
            <tr>
                <td><input type="checkbox" name="order_ids[]" value="<?= (int)$o['id'] ?>" aria-label="<?= esc(I18n::t('admin.orders.select') . ' ' . $o['order_number']) ?>"></td>
                <td><a href="admin.php?p=order&id=<?= $o['id'] ?>"><?= esc($o['order_number']) ?></a></td>
                <td><?= esc($o['customer_name']) ?><?php if (Withdrawal::businessPurchase($o)): ?><br><span class="badge" title="<?= esc(I18n::t('admin.order.business_hint')) ?>" data-order-list-business><?= esc(I18n::t('admin.order.business')) ?></span><?php endif; ?></td>
                <td class="muted"><?= esc($o['customer_email']) ?></td>
                <td><?= I18n::price((int)$o['total'], $o['currency']) ?></td>
                <td><span class="badge badge-<?= esc($o['status']) ?>"><?= esc(OrderStatusLabels::order((string)$o['status'])) ?></span><?php if (isset($parcelStates[(int)$o['id']])): ?><br><strong class="form-error" data-order-list-parcel="<?= esc($parcelStates[(int)$o['id']]) ?>"><?= esc(I18n::t('admin.shipment.label_state.' . $parcelStates[(int)$o['id']])) ?></strong><?php endif; ?></td>
                <td><span class="badge badge-<?= esc($o['payment_status'] ?? 'pending') ?>"><?= esc(OrderStatusLabels::paymentOf($o)) ?></span><br><span class="muted" title="<?= esc((string)($o['payment_method'] ?? '')) ?>"><?= esc(PaymentService::adminLabel($o)) ?></span></td>
                <td class="muted" title="<?= esc((string)($o['shipping_method'] ?? '')) ?>" data-order-list-shipping><?= esc(ConsumerNotice::shippingMethod(['locale' => ''] + $o)) ?></td>
                <td class="muted"><?= esc(I18n::dateTime((string)$o['created_at'])) ?></td>
                <td><a href="admin.php?p=order&id=<?= $o['id'] ?>" class="btn btn-sm"><?= esc(I18n::t('admin.sales.detail')) ?></a></td>
            </tr>
            <?php endforeach; ?>
        </table>
        </form>
        <?php pagination($page, $pages, "admin.php?p=orders&status=" . urlencode($statusFilter) . "&payment_status=" . urlencode($paymentStatusFilter)); ?>
    </div>
    <?php
}
function pageOrder(): void {
    $id = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($id);
    if (!$order) { echo '<p>' . esc(I18n::t('admin.order.not_found')) . '</p>'; return; }

    $items = Orders::items($id);
    $canRefund = Security::adminCan('orders.refund');
    // R14 UX8: only moves the handler accepts (role, payment state); shipping a withdrawn order asks for the acknowledgement.
    $allowed = array_values(array_filter(OrderWorkflow::allowedFor($order), static fn(string $to): bool => OrderWorkflow::adminRejection($order, $to, $canRefund, true) === null && Security::adminCan(Security::orderStatusPermission($to))));
    $paymentTransitions = Security::adminCan('orders.payments') ? adminManualPaymentTransitions($order) : [];
    $paymentTxs = PaymentService::transactionsForOrder($id);
    $refundableBalance = PaymentService::claimableRefund($id);
    $paymentSnapshot = json_decode((string)($order['payment_method_snapshot'] ?? '{}'), true) ?: [];
    $latestPaymentTx = $paymentTxs ? $paymentTxs[count($paymentTxs) - 1] : null;
    $logs = AuditLog::forEntity('order_status', $id, 20);
    $addr = json_decode($order['shipping_addr'] ?? '{}', true);
    $orderConsents = ConsentService::forOrder($id);
    ?>
    <h1><?= esc(I18n::t('admin.order.label')) ?> <?= esc($order['order_number']) ?></h1>
    <?php if (Security::adminCan('orders.print')): ?><p><a class="btn btn-sm" href="admin.php?p=delivery_note&amp;id=<?= $id ?>" target="_blank"><?= esc(I18n::t('admin.delivery_note.html')) ?></a> <a class="btn btn-sm" href="admin.php?p=delivery_note&amp;id=<?= $id ?>&amp;format=pdf" target="_blank"><?= esc(I18n::t('admin.delivery_note.pdf')) ?></a></p><?php endif; ?>

    <div class="grid grid-2">
        <div class="card">
            <h3><?= esc(I18n::t('admin.th.customer')) ?></h3>
            <p><strong><?= esc($order['customer_name']) ?></strong><?php if (Withdrawal::businessPurchase($order)): // R70 (review round 29, medium 6) ?> <span class="badge" data-order-business><?= esc(I18n::t('admin.order.business')) ?></span><br><span class="muted"><?= esc(I18n::t('admin.order.business_hint')) ?></span><?php endif; ?></p>
            <p><?= esc($order['customer_email']) ?></p>
            <p><?= esc($order['customer_phone']) ?></p>
            <?php if ($addr): ?>
            <?php // R33: formatted like the billing address below, the e-mails and the documents (OrderAddress::lines). ?>
            <div class="muted" data-order-delivery><?php foreach (OrderAddress::lines($addr) as $deliveryLine): ?><p><?= esc($deliveryLine) ?></p><?php endforeach; ?></div>
            <?php endif; ?>
            <?php if (OrderAddress::billingDiffers($order)): // R31: invoiced to another address ?><h4 style="margin-top:.75rem"><?= esc(I18n::t('checkout_billing_heading')) ?></h4>
            <div data-order-billing><?php foreach (OrderAddress::lines(OrderAddress::billing($order)) as $billingLine): ?><p><?= esc($billingLine) ?></p><?php endforeach; ?></div><?php endif; ?>
            <?php if (trim((string)($order['notes'] ?? '')) !== ''): ?>
            <h4 style="margin-top:.75rem"><?= esc(I18n::t('admin.order.note')) ?></h4>
            <p data-order-note style="white-space:pre-wrap"><?= esc((string)$order['notes']) ?></p>
            <?php endif; ?>
        </div>
        <div class="card">
            <h3><?= esc(I18n::t('admin.order.status_prefix')) ?>: <span class="badge badge-<?= esc($order['status']) ?>"><?= esc(OrderStatusLabels::order((string)$order['status'])) ?></span></h3>
            <?php if (!empty($allowed)): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=status" style="margin-top:.5rem">
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <?php // R15: no preselected target, or one click on the button cancelled the order (the first allowed move). ?>
                <select name="new_status" required aria-label="<?= esc(I18n::t('admin.order.change_status')) ?>">
                    <option value="" selected>— <?= esc(I18n::t('admin.orders.bulk.choose_status')) ?> —</option>
                    <?php foreach ($allowed as $s): ?>
                    <option value="<?= esc($s) ?>"><?= esc(OrderStatusLabels::order($s)) ?></option>
                    <?php endforeach; ?>
                </select>
                <input name="note" aria-label="<?= esc(I18n::t('admin.common.note')) ?>" placeholder="<?= esc(I18n::t('admin.order.note_placeholder')) ?>">
                <?php if (in_array('shipped', $allowed, true) && Withdrawal::forOrder($id)): ?>
                <label style="display:block;margin:.25rem 0;color:#c62828"><input type="checkbox" name="withdrawal_ack" value="1" data-withdrawal-ack> <?= esc(I18n::t('admin.shipment.withdrawal_ack')) ?></label>
                <?php endif; ?>
                <button class="btn btn-primary btn-sm" type="submit"><?= esc(I18n::t('admin.order.change_status')) ?></button>
            </form>
            <?php else: ?>
            <p class="muted"><?= esc(I18n::t('admin.order.final_status')) ?></p>
            <?php endif; ?>
            <?php /* R57 (review round 22, UX S6): how it ships, in the admin's language */ if (($shippingLabel = ConsumerNotice::shippingMethod(['locale' => ''] + $order)) !== ''): ?><p class="muted" style="margin-top:.5rem" title="<?= esc((string)$order['shipping_method']) ?>" data-order-shipping><?= esc(I18n::t('admin.delivery_note.shipping_method')) ?>: <?= esc($shippingLabel) ?></p><?php endif; ?>
            <p class="muted" style="margin-top:.5rem" title="<?= esc((string)($paymentSnapshot['code'] ?? $order['payment_method']) . (!empty($paymentSnapshot['provider']) ? ' · ' . (string)$paymentSnapshot['provider'] : '')) ?>"><?= esc(I18n::t('admin.order.payment_method')) ?>: <?= esc(PaymentService::adminLabel($order)) ?></p>
            <?php if (OrderWorkflow::isUnpaidInvoicePurchase($order) && (string)$order['status'] === 'pending'): ?>
            <p class="muted" data-invoice-purchase-hint><?= esc(I18n::format('admin.order.invoice_purchase_hint', ['days' => InvoiceService::paymentTermsDays($order, [])])) ?></p>
            <?php endif; ?>
            <?php if ((string)($paymentSnapshot['service_type'] ?? $order['payment_method']) === 'bank_transfer'): ?>
            <p class="muted"><?= esc(I18n::t('admin.order.variable_symbol')) ?>: <strong data-variable-symbol><?= esc(BankTransferInstructions::variableSymbol($order)) ?></strong></p>
            <?php endif; ?>
            <p class="muted"><?= esc(I18n::t('admin.order.payment_reference')) ?>: <?= $order['payment_id'] ? esc($order['payment_id']) : '—' ?></p>
            <p class="muted"><?= esc(I18n::t('admin.sales.payment_status')) ?>: <span class="badge badge-<?= esc($order['payment_status'] ?? 'pending') ?>"><?= esc(OrderStatusLabels::paymentOf($order)) ?></span><?= $latestPaymentTx ? ' · ' . esc(I18n::t('admin.order.last_event')) . ': ' . esc(OrderStatusLabels::transaction((string)$latestPaymentTx['status'])) . ' @ ' . esc(I18n::dateTime((string)$latestPaymentTx['created_at'])) : '' ?><?php /* R75 (review round 33, low 9) */ if (($atDoor = PaymentService::codCollected($order)) > 0): ?><br><span data-cod-collected><?= esc(I18n::format('admin.order.cod_collected', ['amount' => I18n::price($atDoor, $order['currency'])])) ?></span><?php endif; ?></p>
            <?php if (Security::adminCan('orders.edit') && PaymentLink::payable($order)): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=payment_link" style="margin-top:.5rem" data-payment-link>
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.send_payment_link')) ?></button>
            </form>
            <?php endif; ?>
            <?php if (($transferDue = Security::adminCanConfirmPayment() ? OfflinePaymentQueue::confirmableAmount($order) : 0) > 0): ?>
            <form method="post" action="admin.php?p=awaiting_payment&amp;action=confirm" style="margin-top:.5rem" data-payment-received data-confirm="<?= esc(I18n::format('admin.recovery.confirm_paid', ['number' => $order['order_number']])) ?>">
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="return" value="order">
                <input name="note" maxlength="200" aria-label="<?= esc(I18n::t('admin.common.note')) ?>" placeholder="<?= esc(I18n::t('admin.recovery.note_placeholder')) ?>">
                <button class="btn btn-primary btn-sm" type="submit"><?= esc(I18n::format('admin.order.payment_received', ['amount' => I18n::price($transferDue, $order['currency'])])) ?></button>
            </form>
            <?php endif; ?>
            <?php if (!empty($paymentTransitions)): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=payment_transition" style="margin-top:.5rem">
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <select name="new_payment_status" required aria-label="<?= esc(I18n::t('admin.order.change_payment')) ?>">
                    <option value="" selected>— <?= esc(I18n::t('admin.orders.bulk.choose_status')) ?> —</option>
                    <?php foreach ($paymentTransitions as $s): ?>
                    <option value="<?= esc($s) ?>"><?= esc(OrderStatusLabels::payment($s)) ?></option>
                    <?php endforeach; ?>
                </select>
                <input name="amount" aria-label="<?= esc(I18n::format('admin.order.amount', ['currency' => strtoupper((string)$order['currency'])])) ?>" inputmode="decimal" placeholder="<?= esc(I18n::format('admin.order.amount', ['currency' => strtoupper((string)$order['currency'])])) ?>" data-amount-input>
                <input name="note" aria-label="<?= esc(I18n::t('admin.common.note')) ?>" placeholder="<?= esc(I18n::t('admin.order.note_placeholder')) ?>">
                <button class="btn btn-primary btn-sm" type="submit"><?= esc(I18n::t('admin.order.change_payment')) ?></button>
            </form>
            <?php endif; ?>
            <?php $byHandRefund = $canRefund && $refundableBalance > 0 && PaymentService::refundsByHand($order); ?>
            <?php if ($canRefund && $refundableBalance > 0 && !$byHandRefund && PaymentService::canPaymentTransition((string)($order['payment_status'] ?? 'pending'), 'refund_pending')): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_request" style="margin-top:.5rem">
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <input name="amount" aria-label="<?= esc(I18n::format('admin.order.amount', ['currency' => strtoupper((string)$order['currency'])])) ?>" inputmode="decimal" value="<?= esc(Money::decimal($refundableBalance, (string)$order['currency'])) ?>" data-amount-input>
                <input name="note" aria-label="<?= esc(I18n::t('admin.order.refund_reason')) ?>" placeholder="<?= esc(I18n::t('admin.order.refund_reason')) ?>" required>
                <button class="btn btn-danger btn-sm" type="submit"><?= esc(I18n::t('admin.order.request_refund')) ?></button>
            </form>
            <?php elseif (!$byHandRefund): ?>
            <p class="muted" style="margin-top:.5rem"><?= esc(I18n::t('admin.order.refund_unavailable')) ?></p>
            <?php endif; ?>
            <?php if ($canRefund && ($unexecutedRefund = PaymentService::unexecutedRefundRequest($order)) !== null): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_retry" style="margin-top:.5rem" data-refund-retry>
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <span class="muted"><?= esc(I18n::format('admin.order.retry_refund_hint', ['amount' => I18n::price($unexecutedRefund['amount'], $order['currency'])])) ?></span>
                <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.retry_refund')) ?></button>
            </form>
            <?php endif; ?>
            <?php if ($canRefund && ($unconfirmedRefund = PaymentService::unconfirmedProviderRefund($order)) !== null): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_confirm" style="margin-top:.5rem" data-refund-confirm>
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <input type="hidden" name="request_key" value="<?= esc($unconfirmedRefund['request_key']) ?>">
                <input type="hidden" name="refund_amount" value="<?= (int)$unconfirmedRefund['amount'] ?>">
                <span class="muted"><?= esc(I18n::format(empty($unconfirmedRefund['unknown']) ? 'admin.order.confirm_refund_hint' : 'admin.order.unknown_refund_hint', ['amount' => I18n::price($unconfirmedRefund['amount'], $order['currency'])])) ?></span>
                <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" required>
                <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.confirm_refund')) ?></button>
                <?php if (!empty($unconfirmedRefund['unknown'])): ?><button class="btn btn-sm" type="submit" name="outcome" value="not_executed" data-refund-not-executed><?= esc(I18n::t('admin.order.refund_not_executed')) ?></button><?php endif; ?>
            </form>
            <?php endif; ?>
            <?php if ($canRefund && ($stalledRefund = PaymentService::stalledItemRefund($order)) !== null): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_release" style="margin-top:.5rem" data-refund-release>
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <input type="hidden" name="refund_id" value="<?= (int)$stalledRefund['refund_id'] ?>">
                <span class="muted"><?= esc(I18n::format('admin.order.release_refund_hint', ['amount' => I18n::price($stalledRefund['amount'], $order['currency'])])) ?></span>
                <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" required>
                <label class="muted"><input type="checkbox" name="without_provider_check" value="1" data-release-without-check> <?= esc(I18n::t('admin.order.release_refund_without_check')) ?></label>
                <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.release_refund')) ?></button>
            </form>
            <?php endif; ?>
            <?php if ($byHandRefund): ?>
            <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=refund_manual" style="margin-top:.5rem" data-manual-refund>
                <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                <?php if (($requestedByHand = PaymentService::requestedRefundInFlight($order)) > 0): ?><span class="muted" data-manual-refund-pending><?= esc(I18n::format('admin.order.manual_refund_pending_hint', ['amount' => I18n::price($requestedByHand, $order['currency'])])) ?></span><?php endif; ?>
                <input name="amount" aria-label="<?= esc(I18n::format('admin.order.amount', ['currency' => strtoupper((string)$order['currency'])])) ?>" inputmode="decimal" value="<?= /* R75 (review round 33, low 9): the overpayment, not the goods kept */ esc(Money::decimal(($excess = PaymentService::excessOutstanding($order)) > 0 ? min($excess, $refundableBalance) : $refundableBalance, (string)$order['currency'])) ?>" data-amount-input>
                <input name="note" aria-label="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" placeholder="<?= esc(I18n::t('admin.order.manual_refund_note')) ?>" required>
                <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.manual_refund')) ?></button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php renderOrderRefundPayouts($order); // R65: returns' refunds awaiting their payout by hand (RefundPayout.php) ?>

    <div class="card">
        <h3><?= esc(I18n::t('admin.sales.items')) ?></h3>
        <table>
            <tr><th><?= esc(I18n::t('admin.th.sku')) ?></th><th><?= esc(I18n::t('admin.th.name')) ?></th><th><?= esc(I18n::t('admin.th.qty')) ?></th><th><?= esc(I18n::t('admin.th.price_per_unit')) ?></th><th><?= esc(I18n::t('admin.th.total')) ?></th></tr>
            <?php foreach ($items as $item): ?>
            <tr>
                <td><?= esc($item['sku']) ?></td>
                <td><?= esc($item['name']) ?></td>
                <td><?= (int)$item['quantity'] ?></td>
                <td><?= I18n::price((int)$item['unit_price'], $order['currency']) ?></td>
                <td><?= I18n::price((int)$item['total'], $order['currency']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div style="text-align:right;margin-top:.5rem">
            <?php foreach (Orders::totalLines($order) as $totalLine): ?>
            <p data-order-total="<?= esc($totalLine['key']) ?>"><?= esc(I18n::t(Orders::TOTAL_LINE_LABELS[$totalLine['key']])) ?>: <?= I18n::price($totalLine['cents'], $order['currency']) ?></p>
            <?php endforeach; ?>
            <?php $pickupPoint = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true)['pickup_point'] ?? null; if (is_array($pickupPoint)): ?>
            <p><?= esc(I18n::t('pickup_point')) ?>: <?= esc((string)($pickupPoint['name'] ?? '')) ?> (ID <?= esc((string)($pickupPoint['id'] ?? '')) ?>) — <?= esc((string)($pickupPoint['address'] ?? '')) ?></p>
            <?php endif; ?>
            <p style="font-size:1.2rem"><strong><?= esc(I18n::t('admin.order.grand_total')) ?>: <?= I18n::price((int)$order['total'], $order['currency']) ?></strong></p>
        </div>
    </div>

    <?php if (Security::adminCan('orders.edit')) renderOrderItemsEditor($order, $items); ?>

    <?php renderOrderShipments($order); ?>

    <?php renderOrderDigitalDelivery($order); // R65: downloads + "Deliver e-book" (OrderDigital.php) ?>

    <?php if ($orderConsents): ?>
    <div class="card">
        <h3><?= esc(I18n::t('admin.order.consents')) ?></h3>
        <table>
            <tr><th><?= esc(I18n::t('admin.order.consent_key')) ?></th><th><?= esc(I18n::t('admin.order.version')) ?></th><th><?= esc(I18n::t('admin.order.wording')) ?></th><th><?= esc(I18n::t('admin.order.time')) ?></th></tr>
            <?php foreach ($orderConsents as $consent): ?>
            <tr>
                <td><?= esc($consent['consent_key']) ?></td>
                <td><?= esc($consent['version']) ?></td>
                <td><?= esc($consent['consent_text']) ?></td>
                <td><?= esc(I18n::dateTime((string)$consent['created_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php endif; ?>

    <div class="card">
        <h3><?= esc(I18n::t('admin.order.payment_timeline')) ?></h3>
        <?php if ($paymentTxs): ?>
        <table>
            <tr><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.common.provider')) ?></th><th><?= esc(I18n::t('admin.order.tx_reference')) ?></th><th><?= esc(I18n::t('admin.th.amount')) ?></th><th><?= esc(I18n::t('admin.common.event')) ?></th><th><?= esc(I18n::t('admin.order.details')) ?></th><th><?= esc(I18n::t('admin.common.when')) ?></th></tr>
            <?php foreach ($paymentTxs as $tx): ?>
            <?php
                $raw = json_decode((string)($tx['raw_response'] ?? '{}'), true) ?: [];
                $details = [];
                foreach (['reason', 'actor', 'refund_id', 'session_id', 'payment_id'] as $key) {
                    if (!empty($raw[$key]) && is_scalar($raw[$key])) $details[] = I18n::t('admin.order.tx_detail.' . $key) . ': ' . (string)$raw[$key]; // R49: was "refund_id: …"
                }
            ?>
            <tr>
                <td><span class="badge badge-<?= esc($tx['status']) ?>"><?= esc(OrderStatusLabels::transaction((string)$tx['status'])) ?></span></td>
                <td><?= esc(AdminEventLabels::provider((string)$tx['provider'])) ?></td>
                <td class="muted"><?= esc($tx['provider_ref']) ?></td>
                <td><?php /* R62 (finding 5): a refund paid by hand books no money row; its amount is in the event. */ ?><?= I18n::price((int)$tx['amount'] === 0 && (int)($raw['refunded_by_hand'] ?? 0) > 0 ? (int)$raw['refunded_by_hand'] : (int)$tx['amount'], $tx['currency']) ?></td>
                <td class="muted"><?= esc(AuditLogLabels::note('payment_status', $id, (string)($raw['event_type'] ?? ''))) ?></td>
                <td class="muted"><?= esc(implode(' · ', $details)) ?></td>
                <td class="muted"><?= esc(I18n::dateTime((string)$tx['created_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php else: ?>
        <p class="muted"><?= esc(I18n::t('admin.order.no_payment_events')) ?></p>
        <?php endif; ?>
    </div>

    <?php if ($logs): ?>
    <div class="card">
        <h3><?= esc(I18n::t('admin.order.history')) ?></h3>
        <table>
            <tr><th><?= esc(I18n::t('admin.common.action')) ?></th><th><?= esc(I18n::t('admin.order.from')) ?></th><th><?= esc(I18n::t('admin.order.to')) ?></th><th><?= esc(I18n::t('admin.common.note')) ?></th><th><?= esc(I18n::t('admin.common.who')) ?></th><th><?= esc(I18n::t('admin.common.when')) ?></th></tr>
            <?php foreach ($logs as $log): ?>
            <tr>
                <td><?= esc(adminCodeLabel('admin.order.history.action.', (string)$log['action'])) ?></td>
                <td><?= esc(($log['old_value'] ?? '') === '' ? '' : OrderStatusLabels::order((string)$log['old_value'])) ?></td>
                <td><?= esc(($log['new_value'] ?? '') === '' ? '' : OrderStatusLabels::order((string)$log['new_value'])) ?></td>
                <td class="muted"><?= esc(AuditLogLabels::note('order_status', $id, $log['note'] ?? null)) ?></td>
                <td><?= esc($log['actor']) ?></td>
                <td class="muted"><?= esc(I18n::dateTime((string)$log['created_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php endif; ?>

    <?php
    // R24: the log adapter only writes the mail down; it reached nobody, so it does not read "Sent".
    $emailStmt = Db::get()->prepare("SELECT id, template, locale, subject, adapter, CASE WHEN status = 'sent' AND adapter = 'log' THEN 'logged' ELSE status END AS status, error, sent_at, created_at FROM email_log WHERE order_id = :oid ORDER BY id DESC LIMIT 20");
    $emailStmt->execute([':oid' => $id]);
    $emails = $emailStmt->fetchAll();
    ?>
    <?php if ($emails): ?>
    <div class="card">
        <h3><?= esc(I18n::t('admin.order.emails')) ?></h3>
        <table>
            <tr><th><?= esc(I18n::t('admin.common.template')) ?></th><th><?= esc(I18n::t('admin.order.locale')) ?></th><th><?= esc(I18n::t('admin.order.subject')) ?></th><th><?= esc(I18n::t('admin.order.adapter')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.order.sent')) ?></th><th></th></tr>
            <?php foreach ($emails as $em): ?>
            <tr>
                <td><?= esc(adminCodeLabel('admin.email.tpl.', (string)$em['template'])) ?></td>
                <td><?= esc($em['locale']) ?></td>
                <td class="muted"><?= esc($em['subject']) ?></td>
                <td><?= esc($em['adapter']) ?></td>
                <td><span class="badge badge-<?= esc($em['status']) ?>"><?= esc(adminCodeLabel('admin.email.status.', (string)$em['status'])) ?></span>
                    <?php if (!empty($em['error'])): ?><br><small class="muted"><?= esc($em['error']) ?></small><?php endif; ?>
                </td>
                <td class="muted"><?= esc($em['sent_at'] ? I18n::dateTime((string)$em['sent_at']) : I18n::dateTime((string)$em['created_at'])) ?></td>
                <td>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=email_resend" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="log_id" value="<?= (int)$em['id'] ?>">
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.resend')) ?></button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
    </div>
    <?php endif; ?>

    <?php
    $invStmt = Db::get()->prepare("SELECT id, number, issued_at, due_date, total_gross, currency, status, pdf_path, download_token, locale, vat_scenario, reverse_charge_note_key, type, created_at, vat_breakdown, credit_snapshot
                                    FROM invoices WHERE order_id = :oid ORDER BY id DESC");
    $invStmt->execute([':oid' => $id]);
    $invoices = $invStmt->fetchAll();
    ?>
    <div class="card" id="invoices">
        <h3><?= esc(I18n::t('admin.order.invoices')) ?></h3>
        <?php $invExternal = function_exists('adminInvoicesExternal') && adminInvoicesExternal(); if ($invExternal) renderUploadedInvoices($order); ?>
        <?php if ($invoices): ?>
        <table>
            <tr><th><?= esc(I18n::t('admin.common.number')) ?></th><th><?= esc(I18n::t('admin.common.type')) ?></th><th><?= esc(I18n::t('admin.order.vat_scenario')) ?></th><th><?= esc(I18n::t('admin.order.issued')) ?></th><th><?= esc(I18n::t('admin.order.due')) ?></th><th><?= esc(I18n::t('admin.order.grand_total')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.th.actions')) ?></th></tr>
            <?php foreach ($invoices as $inv): $invLabels = InvoiceService::adminLabels($inv, $invoices); ?>
            <tr>
                <td><?= esc($inv['number']) ?></td>
                <td><?= esc($invLabels['type']) ?></td>
                <td><span class="badge badge-vat-<?= esc($inv['vat_scenario'] ?? '') ?>"><?= esc(($inv['vat_scenario'] ?? '') !== '' ? adminCodeLabel('admin.vat_scenario.', (string)$inv['vat_scenario']) : '—') ?></span></td>
                <td><?= esc(I18n::date((string)$inv['issued_at'])) ?></td>
                <td><?= esc(I18n::date((string)$inv['due_date'])) ?></td>
                <td><?= I18n::price((int)$inv['total_gross'], $inv['currency']) ?></td>
                <td><span class="badge badge-<?= esc($invLabels['status']) ?>"><?= esc(adminCodeLabel('admin.invoice.status.', $invLabels['status'])) ?></span></td>
                <td>
                    <a class="btn btn-sm" href="admin.php?p=invoice_pdf&id=<?= (int)$inv['id'] ?>" target="_blank">PDF</a>
                    <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=invoice_resend" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.order.resend')) ?></button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php elseif (!$invExternal): ?>
        <p class="muted"><?= esc(I18n::t('admin.order.no_invoices')) ?></p>
        <?php endif; ?>
        <?php // R72 (review round 31, low 15): only while the order has no invoice in force (issue() would return that one). ?>
        <?php if (!$invExternal && InvoiceService::canIssue($order) && (($invCurrent = InvoiceService::byOrderId($id)) === null
            || ((string)($invCurrent['type'] ?? 'invoice') === 'invoice' && (string)($invCurrent['status'] ?? '') === InvoiceService::STATUS_CANCELLED))): ?>
        <form method="post" action="admin.php?p=order&id=<?= $id ?>&action=invoice_issue" style="display:inline;margin-top:.5rem">
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <button class="btn btn-primary btn-sm" type="submit"><?= esc(I18n::t('admin.order.issue_invoice')) ?></button>
        </form>
        <?php endif; ?>
    </div>

    <a href="admin.php?p=orders" class="btn">← <?= esc(I18n::t('admin.common.back_to_list')) ?></a>
    <?php
}
function pageInvoicePdf(): void {
    Security::adminRequire('orders.view');
    $id = Security::int($_GET['id'] ?? 0);
    $inv = InvoiceService::byId($id);
    if (!$inv) { http_response_code(404); echo esc(I18n::t('admin.order.msg.invoice_missing')); return; }
    $abs = InvoiceService::pdfFile($inv);
    if ($abs === null) { http_response_code(404); echo esc(I18n::t('admin.order.msg.pdf_missing')); return; }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $inv['number'] . '.pdf"');
    header('Content-Length: ' . filesize($abs));
    readfile($abs);
    exit;
}
function pageRma(): void {
    $filter = Security::clean($_GET['status'] ?? '');
    $filter = in_array($filter, Rma::STATUSES, true) ? $filter : null;
    $rmas = Rma::all(200, $filter);
    // Map order ids → order numbers for display
    $orderNos = [];
    $orderIds = array_values(array_unique(array_map(static fn($r) => (int)$r['order_id'], $rmas)));
    if ($orderIds) {
        $ph = implode(',', array_fill(0, count($orderIds), '?'));
        $st = Db::get()->prepare("SELECT id, order_number FROM orders WHERE id IN ({$ph})");
        $st->execute($orderIds);
        foreach ($st->fetchAll() as $r) { $orderNos[(int)$r['id']] = (string)$r['order_number']; }
    }
    // Allowed next-status buttons per current status.
    $next = [
        'requested' => ['approved' => I18n::t('admin.rma.approve'), 'rejected' => I18n::t('admin.rma.reject')],
        'approved'  => ['received' => I18n::t('admin.rma.receive'), 'rejected' => I18n::t('admin.rma.reject')],
        'received'  => Security::adminCan('orders.refund') ? ['refunded' => I18n::t('admin.rma.refund')] : [],
    ];
    ?>
    <h1><?= esc(I18n::t('admin.rma.heading')) ?> <span class="muted">(<?= count($rmas) ?>)</span></h1>
    <div class="card">
        <p>
            <a class="btn btn-sm<?= $filter===null?' btn-primary':'' ?>" href="admin.php?p=rma"><?= esc(I18n::t('admin.common.all')) ?></a>
            <?php foreach (Rma::STATUSES as $s): ?>
            <a class="btn btn-sm<?= $filter===$s?' btn-primary':'' ?>" href="admin.php?p=rma&status=<?= esc($s) ?>"><?= esc(adminCodeLabel('admin.rma.status.', $s)) ?></a>
            <?php endforeach; ?>
        </p>
        <?php if (!$rmas): ?>
        <p class="muted"><?= esc(I18n::t('admin.rma.none')) ?></p>
        <?php else: ?>
        <table>
            <tr><th>RMA</th><th><?= esc(I18n::t('admin.order.label')) ?></th><th><?= esc(I18n::t('admin.sales.items')) ?></th><th><?= esc(I18n::t('admin.rma.reason')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.common.action')) ?></th></tr>
            <?php foreach ($rmas as $r): ?>
            <?php $items = Rma::items((int)$r['id']); $awaiting = ManualRefundPayout::awaitingForRma((int)$r['id']); $rowNext = $awaiting > 0 ? [] : $next; // R65: awaiting payout; R71: read once a row ?>
            <tr>
                <td><?= esc($r['rma_number']) ?><br><span class="muted"><?= esc(I18n::dateTime((string)$r['created_at'])) ?></span></td>
                <td><?= esc($orderNos[(int)$r['order_id']] ?? ('#' . $r['order_id'])) ?></td>
                <td><ul class="muted" style="margin:0;padding-left:16px">
                    <?php foreach ($items as $it): ?>
                    <li><?= esc($it['name']) ?> (<?= (int)$it['quantity'] ?>×)</li>
                    <?php endforeach; ?>
                </ul></td>
                <td><?= esc($r['reason']) ?></td>
                <td><span class="badge badge-<?= esc($r['status']) ?>"><?= esc(adminCodeLabel('admin.rma.status.', (string)$r['status'])) ?></span></td>
                <td style="white-space:nowrap">
                    <?php renderRmaAwaitingPayout($r, $awaiting); ?>
                    <?php [$outside, $due] = isset($rowNext[$r['status']]['refunded']) ? Rma::owedAfterOutside((int)$r['id'], (int)$r['order_id']) : [0, 0]; ?>
                    <?php $currency = (string)(Orders::byId((int)$r['order_id'])['currency'] ?? 'eur'); ?>
                    <?php $invoicePending = isset($rowNext[$r['status']]['refunded']) && !InvoiceService::byOrderId((int)$r['order_id']); // R62 (finding 13): no refund before the invoice (was: "Refunded in full: 0 Ft", refused) ?>
                    <?php if ($invoicePending): ?><p class="muted" data-rma-invoice-pending style="white-space:normal;margin:0 0 4px"><?= esc(I18n::t('admin.rma.invoice_pending')) ?></p><?php endif; ?>
                    <?php if ($outside > 0 && !$invoicePending): ?>
                    <p class="muted" data-rma-refunded-outside data-rma-due="<?= (int)$due ?>" style="white-space:normal;margin:0 0 4px"><?= esc(I18n::format('admin.rma.refunded_outside_hint', ['amount' => I18n::price($outside, $currency), 'due' => I18n::price($due, $currency)])) ?></p>
                    <form method="post" action="admin.php?p=rma&action=status" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="rma_id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="status" value="refunded">
                        <input type="hidden" name="outside_refund" value="deduct">
                        <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.rma.refund_less_outside')) ?></button>
                    </form>
                    <?php /* R60 (review round 25, low): that money (a discount for a late delivery) can stay with the customer.
                        R65: offered only while it pays something (was: "Refunded in full: 0.00 €", refused). */ ?>
                    <?php $keep = Rma::owedKeepingOutside((int)$r['id'], (int)$r['order_id']); /* R61: the amount it pays */ ?>
                    <?php if ($keep > 0): ?>
                    <form method="post" action="admin.php?p=rma&action=status" style="display:inline" data-rma-refund-keep-outside>
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="rma_id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="status" value="refunded">
                        <input type="hidden" name="outside_refund" value="keep">
                        <button class="btn btn-sm" type="submit" data-rma-keep-amount="<?= (int)$keep ?>"><?= esc(I18n::format('admin.rma.refund_keep_outside', ['amount' => I18n::price($keep, $currency)])) ?></button>
                    </form>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php foreach ($outside > 0 ? [] : array_diff_key($rowNext[$r['status']] ?? [], $invoicePending ? ['refunded' => true] : []) as $to => $label): ?>
                    <form method="post" action="admin.php?p=rma&action=status" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                        <input type="hidden" name="rma_id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="status" value="<?= esc($to) ?>">
                        <?php if ($to === 'received'): ?>
                        <select name="disposition" aria-label="<?= esc(I18n::t('admin.rma.disposition')) ?>">
                            <option value="restock"><?= esc(I18n::t('admin.rma.restock')) ?></option>
                            <option value="repair"><?= esc(I18n::t('admin.rma.repair')) ?></option>
                            <option value="discard"><?= esc(I18n::t('admin.rma.discard')) ?></option>
                        </select>
                        <?php endif; ?>
                        <button class="btn btn-sm" type="submit"><?= esc($label) ?></button>
                    </form>
                    <?php endforeach; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>
    </div>
    <?php
}
function handleRmaStatus(): void {
    Security::adminRequire('rma.manage');
    $id = Security::int($_POST['rma_id'] ?? 0);
    $status = Security::clean($_POST['status'] ?? '');
    // Refunding an RMA issues a credit note and a refund — a money decision, not catalogue or warehouse work.
    if ($status === 'refunded') Security::adminRequire('orders.refund');
    try {
        if ($id <= 0) throw new InvalidArgumentException(I18n::t('admin.rma.invalid'));
        if ($status === 'received') {
            $disposition = Security::clean($_POST['disposition'] ?? '');
            if (!in_array($disposition, ['restock', 'repair', 'discard'], true)) throw new InvalidArgumentException(I18n::t('admin.rma.invalid_disposition'));
            $decisions = [];
            foreach (Rma::items($id) as $item) {
                $remaining = (int)$item['quantity'] - (int)$item['received_quantity'];
                if ($remaining > 0) $decisions[(int)$item['id']] = ['quantity' => $remaining, 'disposition' => $disposition];
            }
            if (!$decisions || !Rma::receive($id, $decisions, 'admin-receive-' . $id, 'Admin receipt')) {
                throw new RuntimeException(I18n::t('admin.rma.already_received'));
            }
        } elseif ($status === 'refunded' && !Rma::settleAlreadyRefunded($id)) {
            $rma = Rma::byId($id);
            if (!$rma) throw new RuntimeException(I18n::t('admin.rma.not_found'));
            // R63 (review round 28, finding 13): an older form or a direct POST gets the page's message (was: "no source invoice").
            if (!($source = InvoiceService::byOrderId((int)$rma['order_id']))) throw new RuntimeException(I18n::t('admin.rma.invoice_pending'));
            // R49 (finding 3): money returned outside this return is named, then counted: it closes the return without payout
            // when it covers it, else the credit and refund are less it. R51: a refund still in flight waits until booked.
            if (Rma::refundInFlight((int)$rma['order_id'])) throw new RuntimeException(I18n::t('admin.rma.refund_in_flight'));
            $outside = Rma::refundedOutsideReturns((int)$rma['order_id']);
            // R60 (review round 25, low): or "keep": that money (a discount for a late delivery) stays with the customer and
            // the goods are refunded in full (was: it always came off the return).
            $outsideChoice = Security::clean($_POST['outside_refund'] ?? '');
            $keepOutside = $outside > 0 && $outsideChoice === 'keep';
            if ($outside > 0 && !in_array($outsideChoice, ['deduct', 'keep'], true)) {
                throw new RuntimeException(I18n::format('admin.rma.refunded_outside', ['amount' => I18n::price($outside, (string)(Orders::byId((int)$rma['order_id'])['currency'] ?? 'eur'))]));
            }
            $quantities = InvoiceService::creditableQuantities($id);
            if (!$quantities) throw new LogicException(I18n::t('admin.rma.nothing_to_credit'));
            // R65 (review round 25, low): nothing left to pay in full either (the outside money took the invoice's rest):
            // closed without payout like "count the refunded money". Was: "Refunded in full: 0.00 €" ended in a LogicException.
            if ($keepOutside && InvoiceService::rmaCreditKeepingOutside((int)$source['id'], $id, $quantities) === 0) $keepOutside = false;
            if ($outside > 0 && !$keepOutside && InvoiceService::rmaCreditOwed((int)$source['id'], $id, $quantities, $outside)[1] === 0) {
                if (!Rma::closeWithoutPayout($id)) throw new LogicException(I18n::t('admin.rma.transition_refused'));
                setFlash('ok', I18n::format('admin.rma.closed_without_payout', ['id' => $id]));
                header('Location: admin.php?p=rma');
                exit;
            }
            // One key per attempt: a concurrent double submit shares it, a retry after a failed refund gets a new credit note.
            $credit = InvoiceService::credit((int)$source['id'], $id, $quantities, 'admin-credit-' . $id . '-' . InvoiceService::creditAttempts($id), $outside > 0 && !$keepOutside, $keepOutside);
            // R65 (review round 25, medium 8): paid back by hand, the refund awaits the payout the admin confirms on the
            // order page (RefundPayout.php); was: completed and e-mailed as sent at once.
            if (($flash = ManualRefundPayout::rmaCreditMessage(Orders::byId((int)$rma['order_id']) ?? [], $id, $credit)) !== null) {
                setFlash('ok', $flash);
                header('Location: admin.php?p=order&id=' . (int)$rma['order_id']);
                exit;
            }
        } elseif ($status !== 'refunded' && !Rma::setStatus($id, $status)) {
            throw new LogicException(I18n::t('admin.rma.transition_refused'));
        }
        // R66 (review 26, low): flashes name a status by its label (was: the raw code "approved").
        setFlash('ok', I18n::format('admin.rma.status_changed', ['id' => $id, 'status' => OrderStatusLabels::rma($status)]));
    } catch (Throwable $e) {
        setFlash('err', I18n::format('admin.rma.status_failed', ['error' => $e->getMessage()]));
    }
    header('Location: admin.php?p=rma');
    exit;
}
function handleOrderStatus(): void {
    $newStatus = $_POST['new_status'] ?? '';
    Security::adminRequire(Security::orderStatusPermission(is_string($newStatus) ? $newStatus : ''));
    $orderId = Security::int($_GET['id'] ?? 0);
    $note = trim(Security::str($_POST['note'] ?? ''));

    if (!is_string($newStatus) || !in_array($newStatus, OrderWorkflow::statuses(), true)) {
        setFlash('err', I18n::t('admin.order.msg.invalid_status'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    $order = Orders::byId($orderId);
    if ($newStatus === 'refunded' || ($order && OrderWorkflow::returnsMoney($order, $newStatus))) Security::adminRequire('orders.refund');
    $rejection = OrderWorkflow::adminRejection($order, $newStatus, true, ($_POST['withdrawal_ack'] ?? '') === '1');
    if (in_array($rejection, ['not_found', 'payment_not_confirmed', 'refund_outstanding', 'withdrawn'], true)) {
        setFlash('err', I18n::t(match ($rejection) {
            'payment_not_confirmed' => 'admin.order.msg.confirm_payment_first',
            'refund_outstanding' => 'admin.order.msg.refund_outstanding',
            'withdrawn' => 'admin.shipment.msg.withdrawal_ack',
            default => 'admin.order.msg.not_found',
        }));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }

    try {
        OrderWorkflow::transition($orderId, $newStatus, $note ?: 'Admin status change');
        setFlash('ok', I18n::format('admin.order.msg.status_changed', ['status' => OrderStatusLabels::order($newStatus)]));
    } catch (\LogicException $e) {
        setFlash('err', I18n::t('admin.order.msg.invalid_transition'));
    } catch (\Throwable $e) {
        Logger::phpLog("Order status change error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.status_error'));
    }

    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
/**
 * Payment states an admin may set by hand. Refunds go through the refund ledger. An open order's
 * payment is cancelled only by cancelling the order: a cancelled payment on a pending order would
 * leave the expiry sweep and keep its stock reserved for ever.
 */
function adminManualPaymentTransitions(array $order): array {
    $orderCancelled = (string)($order['status'] ?? '') === 'cancelled';
    // R39 (medium 4): a refund the provider has is confirmed or marked not executed on its own form, never dropped by "paid".
    $refundAtProvider = PaymentService::refundAtProvider($order);
    return array_values(array_filter(
        PaymentService::allowedPaymentTransitions((string)($order['payment_status'] ?? 'pending')),
        static fn(string $to): bool => !in_array($to, ['refund_pending', 'partially_refunded', 'refunded'], true)
            && ($to !== 'cancelled' || $orderCancelled) && !($to === 'paid' && $refundAtProvider)
    ));
}
function handleOrderPaymentTransition(): void {
    Security::adminRequire('orders.payments');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($orderId);
    if (!$order) {
        setFlash('err', I18n::t('admin.order.msg.not_found'));
        header('Location: admin.php?p=orders');
        exit;
    }

    $newStatus = trim((string)($_POST['new_payment_status'] ?? ''));
    // R39 (medium 4): "paid" on a refund in flight releases that refund: the refund permission's decision, not only payments'.
    if ((string)($order['payment_status'] ?? '') === 'refund_pending') Security::adminRequire('orders.refund');
    $amount = trim((string)($_POST['amount'] ?? '')) === '' ? 0 : Money::parseInput($_POST['amount'], (string)$order['currency']);
    if ($amount < 0) {
        setFlash('err', I18n::t('admin.order.msg.refund_amount'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    $note = trim((string)($_POST['note'] ?? ''));

    if (!in_array($newStatus, adminManualPaymentTransitions($order), true)) {
        setFlash('err', I18n::t('admin.order.msg.invalid_payment_transition'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    if (PaymentService::adminPaymentZero($newStatus, (string)($_POST['amount'] ?? ''), $amount)) {
        setFlash('err', I18n::t('admin.order.msg.paid_zero'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    $shortfall = PaymentService::adminPaymentShortfall($order, $newStatus, $amount);
    if ($shortfall > 0) {
        $currency = (string)$order['currency'];
        setFlash('err', I18n::format(PaymentService::codCollected($order) > 0 ? 'admin.order.msg.paid_partial_cod' : 'admin.order.msg.paid_partial', ['amount' => I18n::price($amount, $currency),
            'total' => I18n::price($amount + $shortfall, $currency), 'missing' => I18n::price($shortfall, $currency)]));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }

    try {
        if (PaymentService::recordAdminPayment($order, $newStatus, $amount, $note, Security::adminUser())) {
            setFlash('err', I18n::t('admin.order.msg.paid_on_cancelled'));
        } else {
            $message = I18n::format('admin.order.msg.payment_changed', ['status' => OrderStatusLabels::payment($newStatus)]);
            $over = PaymentService::adminPaymentExcess($order, $newStatus, $amount);
            if ($over > 0) $message .= ' ' . I18n::format('admin.order.msg.paid_over', ['amount' => I18n::price($amount, (string)$order['currency']),
                'total' => I18n::price($amount - $over, (string)$order['currency']), 'over' => I18n::price($over, (string)$order['currency'])]);
            setFlash('ok', $message);
        }
    } catch (\Throwable $e) {
        Logger::phpLog("Payment status change error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t($e instanceof \DomainException ? 'admin.recovery.nothing_owed' : 'admin.order.msg.payment_error'));
    }

    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
function handleOrderRefundRequest(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($orderId);
    if (!$order) {
        setFlash('err', I18n::t('admin.order.msg.not_found'));
        header('Location: admin.php?p=orders');
        exit;
    }

    $amount = Money::parseInput($_POST['amount'] ?? '', (string)$order['currency']);
    $reason = trim((string)($_POST['reason'] ?? $_POST['note'] ?? ''));
    $refundableBalance = PaymentService::claimableRefund($orderId);
    if ($amount <= 0 || $amount > $refundableBalance || $reason === '') {
        setFlash('err', I18n::t('admin.order.msg.refund_amount'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }

    try {
        $key = 'admin_refund_request_' . $orderId . '_' . bin2hex(random_bytes(12));
        // The ledger claim, then the payment_refund job that executes it at the provider.
        PaymentService::requestRefundAndQueue($orderId, $amount, $key, [
            'actor' => Security::adminUser(),
            'amount' => $amount,
            'reason' => $reason,
        ]);
        setFlash('ok', I18n::t('admin.order.msg.refund_requested'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund request error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }

    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
/** Queue the provider refund of a refund request no payment_refund job ever executed (stuck in refund_pending). */
function handleOrderRefundRetry(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    try {
        $queued = PaymentService::retryRefundRequest($orderId, Security::adminUser());
        setFlash($queued ? 'ok' : 'err', I18n::t($queued ? 'admin.order.msg.refund_retry_queued' : 'admin.order.msg.refund_error'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund retry error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
/** Release an item refund whose job died before the provider answered (PaymentService::stalledItemRefund()), after the admin checked it at the provider. */
function handleOrderRefundRelease(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    try {
        $outcome = $note !== '' ? PaymentService::releaseStalledItemRefund($orderId, Security::int($_POST['refund_id'] ?? 0), Security::adminUser(), $note, !empty($_POST['without_provider_check'])) : '';
        setFlash($outcome !== '' ? 'ok' : 'err', I18n::t(['released' => 'admin.order.msg.refund_released', 'already_released' => 'admin.order.msg.refund_released',
            'refunded' => 'admin.order.msg.refund_release_refunded', 'pending' => 'admin.order.msg.refund_release_pending'][$outcome] ?? 'admin.order.msg.refund_error'));
    } catch (\Throwable $e) {
        Logger::phpLog("Refund release error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t(in_array($e->getCode(), [401, 403], true) ? 'admin.order.msg.refund_release_forbidden' : 'admin.order.msg.refund_release_unverified')); // R35: a key without refund read (Stripe 401/403) needs its permission
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
/** Book a provider refund the provider accepted but never confirms (GoPay/ThePay partial refunds), after the admin checked it at the provider. */
function handleOrderRefundConfirm(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    // R40 (medium 1): the refund the page showed; a double click or a stale page no longer settles the next one offered.
    $requestKey = (string)($_POST['request_key'] ?? '');
    $amount = Security::int($_POST['refund_amount'] ?? 0);
    try {
        if ($note === '') throw new \InvalidArgumentException('A refund confirmation needs a note');
        // R38 (medium 8): a refund whose answer was lost, checked at the provider and found not paid out, is released.
        if (($_POST['outcome'] ?? '') === 'not_executed') {
            if (!PaymentService::releaseUnknownRefund($orderId, Security::adminUser(), $note, $requestKey, $amount)) throw new \LogicException('No refund of an unknown outcome on this order');
            setFlash('ok', I18n::t('admin.order.msg.refund_not_executed'));
        } else {
            PaymentService::confirmProviderRefund($orderId, Security::adminUser(), $note, $requestKey, $amount);
            setFlash('ok', I18n::t('admin.order.msg.refund_confirmed'));
        }
    } catch (\Throwable $e) {
        Logger::phpLog("Refund confirm error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
/** Money returned by hand (bank transfer back, cash) for a payment no provider refund API returns. */
function handleOrderManualRefund(): void {
    Security::adminRequire('orders.refund');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($orderId);
    if (!$order) {
        setFlash('err', I18n::t('admin.order.msg.not_found'));
        header('Location: admin.php?p=orders');
        exit;
    }

    $amount = Money::parseInput($_POST['amount'] ?? '', (string)$order['currency']);
    $note = trim((string)($_POST['note'] ?? ''));
    if ($amount <= 0 || $amount > PaymentService::claimableRefund($orderId) || $note === '' || !PaymentService::refundsByHand($order)) {
        setFlash('err', I18n::t('admin.order.msg.refund_amount'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }

    try {
        PaymentService::completeManualRefund($orderId, $amount, Security::adminUser(), $note);
        setFlash('ok', I18n::t('admin.order.msg.manual_refund_recorded'));
    } catch (\Throwable $e) {
        Logger::phpLog("Manual refund error [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.refund_error'));
    }

    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
function handleOrderEmailResend(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $logId   = Security::int($_POST['log_id'] ?? 0);
    if ($logId <= 0 || !Orders::byId($orderId) || !Security::rateLimit('admin_email_resend_' . $logId, 3, 3600, false)) {
        setFlash('err', I18n::t('admin.order.msg.email_resend_refused'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    try {
        $res = MailService::resend($logId, $orderId);
        if (MailService::logged($res)) {
            setFlash('info', I18n::format('admin.order.msg.email_logged', ['adapter' => $res['adapter']])); // R25: not "sent again"; R55 UX: info, not an error
        } elseif (($res['status'] ?? '') === 'sent') {
            setFlash('ok', I18n::format('admin.order.msg.email_resent', ['adapter' => $res['adapter'] ?? '']));
        } else {
            setFlash('err', I18n::format('admin.order.msg.email_failed', ['error' => $res['error'] ?? $res['status'] ?? I18n::t('admin.order.msg.unknown_error')]));
        }
    } catch (\Throwable $e) {
        Logger::phpLog("Resend email #{$logId} failed: " . $e->getMessage());
        setFlash('err', I18n::t('admin.order.msg.email_resend_error'));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
function handleOrderInvoiceIssue(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    if (function_exists('adminInvoicesExternal') && adminInvoicesExternal()) uploadedInvoicesRefuseIssue($orderId); // invoiced in the merchant's own accounting system
    // Same rule as the button: no invoice for an order that is not paid (InvoiceService::issue() refuses it too).
    $order = $orderId > 0 ? Orders::byId($orderId) : null;
    $unpaid = $order !== null && !InvoiceService::byOrderId($orderId) && !InvoiceService::canIssue($order);
    // R65 (review round 25, low): the limit counts this store's order only. Was: keyed by the order id alone and counted
    // before the order was looked up, so a manager of another store used up the order's three tries in an hour.
    if ($order === null || $unpaid
        || !Security::rateLimit('admin_invoice_issue_' . StoreContext::current()->id() . '_' . $orderId, 3, 3600, false)) {
        setFlash('err', I18n::t($unpaid ? 'admin.order.msg.invoice_unpaid' : 'admin.order.msg.invoice_issue_refused'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    try {
        $inv = InvoiceService::issue($orderId);
        // R72 (review round 31, low 15): the invoice is issued now and mailed by the worker after the order's e-mails
        // already queued (the confirmation). Was: mailed here at once, so it could reach the customer before the confirmation.
        $order = Orders::byId($orderId);
        if ($order && filter_var($order['customer_email'] ?? '', FILTER_VALIDATE_EMAIL) && !InvoiceService::mailed($inv)) {
            JobQueue::push('invoice_issue', ['order_id' => $orderId], OrderWorkflow::INVOICE_PRIORITY);
        }
        setFlash('ok', I18n::format('admin.order.msg.invoice_issued', ['number' => $inv['number']]));
    } catch (\Throwable $e) {
        Logger::phpLog("Invoice issue [{$orderId}]: " . $e->getMessage());
        setFlash('err', I18n::format('admin.order.msg.invoice_issue_failed', ['error' => $e->getMessage()]));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}
function handleOrderInvoiceResend(): void {
    Security::adminRequire('orders.edit');
    $orderId   = Security::int($_GET['id'] ?? 0);
    $invoiceId = Security::int($_POST['invoice_id'] ?? 0);
    if ($invoiceId <= 0 || !Security::rateLimit('admin_invoice_resend_' . $invoiceId, 3, 3600, false)) {
        setFlash('err', I18n::t('admin.order.msg.invoice_resend_refused'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    $stmt = Db::get()->prepare("SELECT * FROM invoices WHERE id = :id AND order_id = :order_id AND store_id = :store");
    $stmt->execute([':id' => $invoiceId, ':order_id' => $orderId, ':store' => StoreContext::current()->id()]);
    $inv = $stmt->fetch();
    if (!$inv || !Orders::byId($orderId)) {
        setFlash('err', I18n::t('admin.order.msg.invoice_missing'));
        header("Location: admin.php?p=order&id={$orderId}");
        exit;
    }
    try {
        $order = Orders::byId((int)$inv['order_id']);
        $abs = InvoiceService::pdfFile($inv);
        if ($abs === null) {
            setFlash('err', I18n::t('admin.order.msg.pdf_missing'));
            header("Location: admin.php?p=order&id={$orderId}");
            exit;
        }
        $vars = InvoiceService::mailVars($inv, $order ?: []);
        $res = MailService::send('invoice_issued', $order['customer_email'] ?? '', (string)($inv['locale'] ?? ''), $vars, (int)$inv['order_id'],
            [['path' => $abs, 'filename' => $inv['number'] . '.pdf', 'content_type' => 'application/pdf']]);
        if (MailService::logged($res)) {
            setFlash('info', I18n::format('admin.order.msg.email_logged', ['adapter' => $res['adapter']]));
        } elseif (($res['status'] ?? '') === 'sent') {
            setFlash('ok', I18n::t('admin.order.msg.invoice_resent'));
        } else {
            setFlash('err', I18n::format('admin.order.msg.email_failed', ['error' => $res['error'] ?? $res['status'] ?? I18n::t('admin.order.msg.unknown_error')]));
        }
    } catch (\Throwable $e) {
        Logger::phpLog("Invoice resend [{$invoiceId}]: " . $e->getMessage());
        setFlash('err', I18n::format('admin.order.msg.send_error', ['error' => $e->getMessage()]));
    }
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

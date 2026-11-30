<?php
/** Bulk order operations: CSV export, status change through OrderWorkflow and delivery notes. */

/** POST admin.php?p=orders&action=export — the filtered orders of the current store as CSV. */
function handleOrdersExport(): void {
    // R66 (review 26, low): the export carries every customer's name, e-mail, phone and address of the period, so it needs
    // orders.export (owner, manager; not the viewer or fulfillment roles that may only look at orders) and is in the
    // audit log with its filters. Was: orders.view, and no trace of who took the customers' data.
    Security::adminRequire('orders.export');
    // Logged before the rows stream (an unbuffered MySQL read takes no further query); the search text is not kept.
    $filters = OrderExport::filters($_POST, 'all');
    AuditLog::log('orders_export', 0, null, ['period' => $filters['period'], 'status' => $filters['status'], 'payment_status' => $filters['payment_status'],
        'search' => $filters['q'] !== ''], 'Admin orders export');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="orders-' . StoreContext::current()->id() . '-' . date('Y-m-d') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    try {
        OrderExport::writeCsv($out, $_POST);
    } catch (CsvExportTruncated) {
        CsvExport::abortResponse(); // logged + incident already; an already started download stays incomplete
    }
    fclose($out);
    exit;
}

/** @return int[] order ids posted as order_ids[] (non-array or nested input yields none) */
function postedOrderIds(): array {
    return Security::intList($_POST['order_ids'] ?? []);
}

function handleOrdersBulkStatus(): void {
    $to = Security::str($_POST['new_status'] ?? '');
    Security::adminRequire(Security::orderStatusPermission($to));
    $ids = postedOrderIds();
    $note = trim(Security::str($_POST['note'] ?? ''));
    $back = 'admin.php?' . http_build_query(['p' => 'orders', 'status' => Security::str($_POST['status'] ?? ''), 'payment_status' => Security::str($_POST['payment_status'] ?? '')]);
    // The form's empty "choose a status" option; any other unusable value is refused per order below.
    if (!$ids || ($_POST['new_status'] ?? '') === '') {
        setFlash('err', I18n::t($ids ? 'admin.orders.bulk.choose_status' : 'admin.orders.bulk.none_selected'));
        header('Location: ' . $back);
        exit;
    }
    $result = OrderWorkflow::bulkTransition($ids, $to, $note !== '' ? $note : 'Admin bulk status change', Security::adminCan('orders.refund'));
    $message = strtr(I18n::t('admin.orders.bulk.changed'), ['{count}' => (string)count($result['changed']), '{status}' => OrderStatusLabels::order($to)]);
    if ($result['changed']) $message .= ' (' . implode(', ', $result['changed']) . ')';
    if ($result['rejected']) {
        $reasons = [];
        foreach ($result['rejected'] as $orderId => $reason) $reasons[] = '#' . $orderId . ': ' . I18n::t('admin.orders.reason.' . $reason);
        $message .= ' ' . strtr(I18n::t('admin.orders.bulk.rejected'), ['{count}' => (string)count($result['rejected'])]) . ' ' . implode('; ', $reasons);
    }
    setFlash($result['rejected'] ? 'err' : 'ok', $message);
    header('Location: ' . $back);
    exit;
}

/** R10 UX3: POST ?p=order&id=N&action=payment_link — e-mail the customer a new link to pay the unpaid order. */
function handleOrderPaymentLink(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = Orders::byId($orderId);
    $result = $order !== null && Security::rateLimit('admin_payment_link_' . $orderId, 5, 3600, false) ? PaymentLink::send($order) : ['status' => 'refused'];
    $sent = ($result['status'] ?? '') === 'sent'; // R26: a link only written to the log comes back 'logged'
    if ($sent) AuditLog::log('payment_link_sent', $orderId, '', AuditLogLabels::maskEmail((string)$order['customer_email']), 'Payment link e-mailed by ' . Security::adminUser());
    setFlash($sent ? 'ok' : (($result['status'] ?? '') === 'logged' ? 'info' : 'err'), ($result['status'] ?? '') === 'logged' ? I18n::format('admin.order.msg.email_logged', ['adapter' => 'log']) : I18n::t($sent ? 'admin.order.msg.payment_link_sent' : 'admin.order.msg.payment_link_failed'));
    header("Location: admin.php?p=order&id={$orderId}");
    exit;
}

/** GET ?p=delivery_note&id=N (order detail) or POST order_ids[] (bulk); format=html|pdf. Never shows prices. */
function pageDeliveryNotes(): void {
    Security::adminRequire('orders.print');
    $posted = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if ($posted && !Security::csrfValidate()) {
        http_response_code(403);
        echo 'Forbidden';
        return;
    }
    $shipmentId = !$posted && isset($_GET['shipment']) ? Security::int($_GET['shipment']) : null;
    $notes = DeliveryNote::forOrders($posted ? postedOrderIds() : [Security::int($_GET['id'] ?? 0)], $shipmentId);
    if (!$notes) {
        http_response_code(404);
        echo esc(I18n::t('admin.delivery_note.none'));
        return;
    }
    $format = Security::str($posted ? ($_POST['format'] ?? '') : ($_GET['format'] ?? ''));
    $name = 'delivery-notes-' . (count($notes) === 1 ? preg_replace('/[^A-Za-z0-9_-]/', '', (string)$notes[0]['order']['order_number']) : date('Y-m-d'));
    if ($format === 'pdf') {
        $pdf = DeliveryNote::pdf($notes);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $name . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        return;
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo DeliveryNote::html($notes);
}

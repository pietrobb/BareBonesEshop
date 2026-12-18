<?php
/** Admin: invoices from the merchant's own accounting system — upload the PDF to the order, mail it (UploadedInvoices). */

/** Whether the store being worked in invoices in its own accounting system. */
function adminInvoicesExternal(): bool {
    return UploadedInvoices::external();
}

/** "Issue invoice" posted for a store that invoices in its own accounting system: refused. */
function uploadedInvoicesRefuseIssue(int $orderId): never {
    Security::adminRequire('orders.edit');
    setFlash('err', I18n::t('admin.order.msg.invoice_external'));
    uploadedInvoicesBack($orderId);
}

/** Admin → Stores: who issues the store's invoices (the shop, or the merchant's own accounting system). */
function adminStoreInvoicingField(array $store, string $storeId, ?array $draft): void {
    $invoicing = (string)($draft['invoicing'] ?? (UploadedInvoices::external($store) ? 'external' : 'auto'));
    $field = 'store-' . $storeId . '-invoicing'; ?>
    <div class="form-row"><label for="<?= esc($field) ?>"><?= esc(I18n::t('admin.stores.field.invoicing')) ?></label>
        <select id="<?= esc($field) ?>" name="invoicing" data-store-invoicing aria-describedby="<?= esc($field) ?>-hint">
            <?php foreach (['auto', 'external'] as $option): ?><option value="<?= $option ?>"<?= $option === $invoicing ? ' selected' : '' ?>><?= esc(I18n::t('admin.stores.invoicing.' . $option)) ?></option><?php endforeach; ?>
        </select>
        <small class="muted" id="<?= esc($field) ?>-hint"><?= esc(I18n::t('admin.stores.invoicing_hint')) ?></small></div>
    <?php
}

/** The order's "Invoices" card content for a store with "invoicing": "external": the uploaded PDFs and the upload form. */
function renderUploadedInvoices(array $order): void {
    $id = (int)$order['id'];
    $rows = UploadedInvoices::forOrder($id);
    $canEdit = Security::adminCan('orders.edit');
    ?>
    <div data-uploaded-invoices>
    <p class="muted"><?= esc(I18n::t('admin.order.uploaded.hint')) ?></p>
    <?php if ($rows): ?>
    <div class="table-scroll"><table>
        <tr><th><?= esc(I18n::t('admin.order.uploaded.number')) ?></th><th><?= esc(I18n::t('admin.order.uploaded.uploaded_at')) ?></th><th><?= esc(I18n::t('admin.th.status')) ?></th><th><?= esc(I18n::t('admin.th.actions')) ?></th></tr>
        <?php foreach ($rows as $row): $sent = (string)($row['sent_at'] ?? '') !== ''; ?>
        <tr data-uploaded-invoice="<?= (int)$row['id'] ?>">
            <td class="strong"><?= esc((string)$row['number']) ?><br><span class="muted small"><?= esc((string)$row['original_name']) ?></span></td>
            <td><?= esc(ShopTime::stamp((string)$row['created_at'])) ?><br><span class="muted small"><?= esc((string)$row['uploaded_by']) ?></span></td>
            <td><?php if ($sent): ?><span class="badge badge-paid" data-uploaded-sent><?= esc(I18n::t('admin.order.uploaded.sent')) ?></span><br><span class="muted small"><?= esc(ShopTime::stamp((string)$row['sent_at'])) ?> · <?= esc((string)$row['sent_to']) ?></span>
                <?php else: ?><span class="badge badge-pending" data-uploaded-unsent><?= esc(I18n::t('admin.order.uploaded.not_sent')) ?></span><?php endif; ?></td>
            <td class="btn-group">
                <a class="btn btn-sm" href="admin.php?p=invoice_upload_pdf&amp;id=<?= (int)$row['id'] ?>" target="_blank" rel="noopener">PDF</a>
                <?php if ($canEdit): ?>
                <form method="post" action="admin.php?p=order&amp;id=<?= $id ?>&amp;action=invoice_upload_send" style="display:inline" data-uploaded-send>
                    <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                    <input type="hidden" name="uploaded_id" value="<?= (int)$row['id'] ?>">
                    <button class="btn btn-sm<?= $sent ? '' : ' btn-primary' ?>" type="submit"><?= esc(I18n::t($sent ? 'admin.order.uploaded.resend' : 'admin.order.uploaded.send')) ?></button>
                </form>
                <form method="post" action="admin.php?p=order&amp;id=<?= $id ?>&amp;action=invoice_upload_delete" style="display:inline" data-uploaded-delete
                    onsubmit="return confirm(<?= esc(json_encode(I18n::t('admin.order.uploaded.delete_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)">
                    <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
                    <input type="hidden" name="uploaded_id" value="<?= (int)$row['id'] ?>">
                    <button class="btn btn-sm btn-ghost-danger" type="submit"><?= esc(I18n::t('admin.order.uploaded.delete')) ?></button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table></div>
    <?php else: ?>
    <p class="muted" data-uploaded-none><?= esc(I18n::t('admin.order.uploaded.none')) ?></p>
    <?php endif; ?>
    <?php if ($canEdit): ?>
    <form method="post" action="admin.php?p=order&amp;id=<?= $id ?>&amp;action=invoice_upload" enctype="multipart/form-data" class="upload-box" data-uploaded-form>
        <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
        <div class="form-row"><label for="uploaded-number"><?= esc(I18n::t('admin.order.uploaded.number')) ?></label>
            <input id="uploaded-number" name="invoice_number" required maxlength="<?= UploadedInvoices::MAX_NUMBER ?>" autocomplete="off"></div>
        <div class="form-row"><label for="uploaded-file"><?= esc(I18n::t('admin.order.uploaded.file')) ?></label>
            <input id="uploaded-file" name="invoice_pdf" type="file" accept="application/pdf,.pdf" required></div>
        <label class="check"><input type="checkbox" name="send_now" value="1" checked> <?= esc(I18n::format('admin.order.uploaded.send_now', ['email' => (string)($order['customer_email'] ?? '')])) ?></label>
        <button class="btn btn-primary" type="submit"><?= esc(I18n::t('admin.order.uploaded.upload')) ?></button>
    </form>
    <?php endif; ?>
    </div>
    <?php
}

function uploadedInvoicesBack(int $orderId): never {
    header('Location: admin.php?p=order&id=' . $orderId . '#invoices');
    exit;
}

/** The flash of a mail result (MailService::send()) of the uploaded invoice $number. */
function uploadedInvoicesMailFlash(array $result, string $number): void {
    if (MailService::logged($result)) {
        setFlash('info', I18n::format('admin.order.msg.email_logged', ['adapter' => (string)$result['adapter']]));
    } elseif (($result['status'] ?? '') === 'sent') {
        setFlash('ok', I18n::format('admin.order.uploaded.msg.sent', ['number' => $number]));
    } else {
        setFlash('err', I18n::format('admin.order.msg.email_failed', ['error' => (string)(($result['error'] ?? '') ?: ($result['status'] ?? I18n::t('admin.order.msg.unknown_error')))]));
    }
}

function handleOrderInvoiceUpload(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $order = $orderId > 0 ? Orders::byId($orderId) : null;
    if ($order === null) {
        setFlash('err', I18n::t('admin.order.uploaded.err.missing'));
        uploadedInvoicesBack($orderId);
    }
    $file = $_FILES['invoice_pdf'] ?? null;
    $tmp = is_array($file) && is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
        $tooLarge = is_array($file) && in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        setFlash('err', I18n::t($tooLarge ? 'admin.order.uploaded.err.size' : 'admin.order.uploaded.err.file'));
        uploadedInvoicesBack($orderId);
    }
    $added = UploadedInvoices::add($orderId, (string)($_POST['invoice_number'] ?? ''), $tmp, (string)($file['name'] ?? ''), Security::adminUser());
    if (!$added['ok']) {
        setFlash('err', I18n::t('admin.order.uploaded.err.' . $added['error']));
        uploadedInvoicesBack($orderId);
    }
    $row = $added['row'];
    if (($_POST['send_now'] ?? '') === '1') {
        uploadedInvoicesMailFlash(UploadedInvoices::send($row), (string)$row['number']);
    } else {
        setFlash('ok', I18n::format('admin.order.uploaded.msg.uploaded', ['number' => (string)$row['number']]));
    }
    uploadedInvoicesBack($orderId);
}

/** The uploaded invoice named by the POST of an order page action, or null (flash set). */
function uploadedInvoicesPosted(int $orderId): ?array {
    $row = UploadedInvoices::byId(Security::int($_POST['uploaded_id'] ?? 0));
    if ($row === null || (int)$row['order_id'] !== $orderId) {
        setFlash('err', I18n::t('admin.order.uploaded.err.missing'));
        return null;
    }
    return $row;
}

function handleOrderInvoiceUploadSend(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $row = uploadedInvoicesPosted($orderId);
    if ($row !== null) {
        if (!Security::rateLimit('admin_uploaded_invoice_send_' . StoreContext::current()->id() . '_' . (int)$row['id'], 5, 3600, false)) {
            setFlash('err', I18n::t('admin.order.msg.invoice_resend_refused'));
        } else {
            uploadedInvoicesMailFlash(UploadedInvoices::send($row), (string)$row['number']);
        }
    }
    uploadedInvoicesBack($orderId);
}

function handleOrderInvoiceUploadDelete(): void {
    Security::adminRequire('orders.edit');
    $orderId = Security::int($_GET['id'] ?? 0);
    $row = uploadedInvoicesPosted($orderId);
    if ($row !== null) {
        UploadedInvoices::delete($row);
        setFlash('ok', I18n::format('admin.order.uploaded.msg.deleted', ['number' => (string)$row['number']]));
    }
    uploadedInvoicesBack($orderId);
}

function pageUploadedInvoicePdf(): void {
    Security::adminRequire('orders.view');
    $row = UploadedInvoices::byId(Security::int($_GET['id'] ?? 0));
    $file = $row !== null ? UploadedInvoices::file($row) : null;
    if ($file === null) { http_response_code(404); echo esc(I18n::t('admin.order.msg.pdf_missing')); return; }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . UploadedInvoices::attachmentName((string)$row['number']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

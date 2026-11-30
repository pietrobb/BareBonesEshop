<?php
/**
 * R65 (review round 25, medium 9): a warehouse's own stock on its admin page (SKU, on hand, reserved, free) and moving
 * free units to another warehouse (Warehouse::transfer()). Was: only the total per product, no view or move per warehouse.
 */

/** The warehouse page's stock card: search, the stock rows by SKU (paged) and the transfer form. */
function renderWarehouseStock(array $warehouse): void {
    $id = (int)$warehouse['id'];
    $search = trim(Security::str($_GET['q'] ?? ''));
    $page = max(1, Security::int($_GET['page'] ?? 1));
    $stock = Warehouse::stockPage($id, $search, $page);
    $others = array_values(array_filter(Warehouse::all(), static fn(array $w): bool => (int)$w['id'] !== $id));
    $canMove = Security::adminCan('import');
    ?>
    <div class="card" style="margin-top:1rem" data-warehouse-stock>
        <h3><?= esc(I18n::t('admin.warehouse.stock')) ?></h3>
        <form method="get" action="admin.php" style="margin-bottom:.5rem">
            <input type="hidden" name="p" value="warehouse"><input type="hidden" name="id" value="<?= $id ?>">
            <input name="q" value="<?= esc($search) ?>" aria-label="<?= esc(I18n::t('admin.warehouse.stock_search')) ?>" placeholder="<?= esc(I18n::t('admin.warehouse.stock_search')) ?>">
            <button class="btn btn-sm" type="submit"><?= esc(I18n::t('admin.btn.search')) ?></button>
        </form>
        <?php if (!$stock['rows']): ?>
            <p class="muted"><?= esc(I18n::t('admin.warehouse.stock_empty')) ?></p>
        <?php else: ?>
        <table>
            <thead><tr><th>SKU</th><th><?= esc(I18n::t('admin.th.name')) ?></th><th><?= esc(I18n::t('admin.warehouse.on_hand')) ?></th><th><?= esc(I18n::t('admin.warehouse.reserved')) ?></th><th><?= esc(I18n::t('admin.warehouse.free')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($stock['rows'] as $row): ?>
            <tr data-stock-sku="<?= esc($row['sku']) ?>">
                <td><code><?= esc($row['sku']) ?></code></td>
                <td><?= esc($row['name']) ?><?= $row['variant'] !== '' ? ' — ' . esc($row['variant']) : '' ?></td>
                <td><?= (int)$row['qty'] ?></td>
                <td><?= (int)$row['reserved'] ?></td>
                <td><strong><?= (int)$row['qty'] - (int)$row['reserved'] ?></strong></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php pagination($page, (int)ceil($stock['total'] / 50), 'admin.php?p=warehouse&id=' . $id . ($search !== '' ? '&q=' . rawurlencode($search) : '')); ?>
        <?php endif; ?>
        <?php if ($canMove && $others): ?>
        <h4 style="margin-top:1rem"><?= esc(I18n::t('admin.warehouse.transfer')) ?></h4>
        <form method="post" action="admin.php?p=warehouse&action=stock_transfer&id=<?= $id ?>" data-stock-transfer>
            <input type="hidden" name="csrf_token" value="<?= Security::csrfToken() ?>">
            <input type="hidden" name="transfer_key" value="<?= bin2hex(random_bytes(16)) ?>">
            <input name="sku" required aria-label="SKU" placeholder="SKU">
            <input name="qty" type="number" min="1" required aria-label="<?= esc(I18n::t('admin.warehouse.transfer_qty')) ?>" placeholder="<?= esc(I18n::t('admin.warehouse.transfer_qty')) ?>" style="width:6rem">
            <select name="to_warehouse" required aria-label="<?= esc(I18n::t('admin.warehouse.transfer_to')) ?>">
                <?php foreach ($others as $w): ?><option value="<?= (int)$w['id'] ?>"><?= esc($w['name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-sm btn-primary" type="submit"><?= esc(I18n::t('admin.warehouse.transfer_submit')) ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php
}

/** POST ?p=warehouse&id=N&action=stock_transfer — move free units of one SKU to another warehouse. */
function handleWarehouseStockTransfer(): void {
    Security::adminRequire('import');
    $fromId = Security::int($_GET['id'] ?? 0);
    $toId = Security::int($_POST['to_warehouse'] ?? 0);
    $sku = trim(Security::str($_POST['sku'] ?? ''));
    $qty = Security::int($_POST['qty'] ?? 0);
    $key = (string)($_POST['transfer_key'] ?? '');
    $from = Warehouse::byId($fromId);
    $to = Warehouse::byId($toId);
    if (!$from || !$to || $fromId === $toId || $sku === '' || $qty <= 0 || preg_match('/^[0-9a-f]{32}$/D', $key) !== 1) {
        setFlash('err', I18n::t('admin.warehouse.transfer_invalid'));
    } else {
        try {
            if (!Warehouse::transfer($fromId, $toId, $sku, $qty, $key)) {
                setFlash('err', I18n::t('admin.warehouse.transfer_repeated'));
                header("Location: admin.php?p=warehouse&id={$fromId}&q=" . rawurlencode($sku));
                exit;
            }
            AuditLog::log('warehouse', $fromId, null, ['sku' => $sku, 'qty' => $qty, 'to_warehouse' => $to['code']], 'Admin stock transfer');
            setFlash('ok', strtr(I18n::t('admin.warehouse.transfer_done'), ['{qty}' => (string)$qty, '{sku}' => $sku, '{to}' => (string)$to['name']]));
        } catch (\RuntimeException $e) {
            Logger::phpLog("Stock transfer refused [{$fromId}->{$toId} {$sku}]: " . $e->getMessage());
            setFlash('err', I18n::t('admin.warehouse.transfer_refused'));
        }
    }
    header("Location: admin.php?p=warehouse&id={$fromId}" . ($sku !== '' ? '&q=' . rawurlencode($sku) : ''));
    exit;
}

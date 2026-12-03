<?php

// R65 (review round 25, medium 8): the IBAN a customer gives on the return form of an order paid back by hand (bank
// transfer, cash on delivery), for the merchant's payout of the return (ManualRefundPayout). Erased with the return's
// other personal text (GdprService, data-retention rma_requests_text).
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $columns = $isSqlite
            ? array_column($db->query('PRAGMA table_info(rma_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rma_requests'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('refund_iban', $columns, true)) $db->exec('ALTER TABLE rma_requests ADD COLUMN refund_iban TEXT NULL');
        if (method_exists('Db', 'forgetSchema')) Db::forgetSchema($db);
        // The sales totals now take off the item refunds paid back by hand (SalesReport::offLedgerRefunds()): the days of
        // the orders that have one are built again. Logged as SalesDaily::touchOrders() does, without SalesDaily or a newer
        // Db: an older release's Migrator runs this too (R8 upgrade test).
        $hasChanges = $isSqlite
            ? (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sales_daily_changes'")->fetchColumn()
            : (bool)$db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_daily_changes'")->fetchColumn();
        if (!$hasChanges) return;
        // R71 (review round 30, medium 5): one read of the succeeded refunds, not one per order (a correlated EXISTS on
        // order_id alone cannot use the (store_id, order_id, status) index: 141 s on a large SQLite shop, closed meanwhile).
        $db->exec("INSERT INTO sales_daily_changes (store_id, created_at)
            SELECT o.store_id, o.created_at FROM orders o
            WHERE (o.payment_id IS NULL OR o.payment_id = '')
              AND o.id IN (SELECT r.order_id FROM order_refunds r WHERE r.status = 'succeeded')");
    }
};

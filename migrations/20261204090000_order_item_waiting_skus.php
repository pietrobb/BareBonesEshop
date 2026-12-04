<?php

// R73 (review round 31, medium 6): every stock increase looked for the order lines waiting for its SKUs
// (BackorderAllocation::allocate()) among all waiting lines of the store, because a bundle line waits for its
// components' SKUs, which only its attrs name. 20 000 open preorders of another SKU made a 199-row CSV import take
// 11 s on SQLite and 35-49 s on MySQL/MariaDB, holding the stock locks checkout needs. One row per SKU a waiting line
// waits for, read by store and SKU. Lines of cancelled, refunded or returned orders (stock released) kept their
// backordered_qty and stayed in idx_oi_backordered forever: they wait for nothing.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $short = MigrationSql::short($isSqlite);
        $db->exec("CREATE TABLE IF NOT EXISTS order_item_waiting_skus (
            order_item_id INTEGER NOT NULL,
            sku           {$short} NOT NULL,
            order_id      INTEGER NOT NULL,
            store_id      {$short} NOT NULL,
            PRIMARY KEY (order_item_id, sku)
        )");
        MigrationSql::index($db, $isSqlite, 'order_item_waiting_skus', 'idx_oiws_store_sku', 'store_id, sku');
        MigrationSql::index($db, $isSqlite, 'order_item_waiting_skus', 'idx_oiws_order', 'order_id');

        // One transaction (SQLite: not one commit per row; 20 000 waiting lines took 40 s without).
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        $db->exec('UPDATE order_items SET backordered_qty = 0 WHERE backordered_qty > 0
            AND order_id IN (SELECT id FROM orders WHERE stock_restored = 1)');
        $lines = $db->query('SELECT oi.id, oi.order_id, oi.sku, oi.attrs, o.store_id FROM order_items oi JOIN orders o ON o.id = oi.order_id
            WHERE oi.backordered_qty > 0 AND o.stock_restored = 0')->fetchAll(PDO::FETCH_ASSOC);
        $insert = $db->prepare('INSERT INTO order_item_waiting_skus (order_item_id, sku, order_id, store_id) VALUES (?, ?, ?, ?)');
        $exists = $db->prepare('SELECT 1 FROM order_item_waiting_skus WHERE order_item_id = ? AND sku = ?');
        foreach ($lines as $line) {
            foreach (BackorderAllocation::waitingSkus($line) as $sku) {
                $exists->execute([(int)$line['id'], $sku]);
                if ($exists->fetchColumn() !== false) continue;
                $insert->execute([(int)$line['id'], $sku, (int)$line['order_id'], (string)$line['store_id']]);
            }
        }
        if ($own) $db->commit();
    }
};

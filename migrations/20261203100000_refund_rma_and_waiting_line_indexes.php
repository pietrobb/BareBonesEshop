<?php

// R71 (review round 30, medium 6): the admin return list reads, for every return, the item refunds awaiting their payout
// (ManualRefundPayout::awaitingForRma(): order_refunds by rma_id). Without an index on rma_id that scanned every refund of
// the store for each row (~28 s for the list at 58 000 refunds on MySQL).
// R72 (review round 31, medium 6): every stock increase looks for backordered/preordered order lines
// (BackorderAllocation::allocate()). Found through the store's orders, that read every order of the store (a 1000-row CSV
// import took 60 s on SQLite at 200 000 orders, holding the write lock); the waiting lines are few, read by this index.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        MigrationSql::index($db, $isSqlite, 'order_refunds', 'idx_order_refunds_rma', 'store_id, rma_id, status');
        MigrationSql::index($db, $isSqlite, 'order_items', 'idx_oi_backordered', 'backordered_qty, order_id');
    }
};

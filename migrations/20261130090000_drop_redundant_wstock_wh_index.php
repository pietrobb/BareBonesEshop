<?php

// R66 (review round 26, medium 4): UNIQUE(warehouse_id, sku) already serves every lookup by warehouse (and the foreign
// key). With idx_wstock_wh next to it, MariaDB planned "UPDATE warehouse_stock … WHERE warehouse_id = ? AND sku = ?" on a
// small table (a new shop with one warehouse) through idx_wstock_wh and locked every stock row of the warehouse: 28–34 of
// 180 checkouts deadlocked against each other, a feed or a CSV import. Without it the update locks its one row.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        if ($isSqlite) {
            $db->exec('DROP INDEX IF EXISTS idx_wstock_wh');
            return;
        }
        $indexes = $db->query("SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warehouse_stock'")->fetchAll(PDO::FETCH_ASSOC);
        $byName = [];
        foreach ($indexes as $row) $byName[(string)$row['INDEX_NAME']][(int)$row['SEQ_IN_INDEX']] = strtolower((string)$row['COLUMN_NAME']);
        if (!isset($byName['idx_wstock_wh'])) return;
        // Dropped only while another index starts with warehouse_id (the foreign key needs one).
        foreach ($byName as $name => $columns) {
            if ($name !== 'idx_wstock_wh' && ($columns[1] ?? '') === 'warehouse_id') {
                $db->exec('ALTER TABLE warehouse_stock DROP INDEX idx_wstock_wh');
                return;
            }
        }
    }
};

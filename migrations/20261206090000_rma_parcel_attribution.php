<?php

// R76 (review round 34, medium 1-4): a cash-on-delivery return belongs to the parcels its units came in. rma_items.paid_quantity:
// how many of the line's returned units came in a parcel delivered when the return was opened (its cash collected at the
// door: paid out); rma_item_parcels: the units of a parcel still on its way then, bound to it (capability review 810), paid
// out once it is delivered, set against the debt otherwise (ManualRefundPayout::paidPlaces(), unpaidQuantities()); the
// rest lowers what the order owes. NULL: not recorded (opened before this, or not cash on delivery).
// rma_requests.shipment_id: the refused parcel whose goods came back (the admin's "refused parcel returned",
// Rma::openRefusedParcel()); all its units unpaid.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $this->addColumnIfMissing($db, $isSqlite, 'rma_items', 'paid_quantity', 'INTEGER DEFAULT NULL');
        $this->addColumnIfMissing($db, $isSqlite, 'rma_requests', 'shipment_id', 'INTEGER DEFAULT NULL');
        $autoinc = $isSqlite ? '' : ' AUTO_INCREMENT';
        $db->exec("CREATE TABLE IF NOT EXISTS rma_item_parcels (
            id INTEGER PRIMARY KEY{$autoinc}, rma_item_id INTEGER NOT NULL, shipment_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL, UNIQUE(rma_item_id, shipment_id)
        )");
        MigrationSql::index($db, $isSqlite, 'rma_item_parcels', 'idx_rma_item_parcels_shipment', 'shipment_id');
    }

    private function addColumnIfMissing(PDO $db, bool $isSqlite, string $table, string $column, string $definition): void {
        if ($isSqlite) {
            $columns = array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
            if ($columns === [] || in_array($column, $columns, true)) return;
        } else {
            $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (?, ?)');
            $stmt->execute([$table, 'id', $column]);
            if ((int)$stmt->fetchColumn() !== 1) return;
        }
        $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
};

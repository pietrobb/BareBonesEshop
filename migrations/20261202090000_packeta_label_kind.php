<?php

// R68 (review round 27, low): what a Packeta label needs again later, kept with the label (shipping_labels):
//  - label_kind: "courier" (the home-delivery carrier's own label) or "packeta" (Packeta's label); a reprint fetches the
//    kind the label was created as (PacketaHomeShipping::labelKind()). Was: a reprint always asked for the carrier's.
//  - courier_number, courier_tracking: the parcel's number and tracking number in the carrier's system
//    (packetCourierNumberV2, PacketaApi::courierNumber()).
//  - carrier_status_code, carrier_returning: the last Packeta status polled (PacketaTracking): 9 "posted back" is not
//    final, so a parcel is polled until 7, 10 or 11, and each flagged status is reported once.
// NULL / 0 for labels created before; nothing else changes.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $columns = $isSqlite
            ? array_column($db->query('PRAGMA table_info(shipping_labels)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shipping_labels'")->fetchAll(PDO::FETCH_COLUMN);
        $add = [
            'label_kind' => $isSqlite ? 'TEXT NULL' : 'VARCHAR(20) NULL',
            'courier_number' => $isSqlite ? 'TEXT NULL' : 'VARCHAR(64) NULL',
            'courier_tracking' => $isSqlite ? 'TEXT NULL' : 'VARCHAR(100) NULL',
            'carrier_status_code' => 'INTEGER NULL',
            'carrier_returning' => 'SMALLINT NOT NULL DEFAULT 0',
        ];
        foreach ($add as $column => $type) {
            if (!in_array($column, $columns, true)) $db->exec("ALTER TABLE shipping_labels ADD COLUMN {$column} {$type}");
        }
        if (method_exists('Db', 'forgetSchema')) Db::forgetSchema($db);
    }
};

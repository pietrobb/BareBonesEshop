<?php

// Operator request 2026-12-18: a store that invoices in its own accounting system (stores.json "invoicing": "external")
// uploads the invoice PDF to the order and mails it to the customer from the admin; the shop issues none of its own.
// One row per uploaded PDF (file_path relative to invoice_storage_dir); sent_at: when it last reached the mail server.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $autoinc = $isSqlite ? '' : ' AUTO_INCREMENT';
        $text = $isSqlite ? 'TEXT' : 'VARCHAR(255)';
        $db->exec("CREATE TABLE IF NOT EXISTS order_uploaded_invoices (
            id INTEGER PRIMARY KEY{$autoinc}, store_id {$text} NOT NULL, order_id INTEGER NOT NULL,
            number {$text} NOT NULL, file_path {$text} NOT NULL, original_name {$text} NOT NULL DEFAULT '',
            size_bytes INTEGER NOT NULL DEFAULT 0, uploaded_by {$text} NOT NULL DEFAULT '',
            created_at {$text} NOT NULL, sent_at {$text} DEFAULT NULL, sent_to {$text} DEFAULT NULL
        )");
        MigrationSql::index($db, $isSqlite, 'order_uploaded_invoices', 'idx_order_uploaded_invoices_order', 'store_id, order_id');
    }
};

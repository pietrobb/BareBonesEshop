<?php

// R71 (review round 30, medium 3): a withdrawal statement of goods not delivered yet, on an order whose money the shop holds,
// e-mails the customer a link to give or confirm the refund's IBAN itself (no return opens for it while the goods are not
// delivered, and none ever opens when the merchant cancels). The hash of that link's token and when the IBAN was confirmed.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $columns = $isSqlite
            ? array_column($db->query('PRAGMA table_info(withdrawal_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_requests'")->fetchAll(PDO::FETCH_COLUMN);
        if ($columns === []) return;
        foreach (['iban_token' => $isSqlite ? 'TEXT NULL' : 'CHAR(64) NULL', 'iban_confirmed_at' => $isSqlite ? 'TEXT NULL' : 'DATETIME NULL'] as $column => $type) {
            if (!in_array($column, $columns, true)) $db->exec("ALTER TABLE withdrawal_requests ADD COLUMN {$column} {$type}");
        }
        if (method_exists('Db', 'forgetSchema')) Db::forgetSchema($db);
    }
};

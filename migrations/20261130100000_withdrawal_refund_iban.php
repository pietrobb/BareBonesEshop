<?php

// R66 (review round 26, medium 9): the IBAN a consumer gives on the withdrawal form of an order paid back by hand (bank
// transfer, cash on delivery), for the payout of the withdrawal's return (ManualRefundPayout). Handed over to the
// return the withdrawal opens (or the next one of the order) and cleared there; erased by GdprService unless the
// order's money is still owed.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $columns = $isSqlite
            ? array_column($db->query('PRAGMA table_info(withdrawal_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'withdrawal_requests'")->fetchAll(PDO::FETCH_COLUMN);
        if ($columns === []) return;
        if (!in_array('refund_iban', $columns, true)) $db->exec('ALTER TABLE withdrawal_requests ADD COLUMN refund_iban TEXT NULL');
        if (method_exists('Db', 'forgetSchema')) Db::forgetSchema($db);
    }
};

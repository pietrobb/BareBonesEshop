<?php

// R68 (review round 27, M7b/M7c/L1/L2/L6): where a return's refund IBAN came from (withdrawal_form, account, admin, link)
// and when the customer confirmed it through the e-mailed link (an IBAN typed on the public withdrawal form pays out only
// then), the hash of that link's token, and when an erasure ran over the return (the IBAN it kept goes with the payout).
// A withdrawal statement names the return opened for its lines and when an erasure ran over it.
return new class {
    public function up(PDO $db, bool $isSqlite): void {
        $columns = static function (string $table) use ($db, $isSqlite): array {
            return $isSqlite
                ? array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name')
                : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}'")->fetchAll(PDO::FETCH_COLUMN);
        };
        $stamp = $isSqlite ? 'TEXT NULL' : 'DATETIME NULL';
        $short = $isSqlite ? 'TEXT NULL' : 'VARCHAR(32) NULL';
        $hash = $isSqlite ? 'TEXT NULL' : 'CHAR(64) NULL';
        $rma = $columns('rma_requests');
        if ($rma !== []) {
            foreach (['iban_source' => $short, 'iban_confirmed_at' => $stamp, 'iban_token' => $hash, 'erased_at' => $stamp] as $column => $type) {
                if (!in_array($column, $rma, true)) $db->exec("ALTER TABLE rma_requests ADD COLUMN {$column} {$type}");
            }
            // Returns an erasure ran over before: their reason carries the erasure marker (GdprService::ERASURE_MARKER_PREFIX).
            $db->exec("UPDATE rma_requests SET erased_at = COALESCE(updated_at, created_at, CURRENT_TIMESTAMP) WHERE erased_at IS NULL AND reason LIKE '[erased per GDPR Art.17 at %'");
        }
        $withdrawals = $columns('withdrawal_requests');
        if ($withdrawals !== []) {
            foreach (['rma_id' => 'INTEGER NULL', 'erased_at' => $stamp] as $column => $type) {
                if (!in_array($column, $withdrawals, true)) $db->exec("ALTER TABLE withdrawal_requests ADD COLUMN {$column} {$type}");
            }
        }
        if (method_exists('Db', 'forgetSchema')) Db::forgetSchema($db);
    }
};

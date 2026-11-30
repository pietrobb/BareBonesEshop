<?php

// R66 (review round 26, low): 20261129130000_cod_fee_once set the seeded COD fee to 0 when ANY carrier cash on delivery
// goes with carries a COD surcharge. A carrier the merchant added (linked to COD, or COD left open to every carrier)
// with no surcharge then delivered cash on delivery for free. Where that is so, the fee that migration took away (still
// 0 and never saved in Admin → Payments) is set back to its seeded value: COD costs its fee there again, as before R65.
return new class {
    /** The seeded fixed fee of the COD method per provider scope (20260425071000 and 20261022230000). */
    private const SEEDED_FEE = ['default' => 120, 'cz' => 3900, 'hu' => 49000, 'pl' => 500];

    public function up(PDO $db, bool $isSqlite): void {
        $restore = $db->prepare("UPDATE payment_methods SET fixed_fee = ?
            WHERE store_id = ? AND code = 'cod' AND provider = 'manual' AND fixed_fee = 0 AND percent_fee_bps = 0
              AND (updated_at IS NULL OR updated_at = created_at)
              AND (
                  EXISTS (SELECT 1 FROM payment_method_shipping l JOIN shipping_methods m ON m.store_id = l.store_id AND m.code = l.shipping_method_code
                      WHERE l.store_id = ? AND l.method_code = 'cod'
                        AND (EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = l.store_id AND r.method_code = l.shipping_method_code AND r.cod_surcharge <= 0)
                          OR NOT EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = l.store_id AND r.method_code = l.shipping_method_code)))
                  OR (NOT EXISTS (SELECT 1 FROM payment_method_shipping l WHERE l.store_id = ? AND l.method_code = 'cod')
                      AND EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = ? AND r.cod_surcharge <= 0))
              )");
        foreach (self::SEEDED_FEE as $scope => $fee) $restore->execute([$fee, $scope, $scope, $scope, $scope]);
    }
};

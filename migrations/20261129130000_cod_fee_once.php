<?php

// R65 (review round 25, medium 9): the seeded price lists charged cash on delivery twice — the COD payment method's own
// fee and the carrier's COD surcharge on the shipping rate, which checkout adds to it (1.20 € + 1.50 € on GLS, in the
// Czech store 39 + 35 Kč). The carrier's surcharge stays, the payment method's seeded fee is set to 0 — only where the
// row is still as seeded (fee unchanged, never saved in Admin → Payments) and a COD carrier of its scope does carry a
// surcharge. A merchant's own fee is left alone.
return new class {
    /** The seeded fixed fee of the COD method per provider scope (20260425071000 and 20261022230000). */
    private const SEEDED_FEE = ['default' => 120, 'cz' => 3900, 'hu' => 49000, 'pl' => 500];

    public function up(PDO $db, bool $isSqlite): void {
        $reset = $db->prepare("UPDATE payment_methods SET fixed_fee = 0
            WHERE store_id = ? AND code = 'cod' AND provider = 'manual' AND fixed_fee = ? AND percent_fee_bps = 0
              AND (updated_at IS NULL OR updated_at = created_at)
              AND EXISTS (SELECT 1 FROM payment_method_shipping l JOIN shipping_rates r ON r.store_id = l.store_id AND r.method_code = l.shipping_method_code
                  WHERE l.store_id = ? AND l.method_code = 'cod' AND r.cod_surcharge > 0)");
        foreach (self::SEEDED_FEE as $scope => $fee) $reset->execute([$scope, $fee, $scope]);
    }
};

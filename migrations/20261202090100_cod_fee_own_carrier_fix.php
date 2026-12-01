<?php

// R68 (review round 27, low L3): 20261130110000_cod_fee_own_carrier set the seeded COD fee back (the double fee
// 20261129130000_cod_fee_once removed) for any carrier linked to cash on delivery with a rate without a COD surcharge:
// also an inactive method or rate, a method that does not take cash on delivery, and in-store pickup. The released
// migration stays as it is; this one sets the fee to 0 again only where that migration restored it wrongly: the fee is
// still the seeded one and was never saved in Admin → Payments, cod_fee_once's condition holds (an active COD carrier
// with a surcharge is linked), and no active carrier that takes cash on delivery (not in-store pickup) delivers it without
// a surcharge. Run again it changes nothing (the fee is 0 then).
return new class {
    /** The seeded fixed fee of the COD method per provider scope (20260425071000 and 20261022230000). */
    private const SEEDED_FEE = ['default' => 120, 'cz' => 3900, 'hu' => 49000, 'pl' => 500];

    public function up(PDO $db, bool $isSqlite): void {
        $columns = $isSqlite
            ? array_column($db->query('PRAGMA table_info(shipping_methods)')->fetchAll(PDO::FETCH_ASSOC), 'name')
            : $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'shipping_methods'")->fetchAll(PDO::FETCH_COLUMN);
        if ($columns === [] || !in_array('store_id', $columns, true)) return;
        $notPickup = "m.carrier <> 'pickup'"
            . (in_array('adapter_class', $columns, true) ? " AND COALESCE(m.adapter_class, '') <> 'PersonalPickup'" : '')
            . (in_array('service_type', $columns, true) ? " AND COALESCE(m.service_type, '') NOT IN ('pickup', 'store_pickup')" : '');
        $takesCod = in_array('supports_cod', $columns, true) ? ' AND m.supports_cod = 1' : '';
        $carrier = "SELECT 1 FROM payment_method_shipping l JOIN shipping_methods m ON m.store_id = l.store_id AND m.code = l.shipping_method_code
            WHERE l.store_id = ? AND l.method_code = 'cod' AND m.active = 1{$takesCod} AND {$notPickup}";
        $reset = $db->prepare("UPDATE payment_methods SET fixed_fee = 0
            WHERE store_id = ? AND code = 'cod' AND provider = 'manual' AND fixed_fee = ? AND percent_fee_bps = 0
              AND (updated_at IS NULL OR updated_at = created_at)
              AND EXISTS ({$carrier} AND EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = l.store_id AND r.method_code = l.shipping_method_code
                  AND r.active = 1 AND r.cod_surcharge > 0))
              AND NOT EXISTS ({$carrier} AND (EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = l.store_id AND r.method_code = l.shipping_method_code
                  AND r.active = 1 AND r.cod_surcharge <= 0)
                  OR NOT EXISTS (SELECT 1 FROM shipping_rates r WHERE r.store_id = l.store_id AND r.method_code = l.shipping_method_code AND r.active = 1)))");
        foreach (self::SEEDED_FEE as $scope => $fee) $reset->execute([$scope, $fee, $scope, $scope]);
    }
};

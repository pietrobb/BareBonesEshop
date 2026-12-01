<?php

// Packeta home delivery (PacketaHomeShipping, docs/PACKETA.md "Home delivery"): every price list with the Packeta
// pick-up point method gets the method "packeta_home", INACTIVE, so nothing changes in checkout until the merchant
// reviews its prices and turns it on in Admin → Shipping. Its rates start as a copy of the list's Packeta rates (the
// EUR list also AT, HU, PL and DE, which Packeta delivers to the address); cash on delivery goes with it wherever it
// goes with Packeta. A list that already has the method or its rates is left alone.
return new class {
    /** EUR list: Packeta's built-in tiers for the neighbouring countries (PacketaShipping::fallbackRate()), in cents. */
    private const DEFAULT_NEAR_EU = [
        ['AT', 0, 5000, 799], ['AT', 5001, 10000, 1099], ['HU', 0, 5000, 799], ['HU', 5001, 10000, 1099],
        ['PL', 0, 5000, 799], ['PL', 5001, 10000, 1099], ['DE', 0, 5000, 899], ['DE', 5001, 10000, 1299],
    ];

    public function up(PDO $db, bool $isSqlite): void {
        $insertIgnore = $isSqlite ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $scopes = $db->query("SELECT store_id FROM shipping_methods m WHERE code = 'packeta'
            AND NOT EXISTS (SELECT 1 FROM shipping_methods h WHERE h.store_id = m.store_id AND h.code = 'packeta_home')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($scopes as $scope) {
            $ownsTransaction = !$db->inTransaction();
            if ($ownsTransaction) $db->beginTransaction();
            try {
                $this->seedScope($db, (string)$scope, $insertIgnore);
                if ($ownsTransaction) $db->commit();
            } catch (Throwable $e) {
                if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
                throw $e;
            }
        }
    }

    private function seedScope(PDO $db, string $scope, string $insertIgnore): void {
        $db->prepare("{$insertIgnore} INTO shipping_methods
            (store_id, code, carrier, name, description, adapter_class, service_type, supports_cod, supports_pickup, free_above, free_from_qty, max_weight_g, max_volume_cm3, active, sort_order)
            SELECT store_id, 'packeta_home', 'packeta_home', 'Packeta — doručenie domov', '', 'PacketaHomeShipping', 'parcel', supports_cod, 0, free_above, free_from_qty, max_weight_g, max_volume_cm3, 0, sort_order + 1
            FROM shipping_methods WHERE store_id = ? AND code = 'packeta'")->execute([$scope]);

        $rated = $db->prepare("SELECT 1 FROM shipping_rates WHERE store_id = ? AND method_code = 'packeta_home' LIMIT 1");
        $rated->execute([$scope]);
        if ($rated->fetchColumn() === false) {
            $db->prepare("INSERT INTO shipping_rates
                (store_id, method_code, carrier, country, zone_code, weight_from_g, weight_to_g, volume_to_cm3, price, cod_surcharge, delivery_days, active, sort_order)
                SELECT store_id, 'packeta_home', 'packeta_home', country, zone_code, weight_from_g, weight_to_g, volume_to_cm3, price, cod_surcharge, delivery_days, active, sort_order
                FROM shipping_rates WHERE store_id = ? AND method_code = 'packeta'")->execute([$scope]);
            if ($scope === 'default') $this->seedNearEu($db);
        }

        $db->prepare("{$insertIgnore} INTO payment_method_shipping (store_id, method_code, shipping_method_code)
            SELECT store_id, method_code, 'packeta_home' FROM payment_method_shipping WHERE store_id = ? AND shipping_method_code = 'packeta'")->execute([$scope]);
    }

    /** The EUR list's neighbouring countries, where its zone for them exists and no Packeta rate of its own is set. */
    private function seedNearEu(PDO $db): void {
        $zone = $db->prepare("SELECT zone_code FROM shipping_zone_countries WHERE store_id = 'default' AND country = ? ORDER BY id LIMIT 1");
        $own = $db->prepare("SELECT 1 FROM shipping_rates WHERE store_id = 'default' AND method_code = 'packeta_home' AND country = ? LIMIT 1");
        $insert = $db->prepare("INSERT INTO shipping_rates
            (store_id, method_code, carrier, country, zone_code, weight_from_g, weight_to_g, price, cod_surcharge, delivery_days, sort_order)
            VALUES ('default', 'packeta_home', 'packeta_home', ?, ?, ?, ?, ?, 100, '2-4', ?)");
        $sort = 80;
        $seeded = [];
        foreach (self::DEFAULT_NEAR_EU as [$country, $from, $to, $price]) {
            $sort++;
            if (!isset($seeded[$country])) {
                $own->execute([$country]);
                if ($own->fetchColumn() !== false) continue;
            }
            $zone->execute([$country]);
            $zoneCode = $zone->fetchColumn();
            if ($zoneCode === false) continue;
            $insert->execute([$country, (string)$zoneCode, $from, $to, $price, $sort]);
            $seeded[$country] = true;
        }
    }
};

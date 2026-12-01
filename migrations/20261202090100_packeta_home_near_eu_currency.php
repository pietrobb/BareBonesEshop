<?php

// R68 (review round 27, low): 20261201090000_packeta_home_delivery seeded AT, HU, PL and DE home-delivery rates into the
// "default" price list as EUR cents (7,99 € …), assuming that list is in EUR. A shop whose default store sells in another
// currency got 799 = 7,99 Kč / 7,99 Ft / 7,99 zł. Released migrations do not change: this one removes exactly those
// seeded rows (same country, weights, price, COD surcharge 100, delivery days "2-4") where the default store's currency is
// not EUR and the home-delivery method is still inactive, i.e. not reviewed and turned on. A rate the merchant changed,
// or a list whose method is on, is left alone; Admin → Shipping prices the countries in the list's currency.
return new class {
    /** The rows 20261201090000 seeded: country, weight from, weight to, price (EUR cents). */
    private const SEEDED = [
        ['AT', 0, 5000, 799], ['AT', 5001, 10000, 1099], ['HU', 0, 5000, 799], ['HU', 5001, 10000, 1099],
        ['PL', 0, 5000, 799], ['PL', 5001, 10000, 1099], ['DE', 0, 5000, 899], ['DE', 5001, 10000, 1299],
    ];

    public function up(PDO $db, bool $isSqlite): void {
        $currency = $this->defaultCurrency();
        if ($currency === null || $currency === 'EUR') return;
        $method = $db->query("SELECT active FROM shipping_methods WHERE store_id = 'default' AND code = 'packeta_home'")->fetchColumn();
        if ($method === false || (int)$method !== 0) return;
        $delete = $db->prepare("DELETE FROM shipping_rates WHERE store_id = 'default' AND method_code = 'packeta_home' AND carrier = 'packeta_home'
            AND country = ? AND weight_from_g = ? AND weight_to_g = ? AND price = ? AND cod_surcharge = 100 AND delivery_days = '2-4'");
        foreach (self::SEEDED as $row) $delete->execute($row);
    }

    /** Currency of the store owning the "default" price list (stores.json), upper case; null when it cannot be read. */
    private function defaultCurrency(): ?string {
        if (!class_exists('Bootstrap') || !method_exists('Bootstrap', 'stores')) return null;
        try {
            $stores = Bootstrap::stores();
        } catch (Throwable $e) {
            return null;
        }
        $store = $stores['stores']['default'] ?? null;
        $currency = is_array($store) ? (string)($store['currency'] ?? '') : '';
        if ($currency === '') $currency = (string)($stores['default_currency'] ?? '');
        return preg_match('/^[A-Za-z]{3}$/', $currency) ? strtoupper($currency) : null;
    }
};

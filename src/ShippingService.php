<?php
/**
 * BareBones Shop — ShippingService
 * Orchestrates multi-carrier rate aggregation, label generation, and tracking webhooks.
 *
 * Pricing algorithm:
 *  1. Query shipping_rates DB for carrier+country+weight match (tiered)
 *  2. Apply free_shipping threshold per adapter
 *  3. If no DB rate → adapter hardcoded fallback, only for carriers the store has no shipping method of
 *  4. If adapter returns nothing → legacy Shipping::calculate() JSON fallback
 *
 * Example: 2 kg parcel to SK, subtotal 45 EUR (< 50 EUR free threshold)
 *   Packeta DB lookup → match weight tier 0-2000g SK → 299 cents = 2.99 EUR
 *   + COD surcharge 100 cents = 3.99 EUR total if COD
 */
class ShippingService
{
    /** @var ShippingAdapter[] */
    private static array $adapters = [];

    /**
     * The order fields a carrier's generateLabel() receives: what a parcel needs (recipient, address, amounts, the
     * label's parcel and pickup point). Not the whole row (R17): no IP address, customer account, payment or ERP data.
     */
    public const LABEL_ORDER_FIELDS = [
        'id', 'order_number', 'store_id', 'status', 'customer_name', 'customer_email', 'customer_phone', 'shipping_addr',
        'payment_method', 'subtotal', 'shipping_cost', 'total', 'currency', 'locale', 'shipping_method', 'shipping_zone',
        'shipping_weight_g', 'created_at', 'pickup_point_id', 'cod_amount', 'label_sequence', 'shipment_id',
        // The labelled parcel: its goods value (minor units), weight in grams (0 = unknown) and the order's parcel count.
        'parcel_value', 'parcel_weight_g', 'parcel_count',
    ];

    /** Country names in their own language, so the list reads the same in every storefront locale. */
    private const COUNTRY_NAMES = [
        'AT' => 'Österreich', 'BE' => 'België / Belgique', 'BG' => 'България', 'CH' => 'Schweiz / Suisse', 'CY' => 'Κύπρος',
        'CZ' => 'Česko', 'DE' => 'Deutschland', 'DK' => 'Danmark', 'EE' => 'Eesti', 'ES' => 'España', 'FI' => 'Suomi',
        'FR' => 'France', 'GB' => 'United Kingdom', 'GR' => 'Ελλάδα', 'HR' => 'Hrvatska', 'HU' => 'Magyarország',
        'IE' => 'Ireland', 'IS' => 'Ísland', 'IT' => 'Italia', 'LI' => 'Liechtenstein', 'LT' => 'Lietuva',
        'LU' => 'Luxembourg', 'LV' => 'Latvija', 'MT' => 'Malta', 'NL' => 'Nederland', 'NO' => 'Norge', 'PL' => 'Polska',
        'PT' => 'Portugal', 'RO' => 'România', 'SE' => 'Sverige', 'SI' => 'Slovenija', 'SK' => 'Slovensko',
        'UA' => 'Україна', 'US' => 'United States',
    ];

    /** R19: English names for documents printed in English (an EN delivery note said "Slovensko"). */
    private const COUNTRY_NAMES_EN = [
        'AT' => 'Austria', 'BE' => 'Belgium', 'BG' => 'Bulgaria', 'CH' => 'Switzerland', 'CY' => 'Cyprus',
        'CZ' => 'Czechia', 'DE' => 'Germany', 'DK' => 'Denmark', 'EE' => 'Estonia', 'ES' => 'Spain', 'FI' => 'Finland',
        'FR' => 'France', 'GB' => 'United Kingdom', 'GR' => 'Greece', 'HR' => 'Croatia', 'HU' => 'Hungary',
        'IE' => 'Ireland', 'IS' => 'Iceland', 'IT' => 'Italy', 'LI' => 'Liechtenstein', 'LT' => 'Lithuania',
        'LU' => 'Luxembourg', 'LV' => 'Latvia', 'MT' => 'Malta', 'NL' => 'Netherlands', 'NO' => 'Norway', 'PL' => 'Poland',
        'PT' => 'Portugal', 'RO' => 'Romania', 'SE' => 'Sweden', 'SI' => 'Slovenia', 'SK' => 'Slovakia',
        'UA' => 'Ukraine', 'US' => 'United States',
    ];

    /**
     * Countries the checkout offers: the store's database shipping zones plus the shipping.json
     * zones, as code => name sorted by code. Wildcard zones name no country; with nothing
     * configured the historical default list is kept.
     * @return array<string,string>
     */
    public static function destinationCountries(): array
    {
        $codes = Shipping::zoneCountries();
        if (self::hasDatabasePricing()) {
            $stmt = Db::get()->prepare("SELECT DISTINCT country FROM shipping_zone_countries WHERE store_id = :store");
            $stmt->execute([':store' => StoreContext::current()->providerId()]);
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $code) {
                if (preg_match('/^[A-Za-z]{2}$/', (string)$code)) $codes[] = strtoupper((string)$code);
            }
        }
        $codes = array_unique($codes) ?: ['SK', 'CZ', 'DE', 'AT', 'HU', 'PL'];
        sort($codes);
        $countries = [];
        foreach ($codes as $code) $countries[$code] = self::countryName($code);
        return $countries;
    }

    /**
     * R31: countries a billing address may be in. A buyer is invoiced wherever they are registered, not only where the
     * store delivers, so this is every named country plus the delivery countries, as code => name sorted by code.
     * @return array<string,string>
     */
    public static function billingCountries(): array
    {
        $countries = self::COUNTRY_NAMES + self::destinationCountries();
        ksort($countries);
        return $countries;
    }

    /**
     * R65 (review round 25, low UX): code => name sorted by name for a country picker (the checkout listed them by ISO
     * code: Österreich first, Česko between CH and DE). Accents sort with their letter (Č after C, Ö with O).
     * @param array<string,string> $countries
     * @return array<string,string>
     */
    public static function sortedByName(array $countries, ?string $locale = null): array
    {
        $collator = class_exists(\Collator::class) ? new \Collator($locale ?? I18n::locale()) : null;
        $key = static function (string $name): string {
            $plain = class_exists(\Normalizer::class) ? (string)preg_replace('/\p{Mn}+/u', '', (string)\Normalizer::normalize($name, \Normalizer::FORM_D)) : $name;
            return mb_strtolower($plain, 'UTF-8');
        };
        uksort($countries, static function (string $a, string $b) use ($countries, $collator, $key): int {
            $order = $collator !== null ? (int)$collator->compare($countries[$a], $countries[$b]) : strcmp($key($countries[$a]), $key($countries[$b]));
            return $order !== 0 ? $order : strcmp($a, $b);
        });
        return $countries;
    }

    /** A country's name in its own language ("Slovensko"); an unlisted code stays the code. */
    public static function countryName(string $code): string
    {
        $code = strtoupper(trim($code));
        return self::COUNTRY_NAMES[$code] ?? $code;
    }

    /** A country's name on a document in $locale: English in English, otherwise the name in the country's own language. */
    public static function countryNameIn(string $code, string $locale): string
    {
        $code = strtoupper(trim($code));
        if ($locale === 'en' && isset(self::COUNTRY_NAMES_EN[$code])) return self::COUNTRY_NAMES_EN[$code];
        return self::countryName($code);
    }

    /** Override adapters for testing */
    public static function setAdapters(array $adapters): void
    {
        self::$adapters = $adapters;
    }

    /**
     * Aggregate shipping rates from all registered carrier adapters.
     * Falls back to legacy Shipping::calculate() for methods not covered by adapters.
     *
     * @param string $country   ISO country code
     * @param int    $weightG   Total weight in grams
     * @param int    $subtotal  Cart subtotal in cents
     * @param bool   $cod       Customer wants COD
     * @param ?string $currency Currency charged (the cart's); null = the store's
     * @return array[] List of all available rate options (from all carriers)
     */
    public static function calculateRates(
        string $country,
        int    $weightG,
        int    $subtotal = 0,
        bool   $cod = false,
        int    $volumeCm3 = 0,
        int    $physicalQty = 0,
        ?string $currency = null
    ): array {
        $country = strtoupper(trim($country ?: 'SK'));
        $weightG = max(0, $weightG);
        $subtotal = max(0, $subtotal);
        $volumeCm3 = max(0, $volumeCm3);
        $physicalQty = max(0, $physicalQty);

        $configured = [];
        if (self::hasDatabasePricing() && StoreContext::current()->usesProviderPrices($currency)) {
            $dbRates = self::databaseRates($country, $weightG, $subtotal, $cod, $volumeCm3);
            if (!empty($dbRates)) {
                // R18: the shipping.json delivery methods stay orderable next to the store's own rates.
                $dbCodes = array_map(static fn(array $r): string => (string)($r['method_code'] ?? ''), $dbRates);
                $legacy = self::legacyRates($country, $weightG, $subtotal, strtoupper($currency ?? StoreContext::current()->currency()), $dbCodes);
                $offered = self::withoutUndeliverableRates(self::withoutUnlistedPointRates(array_merge($dbRates, $legacy), $country), $country, $weightG, $cod);
                return self::applyFreeShippingRules($offered, $subtotal, $physicalQty);
            }
        }
        // R35: the merchant's method settings (active, weight limit, zones, COD) hold in every charge currency. In the price
        // lists' currency the store's own rates are the offer; in another one the carrier's built-in tiers apply (R8),
        // but only where one of its methods allows this country, weight, volume and cash on delivery.
        $refusedMethods = [];
        if (self::hasDatabasePricing()) {
            $configured = self::configuredCarriers();
            if (!StoreContext::current()->usesProviderPrices($currency)) {
                $configured = array_values(array_diff($configured, self::allowedCarriers($country, $weightG, $volumeCm3, $cod)));
                // R39 (low): one allowed method let in its carrier's every built-in rate: with "packeta_box" active, the
                // inactive "packeta" (home delivery) was offered at Packeta's built-in price. A built-in rate under the
                // code of a method set up here passes only when that method itself is allowed (not its carrier).
                $refusedMethods = array_values(array_diff(self::configuredMethodCodes(), self::allowedCarriers($country, $weightG, $volumeCm3, $cod, true)));
            }
        }

        $adapters = self::resolveAdapters();
        // Amounts (subtotal, free-shipping thresholds, returned prices) are minor units of the charged currency.
        $currency = strtoupper($currency ?? StoreContext::current()->currency());
        $params   = compact('country', 'weightG', 'subtotal', 'cod', 'currency');
        $params['weight_g'] = $weightG;
        $params['volume_cm3'] = $volumeCm3;

        $rates = [];
        $coveredCarriers = [];

        foreach ($adapters as $providerCode => $adapter) {
            if (is_int($providerCode)) $providerCode = $adapter->carrierId();
            // R35 (medium 2): a carrier the merchant set up as a shipping method goes only where, up to the weight and
            // while active as set there; its built-in prices offered Packeta for 24 kg (10 kg limit) and to Austria.
            if (in_array($adapter->carrierId(), $configured, true)) continue;
            try {
                $adapterRates = $adapter->getRates($params);
            } catch (\Throwable $e) {
                // One carrier outage (HTTP 5xx, timeout, bad config) must not take checkout down for the others.
                Logger::warning('shipping.rates_adapter_failed', ['carrier' => (string)$providerCode, 'exception_type' => get_class($e)]);
                IncidentMonitor::report('shipping.rates_adapter_failed', 'shipping', 'warning', ['exception' => $e]);
                continue;
            }
            if (!empty($adapterRates)) {
                foreach ($adapterRates as $rate) {
                    $rate['provider'] = (string)$providerCode;
                    $rate['method_code'] = $rate['method_code'] ?? $rate['carrier'] ?? $adapter->carrierId();
                    $rate['key'] = $rate['key'] ?? $rate['method_code'];
                    if (in_array((string)$rate['method_code'], $refusedMethods, true)) continue;
                    // R38 (low): an adapter's COD surcharge comes apart from its price (ShippingAdapter::getRates()), and
                    // checkout bills only one carried inside the price (a database rate's base_price + cod_surcharge): the
                    // built-in carriers' surcharge was never charged. It is carried the same way now.
                    $surcharge = max(0, (int)($rate['cod_surcharge'] ?? 0));
                    if ($cod && $surcharge > 0 && !array_key_exists('base_price', $rate)) {
                        $rate['base_price'] = max(0, (int)($rate['price'] ?? 0));
                        $rate['price'] = $rate['base_price'] + $surcharge;
                    }
                    $rates[] = $rate;
                }
                $coveredCarriers[] = $adapter->carrierId();
            }
        }

        $rates = array_merge($rates, self::legacyRates($country, $weightG, $subtotal, $currency, $coveredCarriers));

        $offered = self::withoutUndeliverableRates(self::withoutUnlistedPointRates($rates, $country), $country, $weightG, $cod);
        return self::applyFreeShippingRules($offered, $subtotal, $physicalQty);
    }

    /**
     * A rate whose carrier cannot take this parcel to $country is not offered (optional deliversTo(), Packeta home
     * delivery: no carrier set for the country, over the carrier's weight, or cash on delivery it does not take). Also
     * the store's own rates of that carrier.
     */
    private static function withoutUndeliverableRates(array $rates, string $country, int $weightG, bool $cod): array
    {
        $adapters = [];
        foreach (self::resolveAdapters() as $adapter) $adapters[$adapter->carrierId()] = $adapter;
        return array_values(array_filter($rates, static function (array $rate) use ($adapters, $country, $weightG, $cod): bool {
            $adapter = $adapters[(string)($rate['carrier'] ?? '')] ?? null;
            return $adapter === null || !method_exists($adapter, 'deliversTo') || $adapter->deliversTo($country, $weightG, $cod) === true;
        }));
    }

    /**
     * Why the carrier of $rate refuses this order at checkout (an i18n key), or null (optional checkoutError(): Packeta
     * home delivery needs the recipient's phone). R68 (review round 27, medium 2): $address (street, city, name, email) is
     * checked too: Packeta takes street and city of at most 32 characters.
     */
    public static function checkoutError(array $rate, string $country, string $phone, array $address = []): ?string
    {
        foreach (self::resolveAdapters() as $adapter) {
            if ($adapter->carrierId() !== (string)($rate['carrier'] ?? '')) continue;
            return method_exists($adapter, 'checkoutError') ? $adapter->checkoutError(strtoupper(trim($country)), $phone, $address) : null;
        }
        return null;
    }

    /**
     * R65 (#688): a rate that needs a pick-up point whose carrier never stored the country's point list (Packeta
     * without SHIP_PACKETA_API_KEY and its feed cron) cannot be ordered, so it is not offered. Was: the fresh bookshop
     * listed Packeta first and its checkout always ended in "no pick-up points for this address".
     */
    private static function withoutUnlistedPointRates(array $rates, string $country): array
    {
        return array_values(array_filter($rates, static function (array $rate) use ($country): bool {
            $adapter = self::pickupAdapter($rate);
            if ($adapter === null || !method_exists($adapter, 'pickupPointsListed') || $adapter->pickupPointsListed($country)) return true;
            return !self::pointRequired($rate, $adapter);
        }));
    }

    /**
     * The shipping.json delivery methods (standard, express) a country can get, except those already quoted under
     * the same code. shipping.json prices are in its own "currency" (EUR when absent) and are never quoted to a store
     * in another one.
     *
     * @param list<string> $covered method codes already quoted
     */
    private static function legacyRates(string $country, int $weightG, int $subtotal, string $currency, array $covered): array
    {
        $rates = [];
        $legacyMethods = Shipping::currency() === $currency ? Shipping::CHECKOUT_METHODS : [];
        foreach ($legacyMethods as $method) {
            if (in_array($method, $covered, true)) continue;

            $cost = Shipping::calculate($method, $country, $weightG, $subtotal);
            if ($cost >= 0) { // -1 means "not available for zone"
                $cfg = self::legacyMethodConfig($method);
                $jsonCfg = Shipping::methodConfig($method) ?? [];
                // shipping.json names the method per language; the hardcoded English label is the last resort.
                $names = is_array($jsonCfg['name'] ?? null) ? $jsonCfg['name'] : [];
                $name = $names[I18n::locale()] ?? $names['en'] ?? (is_string($jsonCfg['name'] ?? null) ? $jsonCfg['name'] : null);
                if (is_string($name) && trim($name) !== '') $cfg['label'] = $name;
                if (isset($jsonCfg['delivery_days'])) $cfg['delivery_days'] = (string)$jsonCfg['delivery_days'];
                $rates[] = [
                    'key'           => $method,
                    'method_code'   => $method,
                    'carrier'       => $method,
                    'provider'      => 'legacy',
                    'label'         => $cfg['label'] ?? ucfirst($method),
                    'price'         => $cost,
                    'cod_surcharge' => 0,
                    'delivery_days' => $cfg['delivery_days'] ?? '',
                    'cod'           => false,
                    'free_above'    => isset($jsonCfg['free_above']) ? (int)$jsonCfg['free_above'] : null,
                    'free_from_qty' => isset($jsonCfg['free_from_qty']) ? (int)$jsonCfg['free_from_qty'] : null,
                ];
            }
        }
        return $rates;
    }

    /**
     * R69 (review round 28, medium 3/4): the price of the cheapest standard delivery among $rates (calculated without cash
     * on delivery): a carrier's delivery or pick-up point, not collection in the store. Null when there is none.
     */
    public static function cheapestStandardPrice(array $rates): ?int
    {
        $cheapest = null;
        foreach ($rates as $rate) {
            $code = (string)($rate['method_code'] ?? $rate['key'] ?? '');
            if (($rate['carrier'] ?? '') === 'pickup' || ($rate['service_type'] ?? '') === 'store_pickup' || self::isPickupMethod($code)) continue;
            $price = max(0, (int)($rate['base_price'] ?? $rate['price'] ?? 0));
            $cheapest = $cheapest === null ? $price : min($cheapest, $price);
        }
        return $cheapest;
    }

    public static function selectRate(
        string $methodCode,
        string $country,
        int $weightG,
        int $subtotal = 0,
        bool $cod = false,
        int $volumeCm3 = 0,
        int $physicalQty = 0,
        ?string $currency = null
    ): ?array {
        foreach (self::calculateRates($country, $weightG, $subtotal, $cod, $volumeCm3, $physicalQty, $currency) as $rate) {
            if (($rate['method_code'] ?? $rate['key'] ?? '') === $methodCode) {
                return $rate;
            }
        }
        return null;
    }

    /**
     * Generate a shipping label for an order and store it in shipping_labels.
     *
     * @param int    $orderId
     * @param string $carrierId  e.g. 'packeta', 'gls', 'pickup'
     * @return array {awb, label_data, carrier}
     * @throws \RuntimeException if carrier not found or API error
     */
    public static function generateLabel(int $orderId, string $carrierId, ?int $shipmentId = null): array
    {
        StoreContext::current()->assertPermission('shipping');
        $db = Db::get();
        $store = StoreContext::current()->id();
        $perShipment = Db::hasColumn('shipping_labels', 'shipment_id');
        if ($shipmentId !== null && !$perShipment) throw new \RuntimeException('Run php cli/migrate.php: labels per shipment need migration 20261101130000');
        $shipmentFilter = $shipmentId !== null ? ' AND shipment_id = :shipment' : '';
        $params = [':order_id' => $orderId, ':carrier' => $carrierId, ':store' => $store] + ($shipmentId !== null ? [':shipment' => $shipmentId] : []);
        $existing = $db->prepare("SELECT awb, label_data, carrier" . ($perShipment ? ', cod_amount' : '') . " FROM shipping_labels
            WHERE order_id = :order_id AND carrier = :carrier AND store_id = :store AND status != 'cancelled'{$shipmentFilter} ORDER BY id DESC LIMIT 1");
        $existing->execute($params);
        $label = $existing->fetch(\PDO::FETCH_ASSOC);
        if ($label) return $label;

        $adapter = self::findAdapter($carrierId);
        $order = self::labelOrder($orderId, $carrierId, $shipmentId, $adapter);
        // T9: the carrier API is called with no transaction open. Inside one, a slow carrier held the order lock (on
        // SQLite the whole database) for its timeout, and a rollback after it answered lost a label that exists.
        if ($db->inTransaction()) throw new \LogicException('ShippingService::generateLabel calls the carrier and must run outside a transaction');
        $result = $adapter->generateLabel(array_intersect_key($order, array_flip(self::LABEL_ORDER_FIELDS)));

        $db->beginTransaction();
        try {
            Orders::lockWithin($orderId);
            // Another request labelled the same parcel at this carrier meanwhile: keep that label (the carrier got the
            // same label_sequence reference from both).
            $existing->execute($params);
            $concurrent = $existing->fetch(\PDO::FETCH_ASSOC);
            if ($concurrent) {
                $db->commit();
                // A carrier without an idempotency key (Packeta) created a second parcel: it is cancelled at the carrier.
                if ((string)$concurrent['awb'] !== (string)$result['awb']) self::voidAtCarrier($carrierId, (string)$result['awb'], $orderId);
                return $concurrent;
            }
            // The parcel, or the whole order (R23), was cancelled while the carrier answered: the label is voided at the
            // carrier (after the commit, the carrier is not called under the lock) instead of being recorded as active.
            $parcelCancelled = false;
            if ($shipmentId !== null) {
                $status = $db->prepare("SELECT status FROM shipments WHERE id = :id AND order_id = :order AND store_id = :store");
                $status->execute([':id' => $shipmentId, ':order' => $orderId, ':store' => $store]);
                $parcelCancelled = $status->fetchColumn() === 'cancelled';
            }
            if ($parcelCancelled || (string)(Orders::byId($orderId)['status'] ?? '') === 'cancelled') {
                $db->commit();
                $voided = self::voidAtCarrier($carrierId, (string)$result['awb'], $orderId, $parcelCancelled ? 'error' : 'critical');
                $db->prepare("INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data" . ($perShipment ? ', shipment_id, cod_amount' : '') . ")
                    VALUES (:order_id, :store, :carrier, :awb, :status, ''" . ($perShipment ? ', :shipment_id, 0' : '') . ")")->execute([
                    ':order_id' => $orderId, ':store' => $store, ':carrier' => $carrierId, ':awb' => $result['awb'],
                    ':status' => $voided ? 'cancelled' : 'created',
                ] + ($perShipment ? [':shipment_id' => $shipmentId] : []));
                throw new \RuntimeException($parcelCancelled ? "Shipment {$shipmentId} was cancelled while its label was created" : "Order {$orderId} was cancelled while its label was created");
            }
            // A label of another parcel took the cash on delivery while the carrier answered: the carrier collects what
            // this label carries, so it is recorded as sent and the double collection is reported for the merchant.
            if ($order['cod_amount'] > 0) {
                $codNow = $shipmentId !== null ? (self::parcelCodAmount($order, $shipmentId) ?? 0) : self::labelCodAmount($order);
                if ($codNow !== $order['cod_amount']) {
                    IncidentMonitor::report('shipping.cod_twice', 'shipping', 'critical', ['order_id' => $orderId, 'awb' => (string)$result['awb']]);
                }
            }
            self::recordLabel($db, $order, $orderId, $carrierId, $shipmentId, $perShipment, $result);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        return $result + ['cod_amount' => $order['cod_amount']];
    }

    /**
     * The order as a carrier label sees it (LABEL_ORDER_FIELDS are taken from it): the pick-up point, the cash on delivery
     * of this parcel, the label sequence, the recipient address, and the parcel's goods value, weight and parcel count.
     */
    private static function labelOrder(int $orderId, string $carrierId, ?int $shipmentId, ShippingAdapter $adapter): array
    {
        $order = self::fetchOrder($orderId);
        $parcels = array_values(array_filter(Fulfillment::shipments($orderId), static fn(array $s): bool => ($s['status'] ?? '') !== 'cancelled'));
        if ($shipmentId !== null) {
            $parcel = array_values(array_filter(Fulfillment::shipments($orderId), static fn(array $s): bool => (int)$s['id'] === $shipmentId))[0] ?? null;
            if ($parcel === null) throw new \RuntimeException("Shipment {$shipmentId} does not belong to order {$orderId}");
            if (($parcel['status'] ?? '') === 'cancelled') throw new \RuntimeException("Shipment {$shipmentId} is cancelled");
        }
        $snapshot = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true);
        $order['pickup_point_id'] = (string)($snapshot['pickup_point']['id'] ?? '');
        $order['cod_amount'] = $shipmentId !== null ? (self::parcelCodAmount($order, $shipmentId) ?? 0) : self::labelCodAmount($order);
        // A carrier that cannot collect would deliver it as prepaid (in-store pickup is paid at the counter).
        if ($order['cod_amount'] > 0 && $adapter instanceof ShippingLifecycleAdapter && !$adapter->supportsCOD()) {
            throw new \RuntimeException("Shipping carrier does not support cash on delivery: {$carrierId}");
        }
        // Labels cancelled earlier: a new label is a new carrier request, not a replay of the cancelled one. Counted per
        // parcel: the carrier's idempotency key names the parcel (R14: two parcels labelled at once got one AWB).
        $shipmentFilter = $shipmentId !== null ? ' AND shipment_id = :shipment' : '';
        $cancelled = Db::get()->prepare("SELECT COUNT(*) FROM shipping_labels WHERE order_id = :order_id AND carrier = :carrier AND store_id = :store{$shipmentFilter}");
        $cancelled->execute([':order_id' => $orderId, ':carrier' => $carrierId, ':store' => StoreContext::current()->id()] + ($shipmentId !== null ? [':shipment' => $shipmentId] : []));
        $order['label_sequence'] = (int)$cancelled->fetchColumn() + 1;
        $order['shipment_id'] = $shipmentId;
        // R33: billed elsewhere, the company is on the billing address; the label still names it.
        $order['shipping_addr'] = (string)json_encode(OrderAddress::recipientAddress($order), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $order['parcel_count'] = max(1, count($parcels));
        $order['parcel_value'] = $shipmentId !== null && count($parcels) > 1 ? Fulfillment::parcelGoodsGross($order, $shipmentId) : (int)$order['subtotal'];
        $order['parcel_weight_g'] = $shipmentId !== null && count($parcels) > 1 ? self::parcelWeightG($orderId, $shipmentId) : (int)($order['shipping_weight_g'] ?? 0);
        return $order;
    }

    /** Weight of one parcel's goods in grams, by the products' current weight (0 when none is known). */
    private static function parcelWeightG(int $orderId, int $shipmentId): int
    {
        $products = array_column(Orders::items($orderId), 'product_id', 'id');
        $quantities = [];
        foreach (Fulfillment::shipmentItems([$shipmentId])[$shipmentId] ?? [] as $row) {
            $productId = (int)($products[(int)$row['order_item_id']] ?? 0);
            if ($productId > 0) $quantities[$productId] = ($quantities[$productId] ?? 0) + (int)$row['quantity'];
        }
        if ($quantities === []) return 0;
        $stmt = Db::get()->prepare('SELECT id, weight_g FROM products WHERE id IN (' . implode(',', array_fill(0, count($quantities), '?')) . ')');
        $stmt->execute(array_keys($quantities));
        $grams = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $product) $grams += max(0, (int)$product['weight_g']) * ($quantities[(int)$product['id']] ?? 0);
        return $grams;
    }

    /**
     * Dry run of a label at a carrier that can check one (optional validateLabel(), Packeta's packetAttributesValid):
     * the same packet data as generateLabel(), nothing is created. Throws with the carrier's reasons.
     */
    public static function validateLabel(int $orderId, string $carrierId, ?int $shipmentId = null): void
    {
        StoreContext::current()->assertPermission('shipping');
        $adapter = self::findAdapter($carrierId);
        if (!method_exists($adapter, 'validateLabel')) throw new \RuntimeException("Shipping carrier cannot validate a label: {$carrierId}");
        $order = self::labelOrder($orderId, $carrierId, $shipmentId, $adapter);
        $adapter->validateLabel(array_intersect_key($order, array_flip(self::LABEL_ORDER_FIELDS)));
    }

    /**
     * The printable document of one active label of an order: a PDF from the carrier (a Packeta label missing because its
     * first fetch failed is fetched again and kept), or the mock label text. null for an unknown or cancelled label.
     * @return array{type: string, filename: string, body: string}|null
     */
    public static function labelDocument(int $orderId, int $labelId): ?array
    {
        $kind = Db::hasColumn('shipping_labels', 'label_kind');
        $stmt = Db::get()->prepare("SELECT id, carrier, awb, status, label_data" . ($kind ? ', label_kind, courier_number' : '') . "
            FROM shipping_labels WHERE id = :id AND order_id = :order AND store_id = :store");
        $stmt->execute([':id' => $labelId, ':order' => $orderId, ':store' => StoreContext::current()->id()]);
        $label = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$label || ($label['status'] ?? '') === 'cancelled') return null;
        $body = base64_decode((string)$label['label_data'], true);
        $adapter = $body === false || $body === '' ? self::findAdapter((string)$label['carrier']) : null;
        if ($adapter !== null && method_exists($adapter, 'labelPdf')) {
            $order = Orders::byId($orderId) ?? [];
            // R68 (review round 27, low): the label of the kind it was created as (a carrier's own or Packeta's label); a
            // label from before the kind was stored gets the kind its destination's carrier gives now.
            $stored = ['label_kind' => (string)($label['label_kind'] ?? '') ?: (method_exists($adapter, 'labelKind') ? (string)$adapter->labelKind($order) : ''),
                'courier_number' => (string)($label['courier_number'] ?? '')];
            /** @var array<string, string> $fetched the adapter adds what it fetched (courier_number, courier_tracking) */
            $fetched = $stored;
            $body = (string)$adapter->labelPdf((string)$label['awb'], $fetched);
            if ($kind && ($fetched !== $stored || (string)($label['label_kind'] ?? '') === '')) {
                Db::get()->prepare("UPDATE shipping_labels SET label_kind = :kind, courier_number = :courier, courier_tracking = COALESCE(:tracking, courier_tracking),
                    updated_at = " . Db::now() . " WHERE id = :id")->execute([':kind' => $fetched['label_kind'] ?: null,
                    ':courier' => ($fetched['courier_number'] ?? '') ?: null, ':tracking' => ($fetched['courier_tracking'] ?? '') ?: null, ':id' => $labelId]);
            }
            // R68 (review round 27, medium 1): the label of an order whose customer was erased (GdprService blanked its
            // label_data: it repeats the name, address and phone) is printed but not stored again. Was: the next download
            // stored Packeta's label, and with it the erased personal data, back on the order.
            // R70 (review round 29, low): nor the label the retention erased (shipping_labels_pdf in data-retention.json).
            if (!self::orderErased($order) && !str_starts_with((string)$label['label_data'], GdprService::RETENTION_MARKER)) {
                Db::get()->prepare("UPDATE shipping_labels SET label_data = :data, updated_at = " . Db::now() . " WHERE id = :id")
                    ->execute([':data' => base64_encode($body), ':id' => $labelId]);
            }
        }
        if (!is_string($body) || $body === '') return null;
        $pdf = str_starts_with($body, '%PDF');
        $name = 'label-' . (preg_replace('/[^A-Za-z0-9_-]/', '', (string)$label['awb']) ?: (string)$labelId);
        return ['type' => $pdf ? 'application/pdf' : 'text/plain; charset=utf-8', 'filename' => $name . ($pdf ? '.pdf' : '.txt'), 'body' => $body];
    }

    /**
     * R68 (review round 27, medium 1): the order's customer was erased (GdprService): the account is anonymized, or a guest
     * order's e-mail was erased (as a guest, or with the verified account of that address: R69) after the order was
     * placed. An erasure that cannot be checked counts as one (the label is then only not stored).
     */
    public static function orderErased(array $order): bool
    {
        if ($order === []) return false;
        try {
            if (!empty($order['customer_id'])) {
                $stmt = Db::get()->prepare("SELECT status FROM customers WHERE id = :id");
                $stmt->execute([':id' => (int)$order['customer_id']]);
                return $stmt->fetchColumn() === 'anonymized';
            }
            $email = trim((string)($order['customer_email'] ?? ''));
            if ($email === '') return false;
            // R69 (review round 28, medium): the erasure of a verified account erases the guest orders of its address too.
            // Was: only a guest erasure counted, and such a guest order's label was stored again.
            return GdprService::addressErasedSince($email, (string)($order['created_at'] ?? '')) ?? true;
        } catch (\Throwable $e) {
            Logger::warning('shipping.erasure_check_failed', ['exception_type' => get_class($e), 'order_id' => (int)($order['id'] ?? 0)]);
            return true;
        }
    }

    /** Store the label the carrier created, and its tracking number on the order and the parcel. */
    private static function recordLabel(\PDO $db, array $order, int $orderId, string $carrierId, ?int $shipmentId, bool $perShipment, array $result): void
    {
        $store = StoreContext::current()->id();
        // R70 (review round 29, low): the order's customer erased before or while the carrier answered (read under the
        // order lock): the parcel and its number are recorded, the label (name, address, phone) is not. Was: stored.
        $labelData = self::orderErased(Orders::byId($orderId) ?? $order) ? '' : (string)($result['label_data'] ?? '');
        $db->prepare("
            INSERT INTO shipping_labels (order_id, store_id, carrier, awb, status, label_data" . ($perShipment ? ', shipment_id, cod_amount' : '') . ")
            VALUES (:order_id, :store, :carrier, :awb, 'created', :label_data" . ($perShipment ? ', :shipment_id, :cod_amount' : '') . ")
        ")->execute([
            ':order_id'   => $orderId,
            ':store'      => $store,
            ':carrier'    => $carrierId,
            ':awb'        => $result['awb'],
            ':label_data' => $labelData,
        ] + ($perShipment ? [':shipment_id' => $shipmentId, ':cod_amount' => $order['cod_amount']] : []));
        // R68 (review round 27, low): the kind of label (a carrier's own or Packeta's), the carrier's number and tracking
        // number of the parcel, so a reprint fetches the same label (labelDocument()).
        if (($result['label_kind'] ?? '') !== '' && Db::hasColumn('shipping_labels', 'label_kind')) {
            $db->prepare("UPDATE shipping_labels SET label_kind = :kind, courier_number = :courier, courier_tracking = :tracking WHERE id = :id")->execute([
                ':kind' => mb_substr((string)$result['label_kind'], 0, 20), ':courier' => mb_substr((string)($result['courier_number'] ?? ''), 0, 64) ?: null,
                ':tracking' => mb_substr((string)($result['courier_tracking'] ?? ''), 0, 100) ?: null, ':id' => (int)$db->lastInsertId(),
            ]);
        }

        // Update order (and the parcel) with tracking info
        $db->prepare("
            UPDATE orders SET tracking_number = :awb, carrier = :carrier, updated_at = " . Db::now() . "
            WHERE id = :id AND store_id = :store
        ")->execute([':awb' => $result['awb'], ':carrier' => $carrierId, ':id' => $orderId, ':store' => $store]);
        if ($shipmentId !== null) {
            $recordCod = Db::hasColumn('shipments', 'cod_amount') ? ', cod_amount = COALESCE(cod_amount, :cod)' : '';
            $db->prepare("UPDATE shipments SET carrier = :carrier, tracking_number = :awb{$recordCod}, updated_at = " . Db::now() . "
                WHERE id = :id AND order_id = :order AND store_id = :store")
                ->execute([':carrier' => $carrierId, ':awb' => $result['awb'], ':id' => $shipmentId, ':order' => $orderId, ':store' => $store]
                    + ($recordCod !== '' ? [':cod' => $order['cod_amount']] : []));
        }
    }

    /**
     * A label of a cancelled parcel collects nothing, even while the label itself is still active at the carrier
     * (cancelling a parcel does not call the carrier): the cash moves to the next active parcel.
     */
    private const LABEL_PARCEL_ACTIVE = " AND (shipment_id IS NULL OR shipment_id NOT IN (SELECT id FROM shipments WHERE status = 'cancelled'))";

    /**
     * Cash the carrier collects with the next label: the total of an unpaid cash-on-delivery order, by the payment
     * method frozen on the order (a method renamed or deleted later does not turn it into a prepaid parcel). The whole
     * amount travels on one parcel: while another active label of the order already collects it, the next one is prepaid.
     */
    public static function labelCodAmount(array $order): int
    {
        if (!OrderWorkflow::isUnpaidCashOnDelivery($order)) return 0;
        if (Db::hasColumn('shipping_labels', 'cod_amount')) {
            $stmt = Db::get()->prepare("SELECT COUNT(*) FROM shipping_labels WHERE order_id = :order AND store_id = :store AND status != 'cancelled' AND cod_amount > 0" . self::LABEL_PARCEL_ACTIVE);
            $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
            if ((int)$stmt->fetchColumn() > 0) return 0;
        }
        if (Db::hasColumn('shipments', 'cod_amount')) {
            $stmt = Db::get()->prepare("SELECT COUNT(*) FROM shipments WHERE order_id = :order AND store_id = :store AND status <> 'cancelled' AND cod_amount > 0");
            $stmt->execute([':order' => (int)$order['id'], ':store' => StoreContext::current()->id()]);
            if ((int)$stmt->fetchColumn() > 0) return 0;
        }
        return (int)$order['total'];
    }

    /**
     * Cash on delivery one parcel (shipment) of the order collects, with or without a carrier API. The amount recorded
     * on the parcel when it was shipped, or on its active label, wins. R21: otherwise a parcel collects the gross of the
     * goods it carries (in units the currency shows), and the last parcel still open the rest of the total (shipping and
     * fees included) once every unit of the order is in a parcel; the first parcel collected the whole total.
     * null = cash on delivery does not concern the parcel (prepaid order, cancelled or unknown parcel).
     */
    public static function parcelCodAmount(array $order, int $shipmentId): ?int
    {
        $db = Db::get();
        $store = StoreContext::current()->id();
        $orderId = (int)$order['id'];
        $recorded = Db::hasColumn('shipments', 'cod_amount') ? 'cod_amount' : 'NULL AS cod_amount';
        $stmt = $db->prepare("SELECT id, {$recorded} FROM shipments WHERE order_id = :order AND store_id = :store AND status <> 'cancelled' ORDER BY id");
        $stmt->execute([':order' => $orderId, ':store' => $store]);
        $parcels = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'cod_amount', 'id');
        if (!array_key_exists($shipmentId, $parcels)) return null;
        if ($parcels[$shipmentId] !== null) return (int)$parcels[$shipmentId];
        if (!OrderWorkflow::isUnpaidCashOnDelivery($order)) return null;
        if (Db::hasColumn('shipping_labels', 'cod_amount')) {
            $labels = $db->prepare("SELECT shipment_id, cod_amount FROM shipping_labels WHERE order_id = :order AND store_id = :store AND status != 'cancelled' AND cod_amount IS NOT NULL" . self::LABEL_PARCEL_ACTIVE . ' ORDER BY id');
            $labels->execute([':order' => $orderId, ':store' => $store]);
            foreach ($labels->fetchAll(\PDO::FETCH_ASSOC) as $label) {
                $labelled = (int)($label['shipment_id'] ?? 0);
                // A label of the whole order (no parcel) collected everything.
                if ($labelled === 0 && (int)$label['cod_amount'] > 0) return 0;
                if (array_key_exists($labelled, $parcels) && $parcels[$labelled] === null) $parcels[$labelled] = (int)$label['cod_amount'];
            }
            if ($parcels[$shipmentId] !== null) return (int)$parcels[$shipmentId];
        }
        $left = max(0, (int)$order['total'] - (int)array_sum(array_filter($parcels, static fn($cod): bool => $cod !== null)));
        $currency = (string)($order['currency'] ?? StoreContext::current()->currency());
        $open = array_keys(array_filter($parcels, static fn($cod): bool => $cod === null));
        // R76 (review round 34, low 8): the open parcels' goods are rounded cumulatively, cod_i = round(cum_i) - round(cum_i-1),
        // like the documents. Was: each parcel rounded alone, so in HUF/CZK the parcels collected 1 Ft / 1 Kc off the documents.
        // The cumulative sum runs over every parcel (one shipped earlier recorded its amount the same way); the cap is what is left.
        $cum = 0;
        $before = 0;
        $goods = [];
        $taken = 0;
        foreach (array_keys($parcels) as $id) {
            $cum += Fulfillment::parcelGoodsGross($order, $id);
            $upTo = Money::round($cum, $currency);
            if ($parcels[$id] === null) {
                $goods[$id] = max(0, min($left - $taken, $upTo - $before));
                $taken += $goods[$id];
            }
            $before = $upTo;
        }
        if (end($open) !== $shipmentId || !Fulfillment::fullyInParcels($orderId)) return $goods[$shipmentId];
        return max(0, $left - (array_sum($goods) - $goods[$shipmentId]));
    }

    /**
     * Carriers that create labels, with why labels cannot be created now (null = ready). A carrier whose production
     * API is not connected says so instead of inventing a tracking number: the parcel is then booked in the
     * carrier's own portal and its number entered when shipping.
     * @return array<string, ?string> carrier id => reason it is unavailable
     */
    public static function labelCarriers(): array
    {
        $carriers = [];
        foreach (self::resolveAdapters() as $code => $adapter) {
            if (!in_array('label', Adapters::registry('shipping')[$code]['capabilities'] ?? ['label'], true)) continue;
            $carriers[$adapter->carrierId()] = method_exists($adapter, 'labelUnavailableReason') ? $adapter->labelUnavailableReason() : null;
        }
        return $carriers;
    }

    /**
     * The carrier the customer chose for the order (its frozen rate), or null when the order names none: no rate
     * snapshot, or a shipping.json method (provider "legacy": "standard", "express"), which is a delivery speed
     * the merchant ships with any carrier, not a carrier (R16: it was taken as an unconnected carrier "standard").
     */
    public static function orderCarrier(array $order): ?string
    {
        if (self::isLegacyDeliveryOrder($order)) return null;
        $snapshot = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true);
        $carrier = is_array($snapshot) ? trim((string)($snapshot['carrier'] ?? '')) : '';
        return $carrier !== '' ? $carrier : null;
    }

    /** The order ships by a shipping.json delivery method ("standard", "express"): delivered by a carrier it does not name. */
    public static function isLegacyDeliveryOrder(array $order): bool
    {
        $snapshot = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true);
        return is_array($snapshot) && ($snapshot['provider'] ?? null) === 'legacy';
    }

    /** Labels of an order (newest first), with the shipment they belong to when known. */
    public static function labels(int $orderId): array
    {
        $stmt = Db::get()->prepare("SELECT * FROM shipping_labels WHERE order_id = :order AND store_id = :store ORDER BY id DESC");
        $stmt->execute([':order' => $orderId, ':store' => StoreContext::current()->id()]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * R69 (review round 28, low): what the carrier reported of a parcel gone wrong (PacketaTracking: turning back, returned,
     * cancelled, refused, not collected) for its order page, or null. Was: told only on the dashboard, the order showed
     * the parcel "shipped".
     */
    public static function labelCarrierState(array $label): ?string
    {
        $code = isset($label['carrier_status_code']) ? (int)$label['carrier_status_code'] : null;
        if ($code !== null && isset(PacketaTracking::FLAGGED[$code])) return PacketaTracking::FLAGGED[$code];
        if ((int)($label['carrier_returning'] ?? 0) === 1) return 'returning';
        return ($label['status'] ?? '') === 'failed' ? 'failed' : null;
    }

    /**
     * R70 (review round 29, medium 7): labelCarrierState() of the parcels of $orderIds (current store), for the order
     * list: order id => the state of its newest parcel gone wrong. Was: shown only on the order page.
     * @param list<int> $orderIds
     * @return array<int, string>
     */
    public static function ordersCarrierStates(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));
        if ($orderIds === [] || !Db::tableExists('shipping_labels')) return [];
        $codes = Db::hasColumn('shipping_labels', 'carrier_status_code') ? ', carrier_status_code, carrier_returning' : '';
        $stmt = Db::get()->prepare("SELECT order_id, status{$codes} FROM shipping_labels WHERE store_id = ? AND order_id IN ("
            . implode(',', array_fill(0, count($orderIds), '?')) . ") AND (status = 'failed'" . ($codes !== '' ? ' OR carrier_returning = 1' : '') . ') ORDER BY id');
        $stmt->execute([StoreContext::current()->id(), ...$orderIds]);
        $states = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $label) {
            $state = self::labelCarrierState($label);
            if ($state !== null) $states[(int)$label['order_id']] = $state;
        }
        return $states;
    }

    /** Retrieve carrier pickup points through the optional full lifecycle contract. */
    public static function pickupPoints(string $carrierId, string $country, string $postalCode = ''): array
    {
        StoreContext::current()->assertPermission('shipping');
        $adapter = self::findAdapter($carrierId);
        if (!$adapter instanceof ShippingLifecycleAdapter) {
            throw new \RuntimeException("Shipping carrier does not support pickup points: {$carrierId}");
        }
        return $adapter->pickupPoints(strtoupper(trim($country)), trim($postalCode));
    }

    /**
     * Pick-up points the customer can choose for a selected rate, from its carrier adapter.
     * required: the rate only delivers to a point (service_type pickup or pickup_required);
     * a parcel rate that supports pick-up may also go to the address. Carriers without the
     * lifecycle contract (in-store pickup) offer no list and need no choice.
     * R65 (review round 25, medium 9): a carrier that only delivers to its points (optional pickupPointRequired(), Packeta)
     * needs a point for every rate, parcel included: refused as "choose a point" with its feed stored and as "no pick-up
     * points for this address" when the list was never stored (optional pickupPointsListed(): Packeta without
     * SHIP_PACKETA_API_KEY and its feed cron). Was: a Packeta order without a point was taken either way.
     * @return array{points: list<array{id:string,name:string,address:string}>, required: bool, widget: bool}
     */
    public static function pickupOptions(array $rate, string $country, string $postalCode): array
    {
        $adapter = self::pickupAdapter($rate);
        if ($adapter === null) return ['points' => [], 'required' => false, 'widget' => false];
        $required = self::pointRequired($rate, $adapter);
        // A carrier whose points are chosen on its own map in the checkout (optional pickupWidgetEnabled(), Packeta).
        $widget = method_exists($adapter, 'pickupWidgetEnabled') && $adapter->pickupWidgetEnabled() === true;
        try {
            if (method_exists($adapter, 'pickupPointsListed') && !$adapter->pickupPointsListed(strtoupper(trim($country)))) return ['points' => [], 'required' => $required, 'widget' => $widget];
            $points = $adapter->pickupPoints(strtoupper(trim($country)), trim($postalCode));
        } catch (\Throwable $e) {
            Logger::phpLog('Pick-up points unavailable for ' . $adapter->carrierId() . ': ' . $e->getMessage());
            $points = [];
        }
        return ['points' => array_values(array_filter($points, static fn(array $p): bool => ($p['id'] ?? '') !== '')), 'required' => $required, 'widget' => $widget];
    }

    /** One point of the carrier's whole list, for adapters that can look a point up by id (optional pickupPoint()). */
    public static function pickupPointById(array $rate, string $country, string $pointId): ?array
    {
        $adapter = self::pickupAdapter($rate);
        if ($adapter === null || !method_exists($adapter, 'pickupPoint')) return null;
        try {
            $point = $adapter->pickupPoint(strtoupper(trim($country)), $pointId);
        } catch (\Throwable $e) {
            Logger::phpLog('Pick-up point lookup failed for ' . $adapter->carrierId() . ': ' . $e->getMessage());
            return null;
        }
        return is_array($point) && ($point['id'] ?? '') === $pointId ? $point : null;
    }

    /** Carrier adapter that lists pick-up points for this rate, or null when the rate has no point choice. */
    public static function pickupAdapter(array $rate): ?ShippingLifecycleAdapter
    {
        $choice = ($rate['service_type'] ?? '') === 'pickup' || !empty($rate['pickup_required']) || !empty($rate['supports_pickup']);
        foreach (self::resolveAdapters() as $adapter) {
            if ($adapter->carrierId() !== (string)($rate['carrier'] ?? '')) continue;
            if (!$adapter instanceof ShippingLifecycleAdapter) return null;
            return $choice || self::adapterRequiresPoint($adapter) ? $adapter : null;
        }
        return null;
    }

    /** The rate only delivers to a point: a pickup service, pickup_required, or a carrier that delivers only to its points. */
    private static function pointRequired(array $rate, ShippingLifecycleAdapter $adapter): bool
    {
        return ($rate['service_type'] ?? '') === 'pickup' || !empty($rate['pickup_required']) || self::adapterRequiresPoint($adapter);
    }

    /** A carrier that only delivers to its points (optional pickupPointRequired(), e.g. Packeta) needs one for every rate. */
    private static function adapterRequiresPoint(ShippingLifecycleAdapter $adapter): bool
    {
        return method_exists($adapter, 'pickupPointRequired') && $adapter->pickupPointRequired() === true;
    }

    /**
     * Validate the posted pick-up point against the carrier's own list for this address. A point chosen in the carrier's
     * checkout widget that is not on the stored list is checked with the carrier (optional verifyPickupPoint(), Packeta);
     * $context carries what that check needs (weight_g).
     * R68 (review round 27, medium 5): $context['stored_point'] is the point the order already has (an admin edit of its
     * lines, ManualOrder::editItems()): the same point is taken as it was checked when the order was placed, without
     * asking the carrier again. That check is an HTTP call (10 s timeout) and the edit prices inside its stock transaction,
     * holding the order and stock rows, the OSS lock and on SQLite the checkout lock: a checkout waited 4 s, on SQLite
     * failed. As for labels (generateLabel(), T9), the carrier is never called with a transaction open.
     * @return array{point: ?array{id:string,name:string,address:string}, error: ?string} error is an i18n key
     */
    public static function choosePickupPoint(array $rate, string $country, string $postalCode, string $pointId, array $context = []): array
    {
        $options = self::pickupOptions($rate, $country, $postalCode);
        $pointId = trim($pointId);
        foreach ($options['points'] as $point) {
            if ($pointId !== '' && $point['id'] === $pointId) return ['point' => $point, 'error' => null];
        }
        // The list holds only the nearest points; a point the shopper found by searching is valid too.
        $found = $pointId !== '' ? self::pickupPointById($rate, $country, $pointId) : null;
        $stored = is_array($context['stored_point'] ?? null) ? $context['stored_point'] : null;
        if ($found === null && $pointId !== '' && $stored !== null && (string)($stored['id'] ?? '') === $pointId) $found = $stored;
        if ($found === null && $pointId !== '' && $options['widget'] && ($adapter = self::pickupAdapter($rate)) !== null && method_exists($adapter, 'verifyPickupPoint')) {
            if (Db::get()->inTransaction()) throw new \LogicException('ShippingService::choosePickupPoint calls the carrier and must run outside a transaction');
            $verified = $adapter->verifyPickupPoint(strtoupper(trim($country)), $pointId, $context);
            $found = is_array($verified) && ($verified['id'] ?? '') === $pointId ? $verified : null;
        }
        if ($found !== null) return ['point' => $found, 'error' => null];
        if ($pointId !== '' && ($options['points'] || $options['required'])) return ['point' => null, 'error' => 'pickup_point_invalid'];
        if ($options['required']) return ['point' => null, 'error' => $options['points'] || $options['widget'] ? 'pickup_point_required' : 'pickup_point_unavailable'];
        return ['point' => null, 'error' => null];
    }

    /**
     * Why cash on delivery cannot go to the chosen Packeta point (an i18n key), or null: a Z-BOX takes it only when the
     * sender may send it there (PacketaSettings::codAllowedAt()). R68 (review round 27, medium 4): a point whose kind the
     * validate answer did not name is refused too, and manual orders are checked like checkout (was: checkout only).
     */
    public static function pickupCodError(array $rate, ?array $point, bool $cod): ?string
    {
        if (!$cod || $point === null || (string)($rate['carrier'] ?? '') !== 'packeta' || PacketaSettings::codAllowedAt($point)) return null;
        return ($point['group'] ?? '') === 'zbox' ? 'checkout.error.cod_zbox' : 'checkout.error.cod_point_unknown';
    }

    /**
     * The checkout widget for the rates of this checkout (optional pickupWidget() of their carriers, Packeta): its API key
     * and options, and the method codes it serves. null when no rate's carrier has one switched on.
     * @return array{api_key: string, library: string, options: array<string, mixed>, methods: list<string>}|null
     */
    public static function pickupWidget(array $rates, string $country, string $locale, int $weightG = 0): ?array
    {
        $widget = null;
        $methods = [];
        foreach ($rates as $rate) {
            $adapter = self::pickupAdapter($rate);
            if ($adapter === null || !method_exists($adapter, 'pickupWidget')) continue;
            $own = $adapter->pickupWidget(strtoupper(trim($country)), $locale, $weightG);
            if (!is_array($own)) continue;
            $widget ??= $own;
            $methods[] = (string)($rate['method_code'] ?? $rate['key'] ?? '');
        }
        return $widget === null ? null : $widget + ['methods' => array_values(array_unique(array_filter($methods)))];
    }

    /** Cancel the latest active label exactly once and retain its audit row. */
    public static function cancelLabel(int $orderId, string $carrierId): array
    {
        StoreContext::current()->assertPermission('shipping');
        $db = Db::get();
        $stmt = $db->prepare("SELECT * FROM shipping_labels WHERE order_id = :order_id AND carrier = :carrier AND store_id = :store ORDER BY id DESC LIMIT 1");
        $stmt->execute([':order_id' => $orderId, ':carrier' => $carrierId, ':store' => StoreContext::current()->id()]);
        $label = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$label) throw new \RuntimeException("Shipping label not found for order: {$orderId}");
        if (($label['status'] ?? '') === 'cancelled') {
            return ['awb' => (string)$label['awb'], 'status' => 'cancelled', 'idempotent_replay' => true];
        }
        $adapter = self::findAdapter($carrierId);
        if (!$adapter instanceof ShippingLifecycleAdapter) {
            throw new \RuntimeException("Shipping carrier does not support label cancellation: {$carrierId}");
        }
        $result = $adapter->cancelLabel((string)$label['awb']);
        $db->prepare("UPDATE shipping_labels SET status = 'cancelled', updated_at = " . Db::now() . " WHERE id = :id AND status != 'cancelled'")
            ->execute([':id' => $label['id']]);
        return $result + ['awb' => (string)$label['awb'], 'status' => 'cancelled', 'idempotent_replay' => false];
    }

    /**
     * R14 T4: the active labels of a cancelled parcel are cancelled at the carrier too (a label left active there was
     * still picked up, delivered and collected). Runs outside a transaction (it calls the carrier). Returns the AWBs the
     * carrier did not cancel (no cancellation support or an error): those stay active and are reported for the merchant.
     *
     * @return list<string>
     */
    public static function cancelParcelLabels(int $orderId, int $shipmentId): array
    {
        // A store without carrier labels has none to cancel.
        if (!StoreContext::current()->allows('shipping') || !Db::hasColumn('shipping_labels', 'shipment_id')) return [];
        $db = Db::get();
        $stmt = $db->prepare("SELECT id, carrier, awb FROM shipping_labels
            WHERE order_id = :order AND shipment_id = :shipment AND store_id = :store AND status != 'cancelled' ORDER BY id");
        $stmt->execute([':order' => $orderId, ':shipment' => $shipmentId, ':store' => StoreContext::current()->id()]);
        $labels = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        // Only a carrier call needs to be outside a transaction; a parcel without labels has nothing to call.
        if ($labels !== [] && $db->inTransaction()) throw new \LogicException('ShippingService::cancelParcelLabels calls the carrier and must run outside a transaction');
        return self::voidLabels($labels, $orderId, 'error');
    }

    /**
     * R23: cancelling the whole order cancels its labels at the carrier too, cash on delivery included (only the
     * planned parcels were cancelled, in the database: the carrier still picked the goods up and collected). Runs in the
     * worker after the cancellation committed (job shipping_labels_cancel: it calls the carrier). Returns the AWBs the
     * carrier left active; each is a critical incident (e-mailed to the merchant) and stays listed on the admin order.
     *
     * @return list<string>
     */
    public static function cancelOrderLabels(int $orderId): array
    {
        if (!StoreContext::current()->allows('shipping')) return [];
        $labels = self::strandedLabels($orderId);
        if ($labels !== [] && Db::get()->inTransaction()) throw new \LogicException('ShippingService::cancelOrderLabels calls the carrier and must run outside a transaction');
        return self::voidLabels($labels, $orderId, 'critical');
    }

    /**
     * Labels still active at the carrier for goods that will not ship: the label of a cancelled parcel, and a label
     * of the order itself (no parcel) once the order is cancelled with nothing shipped. Oldest first.
     *
     * @return list<array>
     */
    public static function strandedLabels(int $orderId): array
    {
        $order = Orders::byId($orderId);
        if ($order === null) return [];
        $parcels = array_column(Fulfillment::shipments($orderId), 'status', 'id');
        $orderVoid = ($order['status'] ?? '') === 'cancelled' && array_intersect($parcels, ['shipping', 'shipped']) === [];
        return array_values(array_filter(array_reverse(self::labels($orderId)), static function (array $label) use ($parcels, $orderVoid): bool {
            if (($label['status'] ?? '') === 'cancelled') return false;
            $parcel = $label['shipment_id'] ?? null;
            return $parcel === null ? $orderVoid : ($parcels[(int)$parcel] ?? '') === 'cancelled';
        }));
    }

    /**
     * Cancel labels at their carriers (call outside a transaction) and mark them cancelled. Returns the AWBs the carrier
     * did not cancel (no cancellation support or an error), reported with $severity.
     *
     * @param list<array> $labels shipping_labels rows
     * @return list<string>
     */
    private static function voidLabels(array $labels, int $orderId, string $severity): array
    {
        $left = [];
        foreach ($labels as $label) {
            if (!self::voidAtCarrier((string)$label['carrier'], (string)$label['awb'], $orderId, $severity)) {
                $left[] = (string)$label['awb'];
                continue;
            }
            Db::get()->prepare("UPDATE shipping_labels SET status = 'cancelled', updated_at = " . Db::now() . " WHERE id = :id AND status != 'cancelled'")
                ->execute([':id' => $label['id']]);
        }
        return $left;
    }

    /** Cancel one label at its carrier; false (reported) when the carrier cannot or did not. */
    private static function voidAtCarrier(string $carrierId, string $awb, int $orderId, string $severity = 'error'): bool
    {
        try {
            $adapter = self::findAdapter($carrierId);
            if (!$adapter instanceof ShippingLifecycleAdapter) throw new \RuntimeException("Shipping carrier does not support label cancellation: {$carrierId}");
            $adapter->cancelLabel($awb);
            return true;
        } catch (\Throwable $e) {
            IncidentMonitor::report('shipping.label_still_active', 'shipping', $severity, ['order_id' => $orderId, 'awb' => $awb, 'error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Tracking statuses a carrier webhook may set, by progress. A label never moves to a lower rank
     * (except failed → in_transit, see TRACKING_REOPEN), so a replayed or late "in_transit" cannot undo "delivered". Equal ranks may alternate
     * (a failed attempt is followed by another out_for_delivery). "cancelled" is set only by cancelLabel().
     */
    public const TRACKING_STATUS_RANK = [
        'created' => 0,
        'in_transit' => 1,
        'out_for_delivery' => 2,
        'ready_for_pickup' => 2,
        'failed' => 2,
        'delivered' => 3,
    ];

    /** Lower-rank moves that are real progress: after a failed attempt the parcel goes back to the depot and is re-sent. */
    private const TRACKING_REOPEN = ['in_transit' => ['failed']];

    /** Local brand names of a carrier that the admin may type as a shipment's carrier (carrier key => names). */
    private const CARRIER_BRANDS = ['packeta' => ['Zásielkovňa', 'Zásilkovna']];

    /** Statuses a parcel may move to $status from: equal or lower rank, plus the reopening moves above. */
    private static function trackingSources(string $status): array
    {
        $rank = self::TRACKING_STATUS_RANK[$status];
        return array_merge(array_keys(array_filter(self::TRACKING_STATUS_RANK, static fn(int $r): bool => $r <= $rank)),
            self::TRACKING_REOPEN[$status] ?? []);
    }

    /** Seconds a signed X-Shipping-Timestamp may differ from the shop clock. */
    public const WEBHOOK_TIMESTAMP_TOLERANCE = 300;

    /** Environment variable holding a carrier's webhook secret: SHIP_<CARRIER>_WEBHOOK_SECRET, "-" written as "_". */
    public static function webhookSecretEnvName(string $carrierId): string
    {
        return 'SHIP_' . strtoupper(str_replace('-', '_', $carrierId)) . '_WEBHOOK_SECRET';
    }

    /**
     * Handle a tracking webhook from a carrier.
     * If status = 'delivered' → transitions order to 'delivered' via OrderWorkflow.
     *
     * Signature: hex HMAC-SHA256 of the raw body with the carrier secret. A carrier that also sends
     * a Unix timestamp (X-Shipping-Timestamp) signs "<timestamp>.<raw body>" instead, and the
     * timestamp must be within WEBHOOK_TIMESTAMP_TOLERANCE seconds. The timestamp is required unless
     * config shipping_webhook_require_timestamp is false (a carrier that can only sign the body);
     * replays of body-only events are absorbed by the event idempotency claim and the status order above.
     * An AWB no label or shipment of these stores carries (or more than one) is not "handled": the
     * endpoint answers non-2xx so the carrier redelivers it, and the operator gets an incident.
     *
     * @param string $carrierId
     * @param array  $payload    Parsed webhook body
     * @param string $signature  Raw signature header for verification
     * @param string $rawPayload Exact request body covered by the signature
     * @param string $timestamp  Optional signed timestamp header
     * @return array {handled, awb, status, order_id}
     * @throws ShippingWebhookConfigurationError when the shop side is misconfigured (not the sender's fault)
     */
    public static function handleTrackingWebhook(
        string $carrierId,
        array  $payload,
        string $signature = '',
        string $rawPayload = '',
        string $timestamp = '',
        ?int $now = null
    ): array {
        StoreContext::current()->assertPermission('shipping');
        // R68 (review round 27, low): through Env, like every carrier credential (a staging copy reads live's as unset).
        $envSecret = Env::get(self::webhookSecretEnvName($carrierId));
        $secret = is_string($envSecret) ? $envSecret : '';
        $cfg = require AppConfig::path(dirname(__DIR__));
        if ($secret === '') {
            $secret = (string)($cfg['shipping_webhook_secrets'][$carrierId] ?? '');
        }
        if (strlen($secret) < 16 || trim($secret) !== $secret) {
            throw new ShippingWebhookConfigurationError("Webhook signature secret is not configured securely for carrier: {$carrierId}");
        }
        if ($rawPayload === '' || $signature === '') {
            throw new \RuntimeException("Invalid webhook signature for carrier: {$carrierId}");
        }
        if ($timestamp !== '') {
            $now ??= time();
            if (!preg_match('/^\d{1,12}$/', $timestamp) || abs($now - (int)$timestamp) > self::WEBHOOK_TIMESTAMP_TOLERANCE) {
                throw new \RuntimeException("Invalid webhook signature timestamp for carrier: {$carrierId}");
            }
            $computed = hash_hmac('sha256', $timestamp . '.' . $rawPayload, $secret);
        } elseif (($cfg['shipping_webhook_require_timestamp'] ?? true) !== false) {
            throw new \RuntimeException("Invalid webhook signature (timestamp required) for carrier: {$carrierId}");
        } else {
            $computed = hash_hmac('sha256', $rawPayload, $secret);
        }
        if (!hash_equals($computed, strtolower($signature))) {
            throw new \RuntimeException("Invalid webhook signature for carrier: {$carrierId}");
        }

        // R15: a carrier adapter that reads its own notification format gets the verified body.
        $parser = self::trackingWebhookParser($carrierId);
        if ($parser !== null) {
            /** @var array<string, mixed> $parsed third-party adapter output; validated below */
            $parsed = $parser->parseTrackingWebhook($payload, $rawPayload);
            $awb = is_string($parsed['awb'] ?? null) ? trim($parsed['awb']) : '';
            $status = strtolower(trim(is_string($parsed['status'] ?? null) ? $parsed['status'] : ''));
        } else {
            $awb    = $payload['awb'] ?? $payload['tracking_number'] ?? '';
            $status = strtolower(trim((string)($payload['status'] ?? '')));
        }

        if (!$awb) {
            return ['handled' => false, 'reason' => 'missing_awb'];
        }
        if (!array_key_exists($status, self::TRACKING_STATUS_RANK)) {
            return ['handled' => false, 'reason' => 'unknown_status'];
        }

        // Resolve label record
        // The label may belong to any store sharing the endpoint's provider scope; process it in that store.
        $stores = PaymentWebhookRouting::eligibleStoreIds();
        $label = Db::get()->prepare("SELECT * FROM shipping_labels WHERE awb = ? AND carrier = ? AND store_id IN (" . implode(',', array_fill(0, count($stores), '?')) . ") LIMIT 2");
        $label->execute([$awb, $carrierId, ...$stores]);
        $labelRows = $label->fetchAll(\PDO::FETCH_ASSOC);
        if (count($labelRows) === 1) {
            return PaymentWebhookRouting::within((string)$labelRows[0]['store_id'], static fn(): array => self::applyTrackingUpdate($labelRows[0], $carrierId, (string)$awb, $status, $rawPayload));
        }
        // Parcels shipped in the admin (Fulfillment) carry the carrier and tracking number on the shipment.
        $shipmentRows = $labelRows ? [] : self::shippedShipments($carrierId, (string)$awb, $stores);
        if (count($shipmentRows) === 1) {
            return PaymentWebhookRouting::within((string)$shipmentRows[0]['store_id'], static fn(): array => self::applyShipmentTracking($shipmentRows[0], $carrierId, (string)$awb, $status, $rawPayload));
        }
        if ($labelRows || $shipmentRows) {
            Logger::phpLog("shipping webhook [{$carrierId}] AWB {$awb} is ambiguous across stores");
            return ['handled' => false, 'reason' => 'ambiguous_awb', 'awb' => (string)$awb];
        }
        return ['handled' => false, 'reason' => 'unknown_awb', 'awb' => (string)$awb];
    }

    /**
     * Shipped admin shipments of $carrierId with tracking number $awb in $stores. The admin types both by
     * hand: the tracking number matches without spaces/dashes and case, the carrier by its letters and
     * digits ("Packeta", "Packeta SK" = packeta, "HTTP Carrier" = http-carrier). An empty carrier matches through
     * the carrier of the order's shipping method, and so does a brand name of that carrier ("Zásielkovňa", or a
     * name that the shipping method's own name contains). Any other carrier ("GLS", "DPD") never matches, so
     * carrier A cannot deliver carrier B's parcel.
     * @param list<string> $stores
     * @return list<array<string,mixed>>
     */
    private static function shippedShipments(string $carrierId, string $awb, array $stores): array
    {
        $key = static fn(string $value): string => str_replace('-', '', Str::slug($value));
        $wanted = $key($carrierId);
        $others = array_values(array_filter(array_map($key, array_map('strval', array_keys(Adapters::registry('shipping')))),
            static fn(string $code): bool => $code !== '' && $code !== $wanted));
        $brands = array_map($key, self::CARRIER_BRANDS[$wanted] ?? []);
        $matches = static function (array $row) use ($key, $wanted, $others, $brands): bool {
            $carrier = $key((string)$row['carrier']);
            if ($wanted !== '' && str_contains($carrier, $wanted)) return true;
            foreach ($others as $other) {
                if (str_contains($carrier, $other)) return false;
            }
            if ($key((string)$row['method_carrier']) !== $wanted) return false;
            if ($carrier === '') return true;
            foreach ($brands as $brand) {
                if (str_contains($carrier, $brand)) return true;
            }
            return strlen($carrier) >= 3 && str_contains($key((string)$row['method_name']), $carrier);
        };
        $stmt = Db::get()->prepare("SELECT s.id, s.store_id, s.order_id, s.carrier, m.carrier AS method_carrier, m.name AS method_name FROM shipments s
            LEFT JOIN orders o ON o.id = s.order_id AND o.store_id = s.store_id
            LEFT JOIN shipping_methods m ON m.code = o.shipping_method AND m.store_id = ?
            WHERE s.status = 'shipped' AND s.tracking_number IS NOT NULL
              AND LOWER(REPLACE(REPLACE(s.tracking_number, ' ', ''), '-', '')) = ?
              AND s.store_id IN (" . implode(',', array_fill(0, count($stores), '?')) . ") LIMIT 20");
        $stmt->execute([StoreContext::current()->providerId(), strtolower(str_replace([' ', '-'], '', $awb)), ...$stores]);
        return array_values(array_filter($stmt->fetchAll(\PDO::FETCH_ASSOC), $matches));
    }

    /**
     * Forward-only carrier status on an admin shipment; the order becomes delivered once every parcel
     * of a shipped order is delivered (a parcel still on the way or goods not yet shipped keep it shipped).
     */
    private static function applyShipmentTracking(array $shipment, string $carrierId, string $awb, string $status, string $rawPayload): array
    {
        StoreContext::current()->assertPermission('shipping');
        $db = Db::get();
        $eventId = 'shipping_' . hash('sha256', $carrierId . "\0" . $rawPayload);
        $claim = Idempotency::claim($eventId);
        if ($claim === 'in_flight') return ['handled' => false, 'reason' => 'in_flight', 'retry' => true];
        if ($claim === 'done') return ['handled' => false, 'reason' => 'already_processed', 'duplicate' => true];

        $from = self::trackingSources($status);
        $known = array_keys(self::TRACKING_STATUS_RANK);
        $orderId = (int)$shipment['order_id'];
        try {
            $update = $db->prepare("UPDATE shipments SET tracking_status = ?, updated_at = " . Db::now() . ",
                    delivered_at = CASE WHEN ? = 'delivered' THEN COALESCE(delivered_at, " . Db::now() . ") ELSE delivered_at END
                WHERE id = ? AND store_id = ? AND status = 'shipped'
                  AND (tracking_status IS NULL OR tracking_status IN (" . implode(',', array_fill(0, count($from), '?')) . ")
                       OR tracking_status NOT IN (" . implode(',', array_fill(0, count($known), '?')) . "))");
            $update->execute([$status, $status, (int)$shipment['id'], StoreContext::current()->id(), ...$from, ...$known]);
            // MySQL counts changed rows only: a retried "delivered" within the same second still has to deliver the order.
            $current = $db->prepare('SELECT tracking_status FROM shipments WHERE id = ?');
            $current->execute([(int)$shipment['id']]);
            if ($update->rowCount() === 0 && !($status === 'delivered' && $current->fetchColumn() === 'delivered')) {
                Idempotency::complete($eventId);
                return ['handled' => false, 'reason' => 'stale_status', 'awb' => $awb, 'status' => $status, 'order_id' => $orderId];
            }
            $result = ['handled' => true, 'awb' => $awb, 'status' => $status, 'order_id' => $orderId, 'transitioned' => false];
            if ($status === 'delivered') self::awaitOrderLock($orderId);
            if ($status === 'delivered' && self::allParcelsDelivered($orderId)) {
                try {
                    OrderWorkflow::transition($orderId, 'delivered');
                } catch (\Throwable $e) {
                    if ((Orders::byId($orderId)['status'] ?? '') !== 'delivered') throw $e;
                }
                $result['transitioned'] = true;
            } elseif ($status === 'delivered' && self::collectCodAfterCancel($orderId)) {
                $result['cod_collected'] = true;
            }
            if ($status === 'delivered') PaymentService::flagDoorCashCredited($orderId);
        } catch (\Throwable $e) {
            Idempotency::unmark($eventId);
            throw $e;
        }
        Idempotency::complete($eventId);
        return $result;
    }

    /**
     * R73 (review round 31, medium 5): cash on delivery the shipped parcels of the order collect (recorded when each was
     * shipped), or null when a shipped parcel recorded none. After the rest of an unpaid COD order is cancelled, that is
     * all the carrier will hand over.
     */
    public static function shippedParcelsCod(int $orderId): ?int
    {
        if (!Db::hasColumn('shipments', 'cod_amount')) return null;
        $stmt = Db::get()->prepare("SELECT COUNT(*) AS parcels, COUNT(cod_amount) AS recorded, COALESCE(SUM(cod_amount), 0) AS cod
            FROM shipments WHERE order_id = ? AND store_id = ? AND status = 'shipped'");
        $stmt->execute([$orderId, StoreContext::current()->id()]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row && (int)$row['parcels'] > 0 && (int)$row['parcels'] === (int)$row['recorded'] ? (int)$row['cod'] : null;
    }

    /**
     * R73 (review round 31, medium 5): the last parcel of a cash-on-delivery order whose rest was cancelled before payment
     * is delivered: the carrier collected what it owes (PaymentService::owedAfterCancel()), recorded once. Was: nothing,
     * the order not being "shipped", so the money the carrier remitted could not be booked.
     * R74 (review round 32, medium 3): what the shipped parcels collected (shippedParcelsCod()), not what the order owes
     * net of returns credited (the carrier collects each parcel's COD whatever came back: 7000 booked, 11000 remitted);
     * and also when the cancellation comes after the last parcel was delivered (OrderWorkflow::handleCancellation(); was:
     * the cash paid at the door never booked, the return set against it and the remittance flagged as money on a
     * cancelled order).
     */
    public static function collectCodAfterCancel(int $orderId): bool
    {
        $order = Orders::byId($orderId);
        if (!$order || (string)$order['status'] !== 'cancelled' || (string)($order['payment_status'] ?? '') !== 'cancelled'
            || !OrderWorkflow::isCashOnDelivery($order) || PaymentService::chargedTotal($order) >= (int)$order['total']
            || self::parcelsOutstanding($orderId)) return false;
        $collected = self::shippedParcelsCod($orderId) ?? PaymentService::owedAfterCancel($order);
        return $collected > 0 && PaymentService::transitionPayment($orderId, 'paid', 'cod.collected', $collected, 'cod_collected_' . $orderId, ['source' => 'delivery']);
    }

    /**
     * R75 (review round 33, low 5): a parcel's "delivered" (already written) waits for the order's row lock before the
     * order's state is read. A cancellation of the rest in flight read the parcel as still on its way and cancelled the
     * planned ones uncommitted, while the webhook read the order as shipped with a parcel outstanding: neither booked the
     * cash collected at the door (cancelled/cancelled, debt 0, no incident). Now the cancellation commits first and the
     * webhook books it; one starting after this sees the parcel delivered and books it itself (OrderWorkflow::handleCancellation()).
     */
    private static function awaitOrderLock(int $orderId): void
    {
        $db = Db::get();
        if ($db->inTransaction()) {
            Orders::lockWithin($orderId);
            return;
        }
        $db->beginTransaction();
        try {
            Orders::lockWithin($orderId);
            $db->commit();
        } catch (\Throwable $e) {
            if (Db::transactionOpen($db)) Db::rollBackOpen($db);
            throw $e;
        }
    }

    private static function allParcelsDelivered(int $orderId): bool
    {
        if ((Orders::byId($orderId)['status'] ?? '') !== 'shipped') return false;
        return !self::parcelsOutstanding($orderId);
    }

    /**
     * Whether a parcel of the order is still on the way: an admin shipment not yet shipped or not yet
     * delivered, or a carrier label neither delivered nor cancelled. A shipped shipment without a tracking
     * number (an all-items "shipped" transition) travels under the order's carrier label when it has one.
     */
    private static function parcelsOutstanding(int $orderId): bool
    {
        $store = StoreContext::current()->id();
        $stmt = Db::get()->prepare("SELECT
                (SELECT COUNT(*) FROM shipments s WHERE s.order_id = ? AND s.store_id = ? AND s.status <> 'cancelled'
                    AND NOT (s.status = 'shipped' AND COALESCE(s.tracking_status, '') = 'delivered')
                    AND NOT (s.status = 'shipped' AND COALESCE(s.tracking_number, '') = ''
                        AND EXISTS (SELECT 1 FROM shipping_labels l WHERE l.order_id = s.order_id AND l.store_id = s.store_id AND l.status <> 'cancelled')))
              + (SELECT COUNT(*) FROM shipping_labels WHERE order_id = ? AND store_id = ? AND status NOT IN ('delivered', 'cancelled'))");
        $stmt->execute([$orderId, $store, $orderId, $store]);
        return (int)$stmt->fetchColumn() > 0;
    }

    private static function applyTrackingUpdate(array $labelRow, string $carrierId, string $awb, string $status, string $rawPayload): array
    {
        StoreContext::current()->assertPermission('shipping');
        $db = Db::get();
        $eventId = 'shipping_' . hash('sha256', $carrierId . "\0" . $rawPayload);
        $claim = Idempotency::claim($eventId);
        if ($claim === 'in_flight') return ['handled' => false, 'reason' => 'in_flight', 'retry' => true];
        if ($claim === 'done') return ['handled' => false, 'reason' => 'already_processed', 'duplicate' => true];

        // Forward-only: the label may move to this status from an equal or lower rank, or from a
        // legacy status outside the table; never from a higher rank (except failed → in_transit, a re-sent
        // parcel) and never out of "cancelled".
        $from = self::trackingSources($status);
        $known = array_merge(array_keys(self::TRACKING_STATUS_RANK), ['cancelled']);
        try {
            $update = $db->prepare("UPDATE shipping_labels SET status = ?, updated_at = " . Db::now() . "
                WHERE awb = ? AND carrier = ? AND store_id = ?
                  AND (status IN (" . implode(',', array_fill(0, count($from), '?')) . ")
                       OR status NOT IN (" . implode(',', array_fill(0, count($known), '?')) . "))");
            $update->execute([$status, $awb, $carrierId, StoreContext::current()->id(), ...$from, ...$known]);
        } catch (\Throwable $e) {
            Idempotency::unmark($eventId);
            throw $e;
        }
        if ($update->rowCount() === 0) {
            Idempotency::complete($eventId);
            return ['handled' => false, 'reason' => 'stale_status', 'awb' => $awb, 'status' => $status, 'order_id' => (int)$labelRow['order_id']];
        }

        $orderId = (int)$labelRow['order_id'];
        $result  = ['handled' => true, 'awb' => $awb, 'status' => $status, 'order_id' => $orderId];
        try {
            // The admin shipment of this same parcel (its tracking number is the label AWB) follows the label.
            $shipmentKnown = array_keys(self::TRACKING_STATUS_RANK);
            $db->prepare("UPDATE shipments SET tracking_status = ?, updated_at = " . Db::now() . ",
                    delivered_at = CASE WHEN ? = 'delivered' THEN COALESCE(delivered_at, " . Db::now() . ") ELSE delivered_at END
                WHERE order_id = ? AND store_id = ? AND status = 'shipped' AND tracking_number IS NOT NULL
                  AND LOWER(REPLACE(REPLACE(tracking_number, ' ', ''), '-', '')) = ?
                  AND (tracking_status IS NULL OR tracking_status IN (" . implode(',', array_fill(0, count($from), '?')) . ")
                       OR tracking_status NOT IN (" . implode(',', array_fill(0, count($shipmentKnown), '?')) . "))")
                ->execute([$status, $status, $orderId, StoreContext::current()->id(), strtolower(str_replace([' ', '-'], '', $awb)), ...$from, ...$shipmentKnown]);
        } catch (\Throwable $e) {
            Idempotency::unmark($eventId);
            throw $e;
        }

        // Auto-transition order once its last parcel is delivered. OrderWorkflow owns its deferred jobs.
        try {
            if ($status === 'delivered') self::awaitOrderLock($orderId);
        } catch (\Throwable $e) {
            Idempotency::unmark($eventId);
            throw $e;
        }
        if ($status === 'delivered' && self::parcelsOutstanding($orderId)) {
            $result['transitioned'] = false;
        } elseif ($status === 'delivered' && self::collectCodAfterCancel($orderId)) {
            // R73 (review round 31, medium 5): the labelled last parcel of a part-shipped cash-on-delivery order cancelled
            // before payment, as applyShipmentTracking() (was: an incident, the collected money never recorded).
            $result['transitioned'] = false;
            $result['cod_collected'] = true;
        } elseif ($status === 'delivered' && !in_array($orderStatus = (string)(Orders::byId($orderId)['status'] ?? ''), ['shipped', 'delivered'], true)) {
            // The parcel is delivered but the order was never marked shipped (or was cancelled): the label keeps
            // the status, the order is left to the operator. Throwing here made the carrier retry a 500 forever.
            $result['transitioned'] = false;
            $result['order_status'] = $orderStatus;
            IncidentMonitor::report('shipping.delivered_unshipped_order', 'webhook', 'warning',
                ['order_id' => $orderId, 'carrier' => $carrierId, 'awb' => $awb, 'order_status' => $orderStatus]);
        } elseif ($status === 'delivered') {
            try {
                OrderWorkflow::transition($orderId, 'delivered');
                $result['transitioned'] = true;
            } catch (\Throwable $e) {
                $currentOrder = Orders::byId($orderId);
                if (($currentOrder['status'] ?? '') === 'delivered') {
                    $result['transitioned'] = true;
                } else {
                    Idempotency::unmark($eventId);
                    throw $e;
                }
            }
        }
        // Capability review 812: as applyShipmentTracking().
        if ($status === 'delivered') PaymentService::flagDoorCashCredited($orderId);
        Idempotency::complete($eventId);

        return $result;
    }

    /**
     * A status the shop polled from the carrier (PacketaTracking) for a label of the current store, applied like a
     * tracking webhook (forward-only, the order delivered with its last parcel). $eventKey names the carrier's status
     * event, so the same status polled twice is applied once.
     * @return array{handled: bool, reason?: string, awb?: string, status?: string, order_id?: int, transitioned?: bool}
     */
    public static function applyPolledTracking(string $carrierId, string $awb, string $status, string $eventKey): array
    {
        StoreContext::current()->assertPermission('shipping');
        if (!array_key_exists($status, self::TRACKING_STATUS_RANK)) return ['handled' => false, 'reason' => 'unknown_status'];
        $stmt = Db::get()->prepare("SELECT * FROM shipping_labels WHERE awb = :awb AND carrier = :carrier AND store_id = :store LIMIT 1");
        $stmt->execute([':awb' => $awb, ':carrier' => $carrierId, ':store' => StoreContext::current()->id()]);
        $label = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$label) return ['handled' => false, 'reason' => 'unknown_awb', 'awb' => $awb];
        return self::applyTrackingUpdate($label, $carrierId, $awb, $status, "poll\0{$awb}\0{$status}\0{$eventKey}");
    }

    /**
     * Get tracking info for an AWB from the carrier adapter.
     */
    public static function trackShipment(string $carrierId, string $awb): array
    {
        return self::findAdapter($carrierId)->trackShipment($awb);
    }

    // ─── Private helpers ────────────────────────────────────────────────────────

    private static function databaseRates(string $country, int $weightG, int $subtotal, bool $cod, int $volumeCm3): array
    {
        $db = Db::get();
        $storeId = StoreContext::current()->providerId();
        StoreContext::current()->assertPermission('shipping');

        $stmt = $db->prepare("SELECT zone_code FROM shipping_zone_countries WHERE store_id = :store AND country = :country ORDER BY id");
        $stmt->execute([':store' => $storeId, ':country' => $country]);
        $zones = array_values(array_unique(array_filter(array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'zone_code'))));
        if (empty($zones)) {
            return [];
        }

        $zonePlaceholders = implode(',', array_fill(0, count($zones), '?'));
        $params = array_merge([$storeId, $storeId, $storeId, $country, $weightG, $weightG, $volumeCm3], $zones, [$weightG, $volumeCm3]);
        $stmt = $db->prepare("
            SELECT r.*, m.name AS method_name, m.description AS method_description, m.service_type,
                   m.supports_cod, m.supports_pickup, m.free_above, m.free_from_qty, m.max_weight_g, m.max_volume_cm3,
                   m.active AS method_active, m.sort_order AS method_sort, z.name AS zone_name
            FROM shipping_rates r
            JOIN shipping_methods m ON m.code = r.method_code
            JOIN shipping_zones z ON z.code = r.zone_code
            WHERE r.store_id = ? AND m.store_id = ? AND z.store_id = ?
              AND m.active = 1 AND z.active = 1 AND COALESCE(r.active, 1) = 1
              AND (r.country = ? OR r.country = '')
              AND r.weight_from_g <= ? AND r.weight_to_g >= ?
              AND (r.volume_to_cm3 IS NULL OR r.volume_to_cm3 = 0 OR r.volume_to_cm3 >= ?)
              AND r.zone_code IN ({$zonePlaceholders})
              AND (m.max_weight_g IS NULL OR m.max_weight_g = 0 OR m.max_weight_g >= r.weight_to_g OR m.max_weight_g >= ?)
              AND (m.max_volume_cm3 IS NULL OR m.max_volume_cm3 = 0 OR m.max_volume_cm3 >= ?)
            ORDER BY m.sort_order, r.sort_order, r.price
        ");
        $stmt->execute($params);

        $rates = [];
        $seen = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $methodCode = (string)$row['method_code'];
            if (isset($seen[$methodCode])) continue;
            if ($cod && empty($row['supports_cod'])) continue;

            $price = (int)$row['price'];
            $codSurcharge = $cod ? (int)($row['cod_surcharge'] ?? 0) : 0;
            $rates[] = [
                'key'             => $methodCode,
                'method_code'     => $methodCode,
                'carrier'         => $row['carrier'],
                'provider'        => $row['carrier'],
                'zone_code'       => $row['zone_code'],
                'zone_name'       => $row['zone_name'],
                'label'           => MethodLabels::name('shipping', $methodCode, (string)$row['method_name']),
                'description'     => MethodLabels::description('shipping', $methodCode, (string)($row['method_description'] ?? '')),
                'service_type'    => $row['service_type'] ?? 'parcel',
                'supports_cod'    => (bool)$row['supports_cod'],
                'supports_pickup' => (bool)$row['supports_pickup'],
                'price'           => $price + $codSurcharge,
                'base_price'      => $price,
                'cod_surcharge'   => $codSurcharge,
                'delivery_days'   => $row['delivery_days'] ?? '',
                'free_above'      => isset($row['free_above']) ? (int)$row['free_above'] : null,
                'free_from_qty'   => isset($row['free_from_qty']) ? (int)$row['free_from_qty'] : null,
            ];
            $seen[$methodCode] = true;
        }

        return $rates;
    }

    /**
     * Number of units that need physical delivery. Digital items never count,
     * so "free from N items" cannot be reached with e-books alone.
     */
    public static function physicalQuantity(array $items): int
    {
        $qty = 0;
        foreach ($items as $item) {
            if (VariantAvailability::isDigitalType((string)($item['product_type'] ?? ''))) continue;
            $qty += max(0, (int)($item['qty'] ?? 0));
        }
        return $qty;
    }

    /**
     * How many more physical units unlock free shipping on the cheapest-to-reach
     * method, or null when no quantity rule applies (no physical item in the
     * cart, no method with free_from_qty, or shipping is already free by quantity).
     */
    public static function unitsToFreeShipping(array $rates, int $physicalQty): ?int
    {
        if ($physicalQty < 1) return null;
        $missing = null;
        foreach ($rates as $rate) {
            if (($rate['free_reason'] ?? null) === 'quantity') return null;
            $threshold = (int)($rate['free_from_qty'] ?? 0);
            if ($threshold <= $physicalQty || ($rate['free_reason'] ?? null) !== null) continue;
            $missing = $missing === null ? $threshold - $physicalQty : min($missing, $threshold - $physicalQty);
        }
        return $missing;
    }

    /** Localized "add N more items for free shipping" text; empty when no hint applies. */
    public static function freeShippingHint(?int $unitsToFree): string
    {
        return $unitsToFree !== null && $unitsToFree > 0 ? I18n::plural('free_shipping_add', $unitsToFree) : '';
    }

    /**
     * Localized delivery time of a rate's delivery_days ("2" → "Delivery in 2 days", "1-2" → "Delivery in 1–2 days").
     * Empty for an unknown or zero value; free text a carrier sends is shown as it is.
     */
    public static function deliveryLabel(mixed $days): string
    {
        $days = trim(is_scalar($days) ? (string)$days : '');
        if (preg_match('/^\d+$/', $days)) return (int)$days > 0 ? I18n::plural('delivery_days', (int)$days) : '';
        if (preg_match('/^(\d+)\s*[-–]\s*(\d+)$/u', $days, $range) && (int)$range[2] > 0) {
            return I18n::plural('delivery_days', (int)$range[2], (int)$range[1] . '–' . (int)$range[2]);
        }
        return $days;
    }

    /**
     * Shipping summary for cart/checkout pages: offered rates, the requested
     * (or first) rate, its price, and the free-shipping hint for the cart items.
     */
    public static function cartQuote(array $items, int $subtotal, string $country, string $requestedMethod = '', bool $cod = false): array
    {
        $physicalQty = self::physicalQuantity($items);
        $weightG = 0;
        foreach ($items as $item) $weightG += (int)($item['weight_g'] ?? 0) * (int)($item['qty'] ?? 0);
        $currency = isset($items[0]['currency']) ? (string)$items[0]['currency'] : null; // a cart has one currency
        $rates = self::calculateRates($country, $weightG, $subtotal, $cod, 0, $physicalQty, $currency);
        $selected = $rates[0] ?? null;
        foreach ($rates as $rate) {
            if ($requestedMethod !== '' && ($rate['method_code'] ?? '') === $requestedMethod) { $selected = $rate; break; }
        }
        // Cart summaries estimate a delivered parcel, not a free in-store pickup.
        $delivery = $selected;
        foreach ($rates as $rate) {
            if (($rate['service_type'] ?? '') !== 'pickup' && ($rate['carrier'] ?? '') !== 'pickup') { $delivery = $rate; break; }
        }
        return [
            'rates' => $rates,
            'selected' => $selected,
            'weight_g' => $weightG,
            'price' => $physicalQty > 0 && $selected ? (int)$selected['price'] : 0,
            'delivery_price' => $physicalQty > 0 && $delivery ? (int)$delivery['price'] : 0,
            // R72 (review round 31, medium 9): goods to send and no method: not "free shipping" (0) but no delivery at all.
            'deliverable' => $physicalQty === 0 || $rates !== [],
            'free_above' => $delivery && !empty($delivery['free_above']) ? (int)$delivery['free_above'] : null,
            'hint' => self::freeShippingHint(self::unitsToFreeShipping($rates, $physicalQty)),
        ];
    }

    /**
     * Apply per-method free shipping (order amount or physical unit count) and
     * record which rule fired so the order shipping snapshot keeps the reason.
     */
    private static function applyFreeShippingRules(array $rates, int $subtotal, int $physicalQty): array
    {
        $quantityRules = null;
        foreach ($rates as &$rate) {
            if (!array_key_exists('free_from_qty', $rate)) {
                $quantityRules ??= self::methodQuantityRules();
                $rate['free_from_qty'] = $quantityRules[(string)($rate['method_code'] ?? $rate['key'] ?? '')] ?? null;
            }
            $freeAbove = (int)($rate['free_above'] ?? 0);
            $freeFromQty = (int)($rate['free_from_qty'] ?? 0);
            $reason = null;
            if ($freeAbove > 0 && $subtotal >= $freeAbove) $reason = 'amount';
            elseif ($freeFromQty > 0 && $physicalQty >= $freeFromQty) $reason = 'quantity';

            $rate['free_from_qty'] = $freeFromQty > 0 ? $freeFromQty : null;
            $rate['physical_qty'] = $physicalQty;
            $rate['free_reason'] = $reason;
            if ($reason !== null) {
                $rate['price'] = self::freeShippingPrice($rate);
                if (array_key_exists('base_price', $rate)) $rate['base_price'] = 0;
            }
        }
        unset($rate);
        return $rates;
    }

    /**
     * Price of a rate whose shipping is free (carrier threshold or free-shipping promotion): database rates carry
     * the COD surcharge inside their price and keep charging it; adapter/legacy rates keep COD separate.
     */
    public static function freeShippingPrice(array $rate): int
    {
        return array_key_exists('base_price', $rate) ? max(0, (int)($rate['cod_surcharge'] ?? 0)) : 0;
    }

    /** @return array<string,int> method_code => free_from_qty for adapter-priced methods */
    private static function methodQuantityRules(): array
    {
        try {
            $stmt = Db::get()->prepare("SELECT code, free_from_qty FROM shipping_methods WHERE store_id = :store AND free_from_qty > 0");
            $stmt->execute([':store' => StoreContext::current()->providerId()]);
            $rules = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) $rules[(string)$row['code']] = (int)$row['free_from_qty'];
            return $rules;
        } catch (\Throwable $e) {
            Logger::exception('shipping.free_from_qty_unavailable', $e);
            return [];
        }
    }

    /**
     * R34: whether $methodCode is collection in the seller's store, whatever the cart weighs or where the buyer lives.
     * The VAT scenario looked for a pickup quote at weight 0, which an address abroad never got (the zone's own rates
     * answered there, the pickup adapter only above their weight bands), and taxed collected goods abroad under OSS.
     * R38 (medium 2): a carrier's pick-up point (service_type "pickup", as Packeta's) is no collection in the store: the
     * goods are supplied where the point is (Slovak VAT, no reverse charge and no OSS count were charged for Austria).
     * R39 (low): a method of the store's own ("pick-up in store 2", any carrier code) is one when its type says so
     * (service_type "store_pickup"); it was taxed as a parcel to the buyer's address.
     */
    public static function isPickupMethod(string $methodCode): bool
    {
        if ($methodCode === '') return false;
        if (self::hasDatabasePricing()
            && self::isStorePickupMethod(Db::get(), $methodCode, Db::hasColumn('shipping_methods', 'store_id') ? StoreContext::current()->providerId() : null)) return true;
        foreach (self::resolveAdapters() as $adapter) {
            if ($adapter->carrierId() === 'pickup' && $methodCode === 'pickup') return true;
        }
        return false;
    }

    /**
     * R41 (medium 2): the one test of a configured collection-in-store method, shared with OssThreshold (which has no
     * store context): of the shipping methods of provider scope $providerScope (any when null, a schema without store_id),
     * the pickup carrier or adapter, or service_type "store_pickup".
     */
    public static function isStorePickupMethod(\PDO $db, string $methodCode, ?string $providerScope): bool
    {
        $stmt = $db->prepare("SELECT 1 FROM shipping_methods WHERE code = ? AND (carrier = 'pickup' OR adapter_class = 'PersonalPickup' OR service_type = 'store_pickup')"
            . ($providerScope !== null ? ' AND store_id = ?' : '') . ' LIMIT 1');
        $stmt->execute($providerScope !== null ? [$methodCode, $providerScope] : [$methodCode]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return list<string> codes of the shipping methods the store set up, active or not */
    private static function configuredMethodCodes(): array
    {
        $stmt = Db::get()->prepare("SELECT code FROM shipping_methods WHERE store_id = :store AND code <> ''");
        $stmt->execute([':store' => StoreContext::current()->providerId()]);
        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** Carriers (and method codes) the store set up as shipping methods, active or not. */
    private static function configuredCarriers(): array
    {
        $stmt = Db::get()->prepare("SELECT carrier, code FROM shipping_methods WHERE store_id = :store");
        $stmt->execute([':store' => StoreContext::current()->providerId()]);
        $carriers = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            foreach ([(string)$row['carrier'], (string)$row['code']] as $id) if ($id !== '') $carriers[$id] = true;
        }
        return array_map('strval', array_keys($carriers));
    }

    /**
     * Carriers (and method codes) with an active method that has a rate in an active zone covering $country, within its
     * limits and the rate's weight and volume band (and taking COD when $cod). R36: only the method's maximum weight was
     * checked, so in another currency GLS was offered for 8 kg to Austria where its rates end at 5 kg.
     */
    private static function allowedCarriers(string $country, int $weightG, int $volumeCm3, bool $cod, bool $codesOnly = false): array
    {
        $stmt = Db::get()->prepare("
            SELECT DISTINCT m.carrier, m.code
            FROM shipping_methods m
            JOIN shipping_rates r ON r.method_code = m.code AND r.store_id = m.store_id
            JOIN shipping_zones z ON z.code = r.zone_code AND z.store_id = m.store_id
            JOIN shipping_zone_countries c ON c.zone_code = z.code AND c.store_id = m.store_id
            WHERE m.store_id = :store AND c.country = :country
              AND m.active = 1 AND z.active = 1 AND COALESCE(r.active, 1) = 1
              AND (r.country = :rcountry OR r.country = '')
              AND r.weight_from_g <= :wfrom AND r.weight_to_g >= :wto
              AND (r.volume_to_cm3 IS NULL OR r.volume_to_cm3 = 0 OR r.volume_to_cm3 >= :rvolume)
              AND (m.max_weight_g IS NULL OR m.max_weight_g = 0 OR m.max_weight_g >= :weight)
              AND (m.max_volume_cm3 IS NULL OR m.max_volume_cm3 = 0 OR m.max_volume_cm3 >= :volume)
        " . ($cod ? " AND m.supports_cod = 1" : ''));
        $stmt->execute([':store' => StoreContext::current()->providerId(), ':country' => $country, ':rcountry' => $country,
            ':wfrom' => $weightG, ':wto' => $weightG, ':rvolume' => $volumeCm3, ':weight' => $weightG, ':volume' => $volumeCm3]);
        $carriers = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            foreach ($codesOnly ? [(string)$row['code']] : [(string)$row['carrier'], (string)$row['code']] as $id) if ($id !== '') $carriers[$id] = true;
        }
        return array_map('strval', array_keys($carriers));
    }

    private static function hasDatabasePricing(): bool
    {
        $db = Db::get();
        return self::tableExists($db, 'shipping_methods')
            && self::tableExists($db, 'shipping_zones')
            && self::tableExists($db, 'shipping_zone_countries')
            && self::tableExists($db, 'shipping_rates');
    }

    private static function tableExists(\PDO $db, string $table): bool
    {
        try {
            return Db::tableExists($table, $db);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return ShippingAdapter[] */
    private static function resolveAdapters(): array
    {
        if (!empty(self::$adapters)) {
            return self::$adapters;
        }

        // A carrier that cannot even be constructed (missing key, broken extension) is left out like an outage.
        $adapters = [];
        foreach (Adapters::availableCodes('shipping') as $code) {
            try {
                $adapters[$code] = Adapters::provider('shipping', (string)$code);
            } catch (\Throwable $e) {
                Logger::warning('shipping.adapter_unavailable', ['carrier' => (string)$code, 'exception_type' => get_class($e)]);
                IncidentMonitor::report('shipping.adapter_unavailable', 'shipping', 'warning', ['exception' => $e]);
            }
        }
        return $adapters;
    }

    /** The carrier's adapter when it reads its own tracking notification format (TrackingWebhookAdapter). */
    private static function trackingWebhookParser(string $carrierId): ?TrackingWebhookAdapter
    {
        foreach (self::resolveAdapters() as $adapter) {
            if ($adapter->carrierId() === $carrierId && $adapter instanceof TrackingWebhookAdapter) return $adapter;
        }
        return null;
    }

    private static function findAdapter(string $carrierId): ShippingAdapter
    {
        foreach (self::resolveAdapters() as $adapter) {
            if ($adapter->carrierId() === $carrierId) {
                return $adapter;
            }
        }
        throw new \RuntimeException("Unknown shipping carrier: {$carrierId}");
    }

    private static function fetchOrder(int $orderId): array
    {
        $db   = Db::get();
        $stmt = $db->prepare("SELECT * FROM orders WHERE id = :id AND store_id = :store");
        $stmt->execute([':id' => $orderId, ':store' => StoreContext::current()->id()]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$order) throw new \RuntimeException("Order not found: {$orderId}");
        return $order;
    }

    private static function legacyMethodConfig(string $method): array
    {
        return match($method) {
            'standard' => ['label' => 'Standard Delivery', 'delivery_days' => '5-7'],
            'express'  => ['label' => 'Express Delivery',  'delivery_days' => '1-2'],
            default    => ['label' => ucfirst($method),    'delivery_days' => ''],
        };
    }
}

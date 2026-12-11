<?php
/**
 * Merchant-listing fields of the Product JSON-LD from the store setting `seo.product` in stores.json (Google Search
 * Console "Merchant listings": brand and GTIN fallbacks, offers.itemCondition, offers.shippingDetails and
 * offers.hasMerchantReturnPolicy). A store without seo.product renders its Product JSON-LD unchanged. A part of the
 * setting that is not valid is left out, never guessed; `php cli/setup.php doctor` names it (problems()).
 *
 *   "seo": {"product": {
 *       "brand": "AEON",                      brand of products without one of their own
 *       "gtin_attribute": "isbn",             product attribute holding the GTIN of products without one (ISBN-13 …)
 *       "item_condition": "NewCondition",     default; UsedCondition, RefurbishedCondition, DamagedCondition
 *       "shipping": {"country": "SK", "rate_minor": 350, "handling_days": [0, 1], "transit_days": [1, 2]},
 *       "return_policy": {"days": 14, "method": "ReturnByMail", "fees": "ReturnFeesCustomerResponsibility", "country": "SK"}
 *   }}
 *
 * shipping.rate_minor is the price of the delivery of one item in minor units of the store's currency; digital products
 * are delivered free and without transit and carry no return policy.
 */
final class MerchantListingJsonLd
{
    private const CONDITIONS = ['NewCondition', 'UsedCondition', 'RefurbishedCondition', 'DamagedCondition'];
    private const RETURN_METHODS = ['ReturnByMail', 'ReturnInStore', 'ReturnAtKiosk'];
    private const RETURN_FEES = ['FreeReturn', 'ReturnFeesCustomerResponsibility', 'OriginalShippingFees'];
    private const MAX_DAYS = 365;

    /**
     * $product: the storefront product (custom_fields), $digital: delivered as a download, $storeCurrency: the currency
     * of shipping.rate_minor, $storeCountry: the seller's country (return policy country when none is set).
     */
    public static function apply(array $jsonLd, array $product, mixed $config, bool $digital, string $storeCurrency, string $storeCountry = ''): array
    {
        [$settings] = self::parse($config);
        if ($settings === []) return $jsonLd;
        if (!isset($jsonLd['brand']) && isset($settings['brand'])) $jsonLd['brand'] = ['@type' => 'Brand', 'name' => $settings['brand']];
        if (isset($settings['gtin_attribute']) && array_intersect_key($jsonLd, array_flip(['gtin8', 'gtin12', 'gtin13', 'gtin14'])) === []) {
            $value = $product['custom_fields'][$settings['gtin_attribute']] ?? '';
            // ISBN-13 978-80-89285-15-0 → 9788089285150; only a GTIN with a valid GS1 check digit is published.
            $gtin = is_scalar($value) ? (string)ProductEditor::gtin((string)preg_replace('/[\s-]+/', '', (string)$value)) : '';
            if ($gtin !== '') $jsonLd['gtin' . strlen($gtin)] = $gtin;
        }
        if (!is_array($jsonLd['offers'] ?? null)) return $jsonLd;
        $jsonLd['offers']['itemCondition'] = 'https://schema.org/' . $settings['item_condition'];
        $shipping = $settings['shipping'] ?? null;
        // rate_minor is in the store's currency: an offer in another one gets no shipping rate rather than a wrong one.
        $currency = strtoupper((string)($jsonLd['offers']['priceCurrency'] ?? ''));
        if ($shipping !== null && $currency === strtoupper($storeCurrency)) {
            $days = static fn(array $range): array => ['@type' => 'QuantitativeValue', 'minValue' => $range[0], 'maxValue' => $range[1], 'unitCode' => 'DAY'];
            $delivery = array_filter([
                'handlingTime' => isset($shipping['handling_days']) ? $days($shipping['handling_days']) : null,
                'transitTime' => $digital ? $days([0, 0]) : (isset($shipping['transit_days']) ? $days($shipping['transit_days']) : null),
            ]);
            $jsonLd['offers']['shippingDetails'] = [
                '@type' => 'OfferShippingDetails',
                'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => Money::decimal($digital ? 0 : $shipping['rate_minor'], $currency), 'currency' => $currency],
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => $shipping['country']],
            ] + ($delivery === [] ? [] : ['deliveryTime' => ['@type' => 'ShippingDeliveryTime'] + $delivery]);
        }
        $returns = $settings['return_policy'] ?? null;
        $returnCountry = $returns['country'] ?? $shipping['country'] ?? (preg_match('/^[A-Za-z]{2}$/', $storeCountry) ? strtoupper($storeCountry) : '');
        if ($returns !== null && !$digital && $returnCountry !== '') {
            $jsonLd['offers']['hasMerchantReturnPolicy'] = [
                '@type' => 'MerchantReturnPolicy',
                'applicableCountry' => $returnCountry,
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                'merchantReturnDays' => $returns['days'],
                'returnMethod' => 'https://schema.org/' . $returns['method'],
                'returnFees' => 'https://schema.org/' . $returns['fees'],
            ];
        }
        return $jsonLd;
    }

    /** Why parts of a store's seo.product are left out of the Product JSON-LD (English, for the doctor); [] when none. */
    public static function problems(mixed $config): array
    {
        return self::parse($config)[1];
    }

    /** @return array{0: array, 1: list<string>} the valid settings ([] when not set) and the problems found */
    private static function parse(mixed $config): array
    {
        if ($config === null) return [[], []];
        if (!is_array($config) || ($config !== [] && array_is_list($config))) return [[], ['seo.product must be an object']];
        $settings = ['item_condition' => 'NewCondition'];
        $problems = [];
        if (array_key_exists('brand', $config)) {
            $brand = is_string($config['brand']) ? trim($config['brand']) : '';
            if ($brand !== '' && mb_strlen($brand) <= 150) $settings['brand'] = $brand;
            else $problems[] = 'seo.product.brand must be a name of 1 to 150 characters';
        }
        if (array_key_exists('gtin_attribute', $config)) {
            $attribute = $config['gtin_attribute'];
            // The custom field names the storefront publishes (StorefrontViewModel::customFields()).
            if (is_string($attribute) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,79}$/', $attribute)) $settings['gtin_attribute'] = $attribute;
            else $problems[] = 'seo.product.gtin_attribute must be a product attribute key (letters, digits, _ . -)';
        }
        if (array_key_exists('item_condition', $config)) {
            if (in_array($config['item_condition'], self::CONDITIONS, true)) $settings['item_condition'] = $config['item_condition'];
            else $problems[] = 'seo.product.item_condition must be one of ' . implode(', ', self::CONDITIONS);
        }
        if (array_key_exists('shipping', $config)) {
            [$shipping, $error] = self::shipping($config['shipping']);
            if ($shipping !== null) $settings['shipping'] = $shipping; else $problems[] = 'seo.product.shipping is left out: ' . $error;
        }
        if (array_key_exists('return_policy', $config)) {
            [$returns, $error] = self::returnPolicy($config['return_policy']);
            if ($returns !== null) $settings['return_policy'] = $returns; else $problems[] = 'seo.product.return_policy is left out: ' . $error;
        }
        return [$settings, $problems];
    }

    /** @return array{0: ?array, 1: string} */
    private static function shipping(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) return [null, 'it must be an object'];
        $country = self::country($value['country'] ?? null);
        if ($country === null) return [null, 'country must be an ISO 3166-1 alpha-2 code (SK)'];
        $rate = $value['rate_minor'] ?? null;
        if (!is_int($rate) || $rate < 0) return [null, 'rate_minor must be a whole number of minor units (350 = 3.50), 0 for free delivery'];
        $shipping = ['country' => $country, 'rate_minor' => $rate];
        foreach (['handling_days', 'transit_days'] as $key) {
            if (!array_key_exists($key, $value)) continue;
            $range = $value[$key];
            if (!is_array($range) || !array_is_list($range) || count($range) !== 2 || !is_int($range[0]) || !is_int($range[1])
                || $range[0] < 0 || $range[0] > $range[1] || $range[1] > self::MAX_DAYS) {
                return [null, "{$key} must be [min, max] whole days, 0 <= min <= max <= " . self::MAX_DAYS];
            }
            $shipping[$key] = $range;
        }
        return [$shipping, ''];
    }

    /** @return array{0: ?array, 1: string} */
    private static function returnPolicy(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) return [null, 'it must be an object'];
        $days = $value['days'] ?? null;
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) return [null, 'days must be the return window in whole days, 1 to ' . self::MAX_DAYS];
        $method = $value['method'] ?? 'ReturnByMail';
        if (!in_array($method, self::RETURN_METHODS, true)) return [null, 'method must be one of ' . implode(', ', self::RETURN_METHODS)];
        $fees = $value['fees'] ?? 'ReturnFeesCustomerResponsibility';
        if (!in_array($fees, self::RETURN_FEES, true)) return [null, 'fees must be one of ' . implode(', ', self::RETURN_FEES)];
        $returns = ['days' => $days, 'method' => $method, 'fees' => $fees];
        if (array_key_exists('country', $value)) {
            $country = self::country($value['country']);
            if ($country === null) return [null, 'country must be an ISO 3166-1 alpha-2 code (SK)'];
            $returns['country'] = $country;
        }
        return [$returns, ''];
    }

    private static function country(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[A-Za-z]{2}$/', $value) ? strtoupper($value) : null;
    }
}

<?php
/**
 * Packeta home delivery (carrier "packeta_home", docs/PACKETA.md "Home delivery"): the parcel goes to the customer's
 * address. The packet's addressId is the home-delivery carrier chosen for the destination country (PacketaSettings::
 * homeCarriers(): Packeta Home in SK, Zásilkovna domů in CZ, Austrian Post in AT, Packeta's address delivery in HU, PL,
 * RO and DE by default) and the packet carries street, house number, city and postal code.
 *
 * Rates, the API connection, cancellation and tracking (packetStatus) are those of PacketaShipping; prices come from the
 * store's shipping_rates rows of carrier "packeta_home" (Packeta's built-in tiers as a fallback). No pick-up point is
 * chosen. A country is served only with a carrier for it, within the carrier's maximum weight and, for cash on delivery,
 * by a carrier that takes it (the stored carrier list, syncCarriers()). The label is the carrier's own label
 * (packetCourierNumber + packetCourierLabelPdf, A6) as Packeta asks for home delivery; a carrier without API labels
 * gets Packeta's label. Every home-delivery carrier requires the recipient's phone (requiresPhone in the carrier list).
 */
class PacketaHomeShipping extends PacketaShipping
{
    public const CARRIER = 'packeta_home';

    public function carrierId(): string
    {
        return self::CARRIER;
    }

    public function getRates(array $params): array
    {
        $country = strtoupper((string)($params['country'] ?? 'SK'));
        // Built-in prices only with the Packet API connected: home-delivery packets are booked through it. The store's own
        // "packeta_home" method (Admin → Shipping) is offered by its rates instead.
        if (!PacketaSettings::configured()) return [];
        if (!$this->deliversTo($country, (int)($params['weight_g'] ?? 0), !empty($params['cod']))) return [];
        return array_map(static function (array $rate): array {
            $rate['label'] = I18n::t('carrier.packeta_home') . ((int)($rate['price'] ?? 0) === 0 ? ' — ' . I18n::t('free') : '');
            return $rate;
        }, parent::getRates($params));
    }

    /**
     * Home delivery reaches $country for this parcel: a carrier is set for the country and, when the carrier list is
     * stored, the parcel is within the carrier's maximum weight, cash on delivery only with a carrier that takes it, and no
     * carrier needing customs data or parcel dimensions (the shop sends neither). Also applied to the store's own rates
     * (ShippingService::calculateRates()).
     */
    public function deliversTo(string $country, int $weightG, bool $cod): bool
    {
        $id = PacketaSettings::homeCarrier($country);
        if ($id === '') return false;
        $list = $this->homeCarrierList();
        if ($list === []) return true; // not synced yet: Packeta's own validation refuses what its carrier cannot take
        $carrier = $list[$id] ?? null;
        if ($carrier === null) return false; // no longer available at Packeta (or not a home-delivery carrier)
        if ($carrier['country'] !== strtoupper($country) || !empty($carrier['customs']) || !empty($carrier['requires_size'])) return false;
        if ((int)$carrier['max_weight_g'] > 0 && $weightG > (int)$carrier['max_weight_g']) return false;
        return !$cod || !empty($carrier['cod']);
    }

    /**
     * Carriers that refuse a phone number of another country than the destination (live 2026-11-30: HU "This carrier
     * requires a valid phone number of the destination country"), by country => calling code.
     */
    private const DESTINATION_PHONE = ['HU' => '36'];

    /**
     * Checkout refusal (i18n key) for this delivery: every home-delivery carrier needs the recipient's phone; where the
     * carrier takes only a local number, an international one must have the destination's calling code (a number
     * without one is read as local by Packeta).
     */
    public function checkoutError(string $country, string $phone): ?string
    {
        $digits = (string)preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 6) return 'checkout.error.phone_required_home';
        $code = self::DESTINATION_PHONE[strtoupper($country)] ?? null;
        $international = str_starts_with(trim($phone), '+') || str_starts_with($digits, '00');
        if ($code !== null && $international && !str_starts_with(ltrim(str_starts_with($digits, '00') ? substr($digits, 2) : $digits, '0'), $code)) {
            return 'checkout.error.phone_country_home';
        }
        return null;
    }

    public function pickupPointRequired(): bool
    {
        return false;
    }

    public function pickupPointsListed(string $country): bool
    {
        return true;
    }

    public function pickupWidgetEnabled(): bool
    {
        return false;
    }

    public function pickupWidget(string $country, string $locale = 'en', int $weightG = 0): ?array
    {
        return null;
    }

    public function pickupPoints(string $country, string $postalCode = ''): array
    {
        return [];
    }

    public function pickupPoint(string $country, string $id): ?array
    {
        return null;
    }

    public function verifyPickupPoint(string $country, string $pointId, array $context = []): ?array
    {
        return null;
    }

    /**
     * The home-delivery packet: the recipient and parcel as for a pick-up point, addressId = the destination country's
     * home-delivery carrier, then the delivery address. The house number is sent apart when the street ends in one
     * (some carriers require it, separateHouseNumber).
     * @return array<string, string>
     */
    public function packetAttributes(array $order): array
    {
        $address = self::shippingAddress($order);
        $country = strtoupper(trim((string)($address['country'] ?? '')));
        $carrier = PacketaSettings::homeCarrier($country);
        if ($carrier === '') throw new \RuntimeException("Packeta home delivery has no carrier for {$country} (Admin → Shipping → Packeta)");
        if (self::recipientPhone($order) === '') throw new \RuntimeException('Packeta home delivery needs the recipient\'s phone number (every home-delivery carrier requires it)');
        [$street, $houseNumber] = self::splitStreet(trim((string)($address['street'] ?? '')));
        $city = trim((string)($address['city'] ?? ''));
        $zip = trim((string)($address['zip'] ?? ''));
        if ($street === '' || $city === '' || $zip === '') throw new \RuntimeException('Packeta home delivery needs the street, city and postal code of the delivery address');
        return $this->recipientAttributes($order, $carrier, [
            'street' => mb_substr($street, 0, 64),
            'houseNumber' => $houseNumber !== '' ? mb_substr($houseNumber, 0, 16) : null,
            'city' => mb_substr($city, 0, 64),
            // Digits only lose their spaces ("811 01" → "81101"); "SW1A 1AA" or "00-950" stay as written.
            'zip' => preg_match('/^[\d\s]+$/', $zip) ? (string)preg_replace('/\s+/', '', $zip) : $zip,
        ]);
    }

    /**
     * "Hlavná 12" → ["Hlavná", "12"], "Českomoravská 2408/1a" → ["Českomoravská", "2408/1a"]; a street without a
     * trailing number stays whole with no house number.
     * @return array{0: string, 1: string}
     */
    public static function splitStreet(string $street): array
    {
        $street = trim((string)preg_replace('/\s+/u', ' ', $street));
        if (preg_match('/^(.*\D)\s*,?\s+(\d[\p{L}\p{N}\/\-]*)$/u', $street, $m) && trim($m[1], " ,") !== '') return [trim($m[1], " ,"), $m[2]];
        return [$street, ''];
    }

    /**
     * The carrier's own label (packetCourierNumber, then packetCourierLabelPdf); Packeta's label for a carrier without
     * API labels (apiAllowed false in the carrier list), which Packeta relabels at no charge.
     */
    protected function packetLabel(PacketaApi $api, string $packetId): string
    {
        $carrier = $this->homeCarrierList()[$this->labelCarrierId ?? ''] ?? null;
        if ($carrier !== null && empty($carrier['carrier_label'])) return parent::packetLabel($api, $packetId);
        return $api->packetCourierLabelPdf($packetId, $api->packetCourierNumber($packetId));
    }

    /** The carrier of the packet being labelled (generateLabel()), for packetLabel(). */
    private ?string $labelCarrierId = null;

    public function generateLabel(array $order): array
    {
        $address = self::shippingAddress($order);
        $this->labelCarrierId = PacketaSettings::homeCarrier((string)($address['country'] ?? ''));
        try {
            return parent::generateLabel($order);
        } finally {
            $this->labelCarrierId = null;
        }
    }
}

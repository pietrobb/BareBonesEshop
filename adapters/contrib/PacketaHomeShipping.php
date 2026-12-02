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
 * (packetCourierNumberV2 + packetCourierLabelPdf, A6) as Packeta asks for home delivery; a carrier without API labels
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

    /** Longest street (without the house number), house number, city, name and surname a home-delivery packet takes (docs: PacketAttributes). */
    public const MAX_STREET = 32;
    public const MAX_HOUSE_NUMBER = 16;
    public const MAX_CITY = 32;
    public const MAX_NAME = 32;

    /**
     * R68 (review round 27, medium 3): what may follow the house number in a Slovak, Czech, Polish, Hungarian or Austrian
     * address line without being part of it: the flat, door, entrance or floor ("byt 4", "č. b. 4", "č.d. 12" = door,
     * "m. 4", "lok. 2", "3. em. 4", "Top 5", "vchod B", "3. poschodie", "apt 2").
     */
    private const UNIT_MARKERS = '(?:byt|č\.\s*b\.|čb\.|č\.\s*d(?:v)?\.|č\.\s*dverí|dvere|vchod|poschodie|posch\.|podlažie|podlaží|patro|apt\.?|apartment|flat|unit|suite'
        . '|m\.|m(?=\s?\d)|lok\.?|lokal|mieszkanie|em\.|emelet|ajtó|fszt\.?|fsz\.?|top|stiege|stg\.|tür|whg\.?|wohnung)';

    /**
     * Checkout refusal (i18n key) for this delivery: the recipient's phone where the carrier requires it (every
     * home-delivery carrier does; requiresPhone in the stored carrier list), 6 to 15 digits, and where the carrier takes
     * only a local number, an international one must have the destination's calling code (a number without one is read
     * as local by Packeta). R68 (review round 27, medium 2/3): then the address ($address: street, city, name) within
     * Packeta's limits (street 32 characters without the house number, house number 16, city 32, name and surname 32
     * each), with a house number where the carrier needs it apart (separateHouseNumber). Was: cut at 64 characters on the
     * label, or refused by Packeta only when the merchant created it.
     */
    public function checkoutError(string $country, string $phone, array $address = []): ?string
    {
        $carrier = $this->homeCarrierList()[PacketaSettings::homeCarrier($country)] ?? null;
        $digits = (string)preg_replace('/\D/', '', $phone);
        $national = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        if ($digits === '' && $carrier !== null && ($carrier['requires_phone'] ?? true) === false) return self::addressError($carrier, $address);
        if (strlen($national) < 6) return 'checkout.error.phone_required_home';
        if (strlen($national) > 15) return 'checkout.error.phone_invalid_home';
        $code = self::DESTINATION_PHONE[strtoupper($country)] ?? null;
        $international = str_starts_with(trim($phone), '+') || str_starts_with($digits, '00');
        if ($code !== null && $international && !str_starts_with(ltrim($national, '0'), $code)) {
            return 'checkout.error.phone_country_home';
        }
        return self::addressError($carrier, $address);
    }

    /** The address check of checkoutError(): an i18n key, or null. Without the carrier list the house number is optional. */
    private static function addressError(?array $carrier, array $address): ?string
    {
        if (!isset($address['street']) && !isset($address['city']) && !isset($address['name'])) return null;
        [$street, $houseNumber] = self::splitStreet((string)($address['street'] ?? ''));
        // R69 (review round 28, medium): the courier finds no door without a number, whatever the carrier. Was: asked only
        // by a carrier needing the house number apart (separateHouseNumber).
        if (trim((string)($address['street'] ?? '')) !== '' && $houseNumber === '') return 'checkout.error.house_number_home';
        if (mb_strlen($street) > self::MAX_STREET || mb_strlen($houseNumber) > self::MAX_HOUSE_NUMBER) return 'checkout.error.street_too_long_home';
        if (mb_strlen(trim((string)($address['city'] ?? ''))) > self::MAX_CITY) return 'checkout.error.city_too_long_home';
        $name = trim((string)($address['name'] ?? ''));
        if ($name !== '' && self::nameTooLong($name)) return 'checkout.error.name_too_long_home';
        return null;
    }

    /** The name or the surname (the last word) is longer than Packeta takes, after its characters are cleaned. */
    private static function nameTooLong(string $fullName): bool
    {
        $words = explode(' ', self::packetText($fullName, 400));
        $surname = (string)array_pop($words);
        return mb_strlen($surname) > self::MAX_NAME || mb_strlen(implode(' ', $words)) > self::MAX_NAME;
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
     * home-delivery carrier, then the delivery address: street, the house number apart (parseStreet()), city and postal
     * code; a flat or floor written after the house number goes to the note. R68 (review round 27, medium 2/3): an
     * address beyond Packeta's limits, a carrier needing the house number apart without one, or a recipient without the
     * e-mail or phone the carrier requires is refused with what to correct (PacketaApiException, shown in the admin) —
     * was: street and city cut at 64 characters (Packeta takes 32) and a wrong house number for "Hlavná 1, byt 4".
     * @return array<string, string>
     */
    public function packetAttributes(array $order): array
    {
        $address = self::shippingAddress($order);
        $country = strtoupper(trim((string)($address['country'] ?? '')));
        $carrierId = PacketaSettings::homeCarrier($country);
        if ($carrierId === '') throw new \RuntimeException("Packeta home delivery has no carrier for {$country} (Admin → Shipping → Packeta)");
        $carrier = $this->homeCarrierList()[$carrierId] ?? null;
        [$street, $houseNumber, $unit] = self::parseStreet(trim((string)($address['street'] ?? '')));
        $city = trim((string)($address['city'] ?? ''));
        $zip = trim((string)($address['zip'] ?? ''));
        if ($street === '' && $houseNumber !== '') $street = $city; // R69: a village without streets ("Č.p. 45")
        if ($street === '' || $city === '' || $zip === '') throw new \RuntimeException('Packeta home delivery needs the street, city and postal code of the delivery address');
        $faults = [];
        if (self::recipientPhone($order) === '' && ($carrier['requires_phone'] ?? true) !== false) {
            $faults[] = ['name' => 'phone', 'message' => 'the carrier requires the recipient\'s phone number (6 to 15 digits); the order has none'];
        }
        if (!empty($carrier['requires_email']) && !filter_var(trim((string)($order['customer_email'] ?? '')), FILTER_VALIDATE_EMAIL)) {
            $faults[] = ['name' => 'email', 'message' => 'the carrier requires the recipient\'s e-mail; the order has none'];
        }
        if ($houseNumber === '') { // R69: as the checkout (addressError()), whatever the carrier
            $faults[] = ['name' => 'houseNumber', 'message' => "the courier needs the house number and \"{$street}\" has none"];
        }
        if (mb_strlen($street) > self::MAX_STREET) $faults[] = ['name' => 'street', 'message' => "\"{$street}\" has " . mb_strlen($street) . ' characters, at most ' . self::MAX_STREET . ' (without the house number)'];
        if (mb_strlen($houseNumber) > self::MAX_HOUSE_NUMBER) $faults[] = ['name' => 'houseNumber', 'message' => "\"{$houseNumber}\" has more than " . self::MAX_HOUSE_NUMBER . ' characters'];
        if (mb_strlen($city) > self::MAX_CITY) $faults[] = ['name' => 'city', 'message' => "\"{$city}\" has " . mb_strlen($city) . ' characters, at most ' . self::MAX_CITY];
        $name = trim((string)($address['name'] ?? '')) ?: (string)($order['customer_name'] ?? '');
        if (self::nameTooLong($name)) $faults[] = ['name' => 'name', 'message' => 'the name and the surname take at most ' . self::MAX_NAME . ' characters each'];
        if ($faults !== []) {
            throw new PacketaApiException('AddressInvalid', PacketaApiException::readable('AddressInvalid',
                'Packeta home delivery cannot take the order\'s delivery address as it is (nothing was sent to Packeta); agree a shorter form with the customer and book the parcel in the Packeta client portal', $faults), $faults);
        }
        $note = trim((string)preg_replace('/[";]+/', ' ', $unit));
        return $this->recipientAttributes($order, $carrierId, [
            'note' => $note !== '' ? mb_substr($note, 0, 128) : null,
            'street' => $street,
            'houseNumber' => $houseNumber !== '' ? $houseNumber : null,
            'city' => $city,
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
        [$name, $number] = self::parseStreet($street);
        return [$name, $number];
    }

    /**
     * R68 (review round 27, medium 3): street, house number and what follows it (flat, door, floor) of one address line.
     * The house number is the first number after the street name that ends the line or is followed by a comma, another
     * number or a flat/floor marker (UNIT_MARKERS): "Bratislavská 1, byt 4" → ["Bratislavská", "1", "byt 4"],
     * "Mierová 75, č.d. 12" → ["Mierová", "75", "č.d. 12"], "Dolná 5 / 7" → ["Dolná", "5/7", ""], "Ul. 17. listopadu
     * 1234/5" → ["Ul. 17. listopadu", "1234/5", ""], "Lhota č.p. 12" → ["Lhota", "12", ""], "Fő u. 12. 3/4" →
     * ["Fő u.", "12", "3/4"]. Was: the last number of the line ("Bratislavská 1, byt 4" → house number 4).
     * @return array{0: string, 1: string, 2: string}
     */
    public static function parseStreet(string $line): array
    {
        $line = trim((string)preg_replace('/\s+/u', ' ', $line), " ,");
        // R70 (review round 29, medium 4): a number typed onto the street name ("Hlavná12", "Fő u.12.") starts a word.
        $line = (string)preg_replace('/(?<=\p{Ll}|\p{Ll}\.)(?=\d)/u', ' ', $line);
        $line = (string)preg_replace('~(\d\p{L}?)\s*/\s*(?=\d)~u', '$1/', $line);
        // R70: a flat or stair after a slash ("5/Top 3", "9/Stiege 2") is not part of the house number (was: "5/Top 3" → 3).
        $line = (string)preg_replace('~(?<=\d|\d\p{L})\.?\s*/\s*(?=' . self::UNIT_MARKERS . '(?!\p{L}))~iu', ', ', $line);
        // "č.p. 12", "čp. 12", "č. or. 5", "súp. č. 12", "č. 12": the word "number" before the house number.
        $line = trim((string)preg_replace('/(?<=[\s,]|^)(?:č\.\s*p\.|čp\.|č\.\s*or\.|súp\.\s*č\.|č\.)\s*(?=\d)/iu', '', $line));
        // R69 (review round 28, medium): a range or a lettered number joined by a hyphen ("12-14", "12-A") is one house number.
        // R70 (review round 29, medium 4): a letter joined to the number may end in a full stop ("12a."), one apart not
        // before another number ("5 m 3": flat 3); after a slash a letter may carry digits ("100/A1") or stand apart ("12 B").
        $letter = '(?:[A-Za-z](?!\p{L})|\s[A-Za-z](?![\p{L}.])(?!\s?\d))';
        $pattern = '~(?<=^|[\s,])(\d+' . $letter . '?(?:-(?:\d+\p{L}?|\p{L})(?![\p{L}\d]))?(?:/(?:\d+' . $letter . '?|\p{L}\d*(?!\p{L})))*)\.?(?=$|[\s,;()\-–])~u';
        if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $offset = (int)$match[0][1];
                $street = trim(substr($line, 0, $offset), " ,");
                $rest = trim(substr($line, $offset + strlen($match[0][0])));
                if (!preg_match('/\p{L}/u', $street)) continue; // "29. augusta 5": a number of the street's name
                // R69: a Hungarian floor in Roman numerals ("12. II. 4.") follows the house number too.
                // R70: "II/4." (floor II, door 4) as well.
                if ($rest !== '' && !preg_match('/^(?:[,;(\-–]|\d|(?-i:[IVX]+[.\/])|' . self::UNIT_MARKERS . '(?![\p{L}]))/iu', $rest)) continue; // "17. listopadu 1234"
                return [$street, str_replace(' ', '', $match[1][0]), trim($rest, " ,;-–")];
            }
        }
        // R69 (review round 28, medium): a village without streets, its number first ("Č.p. 45 Dolná Lehota", or only
        // "Č.p. 45" with the village as the town). Not "29. augusta": a number with a full stop is part of a name.
        if (preg_match('~^(\d+(?:/\d+)?\p{L}?)(?:[\s,]+(\p{L}.*))?$~u', $line, $m)) return [trim($m[2] ?? ''), $m[1], ''];
        return [$line, '', ''];
    }

    /**
     * The carrier's own label ("courier"), or Packeta's label ("packeta") for a carrier without API labels (apiAllowed false
     * in the carrier list), which Packeta relabels at no charge. R68 (review round 27, low): decided from the order's
     * destination and stored with the label, so a reprint fetches the same kind (was: a reprint always asked for the
     * carrier's label).
     */
    public function labelKind(array $order): string
    {
        $carrier = $this->homeCarrierList()[PacketaSettings::homeCarrier((string)(self::shippingAddress($order)['country'] ?? ''))] ?? null;
        return $carrier !== null && empty($carrier['carrier_label']) ? 'packeta' : 'courier';
    }

    /**
     * The label of a home-delivery packet by its stored kind: the carrier's own (its courier number, then
     * packetCourierLabelPdf) or Packeta's. The courier number and the carrier's tracking number fetched for it are added
     * to $label (stored with the label, PacketaApi::courierNumber()).
     */
    protected function packetLabel(PacketaApi $api, string $packetId, array &$label = []): string
    {
        if (($label['label_kind'] ?? 'courier') === 'packeta') return parent::packetLabel($api, $packetId, $label);
        if ((string)($label['courier_number'] ?? '') === '') {
            $courier = $api->courierNumber($packetId);
            $label['courier_number'] = $courier['courier_number'];
            if ($courier['tracking_number'] !== '') $label['courier_tracking'] = $courier['tracking_number'];
        }
        return $api->packetCourierLabelPdf($packetId, (string)$label['courier_number']);
    }
}

<?php
/**
 * Packeta (Zásilkovna) Shipping Adapter — delivery to Packeta pick-up points and Z-BOX (docs/PACKETA.md).
 *
 * Rates come from the store's shipping_rates (built-in tiers as a fallback). Pick-up points come from the v5 branch feed
 * stored by cli/packeta-pickup-points.php, or from the Packeta map widget in the checkout (checked on the server).
 * Labels, cancellation and tracking call the Packet API (PacketaApi) once an API key and API password are set
 * (PacketaSettings: Admin → Shipping → Packeta, or SHIP_PACKETA_API_KEY / SHIP_PACKETA_API_PASSWORD / SHIP_PACKETA_SENDER).
 * Without them nothing is invented: labels are unavailable, or mock labels with SHIP_MOCK_LABELS=1 for development.
 * Home delivery is PacketaHomeShipping (carrier "packeta_home"); external carriers' points are not offered.
 */
class PacketaShipping implements ShippingLifecycleAdapter
{
    /** Pick-up points offered at once in the checkout list, nearest postal codes first. */
    private const PICKUP_LIST_LIMIT = 50;
    private const FEED_MAX_BYTES = 32 * 1048576;
    /** appIdentity the widget reports to Packeta. */
    private const APP_IDENTITY = 'bareboneseshop';

    // Free shipping threshold from env or default (5000 = 50 EUR)
    private int $freeAboveCents;
    private string $pointsDir;

    public function __construct(array $config = [])
    {
        $this->freeAboveCents = (int)($_ENV['SHIP_PACKETA_FREE_ABOVE'] ?? 5000);
        $dir = (string)(Env::get('SHIP_PACKETA_POINTS_DIR') ?: '');
        $this->pointsDir = $dir !== '' ? rtrim($dir, '/\\')
            : rtrim((string)($config['private_cache_dir'] ?? $config['cache_dir'] ?? sys_get_temp_dir()), '/\\') . '/packeta';
    }

    public function carrierId(): string
    {
        return 'packeta';
    }

    public function supportsCOD(): bool
    {
        return true;
    }

    /**
     * Packeta rates by weight tier, loaded from shipping_rates DB if available,
     * with hardcoded fallback for SK/CZ.
     */
    public function getRates(array $params): array
    {
        $country  = strtoupper($params['country'] ?? 'SK');
        $weightG  = (int)($params['weight_g'] ?? 0);
        $subtotal = (int)($params['subtotal'] ?? 0);
        $codWanted = !empty($params['cod']);
        // The built-in tiers, the COD fee and SHIP_PACKETA_FREE_ABOVE are EUR cents; other store
        // currencies are quoted only from the store's own shipping_rates rows (entered in that currency).
        $currency = strtoupper((string)($params['currency'] ?? 'EUR'));
        $eur = $currency === 'EUR';

        // Coverage first: free shipping is never offered to a country Packeta does not serve.
        $price = $this->lookupDbRate($country, $weightG, $currency) ?? ($eur ? $this->fallbackRate($country, $weightG) : null);
        if ($price === null) {
            return []; // carrier does not service this country (or has no price in this currency)
        }

        if ($eur && $subtotal >= $this->freeAboveCents && $subtotal > 0) {
            return [[
                'carrier'       => $this->carrierId(),
                'label'         => 'Packeta — ' . I18n::t('free'),
                'price'         => 0,
                'cod_surcharge' => 0,
                'delivery_days' => $this->deliveryDays($country),
                'cod'           => $this->supportsCOD(),
            ]];
        }

        $codSurcharge = ($codWanted && $this->supportsCOD()) ? $this->codSurcharge($country, $currency) : 0;

        return [[
            'carrier'       => $this->carrierId(),
            'label'         => I18n::t('carrier.packeta'),
            'price'         => $price,
            'cod_surcharge' => $codSurcharge,
            'delivery_days' => $this->deliveryDays($country),
            'cod'           => $this->supportsCOD(),
        ]];
    }

    public function generateLabel(array $order): array
    {
        if (PacketaSettings::configured()) return $this->createPacketLabel($order);
        if (PacketaSettings::apiKey() !== '') {
            throw new \RuntimeException('Packeta production API is not connected: the API password is missing (Admin → Shipping → Packeta, or SHIP_PACKETA_API_PASSWORD)');
        }
        self::assertMock('label');

        // Mock (SHIP_MOCK_LABELS=1, development and tests only): deterministic AWB, one per parcel of the order
        $awb = 'PKT' . str_pad((string)$order['id'], 10, '0', STR_PAD_LEFT) . (!empty($order['shipment_id']) ? '-' . (int)$order['shipment_id'] : '');
        return [
            'awb'        => $awb,
            'label_data' => base64_encode("MOCK PACKETA LABEL\nAWB: {$awb}\nOrder: {$order['id']}"
                . (!empty($order['pickup_point_id']) ? "\nPick-up point: {$order['pickup_point_id']}" : '')),
            'carrier'    => $this->carrierId(),
        ];
    }

    /**
     * Why labels cannot be created (null = ready: the Packet API is connected, or mock labels for development). Without
     * the API no tracking number is ever invented: the parcel is booked in the Packeta portal instead.
     */
    public function labelUnavailableReason(): ?string
    {
        if (PacketaSettings::configured()) return null;
        if (PacketaSettings::passwordUnreadable()) return 'Packeta production API is not connected: the saved API password cannot be decrypted (admin_identity_key changed); enter it again in Admin → Shipping → Packeta.';
        if (PacketaSettings::apiKey() !== '') return 'Packeta production API is not connected: enter the API password in Admin → Shipping → Packeta (or SHIP_PACKETA_API_PASSWORD); until then create the parcel in the Packeta client portal and enter its tracking number when shipping.';
        if ((string)Env::get('SHIP_MOCK_LABELS') === '1') return null;
        return 'Packeta API is not connected: enter the API key and password in Admin → Shipping → Packeta, or create the parcel in the Packeta client portal and enter its tracking number when shipping (SHIP_MOCK_LABELS=1 enables mock labels for development).';
    }

    /**
     * Dry run of the label (packetAttributesValid): Packeta checks the packet data the label would send, nothing is
     * created. Throws PacketaApiException with every refused attribute.
     */
    public function validateLabel(array $order): void
    {
        $this->api()->packetAttributesValid($this->packetAttributes($order));
    }

    /**
     * The packet the label creates (PacketAttributes, in the documented order). Packeta points and Z-BOX only:
     * addressId is the order's pick-up point. The value and weight are those of the parcel, cash on delivery only on an
     * unpaid cash-on-delivery parcel, rounded as Packeta takes it (codAmount()).
     * @return array<string, string>
     */
    public function packetAttributes(array $order): array
    {
        $pointId = trim((string)($order['pickup_point_id'] ?? ''));
        if (!preg_match('/^\d{1,12}$/', $pointId)) throw new \RuntimeException('Packeta label needs the order\'s Packeta pick-up point (the order has none)');
        return $this->recipientAttributes($order, $pointId);
    }

    /**
     * PacketAttributes of the order's recipient and parcel with $addressId (a pick-up point, or a home-delivery carrier),
     * then $extra (the delivery address of a home-delivery packet).
     * @param array<string, ?string> $extra
     * @return array<string, string>
     */
    protected function recipientAttributes(array $order, string $addressId, array $extra = []): array
    {
        $address = self::shippingAddress($order);
        [$name, $surname] = self::recipientName(trim((string)($address['name'] ?? '')) ?: (string)($order['customer_name'] ?? ''));
        $currency = strtoupper((string)($order['currency'] ?? '')) ?: strtoupper(StoreContext::current()->currency());
        $email = trim((string)($order['customer_email'] ?? ''));
        $phone = self::recipientPhone($order);
        $company = self::packetText((string)($address['company'] ?? ''), 32);
        $weightG = (int)($order['parcel_weight_g'] ?? 0) > 0 ? (int)$order['parcel_weight_g'] : PacketaSettings::defaultWeightG();
        $cod = (int)($order['cod_amount'] ?? 0);
        $sender = PacketaSettings::sender();
        $attributes = [
            'number' => self::packetNumber($order),
            'name' => $name,
            'surname' => $surname,
            'company' => $company !== '' ? $company : null,
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'phone' => $phone !== '' ? $phone : null,
            'addressId' => $addressId,
            'currency' => $currency,
            'cod' => $cod > 0 ? self::codAmount($cod, $currency, $order) : null, // R68 (L4): the order's parcels add up
            'value' => Money::decimal(max(0, (int)($order['parcel_value'] ?? $order['subtotal'] ?? 0)), $currency),
            'weight' => rtrim(rtrim(number_format($weightG / 1000, 3, '.', ''), '0'), '.'),
            'eshop' => $sender !== '' ? $sender : null,
        ] + $extra;
        return array_filter($attributes, static fn(?string $value): bool => $value !== null);
    }

    /** The order's delivery address (orders.shipping_addr JSON). @return array<string, mixed> */
    protected static function shippingAddress(array $order): array
    {
        $address = json_decode((string)($order['shipping_addr'] ?? ''), true);
        return is_array($address) ? $address : [];
    }

    /**
     * Cash on delivery as Packeta takes it: CZK in whole crowns, HUF in multiples of 5 forints, any other currency with
     * at most two decimals (docs: data-structures, PacketAttributes.cod). Rounded half up; $cents in minor units.
     */
    public static function codAmount(int $cents, string $currency, array $order = []): string
    {
        // R68 (review round 27, low L4): of an order sent in several parcels, the parcel that collects the rest of its total
        // takes the order's amount rounded once, less what the other parcels collect as rounded: the parcels add up to the
        // order's cash on delivery (Packeta's whole crowns / 5 Ft kept). Was: each rounded alone, so 12 343 + 7 773 Ft
        // were collected as 12 345 + 7 775 = 20 120 Ft for an order of 20 116 Ft (20 115 Ft rounded).
        $step = ['CZK' => 100, 'HUF' => 500][strtoupper($currency)] ?? 0;
        $round = static fn(int $minor): int => intdiv(max(0, $minor) + intdiv($step, 2), max(1, $step)) * $step;
        $share = $step > 0 ? self::closingParcelCod($cents, $order, $round) : null;
        if ($share !== null) $cents = $share;
        return match (strtoupper($currency)) {
            'CZK' => (string)intdiv($round($cents), 100),
            'HUF' => (string)intdiv($round($cents), 100),
            default => number_format(max(0, $cents) / 100, 2, '.', ''),
        };
    }

    /**
     * R68 (L4): $cents in minor units for the parcel of $order (a label order: id, shipment_id, parcel_count) that closes
     * the order's cash on delivery: the order's total rounded once ($round) less the other parcels' amounts each rounded.
     * Null for an order in one parcel, a parcel that does not close it, or without the order's parcels. An order total the
     * carrier cannot collect exactly is rounded at the order level, and logged.
     */
    private static function closingParcelCod(int $cents, array $order, callable $round): ?int
    {
        $orderId = (int)($order['id'] ?? 0);
        $shipmentId = (int)($order['shipment_id'] ?? 0);
        if ($orderId <= 0 || $shipmentId <= 0 || (int)($order['parcel_count'] ?? 1) <= 1) return null;
        $full = Orders::byId($orderId);
        if ($full === null) return null;
        $stmt = Db::get()->prepare("SELECT id FROM shipments WHERE order_id = ? AND store_id = ? AND status <> 'cancelled' AND id <> ? ORDER BY id");
        $stmt->execute([$orderId, (string)$full['store_id'], $shipmentId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        // The order's last parcel closes it (ShippingService::parcelCodAmount() gives it the rest); the others round alone.
        if ($ids !== [] && max($ids) > $shipmentId) return null;
        $others = array_map(static fn(int $id): int => (int)(ShippingService::parcelCodAmount($full, $id) ?? 0), $ids);
        $total = (int)$full['total'];
        if ($cents + array_sum($others) !== $total) return null;
        $share = $round($total) - array_sum(array_map($round, $others));
        if ($round($total) !== $total) {
            Logger::info('packeta.cod_rounded', ['order_id' => $orderId, 'total' => $total, 'cod' => $round($total), 'shipment_id' => $shipmentId]);
        }
        return max(0, $share);
    }

    /**
     * Packeta packet number: the order number in letters and digits (1–36, docs: PacketAttributes.number), with the
     * parcel ("S" + shipment id) when the order travels in several parcels.
     */
    public static function packetNumber(array $order): string
    {
        $number = preg_replace('/[^A-Za-z0-9]/', '', (string)($order['order_number'] ?? '')) ?: 'ORDER' . (int)($order['id'] ?? 0);
        $suffix = (int)($order['parcel_count'] ?? 1) > 1 && !empty($order['shipment_id']) ? 'S' . (int)$order['shipment_id'] : '';
        return substr($number, 0, 36 - strlen($suffix)) . $suffix;
    }

    public function trackShipment(string $awb): array
    {
        if (PacketaSettings::configured()) {
            $status = $this->api()->packetStatus($awb);
            $code = (int)$status['statusCode'];
            $text = trim((string)($status['statusText'] ?? '')) ?: trim((string)($status['codeText'] ?? ''));
            return [
                'awb' => $awb,
                'status' => self::trackingStatus($code) ?? 'in_transit',
                'status_code' => $code,
                'status_text' => mb_substr($text, 0, 200),
                'returning' => in_array(strtolower(trim((string)($status['isReturning'] ?? ''))), ['true', '1'], true),
                'events' => [['timestamp' => (string)($status['dateTime'] ?? ''), 'location' => '', 'description' => mb_substr($text, 0, 200)]],
            ];
        }
        self::assertMock('tracking');
        return [
            'awb'    => $awb,
            'status' => 'in_transit',
            'events' => [
                ['timestamp' => date('Y-m-d H:i:s', strtotime('-2 hours')), 'location' => 'Bratislava', 'description' => 'Package received'],
                ['timestamp' => date('Y-m-d H:i:s', strtotime('-1 hour')),  'location' => 'Žilina',      'description' => 'In transit'],
            ],
        ];
    }

    /**
     * Packeta status code (docs: packet status codes) => the core tracking status (ShippingService::TRACKING_STATUS_RANK),
     * null when it changes nothing (999 unknown, a code not listed). 7 delivered; 5 ready for pick-up; 9 posted back,
     * 10 returned, 11 cancelled, 17/18 rejected by the recipient and 20 storage time expired end as "failed" and are
     * flagged for the admin (PacketaTracking).
     */
    public static function trackingStatus(int $code): ?string
    {
        return match (true) {
            $code === 1 => 'created',
            in_array($code, [2, 3, 4, 6, 12, 14, 16], true) => 'in_transit',
            $code === 5 => 'ready_for_pickup',
            $code === 7 => 'delivered',
            in_array($code, [9, 10, 11, 17, 18, 20], true) => 'failed',
            default => null,
        };
    }

    /**
     * The label PDF of a packet created earlier (the download fetches it when the first fetch failed). $label is the stored
     * label (label_kind, courier_number; ShippingService::labelDocument()).
     */
    public function labelPdf(string $awb, array &$label = []): string
    {
        if (!PacketaSettings::configured()) throw new \RuntimeException('Packeta API is not connected');
        return $this->packetLabel($this->api(), $awb, $label);
    }

    /**
     * The kind of label a packet of $order gets: "packeta" (Packeta's own label). R68 (review round 27, low): stored with
     * the label, so a reprint fetches the same kind (PacketaHomeShipping).
     */
    public function labelKind(array $order): string
    {
        return 'packeta';
    }

    /**
     * The label PDF of a packet: Packeta's own label of a pick-up point packet, in the configured format. $label carries
     * the label kind and what the carrier's label needs; what is fetched for it is added (the courier number).
     */
    protected function packetLabel(PacketaApi $api, string $packetId, array &$label = []): string
    {
        return $api->packetLabelPdf($packetId, PacketaSettings::labelFormat());
    }

    /**
     * Checkout widget of this carrier for a country (Packeta points and Z-BOX of that country), or null while the widget is
     * off. The same options are sent to the widget validate endpoint when the point is checked at order time.
     * @return array{api_key: string, library: string, options: array<string, mixed>}|null
     */
    public function pickupWidget(string $country, string $locale = 'en', int $weightG = 0): ?array
    {
        if (!PacketaSettings::widgetEnabled() || !preg_match('/^[A-Za-z]{2}$/', $country)) return null;
        return ['api_key' => PacketaSettings::validApiKey(), 'library' => PacketaSettings::WIDGET_LIBRARY, 'options' => self::widgetOptions($country, $locale, $weightG)];
    }

    /** @return array<string, mixed> Packeta.Widget.pick() options (docs: pudo-delivery/widget) */
    public static function widgetOptions(string $country, string $locale = 'en', int $weightG = 0): array
    {
        $country = strtolower($country);
        $options = [
            'appIdentity' => self::APP_IDENTITY,
            'country' => $country,
            'language' => in_array($locale, ['cs', 'sk', 'hu', 'pl', 'de', 'ro', 'en'], true) ? $locale : 'en',
            // Packeta pick-up points and Z-BOX of the country only; external carriers' points are not offered here.
            'vendors' => [['country' => $country], ['country' => $country, 'group' => 'zbox']],
        ];
        if ($weightG > 0) $options['weight'] = round($weightG / 1000, 3);
        $url = trim((string)(Security::config()['app_url'] ?? ''));
        if (str_starts_with(strtolower($url), 'https://')) $options['webUrl'] = $url;
        return $options;
    }

    /**
     * A point chosen in the widget, checked on the server (the selection can be forged): a point of the stored feed is
     * looked up first (pickupPoint()); one not in it (a Z-BOX, or no feed stored) is checked with Packeta's widget validate
     * endpoint, with the options the widget used. A point Packeta reports with an error (vacation, full, closing,
     * technical) or answers anything but valid for is refused (null). $context: weight_g.
     * R68 (review round 27, medium 4): the point must be in the delivery country (the answer's country, when it names
     * one; the widget options already limit the vendors to it), and its group is "unknown" when the answer has none
     * (cash on delivery is then refused, PacketaSettings::codAllowedAt()); an id in the answer must be the chosen one
     * (PacketaApi::parseWidgetValidate()). Cash on delivery is not sent with the validate request: the docs name no such
     * option (only the NoCashOnDelivery error), so the shop keeps its own rule.
     * R68 (review round 27, low): the name comes from Packeta's answer, or "Packeta <id>"; the label the browser posted
     * (pickup_point_label) is shopper text and never becomes the point's name in the admin and the e-mails.
     * @return array{id: string, name: string, address: string, street: string, city: string, zip: string, country: string, group: string}|null
     */
    public function verifyPickupPoint(string $country, string $pointId, array $context = []): ?array
    {
        if (!PacketaSettings::widgetEnabled() || !preg_match('/^\d{1,12}$/', $pointId) || !preg_match('/^[A-Za-z]{2}$/', $country)) return null;
        $options = self::widgetOptions($country, 'en', (int)($context['weight_g'] ?? 0));
        try {
            $answer = PacketaApi::validateWidgetPoint(PacketaSettings::validApiKey(), $options, $pointId);
        } catch (\Throwable $e) {
            Logger::warning('packeta.widget_validate_failed', ['exception_type' => get_class($e), 'point' => $pointId]);
            return null;
        }
        if (!$answer['valid']) {
            Logger::info('packeta.widget_point_refused', ['point' => $pointId, 'errors' => array_slice($answer['errors'], 0, 5)]);
            return null;
        }
        // The live answer nests street, city, zip and country under point.address (checked 2026-11-30).
        $point = $answer['point'] + (is_array($answer['point']['address'] ?? null) ? $answer['point']['address'] : []);
        $field = static fn(string $key, int $max = 100): string => mb_substr(trim(is_scalar($point[$key] ?? null) ? (string)$point[$key] : ''), 0, $max);
        $pointCountry = strtoupper($field('country', 2));
        if ($pointCountry !== '' && $pointCountry !== strtoupper($country)) {
            Logger::info('packeta.widget_point_refused', ['point' => $pointId, 'errors' => ['point:country_mismatch']]);
            return null;
        }
        $name = $field('name', 200) ?: 'Packeta ' . $pointId;
        $street = $field('street');
        $city = $field('city');
        $zip = $field('zip', 20);
        // group "zbox" marks a Z-BOX, "" a pick-up point (cash on delivery there depends on the sender,
        // PacketaSettings::codAllowedAt()); an answer without the field leaves it unknown.
        $group = array_key_exists('group', $point) && (is_scalar($point['group']) || $point['group'] === null)
            ? (strtolower(trim((string)$point['group'])) === 'zbox' ? 'zbox' : (trim((string)$point['group']) === '' ? '' : 'other')) : 'unknown';
        return ['id' => $pointId, 'name' => $name, 'address' => trim($street . ', ' . trim($zip . ' ' . $city), ', '),
            'street' => $street, 'city' => $city, 'zip' => $zip, 'country' => strtoupper($country), 'group' => $group];
    }

    /**
     * Packeta pick-up points of one country from the locally stored feed (see syncPickupPoints),
     * nearest postal codes first. $postalCode may also be a search text (town, street or point name):
     * then only matching points are listed, so a point beyond the nearest PICKUP_LIST_LIMIT can be found.
     * Nothing is invented: without a synced feed the list is empty.
     */
    public function pickupPoints(string $country, string $postalCode = ''): array
    {
        $points = $this->storedPoints($country);
        // Postal codes, also with a hyphen (PL "00-950"), are not search text: a leftover "-" matched no point.
        $search = self::fold(trim((string)preg_replace(['/\d+(?:[\s-]+\d+)*/u', '/\s+/u'], ' ', $postalCode)));
        if ($search !== '') {
            $points = array_values(array_filter($points, static fn(array $p): bool =>
                str_contains(self::fold($p['name'] . ' ' . $p['street'] . ' ' . $p['city']), $search)));
        }
        $zip = (int)preg_replace('/\D/', '', $postalCode);
        if ($zip > 0) {
            usort($points, static fn(array $a, array $b): int =>
                abs((int)preg_replace('/\D/', '', $a['zip']) - $zip) <=> abs((int)preg_replace('/\D/', '', $b['zip']) - $zip) ?: strcmp($a['id'], $b['id']));
        }
        return array_map([self::class, 'pointView'], array_slice($points, 0, self::PICKUP_LIST_LIMIT));
    }

    /**
     * R65 (review round 25, medium 9): whether the country's point feed was ever stored (cli/packeta-pickup-points.php with
     * SHIP_PACKETA_API_KEY). Without it no point can be chosen, so a Packeta delivery is refused rather than taken without
     * a point (ShippingService::choosePickupPoint()). With the checkout widget on, points are chosen on Packeta's map.
     */
    public function pickupPointsListed(string $country): bool
    {
        return is_file($this->pointsFile($country)) || PacketaSettings::widgetEnabled();
    }

    /** R68 (review round 27, low): the country's point feed is stored (the list a checkout without JavaScript offers). */
    public function pickupFeedStored(string $country): bool
    {
        return is_file($this->pointsFile($country));
    }

    /** The checkout chooses points in Packeta's widget (pickupWidget()). */
    public function pickupWidgetEnabled(): bool
    {
        return PacketaSettings::widgetEnabled();
    }

    /**
     * R65 (review round 25, medium 9): Packeta delivers only to its branches (the label carries pickup_point_id; there is
     * no home-delivery carrier here), so every Packeta rate needs a chosen point — with the feed stored as well as without.
     */
    public function pickupPointRequired(): bool
    {
        return true;
    }

    /** Any point of the country's feed by id, also one that is not among the listed nearest ones. */
    public function pickupPoint(string $country, string $id): ?array
    {
        foreach ($this->storedPoints($country) as $point) {
            if ($point['id'] === $id) return self::pointView($point);
        }
        return null;
    }

    /** @return list<array{id:string,name:string,street:string,city:string,zip:string}> */
    private function storedPoints(string $country): array
    {
        $file = $this->pointsFile($country);
        $points = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($points) ? array_values($points) : [];
    }

    private static function pointView(array $p): array
    {
        return ['id' => $p['id'], 'name' => $p['name'], 'address' => trim($p['street'] . ', ' . $p['zip'] . ' ' . $p['city'], ', ')];
    }

    /** Lower case without diacritics, so "zilina" finds "Žilina". */
    private static function fold(string $text): string
    {
        return Str::removeDiacritics($text);
    }

    /**
     * Download the official v5 branch feed of one country and keep the points customers can pick:
     * in operation (statusId 1) and meant for the frontend (displayFrontend 1).
     * https://docs.packeta.com/docs/pudo-delivery/packeta-pudos — Packeta asks for 1–4 refreshes a day.
     */
    public function syncPickupPoints(string $country): int
    {
        $apiKey = PacketaSettings::validApiKey();
        if ($apiKey === '') throw new \RuntimeException('Packeta API key is not configured (SHIP_PACKETA_API_KEY or Admin → Shipping → Packeta)');
        $country = $this->assertCountry($country);
        // The live feed is 1.7 MB for SK and 5.7 MB for CZ (2026-11-30): the 1 MiB default of other integrations is too small.
        $feed = JsonHttpClient::request('https://pickup-point.api.packeta.com', '/v5/' . $apiKey . '/branch/json?country=' . strtolower($country) . '&lang=sk',
            'GET', null, [], 120, [], self::FEED_MAX_BYTES);
        return $this->storePickupPoints($country, $feed);
    }

    /** @param array<int,array<string,mixed>> $branches Branch objects in the v5 feed format. */
    public function storePickupPoints(string $country, array $branches): int
    {
        $country = $this->assertCountry($country);
        $points = [];
        foreach ($branches as $branch) {
            if (!is_array($branch) || strtoupper((string)($branch['country'] ?? '')) !== $country) continue;
            if ((string)($branch['status']['statusId'] ?? '') !== '1' || (string)($branch['displayFrontend'] ?? '') !== '1') continue;
            $id = (string)($branch['id'] ?? '');
            if (!preg_match('/^\d{1,12}$/', $id)) continue;
            $points[] = ['id' => $id, 'name' => (string)($branch['name'] ?? ''), 'street' => (string)($branch['street'] ?? ''),
                'city' => (string)($branch['city'] ?? ''), 'zip' => (string)($branch['zip'] ?? '')];
        }
        if (!is_dir($this->pointsDir) && !mkdir($this->pointsDir, 0750, true) && !is_dir($this->pointsDir)) {
            throw new \RuntimeException('Cannot create Packeta pick-up point directory');
        }
        $file = $this->pointsFile($country);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($points, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        rename($tmp, $file);
        return count($points);
    }

    /**
     * Download Packeta's carrier list (v5 carrier feed, docs: pudo-delivery/packeta-pudos "List of carriers") and keep
     * the home-delivery carriers (available, no pick-up points) with what the shop checks: maximum weight, cash on
     * delivery, carrier labels, customs and size requirements. 131 carriers, 48 kB (2026-11-30).
     */
    public function syncCarriers(): int
    {
        $apiKey = PacketaSettings::validApiKey();
        if ($apiKey === '') throw new \RuntimeException('Packeta API key is not configured (SHIP_PACKETA_API_KEY or Admin → Shipping → Packeta)');
        return $this->storeCarriers(JsonHttpClient::request('https://pickup-point.api.packeta.com', '/v5/' . $apiKey . '/carrier/json?lang=en',
            'GET', null, [], 60, [], 4 * 1048576));
    }

    /** @param array<int, mixed> $carriers carrier objects in the v5 feed format (flags as "true"/"false") */
    public function storeCarriers(array $carriers): int
    {
        $flag = static fn(mixed $value): bool => $value === true || $value === 'true' || $value === 1 || $value === '1';
        $home = [];
        foreach ($carriers as $carrier) {
            if (!is_array($carrier) || !$flag($carrier['available'] ?? false) || $flag($carrier['pickupPoints'] ?? false)) continue;
            $id = (string)($carrier['id'] ?? '');
            $country = strtoupper((string)($carrier['country'] ?? ''));
            if (!preg_match('/^\d{1,9}$/', $id) || !preg_match('/^[A-Z]{2}$/', $country)) continue;
            $home[$id] = ['id' => $id, 'name' => mb_substr(trim((string)($carrier['name'] ?? '')), 0, 100), 'country' => $country,
                'max_weight_g' => (int)round((float)($carrier['maxWeight'] ?? 0) * 1000), 'cod' => !$flag($carrier['disallowsCod'] ?? false),
                'separate_house_number' => $flag($carrier['separateHouseNumber'] ?? false), 'carrier_label' => $flag($carrier['apiAllowed'] ?? false),
                'customs' => $flag($carrier['customsDeclarations'] ?? false), 'requires_size' => $flag($carrier['requiresSize'] ?? false),
                // R68 (review round 27, low): what the carrier needs of the recipient (checked at checkout and on the label).
                'requires_email' => $flag($carrier['requiresEmail'] ?? false), 'requires_phone' => $flag($carrier['requiresPhone'] ?? true)];
        }
        if ($home === []) throw new \RuntimeException('Packeta carrier list has no home-delivery carrier');
        if (!is_dir($this->pointsDir) && !mkdir($this->pointsDir, 0750, true) && !is_dir($this->pointsDir)) {
            throw new \RuntimeException('Cannot create Packeta pick-up point directory');
        }
        $file = $this->carriersFile();
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($home, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        rename($tmp, $file);
        return count($home);
    }

    /**
     * The stored home-delivery carriers by id ([] before syncCarriers() ran).
     * @return array<string, array{id: string, name: string, country: string, max_weight_g: int, cod: bool, separate_house_number: bool, carrier_label: bool, customs: bool, requires_size: bool, requires_email?: bool, requires_phone?: bool}>
     */
    public function homeCarrierList(): array
    {
        $file = $this->carriersFile();
        $list = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($list) ? $list : [];
    }

    private function carriersFile(): string
    {
        return $this->pointsDir . '/carriers-home.json';
    }

    public function cancelLabel(string $awb): array
    {
        if (PacketaSettings::configured()) {
            // Only before the parcel is handed in: Packeta answers CancelNotAllowedFault afterwards (reported by the caller).
            $this->api()->cancelPacket($awb);
            return ['awb' => $awb, 'status' => 'cancelled'];
        }
        if (PacketaSettings::apiKey() !== '') {
            throw new \RuntimeException('Packeta production API is not connected: the API password is missing, cancel the parcel in the Packeta client portal');
        }
        self::assertMock('label cancellation');
        return ['awb' => $awb, 'status' => 'cancelled'];
    }

    // ─── Private helpers ───────────────────────────────────────────────────────

    /** The Packet API client with the configured password (PacketaSettings). */
    protected function api(): PacketaApi
    {
        return new PacketaApi(PacketaSettings::apiPassword());
    }

    /**
     * Create the packet, then fetch its label PDF in the configured format. The packet is kept even when its label
     * cannot be fetched (logged; the label download fetches it again): its barcode is already the parcel's tracking number.
     */
    private function createPacketLabel(array $order): array
    {
        $api = $this->api();
        $packet = $api->createPacket($this->packetAttributes($order));
        $pdf = '';
        $label = ['label_kind' => $this->labelKind($order)];
        try {
            $pdf = base64_encode($this->packetLabel($api, $packet['id'], $label));
        } catch (\Throwable $e) {
            Logger::warning('packeta.label_pdf_failed', ['packet_id' => $packet['id'], 'fault' => $e instanceof PacketaApiException ? $e->fault : get_class($e)]);
        }
        Logger::info('packeta.packet_created', ['packet_id' => $packet['id'], 'order_id' => (int)($order['id'] ?? 0), 'carrier' => $this->carrierId()]);
        return ['awb' => $packet['barcode'], 'label_data' => $pdf, 'carrier' => $this->carrierId(), 'packet_id' => $packet['id']] + $label;
    }

    /**
     * Name and surname as Packeta takes them (1–32 characters each of letters, digits, space and , . ' - & ( )): the last
     * word is the surname; a single word is both.
     * @return array{0: string, 1: string}
     */
    protected static function recipientName(string $fullName): array
    {
        $clean = self::packetText($fullName, 200);
        $words = $clean === '' ? [] : explode(' ', $clean);
        if ($words === []) throw new \RuntimeException('Packeta label needs the recipient\'s name');
        $surname = (string)array_pop($words);
        $name = $words === [] ? $surname : implode(' ', $words);
        return [mb_substr($name, 0, 32), mb_substr($surname, 0, 32)];
    }

    /** Text Packeta accepts in a name field: other characters become spaces, at most $max characters. */
    protected static function packetText(string $text, int $max): string
    {
        $text = (string)preg_replace("/[^\\p{L}\\p{N} ,.'\\-&()]+/u", ' ', mb_scrub($text, 'UTF-8'));
        return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $text)), 0, $max);
    }

    /** The recipient's phone as Packeta takes it (delivery address first, then the order's), '' when none. */
    protected static function recipientPhone(array $order): string
    {
        $address = self::shippingAddress($order);
        return self::phone((string)(($address['phone'] ?? '') ?: ($order['customer_phone'] ?? '')));
    }

    /**
     * A phone number as digits with an optional leading "+" (without a country code Packeta assumes the destination's).
     * R68 (review round 27, low): 6 to 15 digits (E.164 allows 15 with the country code); another one is no phone.
     */
    protected static function phone(string $phone): string
    {
        $written = (string)preg_replace('/\D/', '', $phone);
        $digits = str_starts_with($written, '00') ? substr($written, 2) : $written;
        if (strlen($digits) < 6 || strlen($digits) > 15) return '';
        return (str_starts_with(trim($phone), '+') || $digits !== $written ? '+' : '') . $digits;
    }

    /** Without the API, an invented AWB looked like a real parcel. Mock data only when explicitly asked for. */
    private static function assertMock(string $what): void
    {
        if ((string)(Env::get('SHIP_MOCK_LABELS')) !== '1') {
            throw new \RuntimeException("Packeta {$what} is not available: the Packeta API is not connected (SHIP_MOCK_LABELS=1 enables mock data for development)");
        }
    }

    private function assertCountry(string $country): string
    {
        $country = strtoupper(trim($country));
        if (!preg_match('/^[A-Z]{2}$/', $country)) throw new \InvalidArgumentException('Invalid country code');
        return $country;
    }

    private function pointsFile(string $country): string
    {
        return $this->pointsDir . '/branch-' . $this->assertCountry($country) . '.json';
    }

    private function lookupDbRate(string $country, int $weightG, string $currency): ?int
    {
        if (!StoreContext::current()->usesProviderPrices($currency)) return null;
        try {
            $db   = Db::get();
            $stmt = $db->prepare("
                SELECT price FROM shipping_rates
                WHERE carrier = :carrier AND country = :country AND store_id = :store
                  AND :weight BETWEEN weight_from_g AND weight_to_g
                ORDER BY weight_from_g ASC LIMIT 1
            ");
            $stmt->execute([':carrier' => $this->carrierId(), ':country' => $country, ':weight' => $weightG, ':store' => StoreContext::current()->providerId()]);
            $row = $stmt->fetch();
            return $row ? (int)$row['price'] : null;
        } catch (\Throwable $e) {
            return null; // table may not exist in test env
        }
    }

    private function lookupDbCodSurcharge(string $country, string $currency): ?int
    {
        if (!StoreContext::current()->usesProviderPrices($currency)) return null;
        try {
            $db   = Db::get();
            $stmt = $db->prepare("
                SELECT cod_surcharge FROM shipping_rates
                WHERE carrier = :carrier AND country = :country AND store_id = :store
                ORDER BY weight_from_g ASC LIMIT 1
            ");
            $stmt->execute([':carrier' => $this->carrierId(), ':country' => $country, ':store' => StoreContext::current()->providerId()]);
            $row = $stmt->fetch();
            return $row ? (int)$row['cod_surcharge'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Hardcoded tiered fallback (cents) */
    private function fallbackRate(string $country, int $weightG): ?int
    {
        $tiers = [
            'SK' => [[0, 2000, 299], [2001, 5000, 349], [5001, 10000, 449], [10001, 999999, 599]],
            'CZ' => [[0, 2000, 399], [2001, 5000, 449], [5001, 10000, 599], [10001, 999999, 799]],
            'DE' => [[0, 5000, 899], [5001, 999999, 1299]],
            'AT' => [[0, 5000, 799], [5001, 999999, 1099]],
            'HU' => [[0, 5000, 799], [5001, 999999, 1099]],
            'PL' => [[0, 5000, 799], [5001, 999999, 1099]],
        ];
        foreach ($tiers[$country] ?? [] as [$from, $to, $price]) {
            if ($weightG >= $from && $weightG <= $to) return $price;
        }
        return null;
    }

    private function codSurcharge(string $country, string $currency): int
    {
        // The 1 EUR default only applies to EUR carts; other currencies use the store's own row.
        return $this->lookupDbCodSurcharge($country, $currency) ?? ($currency === 'EUR' ? 100 : 0);
    }

    private function deliveryDays(string $country): string
    {
        return match($country) {
            'SK' => '1-2', 'CZ' => '1-2',
            default => '3-5',
        };
    }
}

<?php
declare(strict_types=1);
/** Canonical application boundary shared by HTML and JSON checkout transports. */
class CheckoutService {
    /** Session key of the contact and address the shopper last posted at checkout (formState()). */
    public const DRAFT_KEY = 'checkout_draft';
    /** Longest contact and address fields a checkout accepts (characters); customer_name/email/phone are VARCHAR(191) on MySQL. */
    public const FIELD_MAX_LENGTH = ['name' => 191, 'email' => 191, 'phone' => 40, 'street' => 200, 'city' => 100, 'zip' => 20, 'company' => 255]
        + OrderAddress::BILLING_FIELDS;
    /** HTML checkout fields a refusal code points at when the refusal names no field itself (aria-invalid + focus). */
    public const ERROR_FIELDS = ['checkout.error.name_required' => 'name', 'checkout.error.email_required' => 'email', 'checkout.error.email_invalid' => 'email',
        'checkout.error.phone_invalid' => 'phone', 'checkout.error.phone_required' => 'phone', 'checkout.error.phone_required_home' => 'phone', 'checkout.error.phone_country_home' => 'phone',
        'checkout.error.phone_invalid_home' => 'phone', 'checkout.error.address_required' => 'street', 'checkout.error.house_number_home' => 'street',
        'checkout.error.street_too_long_home' => 'street', 'checkout.error.city_too_long_home' => 'city', 'checkout.error.name_too_long_home' => 'name',
        'checkout.error.zip_invalid' => 'zip'];

    /** The HTML checkout field a refused order marks aria-invalid and focuses: [field => true], or [] when it names none. */
    public static function invalidFields(array $placed): array {
        $field = (string)($placed['field'] ?? '') ?: (self::ERROR_FIELDS[(string)($placed['error_code'] ?? '')] ?? '');
        return $field === '' ? [] : [$field => true];
    }

    /**
     * A phone is required for goods that travel (the carrier texts the delivery notice or pick-up code to it) unless the
     * store's "checkout_phone" is "carrier": then only a carrier that needs one asks (home delivery). Downloads never.
     */
    public static function phoneRequired(): bool {
        return (StoreContext::current()->config()['checkout_phone'] ?? 'physical') !== 'carrier';
    }

    /** R72 (review round 31, low 16): a phone number is digits (at least six) with spaces, dashes, brackets, dots, a slash and a leading "+". */
    public static function phoneLooksValid(string $phone): bool {
        return preg_match('~^\+?[0-9 ()./-]+$~', $phone) === 1 && preg_match_all('/[0-9]/', $phone) >= 6;
    }

    /**
     * R51 (low): Unicode bidi controls (U+202E RIGHT-TO-LEFT OVERRIDE and the other embeddings, overrides, isolates and
     * marks) and C1 controls are removed from the buyer's fields: "Ján\u{202E}gnp.exe" reversed how a name read in the
     * admin, e-mails and labels. A field that is not UTF-8 is left for the caller to refuse.
     */
    public static function withoutBidiControls(array $input): array {
        foreach ([...array_keys(self::FIELD_MAX_LENGTH), 'note', 'vat_id', 'ico', 'dic'] as $field) {
            if (is_string($input[$field] ?? null)) $input[$field] = Security::plainText($input[$field]);
        }
        return $input;
    }

    public static function isDigitalOnly(array $items): bool {
        if (!function_exists('cartIsDigitalOnly')) require_once __DIR__ . '/Http/ApiHandlers.php';
        return cartIsDigitalOnly($items);
    }

    /** R33: whether the lines hold a download — taxed in the billing country, so the form re-prices when it changes. */
    public static function hasDownload(array $items): bool {
        foreach ($items as $item) {
            if (VariantAvailability::isDigitalItem($item)) return true;
        }
        return false;
    }

    public static function digitalRate(): array {
        if (!function_exists('digitalDeliveryRate')) require_once __DIR__ . '/Http/ApiHandlers.php';
        return digitalDeliveryRate();
    }

    /**
     * Why checkout offers no payment, in words the buyer can act on (UX5): the deliveries that do have a payment method
     * when the chosen one has none (cash on delivery not with pickup, no IBAN for a transfer), else the store's e-mail.
     */
    public static function paymentUnavailableMessage(array $cart, int $goods, string $country, string $currency, string $shippingMethod, ?int $customerId): string {
        $chosen = $shippingMethod;
        $others = [];
        if ($shippingMethod !== '' && !self::isDigitalOnly($cart)) {
            foreach ((array)(self::deliveryQuote($cart, $goods, $country, $shippingMethod)['rates'] ?? []) as $rate) {
                $code = (string)($rate['method_code'] ?? '');
                if ($code === $shippingMethod) { $chosen = (string)($rate['label'] ?? $code); continue; }
                if (PaymentService::availableMethods($country, $currency, $goods + (int)($rate['price'] ?? 0), $code, $customerId) !== []) $others[] = (string)($rate['label'] ?? $code);
            }
        }
        if ($others !== []) return sprintf(I18n::t('payment_unavailable_shipping'), $chosen, implode(', ', $others));
        $email = trim((string)(StoreContext::current()->sellerLegal()['email'] ?? ''));
        return $email !== '' ? sprintf(I18n::t('payment_unavailable_contact'), $email) : I18n::t('payment_unavailable');
    }

    /** Delivery quote of the checkout form: a digital-only cart gets only the free electronic delivery. */
    public static function deliveryQuote(array $cart, int $subtotal, string $country, mixed $method, bool $cod = false): array {
        if (self::isDigitalOnly(array_values(array_filter($cart, static fn(array $item): bool => $item['available'] ?? true)))) {
            $rate = self::digitalRate();
            return ['rates' => [$rate], 'selected' => $rate, 'price' => 0, 'hint' => '', 'digital' => true];
        }
        return ShippingService::cartQuote($cart, $subtotal, $country, is_string($method) ? Security::clean($method) : '', $cod) + ['digital' => false];
    }

    /**
     * VAT scenario of a checkout for the buyer's country, VAT ID and delivery method. execute() charges by it and the
     * previews (cart, checkout form, shipping/payment API) price by it, so reverse charge and export show the net
     * amounts the order charges. $verifyVatId=false treats a VAT ID as unverified (no VIES call); $knownVatIdStatus is
     * the result of an earlier check (an order being edited keeps the verification it was placed with).
     * R33: $billingCountry (the billing address, when the order is billed elsewhere) is where a download is supplied:
     * an e-service is taxed where the consumer lives or the business is established, not where a parcel goes.
     * @return array{context: array, scenario: array, net: bool, vat_id_valid: bool, vat_id_status: ?string, vat_id_of_seller: bool, seller_country: string, tax_provider: string, oss_threshold: mixed, residence_choices: array, residence_required: bool}
     */
    public static function vatContext(string $country, string $vatId, string $shippingMethod, bool $verifyVatId = true, ?string $knownVatIdStatus = null, string $billingCountry = '', string $company = '', string $declaredResidence = '', string $ipCountry = '', bool $declarationDecided = false): array {
        $store = StoreContext::current()->config();
        // R58 (review round 23, high V1): the seller's country and VAT status through legal.seller (StoreContext::sellerLegal()),
        // as the invoice names them. Was: the store's own block, so a store added in Admin → Stores ({"seller": "default"})
        // of a Czech shop charged its Czech buyers 23 % Slovak VAT.
        $sellerLegal = StoreContext::current()->sellerLegal();
        $sellerCountry = SellerLegal::country($sellerLegal);
        $vatIdValid = false;
        $vatIdStatus = null;
        if ($vatId !== '' && $knownVatIdStatus !== null) {
            $vatIdStatus = $knownVatIdStatus;
            $vatIdValid = $knownVatIdStatus === 'valid';
        } elseif ($vatId !== '' && $verifyVatId) {
            try {
                $vatIdStatus = (string)VatService::validateVatId($vatId, VatService::defaultValidator())['status'];
                $vatIdValid = $vatIdStatus === 'valid';
            } catch (\Throwable $e) {
                IncidentMonitor::report('checkout.vat_verification_failed', 'tax', 'warning', ['exception' => $e]);
                $vatIdStatus = 'unverified';
            }
        } elseif ($vatId !== '') {
            $vatIdStatus = 'unverified';
        }
        // R38 (low): a foreign VAT ID reverse charges only for its holder: the company is the one VIES names
        // (VatService::vatIdHolderMismatch()). Otherwise the sale is charged VAT. R39: registered in any other state (art. 138).
        $foreignVatId = (substr($vatId, 0, 2) === 'EL' ? 'GR' : substr($vatId, 0, 2)) !== $sellerCountry;
        $vatIdMismatch = $vatIdValid && $foreignVatId ? VatService::vatIdHolderMismatch($vatId, $company) : null;
        if ($vatIdMismatch !== null) [$vatIdValid, $vatIdStatus] = [false, 'mismatch_' . $vatIdMismatch];
        $vatCart = Cart::enriched();
        $vatGoods = self::availableItems($vatCart['items'] ?? []);
        $digitalOnly = self::isDigitalOnly($vatGoods);
        // Goods collected in the seller's own store are supplied there, whatever the buyer's address. R34: known from the
        // method itself; a quote at weight 0 missed the pickup rate of an address abroad. R36 (medium 3): only when the
        // method is offered to this address, quoted at the cart's weight: after a change of country the form still named
        // in-store pickup (the default), which is not offered abroad, and the preview charged a business with a valid ATU
        // Slovak VAT (26.40) while the order went by courier under reverse charge (22.68).
        $vatWeight = 0;
        foreach ($vatGoods as $item) $vatWeight += (int)($item['weight_g'] ?? 0) * (int)($item['qty'] ?? 0);
        $rate = $digitalOnly ? null : ShippingService::selectRate($shippingMethod, $country, $vatWeight, 0, false, 0, ShippingService::physicalQuantity($vatGoods), isset($vatCart['currency']) ? (string)$vatCart['currency'] : null);
        if ($rate !== null && ($rate['carrier'] ?? '') !== 'pickup' && ShippingService::isPickupMethod($shippingMethod)) $rate = ['carrier' => 'pickup'];
        $taxProviderCode = Adapters::defaultProviderCode('tax');
        // A business with a valid VAT ID gets downloads where it is established (below), so no residence is asked.
        $residenceCheck = self::hasDownload($vatGoods) && !$vatIdValid
            ? self::digitalResidence($digitalOnly, $billingCountry, $country, ($rate['carrier'] ?? '') === 'pickup', $declaredResidence, $ipCountry, $declarationDecided)
            : ['country' => strtoupper(trim(vatSupplyCountry($rate, $country, $sellerCountry))), 'choices' => [], 'required' => false, 'evidence' => []];
        $residence = $residenceCheck['country'];
        $consumerResidence = $residence;
        // Reverse charge needs a VAT ID of another member state; Greece's prefix is EL.
        $vatIdCountry = substr($vatId, 0, 2) === 'EL' ? 'GR' : substr($vatId, 0, 2);
        $vatIdOfSeller = $vatIdCountry === $sellerCountry;
        // R34 (low): an e-service to a business is supplied where it is established (art. 44): a valid VAT ID of another
        // member state puts a download there under reverse charge, wherever it is billed (the seller's state, outside the EU).
        if ($vatIdValid && !$vatIdOfSeller && VatService::isEuCountry($vatIdCountry)) $residence = $vatIdCountry;
        // R35 (low): so is a business registered for VAT in the seller's state: a Slovak company's e-book next to goods
        // exported to the USA was zero-rated with them; it pays the seller's VAT.
        if ($vatIdValid && $vatIdOfSeller) $residence = $sellerCountry;
        $context = [
            'seller_country'        => $sellerCountry,
            'seller_vat_registered' => StoreSettings::vatRegistered($sellerLegal),
            // R39 (low): the VAT payer's OSS registration, whichever of its stores it was switched on in.
            'seller_oss_enabled'    => OssThreshold::sellerOssEnabled(StoreContext::current()->id(), $store),
            // Goods are supplied where they are delivered (or collected); a download where the buyer lives (R33).
            'customer_country'      => $digitalOnly ? $residence : vatSupplyCountry($rate, $country, $sellerCountry),
            'customer_vat_id_valid' => $vatIdValid && !$vatIdOfSeller,
            // R33: a business registered for VAT in the seller's own state is no consumer: no OSS distance sale.
            'customer_vat_id_domestic' => $vatIdValid && $vatIdOfSeller,
            'is_b2b'                => $vatId !== '',
            // Goods dispatched to the address back the country; a digital-only order has nothing but the shopper's claim.
            'customer_country_verified' => !$digitalOnly,
            // Downloads next to goods are supplied where the buyer lives (R39: digitalResidence()), unless a valid VAT ID says otherwise.
            'digital_customer_country' => $digitalOnly ? '' : $residence,
            'digital_residence_evidence' => $residenceCheck['evidence'],
            'tax_provider'          => $taxProviderCode,
        ];
        // R35 (low): past the 10 000 EUR threshold a consumer of another member state pays their own VAT, OSS on or not.
        // R36 (low): so does the sale that passes it — the cart's goods sent to such a consumer, its downloads when the
        // consumer lives there (OssThreshold::saleNet(); Orders::create() checks the decision again under a lock).
        // The cart lines are an estimate; an order decides on what it is invoiced at (thresholdVat()).
        $threshold = null;
        if (!$context['seller_oss_enabled']) {
            $goodsAbroad = Adapters::tax($taxProviderCode)::resolveScenario($context)['scenario'] === VatService::SCENARIO_DOMESTIC_SUBTHRESH;
            $downloadsAbroad = !$vatIdValid && $consumerResidence !== $sellerCountry && VatService::isEuCountry($consumerResidence);
            if ($goodsAbroad || $downloadsAbroad) {
                $threshold = ['goods' => $goodsAbroad, 'digital' => $downloadsAbroad, 'home_context' => $context];
                $lines = array_map(static fn(array $item): array => ['gross' => (int)($item['total'] ?? 0), 'vat_class' => (string)($item['vat_class'] ?? 'standard'),
                    'digital' => VariantAvailability::isDigitalType((string)($item['product_type'] ?? ''))], array_values(self::availableItems($vatCart['items'] ?? [])));
                $saleNet = OssThreshold::saleNet($lines, $goodsAbroad, $downloadsAbroad, $sellerCountry);
                try {
                    $context['seller_oss_enabled'] = OssThreshold::exceeded($saleNet, (string)($vatCart['currency'] ?? 'eur'));
                    if ($context['seller_oss_enabled']) $context['oss_threshold_reason'] = OssThreshold::lastReason();
                } catch (OssThresholdUnavailableException $e) {
                    // R38 (low): the page is shown at home VAT; placing the order decides again and refuses (thresholdVat()).
                    $threshold['unavailable'] = true;
                }
            }
        }
        $scenario = Adapters::tax($taxProviderCode)::resolveScenario($context);
        return ['context' => $context, 'scenario' => $scenario, 'net' => Cart::chargesNetOfDomesticVat($scenario),
            'vat_id_valid' => $vatIdValid, 'vat_id_status' => $vatIdStatus, 'vat_id_of_seller' => $vatId !== '' && $vatIdOfSeller, 'seller_country' => $sellerCountry, 'tax_provider' => $taxProviderCode,
            'oss_threshold' => $threshold, 'residence_choices' => $residenceCheck['choices'], 'residence_required' => $residenceCheck['required']];
    }

    /**
     * R39 (low): where a buyer of downloads lives (art. 24b, 24f Reg. 282/2011: two non-contradictory items of evidence).
     * R38 took the delivery country next to goods, a rule and no evidence: a gift billed in Luxembourg and sent to
     * Slovakia paid Slovak VAT on the e-book, and an Austrian collecting the goods in the Bratislava store too (and it
     * was not counted toward the OSS threshold). The billing address (the delivery one when not billed apart) is one
     * item; goods sent to an address are another, collection in the store is none. When they contradict, the country the
     * buyer declares, one of the two, decides (with the item it matches); until declared the order is refused
     * ('required') and the previews price with the billing country. Without a contradiction a declaration is not
     * needed (nor taken). A digital-only order had nothing but the billing country the buyer typed: the country of the
     * buyer's IP address ($ipCountry, art. 24f(b); ipCountry()) is a second item when the store's proxy supplies it.
     * R41 (low 7): $declarationDecided — an edit of an order the declaration decided (placed before R40's rule, which lets two
     * matching items outrank it): it still decides, else the edit was refused ("VAT changed").
     * @return array{country: string, choices: list<string>, required: bool, evidence: array<string, string>}
     */
    public static function digitalResidence(bool $digitalOnly, string $billingCountry, string $deliveryCountry, bool $collectedInStore, string $declared, string $ipCountry = '', bool $declarationDecided = false): array {
        $delivery = strtoupper(trim($deliveryCountry));
        $billing = strtoupper(trim($billingCountry)) ?: $delivery;
        $declared = strtoupper(trim($declared));
        $evidence = ['billing' => $billing];
        if (!$digitalOnly && !$collectedInStore && $delivery !== '') $evidence['delivery'] = $delivery;
        $ipCountry = strtoupper(trim($ipCountry));
        if (array_key_exists($ipCountry, ShippingService::billingCountries())) $evidence['ip'] = $ipCountry;
        $choices = array_values(array_unique(array_filter($evidence)));
        if (count($choices) <= 1) return ['country' => $billing, 'choices' => [], 'required' => false, 'evidence' => $evidence];
        if ($declarationDecided && in_array($declared, $choices, true)) return ['country' => $declared, 'choices' => $choices, 'required' => false, 'evidence' => $evidence + ['declared' => $declared]];
        // R40 (low): two items naming one country are the two non-contradictory items of art. 24b: they decide, and the
        // third is no reason to ask (billed and delivered in Slovakia, an Austrian IP declared Austria and paid its VAT).
        $counts = array_count_values(array_filter($evidence));
        arsort($counts);
        if (reset($counts) >= 2) return ['country' => (string)key($counts), 'choices' => [], 'required' => false, 'evidence' => $evidence + ['decided' => (string)key($counts)]];
        if (!in_array($declared, $choices, true)) return ['country' => $billing, 'choices' => $choices, 'required' => true, 'evidence' => $evidence];
        return ['country' => $declared, 'choices' => $choices, 'required' => false, 'evidence' => $evidence + ['declared' => $declared]];
    }

    /**
     * R39 (low): the country of the buyer's IP address, from the request header the store's trusted proxy sets
     * (store setting vat_ip_country_header, e.g. "CF-IPCountry"); '' when none is configured — a client could send it.
     * R40 (low): and only from a request of a trusted proxy (trusted_proxies); a client reaching the shop directly sent it.
     */
    public static function ipCountry(array $store): string {
        $header = trim((string)($store['vat_ip_country_header'] ?? ''));
        if ($header === '' || !Security::fromTrustedProxy()) return '';
        $value = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $header))] ?? '';
        return is_string($value) ? strtoupper(trim($value)) : '';
    }

    /**
     * R39 (low): the checkout form's declaration of residence (offered when the evidence contradicts, digitalResidence())
     * and why the order is charged the VAT it is ($shownVat: the scenario the order is placed in, thresholdVat()). The
     * buyer saw the amounts only: foreign VAT on an e-book, or none on a business order, came without a word.
     */
    public static function residenceView(array $shownVat, array $vat, array $countries, string $declared, array $placed = []): array {
        $countries += ShippingService::billingCountries();
        $name = static fn(string $code): string => (string)($countries[strtoupper($code)] ?? strtoupper($code));
        $declared = strtoupper(trim($declared));
        $context = (array)($shownVat['context'] ?? []);
        $scenario = (string)($shownVat['scenario']['scenario'] ?? '');
        $reason = match ($scenario) {
            VatService::SCENARIO_OSS => sprintf(I18n::t('checkout.vat_reason.oss'), $name((string)($shownVat['scenario']['rate_country'] ?? ''))),
            VatService::SCENARIO_REVERSE_CHARGE => I18n::t('checkout.vat_reason.reverse_charge'),
            VatService::SCENARIO_EXPORT => I18n::t('checkout.vat_reason.export'),
            VatService::SCENARIO_DOMESTIC, VatService::SCENARIO_DOMESTIC_SUBTHRESH => sprintf(I18n::t('checkout.vat_reason.domestic'), $name((string)($context['seller_country'] ?? ''))),
            default => '',
        };
        $evidence = (array)($context['digital_residence_evidence'] ?? []);
        $residence = (string)($evidence['declared'] ?? $evidence['decided'] ?? $evidence['billing'] ?? '');
        if ($reason !== '' && $residence !== '' && !in_array($scenario, [VatService::SCENARIO_REVERSE_CHARGE, VatService::SCENARIO_EXPORT], true)) {
            $reason .= ' ' . sprintf(I18n::t('checkout.vat_reason.digital'), $name($residence));
        }
        $notice = self::vatIdNotice($vat, $scenario);
        if ($notice !== '') $reason = trim($reason . ' ' . $notice);
        return [
            'vat_reason' => $reason, 'vat_id_notice' => $notice,
            'residence_label' => I18n::t('checkout.residence.label'), 'residence_hint' => I18n::t('checkout.residence.hint'),
            'residence_invalid' => ($placed['error_code'] ?? '') === 'checkout.error.residence_required',
            'residence_options' => array_map(static fn(string $code): array => ['code' => $code, 'name' => $name($code), 'selected' => $code === $declared],
                (array)($vat['residence_choices'] ?? [])),
        ];
    }

    /**
     * The VAT ID's part of the VAT reason ('' when none). R66 (review round 26, medium 10): also returned by the quote
     * APIs, so the JavaScript checkout re-renders when it changes within the same scenario (a domestic IČ DPH VIES calls
     * invalid stays domestic, and the warning was shown only after a full submit).
     */
    public static function vatIdNotice(array $vat, string $scenario): string {
        $status = (string)($vat['vat_id_status'] ?? '');
        $charged = in_array($scenario, [VatService::SCENARIO_OSS, VatService::SCENARIO_DOMESTIC, VatService::SCENARIO_DOMESTIC_SUBTHRESH], true);
        $parts = [];
        // R40 (low): a VAT ID VIES registers to another name was charged VAT without a word (vatIdHolderMismatch()).
        // R41 (low 8): only when VAT is charged; an export (no VAT whatever the VAT ID) told the buyer VAT was charged for it.
        if ($charged && str_starts_with($status, 'mismatch_')) $parts[] = I18n::t('checkout.vat_reason.vat_id_holder');
        // R49 (low): VIES could not answer for the VAT ID (down, rate-limited): VAT was charged without a word.
        if ($charged && in_array($status, ['unverified', 'unavailable', 'error'], true)) $parts[] = I18n::t('checkout.vat_reason.vat_id_unverified');
        // R65 (review round 25, medium 9): a domestic IČ DPH VIES answers is invalid stays on the order, as unverified.
        // R68 (review round 27, low L1): so does a foreign one (a Czech company in the Slovak shop), charged VAT for it (no
        // reverse charge); was: VAT charged, the VAT ID dropped from the order and invoice, and not a word in the checkout.
        if ($status === 'invalid') $parts[] = I18n::t(!empty($vat['vat_id_of_seller']) ? 'checkout.vat_reason.vat_id_invalid_domestic' : 'checkout.vat_reason.vat_id_invalid');
        return implode(' ', $parts);
    }

    /**
     * R36 (capability review): the sale that passes the OSS threshold is decided on what its invoice records — the
     * goods after discounts plus shipping and payment fee, priced at home VAT (OssThreshold::snapshotNet()) — not on the
     * cart lines vatContext() estimates with: 9 990 € sold, 7,32 € of goods and 4,07 € of shipping were charged home VAT
     * and invoiced to 10 001,39 €. $amounts are buildSnapshot()'s; the same under both decisions (consumer sales are
     * charged gross). Returns [$vat, $items] to price the order with: re-resolved and the lines re-priced when it differs.
     * @param list<array<string, mixed>> $items the lines ordered (Cart::enriched() under $vat)
     * @return array{0: array, 1: list<array<string, mixed>>}
     */
    public static function thresholdVat(array $vat, array $items, array $amounts): array {
        $check = $vat['oss_threshold'] ?? null;
        if (!is_array($check)) return [$vat, $items];
        $home = $check['home_context'];
        $taxProvider = Adapters::tax((string)$vat['tax_provider']);
        // R37: the crossing is decided on the sale at the seller's own VAT. Lines priced abroad that keep their net
        // (Cart::keepsNetAbroad()) carry another gross: the home snapshot prices them at home.
        $homeItems = $items;
        if (!empty($vat['context']['seller_oss_enabled']) && Cart::keepsNetAbroad()) {
            $atHome = array_column(Cart::enriched($home)['items'] ?? [], null, 'key');
            $homeItems = array_map(static fn(array $item): array => $atHome[$item['key'] ?? ''] ?? $item, $items);
        }
        $snapshot = $taxProvider::buildSnapshot($homeItems, $home, $amounts);
        $abroad = OssThreshold::exceeded(OssThreshold::snapshotNet($snapshot, $homeItems, (bool)$check['goods'], (bool)$check['digital']), (string)($snapshot['currency'] ?? 'eur'));
        $reason = $abroad ? OssThreshold::lastReason() : null;
        if ($abroad === (bool)$vat['context']['seller_oss_enabled']) {
            if ($abroad) $vat['context']['oss_threshold_reason'] = $reason;
            return [$vat, $items];
        }
        $context = ['seller_oss_enabled' => $abroad] + ($abroad ? ['oss_threshold_reason' => $reason] : []) + $home;
        $scenario = $taxProvider::resolveScenario($context);
        $priced = array_column(Cart::enriched($context)['items'] ?? [], null, 'key');
        $items = array_map(static fn(array $item): array => $priced[$item['key'] ?? ''] ?? $item, $items);
        return [['context' => $context, 'scenario' => $scenario, 'net' => Cart::chargesNetOfDomesticVat($scenario)] + $vat, $items];
    }

    /**
     * R36 (capability review): the VAT the checkout page shows is the one the order is charged. The page decided the sale
     * that passes the OSS threshold on the cart lines: a mug and its parcel to Austria were shown under Slovak VAT and
     * charged Austrian VAT (the gross is the same). Decided as checkoutExecute() does, on the goods after discounts
     * ($preview: discountPreview()) plus the shipping and payment fee shown.
     * @param list<array<string, mixed>> $goods the lines ordered (Cart::enriched() under $vat)
     */
    public static function shownVat(array $vat, array $goods, int $subtotal, array $preview, int $shipping, int $paymentFee, ?int $customerId): array {
        // R72 (review round 31, medium 8): no line to order (all sold out or priced in another currency) decides no sale.
        if (!is_array($vat['oss_threshold'] ?? null) || $goods === []) return $vat;
        $currency = strtolower((string)($goods[0]['currency'] ?? 'eur'));
        $promotion = (int)$preview['promotion_discount'];
        $lineDiscounts = $promotion > 0 && class_exists('Promotions') ? Promotions::lineDiscounts(Pricing::autoCartRules($subtotal, $goods, $customerId, $currency), $goods) : [];
        try {
            return self::thresholdVat($vat, $goods, ['discount' => min($subtotal, (int)$preview['coupon_discount'] + $promotion), 'line_discounts' => $lineDiscounts,
                'shipping' => $shipping, 'payment_fee' => $paymentFee, 'currency' => $currency, 'effective_date' => ShopTime::date('Y-m-d')])[0];
        } catch (OssThresholdUnavailableException $e) {
            return $vat; // R38 (low): shown at home VAT; placing the order refuses until the count works again
        }
    }

    /**
     * VAT scenario of a preview: a VAT ID is checked in VIES (cached) within a per-client budget, else it counts as
     * unverified. R34: the budget counts only lookups VIES has to answer (a cached answer is free) and running out of it
     * never answers the preview with HTTP 429: the shipping and payment previews of a business behind one office IP
     * kept failing after ~10 changes, and checkout could not be finished.
     */
    public static function previewVatContext(string $country, string $vatId, string $shippingMethod, string $billingCountry = '', string $company = '', string $declaredResidence = ''): array {
        $known = $vatId !== '' ? VatService::cachedVatIdStatus($vatId) : null;
        $verify = $known === null && $vatId !== '' && Security::rateLimitAllows('checkout_vat_preview', 20, 600);
        if ($verify) Security::rateLimitRecord('checkout_vat_preview');
        if ($vatId !== '') self::rememberUncheckedVatId($vatId, $known === null && !$verify);
        return self::vatContext($country, $vatId, $shippingMethod, $verify, $known, $billingCountry, $company, $declaredResidence, self::ipCountry(StoreContext::current()->config()));
    }

    /**
     * R35 (low): a VAT ID the previews could not check (budget used up) was shown with VAT, but the order checked it in
     * VIES and charged reverse charge (27,89 € shown, 22,68 € charged; without JS a "total changed" the buyer did not
     * cause). The session remembers it, and the order prices it as the previews did: unverified, at the total shown.
     */
    private static function rememberUncheckedVatId(string $vatId, bool $unchecked): void {
        Security::sessionStart();
        $ids = is_array($_SESSION['checkout_vat_unchecked'] ?? null) ? $_SESSION['checkout_vat_unchecked'] : [];
        unset($ids[$vatId]);
        if ($unchecked) $ids[$vatId] = true;
        $_SESSION['checkout_vat_unchecked'] = array_slice($ids, -10, null, true);
    }

    /** The status an order prices $vatId with: unverified when the previews could not check it, else null (check it). */
    public static function orderVatIdStatus(string $vatId): ?string {
        if ($vatId === '' || VatService::cachedVatIdStatus($vatId) !== null) return null;
        Security::sessionStart();
        return isset($_SESSION['checkout_vat_unchecked'][$vatId]) ? 'unverified' : null;
    }

    /**
     * The cart as an HTML preview shows it: priced in the order's VAT scenario, plus the lines checkout orders.
     * $billingCountry: the billing address's country when the order is billed elsewhere (formState()), else ''.
     * @return array{vat: array, cart: array, goods: list<array>}
     */
    public static function previewCart(string $country, array $values, string $shippingMethod, string $billingCountry = '', string $declaredResidence = ''): array {
        $buyer = self::buyerCompany($values);
        $vat = self::previewVatContext($country, $buyer['vat_id'], $shippingMethod, $billingCountry, (string)($buyer['fields']['company'] ?? ''), $declaredResidence);
        $cart = Cart::enriched($vat['context']);
        return ['vat' => $vat, 'cart' => $cart, 'goods' => self::availableItems($cart['items'])];
    }

    /** A delivery charge (rates include domestic VAT like catalog prices) as checkout bills it under $vat (vatContext()). */
    public static function chargedShipping(int $price, array $vat, string $currency): int {
        if ($price > 0 && $vat['net']) $price = Cart::netOfDomesticVat($price, (string)$vat['seller_country'], 'standard', (string)$vat['tax_provider']);
        return Money::round($price, $currency);
    }

    /** A delivery quote (deliveryQuote/cartQuote) with every price as checkout charges it under $vat. */
    public static function chargedQuote(array $quote, array $vat, string $currency): array {
        $charge = static fn(array $rate): array => ['price' => self::chargedShipping((int)($rate['price'] ?? 0), $vat, $currency)] + $rate;
        $quote['rates'] = array_map($charge, $quote['rates'] ?? []);
        if (is_array($quote['selected'] ?? null)) $quote['selected'] = $charge($quote['selected']);
        if (isset($quote['delivery_price'])) $quote['delivery_price'] = self::chargedShipping((int)$quote['delivery_price'], $vat, $currency);
        $quote['price'] = self::chargedShipping((int)($quote['price'] ?? 0), $vat, $currency);
        return $quote;
    }

    /** What a free-shipping promotion still charges: the carrier's COD surcharge when paying cash on delivery. */
    private static function freeShippingCharge(array $cart, int $subtotal, string $country, string $method, ?array $payment, ?array $vat, string $currency): int {
        if (($payment['service_type'] ?? '') !== 'cod' || $method === '') return 0;
        $rate = self::deliveryQuote($cart, $subtotal, $country, $method, true)['selected'] ?? null;
        $price = is_array($rate) && ($rate['method_code'] ?? '') === $method ? ShippingService::freeShippingPrice($rate) : 0;
        return $vat !== null ? self::chargedShipping($price, $vat, $currency) : $price;
    }

    /**
     * The COD surcharge as execute() charges it: a carrier rate's surcharge on its own (chargedShipping), never as the
     * difference of two rounded prices, which under a zero-rated scenario or a whole-unit currency can be a unit off.
     * A rate without a separate surcharge (adapter-priced) adds whatever its COD price adds to the carriage.
     */
    private static function codSurchargeCharge(array $cart, int $subtotal, string $country, string $method, int $shipping, ?array $vat, string $currency): int {
        $rate = self::deliveryQuote($cart, $subtotal, $country, $method, true)['selected'] ?? null;
        if (!is_array($rate) || ($rate['method_code'] ?? '') !== $method) return 0;
        if (!array_key_exists('base_price', $rate)) {
            $codPrice = $vat !== null ? self::chargedShipping((int)$rate['price'], $vat, $currency) : (int)$rate['price'];
            return max(0, $codPrice - $shipping);
        }
        $surcharge = self::rateCodSurcharge($rate, true);
        return $vat !== null ? self::chargedShipping($surcharge, $vat, $currency) : $surcharge;
    }

    /**
     * Payment methods of the checkout form, priced like execute(): on the goods after discounts plus the shipping
     * the order charges (cash on delivery adds the carrier surcharge to its fee, which a free-shipping promotion keeps).
     * $shipping is the selected rate's charged price ('' method = no rate offered, so no payment either). Under a
     * zero-rated $vat scenario (vatContext()) shipping and fixed fees lose the domestic VAT as execute() charges them.
     * @return array{methods: list<array>, selected: ?array, shipping: int}
     */
    public static function paymentPreview(array $cart, int $goods, string $country, string $currency, string $method, int $shipping, bool $freeShipping, string $postedPayment, ?int $customerId, ?array $vat = null): array {
        if ($method !== '' && $goods + $shipping === 0 && self::isDigitalOnly($cart)) {
            // As execute(): a digital order with nothing to pay is placed with the fee-less free method.
            if (!function_exists('freeDigitalPayment')) require_once __DIR__ . '/Http/ApiHandlers.php';
            $free = freeDigitalPayment();
            return ['methods' => [$free], 'selected' => $free, 'shipping' => 0];
        }
        $methods = $method !== '' ? PaymentService::availableMethods($country, $currency, $goods + $shipping, $method, $customerId) : [];
        $shipping = $freeShipping ? 0 : $shipping;
        // Cash on delivery charges one fee: the carrier rate's COD surcharge is part of the COD method's fee (priced on
        // the same amount as before), never a second, unlabelled charge inside the shipping price.
        $surcharge = 0;
        if ($method !== '') {
            $cod = ['service_type' => 'cod'];
            $surcharge = $freeShipping ? self::freeShippingCharge($cart, $goods, $country, $method, $cod, $vat, $currency) : self::codSurchargeCharge($cart, $goods, $country, $method, $shipping, $vat, $currency);
        }
        $methods = array_map(static function (array $m) use ($surcharge, $country, $currency, $goods, $shipping, $method, $customerId): array {
            if ($surcharge === 0 || ($m['service_type'] ?? '') !== 'cod') return $m;
            return (PaymentService::selectMethod((string)$m['code'], $country, $currency, $goods + $shipping + $surcharge, $method, $customerId) ?? $m) + ['cod_surcharge' => $surcharge];
        }, $methods);
        if ($vat !== null) $methods = self::chargedFees($methods, $vat);
        $methods = array_map(static fn(array $m): array => self::withCodSurcharge($m, (int)($m['cod_surcharge'] ?? 0)), $methods);
        $selected = array_values(array_filter($methods, static fn(array $m): bool => (string)$m['code'] === $postedPayment))[0] ?? $methods[0] ?? null;
        return ['methods' => $methods, 'selected' => $selected, 'shipping' => $shipping];
    }

    /**
     * R72 (review round 31, low 16): why purchase on invoice is not offered to a company buyer whose order exceeds the
     * credit it has left ('' when it is offered or never would be). Was: the method silently missing from the list.
     */
    public static function invoiceOverLimitNotice(array $methods, ?int $customerId, string $country, string $currency, string $shippingMethod, int $amount, Closure $price): string {
        if ($customerId === null || $shippingMethod === '') return '';
        foreach ($methods as $method) if (($method['service_type'] ?? '') === 'invoice') return '';
        $left = Customers::invoiceCreditLeft($customerId);
        if ($left === null || $amount <= $left) return '';
        foreach (PaymentService::availableMethods($country, $currency, $left, $shippingMethod, $customerId) as $method) {
            if (($method['service_type'] ?? '') === 'invoice') return I18n::format('checkout.invoice_over_limit', ['credit' => $price($left)]);
        }
        return '';
    }

    /** A payment quote whose fee includes the carrier's COD surcharge (already charged under the order's VAT scenario). */
    public static function withCodSurcharge(array $payment, int $surcharge): array {
        if ($surcharge <= 0) return $payment;
        return ['fee' => (int)($payment['fee'] ?? 0) + $surcharge, 'cod_surcharge' => $surcharge] + $payment;
    }

    /**
     * The carrier's COD surcharge a selected database rate carries inside its price (0 for other rates or when not
     * paying cash on delivery): checkout bills it as part of the COD payment fee, the shipping line is the carriage.
     */
    public static function rateCodSurcharge(array $rate, bool $cod): int {
        return $cod && array_key_exists('base_price', $rate) ? max(0, min((int)($rate['cod_surcharge'] ?? 0), (int)($rate['price'] ?? 0))) : 0;
    }

    /** Payment method quotes with the fee checkout charges under $vat (PaymentService::chargedFee). */
    public static function chargedFees(array $methods, array $vat): array {
        return array_map(static fn(array $m): array => ['fee' => PaymentService::chargedFee($m, (bool)$vat['net'], (string)$vat['seller_country'], (string)$vat['tax_provider'])] + $m, $methods);
    }

    /** The cart lines execute() orders: unavailable lines carry no weight, quantity or promotion in any preview either. */
    public static function availableItems(array $items): array {
        return array_values(array_filter($items, static fn(array $item): bool => $item['available'] ?? true));
    }

    /**
     * R73 (review round 31, medium 8): '' when every line can be ordered in this store's currency, else what the customer
     * must do — the lines not sold here named ("… is not sold in this store, remove it or save it for later"). The cart
     * offers no checkout and the checkout refuses such a cart (was: "different currencies" for a phone not sold here at all).
     */
    public static function notSoldHereMessage(array $items): string {
        $names = [];
        foreach ($items as $item) {
            if (($item['unavailable_reason'] ?? null) !== Cart::UNAVAILABLE_CURRENCY) continue;
            $names[] = '„' . $item['name'] . (($item['variant_name'] ?? '') !== '' ? ' (' . $item['variant_name'] . ')' : '') . '“';
        }
        return $names === [] ? '' : sprintf(I18n::t('cart.not_sold_here_lines'), implode(', ', array_unique($names)));
    }

    /** R72 (review round 31, medium 8): why a cart line cannot be ordered ('' when it can): not sold in this store's currency, or not available. */
    public static function unavailableLabel(array $item): string {
        if ($item['available'] ?? true) return '';
        return I18n::t(($item['unavailable_reason'] ?? null) === Cart::UNAVAILABLE_CURRENCY ? 'cart.unavailable_currency' : 'cart.unavailable');
    }

    public static function consentDefinitions(string $country, array $items): array {
        $available = self::availableItems($items);
        return ConsentService::definitions(['country' => $country, 'product_types' => array_values(array_unique(array_column($available, 'product_type')))]);
    }

    /** R34: a re-rendered form (recalculation, billing country, refusal) keeps the consents the buyer already ticked. */
    public static function consentsView(string $country, array $items, mixed $ticked): array {
        $ticked = is_array($ticked) ? $ticked : [];
        return array_values(array_map(static fn(array $consent): array => ['checked' => ($ticked[$consent['key'] ?? ''] ?? null) === '1'] + $consent, self::consentDefinitions($country, $items)));
    }

    /** R34: a free-shipping coupon or promotion waives every method's carriage, as execute() charges it (and the JSON rates list it). */
    public static function waiveCarriage(array $delivery, bool $free): array {
        if ($free) $delivery['rates'] = array_map(static fn(array $rate): array => ['price' => ShippingService::freeShippingPrice($rate)] + $rate, $delivery['rates']);
        return $delivery;
    }

    /**
     * The accepted abandoned-cart reminder consent of a checkout submit: the configured
     * checkout_consents entry AbandonedCarts::CONSENT_KEY, ticked (consents[cart_reminder] === true).
     * Null when it is not configured for this country or not given; the cart is then not kept for reminders.
     * @return array{version:string,text:string}|null
     */
    public static function cartReminderConsent(array $input, string $country): ?array {
        $definition = ConsentService::definitions(['country' => $country])[AbandonedCarts::CONSENT_KEY] ?? null;
        $submitted = is_array($input['consents'] ?? null) ? $input['consents'] : [];
        if ($definition === null || ($submitted[AbandonedCarts::CONSENT_KEY] ?? null) !== true) return null;
        return ['version' => (string)$definition['version'], 'text' => (string)$definition['text']];
    }

    /**
     * R60 (review round 25, low): the message of a failed checkout without what the shopper typed and without tokens. The
     * log masked e-mails, phones and keyed values only: a name, street or note quoted in free text ("Ján Novák, Hlavná 5")
     * and a token (a 32+ character key or hash, a provider's session id) went to the PHP log as written.
     */
    private static function logSafeMessage(string $message, array $input): string {
        $typed = [];
        $phones = [];
        foreach ($input as $key => $value) {
            if (!is_string($value) || !preg_match('/name|street|city|zip|address|phone|company|notes?$|vat_id|tax_id|(?:^|_)(?:ico|dic|ic_dph)$|token|key|nonce|secret|password/i', (string)$key)) continue;
            foreach (preg_split('/\R/u', trim($value)) ?: [] as $part) {
                if (mb_strlen(trim($part)) >= 3) $typed[trim($part)] = true;
                // R65 (review round 25, low): each word of a name or address on its own too: "Novák" alone was logged.
                if (preg_match('/name|street|city|address|company/i', (string)$key)) {
                    foreach (preg_split('/[\s,]+/u', trim($part)) ?: [] as $word) if (mb_strlen($word) >= 3) $typed[$word] = true;
                }
            }
            if (preg_match('/phone/i', (string)$key)) {
                $digits = ltrim((string)preg_replace('/\D/', '', $value), '0');
                if (strlen($digits) >= 7) $phones[] = $digits;
            }
        }
        // R63 (review round 28, medium): a numeric value ("10115") is an int key; str_ireplace() under strict_types threw in the catch block.
        $typed = array_map('strval', array_keys($typed));
        usort($typed, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        // R65: case-insensitive for every letter (str_ireplace() folds ASCII only: "JÁN NOVÁK" passed for "Ján Novák").
        // R63 (low f, open in R71): whole words and numbers only (was: inside them, "Str" of a street made "Integrity
        // con[input]aint" and a zip "101" took a piece of an order number).
        foreach ($typed as $value) $message = (string)(preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($value, '/') . '(?![\p{L}\p{N}])/iu', '[input]', $message) ?? str_ireplace($value, '[input]', $message));
        // R65: the phone in another format: national (0905 123 456) for an international one typed (+421 905 123 456), or back.
        if ($phones !== []) {
            $message = (string)preg_replace_callback('/(?<![\w+])\+?\d[\d \-\/.()]{5,}\d(?!\w)/', static function (array $m) use ($phones): string {
                $core = ltrim((string)preg_replace('/\D/', '', $m[0]), '0');
                if (strlen($core) < 7) return $m[0];
                foreach ($phones as $phone) if (str_ends_with($phone, $core) || str_ends_with($core, $phone)) return '[input]';
                return $m[0];
            }, $message);
        }
        // Provider ids (cs_test_…, pi_…) and long random keys or hashes.
        return (string)preg_replace('/\b(?:(?:cs|pi|ch|re|seti|pm|tok|src)_(?:(?:live|test)_)?[A-Za-z0-9]{10,}|(?=[A-Za-z0-9_-]*\d)(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]{32,})\b/', '[token]', $message);
    }

    public static function execute(array $input, ?array $runtimeConfig = null): array {
        if (!function_exists('checkoutExecute')) {
            require_once __DIR__ . '/Http/ApiHandlers.php';
        }
        $input = OrderAddress::flattenBillingInput($input);
        foreach (['name', 'email', 'phone', 'country', 'street', 'city', 'zip', 'shipping_method', 'payment_method', 'vat_id', 'coupon_code', 'notes',
            'billing_name', 'billing_street', 'billing_city', 'billing_zip', 'billing_country'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) {
                http_response_code(422);
                return ['success' => false, 'error' => I18n::t('checkout.failed'), 'error_code' => 'checkout.invalid_input'];
            }
        }
        // R59 (review round 24, low): a store whose legal.seller names no seller (a missing store, a loop) cannot invoice
        // its orders (InvoiceService refuses its series). Was: it took the order and its payment, and the invoice failed.
        $store = StoreContext::current();
        if (trim((string)($store->legal()['seller'] ?? '')) !== '' && SellerLegal::sellerCode(Bootstrap::stores(), $store->id()) === null) {
            IncidentMonitor::report('checkout.seller_missing', 'checkout', 'critical', ['store' => $store->id(), 'seller' => (string)$store->legal()['seller']]);
            http_response_code(503);
            return ['success' => false, 'error' => I18n::t('checkout.failed'), 'error_code' => 'checkout.seller_missing'];
        }
        try {
            return checkoutExecute($input, $runtimeConfig);
        } catch (Throwable $e) {
            IncidentMonitor::report('checkout.failed', 'checkout', 'error', ['exception' => $e]);
            // R52 (idea 40): the cause, under the correlation ID the shopper's error carries, with e-mails and secrets
            // masked, as the other unexpected faults log it. Was: the incident's exception type only, so a checkout that
            // failed once in CI (PHP 8.1) could not be traced to what threw.
            Logger::phpLog('Checkout failed [' . Logger::correlationId() . '] ' . get_debug_type($e) . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ': '
                . self::logSafeMessage($e->getMessage(), $input));
            http_response_code(503);
            return ['success' => false, 'error' => I18n::t('checkout.failed'), 'error_code' => 'checkout.failed', 'correlation_id' => Logger::correlationId()];
        }
    }

    /**
     * Buyer company details for the invoice, from the HTML form or the JSON body: company name,
     * company ID (IČO), tax ID (DIČ) and EU VAT ID (IČ DPH). All optional, but any ID needs the name.
     * Returns the address fields the invoice reads (company, ico, dic, ic_dph) or an i18n refusal.
     * @return array{fields: array<string,string>, vat_id: string, error: ?string}
     */
    public static function buyerCompany(array $input): array {
        $text = static fn(string $key, int $max): string => is_string($input[$key] ?? null) ? mb_substr(trim(Security::str($input[$key])), 0, $max) : '';
        $company = $text('company', 255);
        $ico = strtoupper((string)preg_replace('/\s+/', '', $text('ico', 40)));
        $dic = strtoupper((string)preg_replace('/\s+/', '', $text('dic', 40)));
        $vatId = strtoupper((string)preg_replace('/[\s.-]+/', '', $text('vat_id', 40)));
        $invalid = match (true) {
            $ico !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\/-]{1,19}$/', $ico) => 'checkout_ico',
            $dic !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\/-]{1,19}$/', $dic) => 'checkout_dic',
            $vatId !== '' && !preg_match('/^[A-Z]{2}[A-Z0-9+*]{6,14}$/', $vatId) => 'checkout_vat_id',
            default => null,
        };
        $error = $invalid !== null ? sprintf(I18n::t('checkout_company_invalid'), I18n::t($invalid))
            : ($company === '' && ($ico . $dic . $vatId) !== '' ? I18n::t('checkout_company_required') : null);
        $fields = array_filter(['company' => $company, 'ico' => $ico, 'dic' => $dic, 'ic_dph' => $vatId], static fn(string $v): bool => $v !== '');
        return ['fields' => $error === null ? $fields : [], 'vat_id' => $error === null ? $vatId : '', 'error' => $error];
    }

    /**
     * R33 (low): the company fields of an order address without an IČ DPH VIES answered is invalid: the invoice printed
     * it as the buyer's VAT registration. An unverified one (VIES unreachable) is kept: the order was charged VAT anyway.
     * R34 (low): it is marked unverified, so the invoice does not show it as a checked registration.
     * R65 (review round 25, medium 9): an IČ DPH of the seller's own state VIES answers is invalid is kept, marked unverified
     * (the checkout says so, residenceView()): a domestic sale is taxed the same either way and the buyer's registration
     * belongs on the invoice; it was dropped without a word ($sellerCountry '' keeps R33's rule for every VAT ID).
     */
    public static function withoutInvalidVatId(array $fields, ?string $vatIdStatus, string $sellerCountry = ''): array {
        // R68 (review round 27, low L1): a foreign one too, as the domestic one (the checkout says so, vatIdNotice()): it was
        // dropped without a word while the order was charged VAT for it. $sellerCountry '' keeps R33's rule.
        if ($vatIdStatus === 'invalid' && $sellerCountry === '') unset($fields['ic_dph']);
        // R38 (low): nor as the registration of a buyer VIES does not name (mismatch_country / mismatch_name).
        if (($vatIdStatus === 'unverified' || $vatIdStatus === 'invalid' || str_starts_with((string)$vatIdStatus, 'mismatch_')) && isset($fields['ic_dph'])) $fields['ic_dph_unverified'] = '1';
        return $fields;
    }

    /**
     * Company name and labelled IDs stored on an order address, for order detail screens. $locale: label them in that
     * language (an order's e-mail, R33), else in the current one.
     */
    public static function companyLines(array $address, ?string $locale = null): array {
        $lines = [];
        foreach (['company' => null, 'ico' => 'checkout_ico', 'dic' => 'checkout_dic', 'ic_dph' => 'checkout_vat_id'] as $key => $label) {
            $value = trim((string)($address[$key] ?? ''));
            if ($value !== '') $lines[] = $label === null ? $value : ($locale !== null ? I18n::tIn($label, $locale) : I18n::t($label)) . ': ' . $value;
        }
        return $lines;
    }

    /** R50 (review round 20, medium): the terms, the withdrawal information and the privacy notice linked at the order button. */
    public static function legalView(): array {
        return ['legal_intro' => I18n::t('checkout.legal_intro'), 'legal_links' => array_map(static fn(string $page): array => [
            'label' => I18n::t('checkout.legal_' . $page), 'url' => Template::storeUrl('/?page=' . $page)], ['terms', 'withdrawal', 'privacy'])];
    }

    /** Labels of the optional company part of the checkout form. */
    public static function companyLabels(): array {
        return ['company_heading' => I18n::t('checkout_company_heading'), 'company_label' => I18n::t('checkout_company'),
            'ico_label' => I18n::t('checkout_ico'), 'dic_label' => I18n::t('checkout_dic'), 'vat_id_label' => I18n::t('checkout_vat_id')];
    }

    /**
     * R31: the billing part of the checkout form (another address than the delivery one), from formState().
     * R33: its fields are required while it is open, and a refusal ($placed from processCheckout) marks the field
     * it is about: an empty one for a missing billing address, the named one for a too long or invalid value.
     */
    public static function billingView(array $state, array $placed = []): array {
        $code = (string)($placed['error_code'] ?? '');
        $invalid = [];
        foreach (['name', 'street', 'city', 'zip'] as $key) {
            $invalid[$key] = ($placed['field'] ?? '') === 'billing_' . $key
                || ($code === 'checkout.error.billing_address_required' && trim((string)($state['values']['billing_' . $key] ?? '')) === '');
        }
        return ['billing_invalid' => $invalid, 'billing_country_invalid' => $code === 'checkout.error.billing_country_invalid',
            'delivery_address_label' => I18n::t('checkout_delivery_heading'), 'billing_heading' => I18n::t('checkout_billing_heading'),
            'billing_different_label' => I18n::t('checkout_billing_different'), 'billing_different' => $state['billing_different'],
            'billing_name_label' => I18n::t('checkout_billing_name'), 'saved_billing_addresses' => $state['billing_addresses'],
            'saved_billing_address_label' => I18n::t('checkout_saved_billing_address'),
            'billing_country_options' => array_map(static fn(string $code, string $name): array => ['code' => $code, 'name' => $name, 'selected' => $code === $state['billing_country']],
                array_keys($state['billing_countries']), $state['billing_countries'])];
    }

    /**
     * What the checkout form shows. A posted form keeps the shopper's values (after any refusal);
     * a fresh form starts from the signed-in customer's profile and default shipping address, then what the shopper
     * last posted in this session (R15 low: a reload or a trip back to the cart keeps the typed contact and address;
     * cleared when the order is placed and on logout).
     * Picking one of the customer's own saved addresses replaces the address fields; an id of
     * another customer's address is ignored. Countries come from the store's shipping zones.
     * R31: the billing part (billing_* values, billing_different, billing_country) works the same way with the
     * customer's saved billing addresses; billing countries are not limited to where the shop delivers.
     * @return array{values: array<string,string>, country: string, countries: array<string,string>, addresses: list<array{id:int,label:string,selected:bool}>,
     *     billing_different: bool, billing_country: string, billing_countries: array<string,string>, billing_addresses: list<array{id:int,label:string,selected:bool}>}
     */
    public static function formState(array $post, bool $posted, bool $remember = false): array {
        $values = [];
        foreach (['name' => 255, 'email' => 255, 'phone' => 64, 'street' => 255, 'city' => 255, 'zip' => 32, 'notes' => 2000,
            'company' => 255, 'ico' => 40, 'dic' => 40, 'vat_id' => 40,
            'billing_name' => 255, 'billing_street' => 255, 'billing_city' => 255, 'billing_zip' => 32] as $key => $max) {
            $values[$key] = $posted && is_string($post[$key] ?? null) ? mb_substr(trim($post[$key]), 0, $max) : '';
        }
        $country = $posted && is_string($post['country'] ?? null) ? strtoupper(trim($post['country'])) : '';
        $billingCountry = $posted && is_string($post['billing_country'] ?? null) ? strtoupper(trim($post['billing_country'])) : '';
        $billingDifferent = $posted && OrderAddress::billingRequested($post);
        $customer = Customers::current();
        $addresses = $customer ? Customers::addresses((int)$customer['id'], 'shipping') : [];
        $billingAddresses = $customer ? Customers::addresses((int)$customer['id'], 'billing') : [];
        $pickedId = $posted && ($post['address_action'] ?? '') === 'use' && is_string($post['saved_address'] ?? null) ? (int)$post['saved_address'] : 0;
        $picked = $posted ? null : ($addresses[0] ?? null);
        foreach ($addresses as $address) if ((int)$address['id'] === $pickedId) $picked = $address;
        // R31: a saved billing address is picked like a delivery one; a fresh form starts from the default one.
        $pickedBillingId = $posted && ($post['address_action'] ?? '') === 'use_billing' && is_string($post['saved_billing_address'] ?? null) ? (int)$post['saved_billing_address'] : 0;
        $pickedBilling = $posted ? null : ($billingAddresses[0] ?? null);
        foreach ($billingAddresses as $address) if ((int)$address['id'] === $pickedBillingId) $pickedBilling = $address;
        if (!$posted && $customer) {
            // A B2B member buys for their company: its legal name and VAT ID come first, then the customer's own VAT ID.
            $profile = Customers::commerceProfile((int)$customer['id']) ?? [];
            $values = array_merge($values, ['name' => (string)$customer['name'], 'email' => (string)$customer['email'], 'phone' => (string)($customer['phone'] ?? ''),
                'company' => (string)($profile['legal_name'] ?? ''), 'ico' => (string)($profile['registration_number'] ?? ''),
                'vat_id' => (string)(($profile['vat_id'] ?? '') ?: ($customer['vat_id'] ?? ''))]);
        }
        if ($picked) {
            foreach (['name', 'phone', 'street', 'city', 'zip', 'company', 'ico', 'dic', 'vat_id'] as $key) {
                if (trim((string)($picked[$key] ?? '')) !== '') $values[$key] = (string)$picked[$key];
            }
            $country = strtoupper((string)$picked['country']);
        }
        if ($pickedBilling) {
            foreach (['name', 'street', 'city', 'zip'] as $key) $values['billing_' . $key] = (string)($pickedBilling[$key] ?? '');
            foreach (['company', 'ico', 'dic', 'vat_id'] as $key) {
                if (trim((string)($pickedBilling[$key] ?? '')) !== '') $values[$key] = (string)$pickedBilling[$key];
            }
            $billingCountry = strtoupper((string)$pickedBilling['country']);
            $billingDifferent = true;
        }
        $draft = $_SESSION[self::DRAFT_KEY] ?? null;
        // R33: a draft belongs to who typed it. A guest's draft on a shared computer must not be mixed into the saved
        // address of a member who signs in afterwards (the guest's name and city with the member's street).
        $shopper = $customer ? (int)$customer['id'] : 0;
        if (is_array($draft) && (int)($draft['customer_id'] ?? 0) !== $shopper) $draft = null;
        if ($posted) {
            // Only a submit that passed CSRF ($remember): a forged one must not prefill every later form in the session.
            if ($remember) $_SESSION[self::DRAFT_KEY] = ['values' => $values, 'country' => $country, 'billing_country' => $billingCountry, 'billing_different' => $billingDifferent, 'customer_id' => $shopper];
        } elseif (is_array($draft)) {
            foreach ((array)($draft['values'] ?? []) as $key => $value) {
                if (array_key_exists($key, $values) && is_string($value) && $value !== '') $values[$key] = $value;
            }
            if (is_string($draft['country'] ?? null) && $draft['country'] !== '') $country = $draft['country'];
            if (is_string($draft['billing_country'] ?? null) && $draft['billing_country'] !== '') $billingCountry = $draft['billing_country'];
            if (is_bool($draft['billing_different'] ?? null)) $billingDifferent = $draft['billing_different'];
            // The picker marks a saved address only while the fields still hold it, not over a typed draft.
            $holds = static fn(?array $a, string $prefix, string $in): bool => $a !== null && strtoupper((string)$a['country']) === $in
                && array_filter(['street', 'city', 'zip'], static fn(string $k): bool => trim((string)($a[$k] ?? '')) !== trim($values[$prefix . $k])) === [];
            if (!$holds($picked, '', $country)) $picked = null;
            if (!$holds($pickedBilling, 'billing_', $billingCountry)) $pickedBilling = null;
        }
        $countries = ShippingService::destinationCountries();
        if (!isset($countries[$country])) {
            $storeCountry = StoreContext::current()->marketCountry();
            $country = isset($countries[$storeCountry]) ? $storeCountry : (string)array_key_first($countries);
        }
        $billingCountries = ShippingService::billingCountries();
        if (!isset($billingCountries[$billingCountry])) $billingCountry = $country;
        $label = static fn(array $a): string => implode(', ', array_filter([(string)$a['name'], (string)$a['street'], trim(OrderAddress::displayPostcode((string)$a['zip'], (string)$a['country']) . ' ' . $a['city']), strtoupper((string)$a['country'])], static fn(string $p): bool => $p !== ''));
        [$countries, $billingCountries] = [ShippingService::sortedByName($countries), ShippingService::sortedByName($billingCountries)];
        return ['values' => $values, 'country' => $country, 'countries' => $countries, 'addresses' => array_map(static fn(array $a): array => [
            'id' => (int)$a['id'], 'selected' => $picked !== null && (int)$a['id'] === (int)$picked['id'], 'label' => $label($a),
        ], $addresses), 'billing_different' => $billingDifferent, 'billing_country' => $billingCountry, 'billing_countries' => $billingCountries,
            'billing_addresses' => array_map(static fn(array $a): array => [
                'id' => (int)$a['id'], 'selected' => $pickedBilling !== null && (int)$a['id'] === (int)$pickedBilling['id'], 'label' => $label($a),
            ], $billingAddresses)];
    }

    /**
     * Pick-up point part of the checkout form for the selected rate, keeping the posted choice.
     * The refresh button re-renders the list without JS after the shopper switches carrier or zip.
     * A carrier with a checkout widget (Packeta, when switched on) also gets its map button; storefront.js shows it for the
     * methods it serves and hides the list then. $weightG and the posted label (the point as the widget showed it) feed it.
     */
    public static function pickupView(array $rates, ?array $selected, string $country, string $zip, string $postedPoint, string $search = '', int $weightG = 0, string $postedLabel = ''): array {
        $capable = static fn(array $rate): bool => ShippingService::pickupAdapter($rate) !== null;
        // A search (town, street, point name or another postal code) replaces the address zip as the list's anchor.
        $options = $selected ? ShippingService::pickupOptions($selected, $country, $search !== '' ? $search : $zip) : ['points' => [], 'required' => false, 'widget' => false];
        if ($selected && $postedPoint !== '' && !in_array($postedPoint, array_column($options['points'], 'id'), true)) {
            $chosen = ShippingService::pickupPointById($selected, $country, $postedPoint);
            if ($chosen !== null) array_unshift($options['points'], $chosen);
        }
        $offerRefresh = !($selected && $capable($selected)) && array_filter($rates, $capable) !== [];
        $widget = ShippingService::pickupWidget($rates, $country, I18n::locale(), $weightG);
        $postedLabel = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $postedLabel)), 0, 200);
        return [
            'pickup_widget' => $widget === null ? null : [
                'api_key' => $widget['api_key'], 'options_json' => (string)json_encode($widget['options'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'methods' => implode(' ', $widget['methods']), 'library' => $widget['library'],
                'button_label' => I18n::t('pickup_point_widget'), 'failed_label' => I18n::t('pickup_point_widget_failed'),
                'refused_label' => I18n::t('pickup_point_widget_refused'),
                'point' => preg_match('/^\d{1,12}$/', $postedPoint) ? $postedPoint : '', 'chosen' => preg_match('/^\d{1,12}$/', $postedPoint) ? $postedLabel : '',
            ],
            'pickup_show' => $options['points'] || $options['required'] || $offerRefresh || $widget !== null,
            // R71 (review round 30, low 16): the methods delivering to a point; storefront.js hides the block for the others
            // (was: under an address delivery the block's label and refresh button stayed).
            'pickup_methods' => implode(' ', array_values(array_unique(array_filter(array_map(
                static fn(array $rate): string => $capable($rate) ? (string)($rate['method_code'] ?? $rate['key'] ?? '') : '', $rates))))),
            'pickup_points' => array_map(static fn(array $p): array => [
                'id' => $p['id'], 'label' => $p['name'] . ($p['address'] !== '' ? ' — ' . $p['address'] : ''), 'selected' => $p['id'] === $postedPoint,
            ], $options['points']),
            'pickup_point_label' => I18n::t('pickup_point'), 'pickup_refresh_label' => I18n::t('pickup_point_refresh'),
            'pickup_search_capable' => $selected !== null && $capable($selected), 'pickup_search' => $search, 'pickup_search_label' => I18n::t('pickup_point_search'),
            'pickup_point_none' => I18n::t($options['required'] ? 'pickup_point_choose' : 'pickup_point_address'),
            'pickup_unavailable' => $options['required'] && !$options['points'] && !$options['widget'] ? I18n::t('pickup_point_unavailable') : '',
            // R68 (review round 27, low): the map widget without a stored point list cannot work without JavaScript: say so
            // (<noscript>) instead of a form that can never be sent.
            'pickup_widget_nojs' => $options['required'] && !$options['points'] && $options['widget'] ? I18n::t('pickup_point_widget_nojs') : '',
        ];
    }

    /**
     * Coupon of checkout and its preview, priced after the automatic promotions ($promotionDiscount).
     * A stacking coupon applies (minimum order included) to the subtotal the promotions leave; any other
     * coupon is an alternative to them (Pricing::combineDiscounts), so it is priced on the full subtotal.
     */
    public static function couponFor(string $code, int $subtotal, int $promotionDiscount, ?string $email, string $currency): array {
        $coupon = Pricing::applyCoupon($code, $subtotal, $email, $currency);
        if ($promotionDiscount > 0 && Pricing::couponApplies($coupon) && (string)($coupon['stacking'] ?? 'stack') === 'stack') {
            $coupon = Pricing::applyCoupon($code, max(0, $subtotal - $promotionDiscount), $email, $currency);
        }
        // A percentage coupon is charged in units the cart's currency shows (whole Kč/Ft).
        if ((int)$coupon['discount'] > 0) $coupon['discount'] = min($subtotal, Money::round((int)$coupon['discount'], $currency));
        return $coupon;
    }

    /**
     * Lang key (with a %s for the code) of a coupon refusal reason from Pricing::applyCoupon(). Unknown,
     * expired, used-up and already used codes look the same (no code-guessing oracle); the minimum order is
     * only reported for an otherwise valid code.
     */
    public static function couponErrorKey(string $error): string {
        return $error === 'Minimum order not met' ? 'coupon_min_subtotal' : 'coupon_invalid';
    }

    /** Coupon code guessing: 10 attempts per 10 minutes per client IP and per session, one budget for the coupon API and the checkout form. */
    public static function couponAttemptAllowed(): bool {
        $sessionKey = Security::sessionKey();
        return Security::rateLimit('validate_coupon', 10, 600)
            && ($sessionKey === '' || Security::rateLimit('validate_coupon_s' . $sessionKey, 10, 600, false));
    }

    /**
     * Whether the checkout form may price $code, whichever of its buttons sent it: the code this session last had
     * accepted ($_SESSION['checkout_coupon']) is free, any other spends a coupon attempt (couponAttemptAllowed()).
     */
    public static function formCouponAllowed(string $code): bool {
        return $code === '' || $code === ($_SESSION['checkout_coupon'] ?? null) || self::couponAttemptAllowed();
    }

    /** The coupon code the checkout form last had accepted in this session ('' = none): a reload keeps pricing with it. */
    public static function acceptedCoupon(): string {
        $code = $_SESSION['checkout_coupon'] ?? '';
        return is_string($code) ? $code : '';
    }

    /** Remember the coupon the checkout form accepted ('' forgets it: removed, refused or used by an order). */
    public static function rememberCoupon(string $code): void {
        if ($code === '') unset($_SESSION['checkout_coupon']);
        else $_SESSION['checkout_coupon'] = $code;
    }

    /**
     * Discount the checkout form shows before the order exists, with the same rules execute() applies:
     * the coupon (i18n key of the refusal reason when it gives nothing) plus automatic promotions.
     * coupon_applied: the coupon was accepted (it may only waive the shipping, with coupon_discount 0).
     * @return array{coupon_discount: int, coupon_error: ?string, coupon_applied: bool, promotion_discount: int, free_shipping: bool}
     */
    public static function discountPreview(string $couponCode, int $subtotal, ?string $email, array $items, ?int $customerId): array {
        $promotionDiscount = 0;
        $currency = strtolower((string)($items[0]['currency'] ?? 'eur'));
        foreach (Pricing::autoCartRules($subtotal, $items, $customerId, $currency) as $rule) {
            $promotionDiscount += max(0, (int)($rule['discount'] ?? 0));
        }
        $couponDiscount = 0;
        $couponError = null;
        $couponStacking = 'stack';
        $couponFreeShipping = false;
        if ($couponCode !== '') {
            $coupon = self::couponFor($couponCode, $subtotal, $promotionDiscount, $email, $currency);
            $couponDiscount = max(0, (int)$coupon['discount']);
            $couponStacking = (string)($coupon['stacking'] ?? 'stack');
            $couponFreeShipping = !empty($coupon['free_shipping']);
            if (!Pricing::couponApplies($coupon)) $couponError = self::couponErrorKey((string)($coupon['error'] ?? ''));
        }
        $combined = Pricing::combineDiscounts($couponDiscount, $couponStacking, $promotionDiscount);
        if ($couponDiscount > 0 && $combined['coupon'] === 0) $couponError = 'coupon_not_combinable';
        $couponDiscount = $combined['coupon'];
        $promotionDiscount = $combined['promotion'];
        $freeShipping = $couponFreeShipping || Pricing::freeShippingEarned($subtotal - min($subtotal, $couponDiscount + $promotionDiscount), $items, $customerId, $currency);
        $couponApplied = $couponCode !== '' && $couponError === null;
        return ['coupon_discount' => $couponDiscount, 'coupon_error' => $couponError, 'coupon_applied' => $couponApplied, 'promotion_discount' => $promotionDiscount, 'free_shipping' => $freeShipping];
    }
}

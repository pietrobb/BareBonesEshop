<?php
declare(strict_types=1);
/**
 * R10 UX7: orders the admin enters (phone, e-mail, counter sale) and edits of a pending order's lines. Lines are
 * priced exactly like the storefront cart (Cart::enriched with the buyer's price list, VAT scenario, automatic
 * promotions, shipping rate, payment method and fee, financial snapshot) and reserved by Orders::create /
 * Orders::replaceItems. Coupons are not applied here; an online payment is collected with the "send payment link" e-mail.
 */
final class ManualOrder {
    /** Most lines one manual order takes. */
    public const MAX_LINES = 50;

    /**
     * "SKU quantity" per line (quantity defaults to 1; "SKU x 2", "SKU;2" and "SKU 2" all work).
     * @return array{lines: list<array{product_id:int, variant_id:?int, qty:int, sku:string}>, errors: list<string>}
     */
    public static function parseLines(string $text): array {
        $lines = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) ?: [] as $raw) {
            $raw = trim($raw);
            if ($raw === '') continue;
            if (!preg_match('/^(\S+?)(?:\s*[x×;,]\s*|\s+)?(\d{1,3})?$/u', $raw, $m)) {
                $errors[] = mb_substr($raw, 0, 60);
                continue;
            }
            $sku = $m[1];
            $qty = isset($m[2]) ? (int)$m[2] : 1; // an unmatched trailing group is absent from $m
            $resolved = self::resolveSku($sku);
            if ($resolved === null || $qty < 1 || $qty > Cart::MAX_QTY) {
                $errors[] = $sku;
                continue;
            }
            $lines[] = $resolved + ['qty' => $qty, 'sku' => $sku];
        }
        if (count($lines) > self::MAX_LINES) $errors[] = '…';
        return ['lines' => array_slice($lines, 0, self::MAX_LINES), 'errors' => $errors];
    }

    /** The current lines of an order in the parseLines() format, for the edit form. */
    public static function linesText(array $orderItems): string {
        return implode("\n", array_map(static fn(array $item): string => $item['sku'] . ' ' . (int)$item['quantity'], $orderItems));
    }

    /** @return array{shipping: list<array{code:string, label:string}>, payment: list<array{code:string, label:string}>} */
    public static function formOptions(string $country): array {
        $shipping = [];
        foreach (ShippingService::calculateRates($country, 0, 0, false, 0, 0, StoreContext::current()->currency()) as $rate) {
            $code = (string)($rate['method_code'] ?? $rate['key'] ?? '');
            if ($code !== '') $shipping[$code] = ['code' => $code, 'label' => (string)($rate['label'] ?? $rate['name'] ?? $code)];
        }
        $payment = [];
        $stmt = Db::get()->prepare("SELECT code, name FROM payment_methods WHERE store_id = :store AND active = 1 ORDER BY sort_order, name");
        $stmt->execute([':store' => StoreContext::current()->providerId()]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $payment[] = ['code' => (string)$row['code'], 'label' => (string)$row['name']];
        return ['shipping' => array_values($shipping), 'payment' => $payment];
    }

    /**
     * Create the order. $buyer: name, email, phone, country, street, city, zip, company, ico, dic, vat_id, pickup_point,
     * shipping_method, payment_method, notes, locale. With $notify the customer gets the confirmation (offline payment)
     * or the payment link (online payment).
     * @return array{ok: bool, error: ?string, order_id?: int, detail?: string}
     */
    public static function create(array $lines, array $buyer, bool $notify): array {
        foreach (['name', 'phone', 'street', 'city', 'zip', 'company', 'notes'] as $field) {
            if (isset($buyer[$field]) && !is_string($buyer[$field])) return self::refusal('admin.order.manual.invalid');
        }
        // R58 (review round 23, low N2): name, address and company trimmed of invisible characters (Security::typedText()),
        // so one of them alone (U+200B, U+3164, a combining mark) is missing; a Slovak or Czech postcode is five digits.
        foreach (['name', 'street', 'city', 'zip', 'company'] as $field) {
            if (isset($buyer[$field])) $buyer[$field] = Security::typedText((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $buyer[$field]));
        }
        if (trim((string)($buyer['zip'] ?? '')) !== '') {
            $zip = OrderAddress::postcode((string)$buyer['zip'], strtoupper(trim(Security::str($buyer['country'] ?? ''))));
            if ($zip === null) return self::refusal('checkout.error.zip_invalid');
            $buyer['zip'] = $zip;
        }
        $name = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', Security::str($buyer['name'] ?? ''))), 0, 255);
        $email = Security::email($buyer['email'] ?? '');
        if ($name === '' || !$email) return self::refusal('admin.order.manual.name_email');
        if ($lines === []) return self::refusal('admin.order.manual.no_lines');
        $customerId = self::customerIdFor($email);
        $locale = self::locale((string)($buyer['locale'] ?? ''));
        unset($buyer['placed_ip_country']); // an edit's evidence of the order placed (editItems()), never posted
        unset($buyer['residence_decided']); // R41: likewise
        unset($buyer['stored_pickup_point'], $buyer['order_edit']); // R68: likewise
        // R31: billed to another address than delivered to (billing_different + billing_*); the company goes with it.
        foreach (OrderAddress::BILLING_FIELDS as $field => $max) {
            if (isset($buyer[$field]) && (!is_string($buyer[$field]) || mb_strlen(trim($buyer[$field])) > $max)) return self::refusal('admin.order.manual.invalid');
        }
        if (trim((string)($buyer['billing_country'] ?? '')) === '') $buyer['billing_country'] = (string)($buyer['country'] ?? '');
        $billing = OrderAddress::billingFromInput($buyer);
        if ($billing['error_code'] !== null) return self::refusal((string)$billing['error_code']);
        $priced = self::priced($lines, $buyer, $customerId, null, $locale);
        if (isset($priced['error'])) return self::refusal($priced['error'], (string)($priced['detail'] ?? ''));
        // As checkout: the address of an order of downloads only is the one it is invoiced to.
        if ($priced['shipping_method'] === 'digital') $billing['address'] ??= OrderAddress::billingOfDownloads($buyer, $name, (string)$priced['address']['country']);
        if ($billing['address'] !== null) {
            $billing['address'] += array_intersect_key($priced['address'], array_flip(OrderAddress::COMPANY_KEYS));
            $priced['address'] = array_diff_key($priced['address'], array_flip(OrderAddress::COMPANY_KEYS));
        }

        $customer = [
            'customer_id' => $customerId,
            'name' => $name,
            'email' => $email,
            'phone' => mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', Security::str($buyer['phone'] ?? ''))), 0, 64),
            'address' => $priced['address'],
            'billing_address' => $billing['address'],
            'currency' => $priced['currency'],
            'locale' => $locale,
            'shipping_cost' => $priced['shipping_cost'],
            'payment_fee' => $priced['payment_fee'],
            'payment_method_snapshot' => $priced['payment_method_snapshot'],
            'shipping_method' => $priced['shipping_method'],
            'shipping_zone' => $priced['shipping_zone'],
            'shipping_weight_g' => $priced['shipping_weight_g'],
            'shipping_rate_snapshot' => $priced['shipping_rate_snapshot'],
            'tax_amount' => $priced['financial_snapshot']['totals']['vat'],
            'coupon_discount' => $priced['discount'],
            'financial_snapshot' => $priced['financial_snapshot'],
            'vat_scenario' => $priced['vat_scenario'],
            'notes' => is_string($buyer['notes'] ?? null) ? mb_substr(trim((string)preg_replace('/[^\P{C}\n\t]/u', '', $buyer['notes'])), 0, 2000) : '',
        ];
        try {
            $orderId = Orders::create($priced['items'], $customer, $priced['payment_code']);
        } catch (CreditLimitExceededException $e) {
            return self::refusal('checkout.error.credit_limit');
        } catch (OrderRejectedException $e) {
            return self::refusal('admin.order.edit.out_of_stock');
        } catch (VatChangedException $e) {
            return self::refusal('checkout.error.vat_changed');
        } catch (OssThresholdUnavailableException $e) {
            return self::refusal('checkout.error.vat_unavailable');
        }
        AuditLog::log('order', $orderId, null, ['source' => 'admin', 'admin' => Security::adminUser()], 'Manual order entered in the admin');
        if ($priced['payment_code'] === 'free') {
            PaymentService::updatePaymentStatus($orderId, 'paid');
            OrderWorkflow::transition($orderId, 'paid', 'Manual order without charge');
        }
        if ($notify) self::notify($orderId);
        return ['ok' => true, 'error' => null, 'order_id' => $orderId];
    }

    /**
     * Replace the lines of a pending order; buyer, address, shipping and payment method stay those of the order.
     * @return array{ok: bool, error: ?string, detail?: string, notice?: string}
     */
    public static function editItems(int $orderId, array $lines): array {
        $order = Orders::byId($orderId);
        if ($order === null) return self::refusal('admin.order.edit.not_found');
        $refusal = Orders::editRefusal($order);
        if ($refusal !== null) return self::refusal($refusal);
        if ($lines === []) return self::refusal('admin.order.manual.no_lines');
        $address = json_decode((string)($order['shipping_addr'] ?? ''), true) ?: [];
        $rate = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true) ?: [];
        // R33: billed elsewhere, the company and its VAT ID live on the billing address and a download is supplied in
        // its country; re-pricing from the delivery address alone lost the VAT ID and refused a reverse-charge order.
        if (OrderAddress::billingDiffers($order)) {
            $billing = OrderAddress::billing($order);
            $address = array_diff_key($address, array_flip(OrderAddress::COMPANY_KEYS))
                + array_intersect_key($billing, array_flip(OrderAddress::COMPANY_KEYS))
                + ['billing_different' => true, 'billing_country' => (string)($billing['country'] ?? '')];
        }
        $stored = json_decode((string)($order['financial_snapshot'] ?? ''), true);
        $stored = is_array($stored) ? $stored : [];
        $buyer = $address + [
            'vat_id' => (string)($address['ic_dph'] ?? ''),
            'shipping_method' => (string)($order['shipping_method'] ?? ''),
            'payment_method' => (string)$order['payment_method'],
            'pickup_point' => (string)($rate['pickup_point']['id'] ?? ''),
            // R68 (review round 27, medium 5): the point as it was checked when the order was placed. The lines are priced
            // inside the stock transaction (Orders::replaceItems()), where the carrier must not be asked again.
            'stored_pickup_point' => is_array($rate['pickup_point'] ?? null) ? $rate['pickup_point'] : null,
            'order_edit' => true,
            // R39: the residence stated when the order was placed still decides where its downloads are supplied.
            'residence_country' => (string)($stored['digital_residence']['declared'] ?? ''),
            // R40 (low): so does the IP country it was placed with (the admin's request has none): an e-book-only order
            // taxed where its IP was could not be edited ("VAT changed").
            'placed_ip_country' => (string)($stored['digital_residence']['ip'] ?? ''),
            // R41 (low 7): and a declaration that decided it still does, two matching items aside (R40's rule came later).
            'residence_decided' => isset($stored['digital_residence']['declared']),
        ];
        $customerId = !empty($order['customer_id']) ? (int)$order['customer_id'] : null;
        // The VAT ID was checked when the order was placed. The edit keeps that verification instead of asking VIES again
        // inside the stock transaction. R34: a line reverse charged next to goods taxed at home (an e-book for a German
        // business) proves it valid too, and so does the check on record; the whole order's scenario alone did not.
        $storedScenario = (string)($order['vat_scenario'] ?? '');
        $placedStatus = self::placedVatIdStatus($order, $stored, (string)$buyer['vat_id']);
        $statuses = $buyer['vat_id'] === '' ? [$placedStatus] : array_values(array_unique([$placedStatus, 'valid', 'unverified']));
        $detail = '';
        $locale = self::locale((string)($order['locale'] ?? ''));
        $error = Orders::replaceItems($orderId, static function () use ($orderId, $lines, $buyer, $customerId, $order, $statuses, $stored, $storedScenario, $locale, &$detail): array {
            foreach ($statuses as $vatIdStatus) {
                // The order's old total is replaced, not added to: the credit check of the edit itself is in replaceItems().
                $priced = Customers::excludingOrder($orderId, static fn(): array => self::priced($lines, $buyer, $customerId, $vatIdStatus, $locale));
                if (isset($priced['error'])) {
                    // R39: a VAT ID status the order was not placed under that needs a residence cannot reproduce it.
                    if ($priced['error'] === 'checkout.error.residence_required' && $vatIdStatus !== $statuses[0]) continue;
                    $detail = (string)($priced['detail'] ?? '');
                    return $priced;
                }
                if (strtolower($priced['currency']) !== strtolower((string)$order['currency'])) return ['error' => 'admin.order.manual.currency'];
                // Never re-price an order under a VAT treatment it was not placed under (e.g. an OSS threshold crossed
                // since): neither the order's scenario nor, R34, the scheme and country of any of its lines.
                if (($storedScenario === '' || $priced['vat_scenario'] === $storedScenario) && self::keepsLineSupplies($stored, $priced)) return $priced;
            }
            return ['error' => 'admin.order.edit.vat_changed'];
        }, $lines);
        if ($error !== null) return self::refusal($error, $detail);
        self::resendTransferDetails($order);
        $limited = self::limitedDownloads($orderId, $lines);
        return ['ok' => true, 'error' => null] + ($limited === '' ? [] : ['notice' => $limited]);
    }

    /**
     * R50: an edit that changed the amount of an order awaiting a bank transfer sends the confirmation again with the
     * new amount and payment details (QR); the customer would transfer the old amount.
     */
    private static function resendTransferDetails(array $before): void {
        $after = Orders::byId((int)$before['id']);
        if ($after === null || (int)$after['total'] === (int)$before['total']) return;
        $snapshot = json_decode((string)($after['payment_method_snapshot'] ?? ''), true);
        if (!OfflinePaymentQueue::isOfflineTransfer($after, is_array($snapshot) ? $snapshot : [])) return;
        JobQueue::push('email_send', ['template' => 'order_confirmation', 'to' => (string)$after['customer_email'], 'order_id' => (int)$after['id']]);
        AuditLog::log('order', (int)$after['id'], null, ['total' => (int)$after['total']], 'New bank transfer details sent after the edit');
    }

    /** R34: the downloads asked for more than once and saved once (a download is sold one per order line), by SKU. */
    private static function limitedDownloads(int $orderId, array $lines): string {
        $stmt = Db::get()->prepare('SELECT sku, quantity FROM order_items WHERE order_id = :id AND digital = 1');
        $stmt->execute([':id' => $orderId]);
        $saved = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'quantity', 'sku');
        $limited = [];
        foreach ($lines as $line) {
            $sku = (string)($line['sku'] ?? '');
            if (isset($saved[$sku]) && (int)$line['qty'] > (int)$saved[$sku]) $limited[$sku] = $sku;
        }
        return implode(', ', $limited);
    }

    /**
     * R34: the VAT ID status an order was placed with: valid when a line of it was reverse charged, else the last VIES
     * answer on record from before the order (the check log, then the cache), else unverified.
     */
    private static function placedVatIdStatus(array $order, array $snapshot, string $vatId): string {
        if ($vatId === '') return 'unverified';
        if ((string)($order['vat_scenario'] ?? '') === VatService::SCENARIO_REVERSE_CHARGE) return 'valid';
        foreach ((array)($snapshot['components'] ?? []) as $component) {
            if (($component['supply'] ?? '') === VatService::SCENARIO_REVERSE_CHARGE) return 'valid';
        }
        $placedAt = (string)($order['created_at'] ?? '');
        $latest = ['', 'unverified'];
        foreach (['vat_id_checks', 'vat_id_cache'] as $table) {
            if ($placedAt === '' || !Db::tableExists($table)) continue;
            $check = Db::get()->prepare("SELECT checked_at, status FROM {$table} WHERE vat_id = :vat_id AND checked_at <= :placed ORDER BY checked_at DESC LIMIT 1");
            $check->execute([':vat_id' => $vatId, ':placed' => $placedAt]);
            $row = $check->fetch(PDO::FETCH_NUM);
            if ($row !== false && (string)$row[0] >= $latest[0]) $latest = [(string)$row[0], (string)$row[1]];
        }
        return $latest[1] === 'valid' ? 'valid' : 'unverified';
    }

    /**
     * R34: whether re-priced lines keep how the order's lines were supplied ("scheme country" of each product line):
     * every line already on the order its own, a download added to it the one of a download it holds. Without a
     * financial snapshot (older orders) only the order's scenario is compared.
     */
    private static function keepsLineSupplies(array $stored, array $priced): bool {
        $before = self::lineSupplies($stored);
        if ($before === []) return true;
        $digital = [];
        foreach ($priced['items'] as $item) $digital[(int)$item['product_id'] . ':' . (int)($item['variant_id'] ?? 0)] = VariantAvailability::isDigitalItem($item);
        $storedDownload = null;
        foreach ((array)($stored['components'] ?? []) as $component) {
            $key = (int)($component['product_id'] ?? 0) . ':' . (int)($component['variant_id'] ?? 0);
            if (($component['type'] ?? '') === 'product' && (isset($component['supply']) || !empty($digital[$key]))) {
                $storedDownload = $before[$key];
                break;
            }
        }
        foreach (self::lineSupplies((array)$priced['financial_snapshot']) as $key => $supply) {
            $expected = $before[$key] ?? (!empty($digital[$key]) ? $storedDownload : null);
            if ($expected !== null && $expected !== $supply) return false;
        }
        return true;
    }

    /** @return array<string, string> "product_id:variant_id" => "scheme COUNTRY" of each product line of a snapshot. */
    private static function lineSupplies(array $snapshot): array {
        $supplies = [];
        foreach ((array)($snapshot['components'] ?? []) as $component) {
            if (($component['type'] ?? '') !== 'product') continue;
            $supplies[(int)($component['product_id'] ?? 0) . ':' . (int)($component['variant_id'] ?? 0)] = (string)($component['supply'] ?? $snapshot['scenario'] ?? '')
                . ' ' . strtoupper((string)($component['rate_country'] ?? $snapshot['rate_country'] ?? ''));
        }
        return $supplies;
    }

    /** The customer hears about the order: confirmation now for offline payment, else the e-mail with the payment link. */
    private static function notify(int $orderId): void {
        $order = Orders::byId($orderId);
        if ($order === null) return;
        try {
            if (PaymentLink::payable($order)) {
                // R27: only written to the log for a misconfigured mail provider: sent again once it may be fixed. R74 (review
                // round 32, medium 7): refused by the mail server or rate-limited, it is queued as well (was: never sent).
                WorkerJobs::retryCustomerMail('payment_link_send', ['order_id' => $orderId], PaymentLink::send($order));
            } elseif (!OrderWorkflow::confirmedAtPayment($order)) {
                JobQueue::push('email_send', ['template' => 'order_confirmation', 'to' => (string)$order['customer_email'], 'order_id' => $orderId]);
            }
        } catch (Throwable $e) {
            IncidentMonitor::report('admin.manual_order.notification_failed', 'notification', 'error', ['order_id' => $orderId, 'exception' => $e]);
        }
    }

    /**
     * Price $lines for $buyer the way checkout does. Returns ['error' => key, 'detail' => ...] or the order inputs.
     * $vatIdStatus null checks the VAT ID in VIES; else it is the status the order was placed with. R18: priced in the
     * order's $locale, so the order lines (and their documents) carry the product names in the customer's language.
     * @return array<string, mixed>
     */
    private static function priced(array $lines, array $buyer, ?int $customerId, ?string $vatIdStatus, string $locale): array {
        $adminLocale = I18n::locale();
        I18n::setLocale($locale);
        try {
            return self::pricedInLocale($lines, $buyer, $customerId, $vatIdStatus);
        } finally {
            I18n::setLocale($adminLocale);
        }
    }

    /** @return array<string, mixed> */
    private static function pricedInLocale(array $lines, array $buyer, ?int $customerId, ?string $vatIdStatus): array {
        if (!function_exists('shippingCartMetrics')) require_once __DIR__ . '/Http/ApiHandlers.php';
        return self::withShopperSession($lines, $customerId, static function () use ($lines, $buyer, $customerId, $vatIdStatus): array {
            $country = strtoupper(trim(Security::str($buyer['country'] ?? '')));
            if (!preg_match('/^[A-Z]{2}$/', $country)) return ['error' => 'checkout.error.invalid_country'];
            $shippingMethod = Security::code($buyer['shipping_method'] ?? '');
            $paymentMethod = Security::str($buyer['payment_method'] ?? '');
            // R18: the admin picks both; the form preselects neither, an empty choice is never replaced by a default.
            if ($paymentMethod === '') return ['error' => 'admin.order.manual.choose_methods'];
            if (!preg_match('/^[a-z0-9_-]{2,40}$/', $paymentMethod)) return ['error' => 'checkout.error.invalid_payment_method'];
            $company = CheckoutService::buyerCompany($buyer);
            if ($company['error'] !== null) return ['error' => 'admin.order.manual.company', 'detail' => (string)$company['error']];
            $vatId = $company['vat_id'];
            // R33: a download is supplied in the billing country (billed elsewhere), goods where they are delivered.
            $billingCountry = OrderAddress::billingRequested($buyer) ? strtoupper(trim(Security::str($buyer['billing_country'] ?? ''))) : '';
            // R39 (low): when billing and delivery countries contradict on where the buyer of a download lives, the admin
            // states it (residence_country, CheckoutService::digitalResidence()); the billing country is no default.
            $declared = strtoupper(trim(Security::str($buyer['residence_country'] ?? '')));
            $placedIp = strtoupper(trim(Security::str($buyer['placed_ip_country'] ?? '')));
            $vat = CheckoutService::vatContext($country, $vatId, $shippingMethod, true, $vatIdStatus, $billingCountry, (string)($company['fields']['company'] ?? ''), $declared, $placedIp,
                ($buyer['residence_decided'] ?? false) === true);
            if ($vat['residence_required']) return ['error' => 'checkout.error.residence_required', 'detail' => implode(' / ', $vat['residence_choices'])];
            $company['fields'] = CheckoutService::withoutInvalidVatId($company['fields'], $vat['vat_id_status'], $vat['seller_country']);
            $cart = Cart::enriched($vat['context']);
            $requested = [];
            foreach ($lines as $line) {
                $key = $line['variant_id'] === null ? 'p_' . $line['product_id'] : 'v_' . $line['variant_id'];
                $requested[$key] = ($requested[$key] ?? 0) + (int)$line['qty'];
            }
            $items = [];
            foreach ($cart['items'] as $item) {
                $label = (string)$item['sku'];
                if (!($item['available'] ?? true)) return ['error' => 'admin.order.manual.unavailable', 'detail' => $label];
                // The shop never sells fewer units than were asked for without saying so.
                if (!VariantAvailability::isDigitalItem($item)
                    && (int)$item['qty'] < min(Cart::MAX_QTY, $requested[$item['key']] ?? 0)) {
                    return ['error' => 'admin.order.manual.not_enough_stock', 'detail' => $label];
                }
                $items[] = $item;
            }
            if ($items === []) return ['error' => 'admin.order.manual.no_lines'];
            if (count(array_unique(array_map(static fn(array $i): string => strtolower((string)$i['currency']), $items))) > 1) {
                return ['error' => 'checkout.error.mixed_currency'];
            }
            $currency = strtolower((string)$items[0]['currency']);
            $subtotal = array_sum(array_column($items, 'total'));
            $digitalOnly = CheckoutService::isDigitalOnly($items);
            if (!$digitalOnly) {
                if ($shippingMethod === '') return ['error' => 'admin.order.manual.choose_methods'];
                foreach (['street', 'city', 'zip'] as $field) {
                    if (trim(Security::str($buyer[$field] ?? '')) === '') return ['error' => 'checkout.error.address_required'];
                }
                if (!array_key_exists($country, ShippingService::destinationCountries())) return ['error' => 'checkout.error.shipping_unavailable'];
            }

            $autoRules = Pricing::autoCartRules($subtotal, $items, $customerId, $currency);
            $promotion = 0;
            foreach ($autoRules as $rule) $promotion += max(0, (int)($rule['discount'] ?? 0));
            $promotion = Pricing::combineDiscounts(0, 'stack', $promotion)['promotion'];
            $discount = min($subtotal, $promotion);
            $freeShipping = Pricing::freeShippingEarned($subtotal - $discount, $items, $customerId, $currency);

            $metrics = shippingCartMetrics($items);
            $weight = $digitalOnly ? 0 : (int)$metrics['weight_g'];
            $rate = $digitalOnly
                ? digitalDeliveryRate()
                : ShippingService::selectRate($shippingMethod, $country, $weight, $subtotal - $discount, PaymentService::isCashOnDelivery($paymentMethod),
                    (int)$metrics['volume_cm3'], ShippingService::physicalQuantity($items), $currency);
            if (!$rate) return ['error' => 'checkout.error.shipping_unavailable'];
            if (!$digitalOnly) {
                $pickup = ShippingService::choosePickupPoint($rate, $country, trim(Security::str($buyer['zip'] ?? '')), Security::str($buyer['pickup_point'] ?? ''),
                    ['weight_g' => $weight, 'stored_point' => is_array($buyer['stored_pickup_point'] ?? null) ? $buyer['stored_pickup_point'] : null]);
                if ($pickup['error'] !== null) return ['error' => (string)$pickup['error']];
                // R68 (review round 27, medium 4): cash on delivery to a Z-BOX (or a point of unknown kind) as checkout.
                $codError = ShippingService::pickupCodError($rate, $pickup['point'], PaymentService::isCashOnDelivery($paymentMethod));
                if ($codError !== null) return ['error' => $codError];
                if ($pickup['point'] !== null) $rate['pickup_point'] = $pickup['point'];
                // R68 (review round 27, medium 2): a new order's address within the carrier's limits, as checkout (an edit
                // keeps the order's address and phone).
                if (empty($buyer['order_edit'])) {
                    $carrierError = ShippingService::checkoutError($rate, $country, Security::str($buyer['phone'] ?? ''), ['street' => trim(Security::str($buyer['street'] ?? '')),
                        'city' => trim(Security::str($buyer['city'] ?? '')), 'name' => Security::str($buyer['name'] ?? ''), 'email' => Security::str($buyer['email'] ?? '')]);
                    if ($carrierError !== null) return ['error' => $carrierError];
                }
            }
            // As checkout: the carrier's COD surcharge is billed as part of the COD fee, not inside the shipping price.
            $codSurcharge = CheckoutService::rateCodSurcharge($rate, PaymentService::isCashOnDelivery($paymentMethod));
            $shippingCost = $freeShipping ? 0 : (int)$rate['price'] - $codSurcharge;
            $shippingCost = CheckoutService::chargedShipping($shippingCost, $vat, $currency);
            $codSurcharge = CheckoutService::chargedShipping($codSurcharge, $vat, $currency);
            if (!$digitalOnly) {
                // R69: as checkout, the cheapest standard delivery at this order's prices (Withdrawal::cheapestStandardDelivery()).
                $standard = ShippingService::cheapestStandardPrice(ShippingService::calculateRates($country, $weight, $subtotal - $discount, false,
                    (int)$metrics['volume_cm3'], ShippingService::physicalQuantity($items), $currency));
                if ($standard !== null) $rate['standard_delivery'] = CheckoutService::chargedShipping($standard, $vat, $currency);
            }
            $paymentBase = max(0, $subtotal - $discount) + $shippingCost + $codSurcharge;
            if ($digitalOnly && $paymentBase === 0) {
                $paymentMethod = 'free';
                $payment = freeDigitalPayment();
            } else {
                $payment = PaymentService::selectMethod($paymentMethod, $country, $currency, $paymentBase, (string)$rate['method_code'], $customerId);
            }
            if (!$payment || ($digitalOnly && ($payment['service_type'] ?? '') === 'cod')) return ['error' => 'checkout.error.payment_unavailable'];
            $paymentFee = (int)CheckoutService::chargedFees([$payment], $vat)[0]['fee'] + $codSurcharge;
            $payment = CheckoutService::withCodSurcharge($payment, $codSurcharge);
            $providers = [
                'tax' => $vat['tax_provider'],
                'payment' => (string)$payment['provider'],
                'shipping' => (string)($rate['provider'] ?? $rate['carrier'] ?? 'none'),
                'mail' => Adapters::defaultProviderCode('mail'),
            ];
            if (Adapters::integration() !== null) $providers['erp'] = Adapters::defaultProviderCode('erp');
            $amounts = [
                'discount' => $discount,
                'line_discounts' => $promotion > 0 && class_exists('Promotions') ? Promotions::lineDiscounts($autoRules, $items) : [],
                'shipping' => $shippingCost,
                'payment_fee' => $paymentFee,
                'currency' => $currency,
                'effective_date' => ShopTime::date('Y-m-d'),
                'providers' => $providers,
            ];
            // R36: the sale that passes the OSS threshold is decided on all it is invoiced at (as checkout).
            try {
                [$vat, $items] = CheckoutService::thresholdVat($vat, $items, $amounts);
            } catch (OssThresholdUnavailableException $e) {
                return ['error' => 'checkout.error.vat_unavailable']; // R38 (low): never the seller's VAT by default
            }
            $snapshot = Adapters::tax($vat['tax_provider'])::buildSnapshot($items, $vat['context'], $amounts);
            $text = static fn(string $field): string => $digitalOnly ? '' : mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', Security::str($buyer[$field] ?? ''))), 0, 255);
            return [
                'items' => $items,
                'currency' => $currency,
                'discount' => $discount,
                'address' => ['street' => $text('street'), 'city' => $text('city'), 'zip' => $text('zip'), 'country' => $country] + $company['fields'],
                'shipping_cost' => $shippingCost,
                'payment_fee' => $paymentFee,
                'payment_code' => $paymentMethod,
                'payment_method_snapshot' => json_encode($payment, JSON_UNESCAPED_UNICODE),
                'shipping_method' => (string)$rate['method_code'],
                'shipping_zone' => (string)($rate['zone_code'] ?? ''),
                'shipping_weight_g' => $weight,
                'shipping_rate_snapshot' => json_encode($rate, JSON_UNESCAPED_UNICODE),
                'financial_snapshot' => $snapshot,
                'vat_scenario' => $vat['scenario']['scenario'],
            ];
        });
    }

    /**
     * Run $fn with a session cart holding only $lines and the buyer as the signed-in customer (their price list and
     * promotions), then put the admin's own session back.
     */
    private static function withShopperSession(array $lines, ?int $customerId, callable $fn): array {
        $hadCart = isset($_SESSION) && array_key_exists('cart', $_SESSION);
        $hadCustomer = isset($_SESSION) && array_key_exists('customer_id', $_SESSION);
        $savedCart = $_SESSION['cart'] ?? null;
        $savedCustomer = $_SESSION['customer_id'] ?? null;
        $_SESSION['cart'] = [];
        if ($customerId !== null) $_SESSION['customer_id'] = $customerId;
        else unset($_SESSION['customer_id']);
        try {
            foreach ($lines as $line) {
                $added = Cart::addValidated((int)$line['product_id'], $line['variant_id'] === null ? null : (int)$line['variant_id'], (int)$line['qty']);
                if (!$added['ok']) return ['error' => 'admin.order.manual.unavailable', 'detail' => (string)($line['sku'] ?? '')];
            }
            return $fn();
        } finally {
            if ($hadCart) $_SESSION['cart'] = $savedCart;
            else unset($_SESSION['cart']);
            if ($hadCustomer) $_SESSION['customer_id'] = $savedCustomer;
            else unset($_SESSION['customer_id']);
        }
    }

    /** @return array{product_id:int, variant_id:?int}|null */
    private static function resolveSku(string $sku): ?array {
        $catalog = StoreContext::current()->catalogId();
        $stmt = Db::get()->prepare("SELECT v.id, v.product_id FROM variants v JOIN products p ON p.id = v.product_id
            WHERE v.sku = :sku AND p.store_id = :store LIMIT 1");
        $stmt->execute([':sku' => $sku, ':store' => $catalog]);
        $variant = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($variant) return ['product_id' => (int)$variant['product_id'], 'variant_id' => (int)$variant['id']];
        $product = Products::bySku($sku);
        return $product === null ? null : ['product_id' => (int)$product['id'], 'variant_id' => null];
    }

    /**
     * R15 high 2: only an account that proved this e-mail gets the order. Anyone can sign up with someone else's
     * address; the order (address, phone, invoice, downloads) then stays a guest order and joins the account through
     * Customers::attachGuestOrders() once the address is verified by the account holder.
     */
    private static function customerIdFor(string $email): ?int {
        $stmt = Db::get()->prepare("SELECT id FROM customers WHERE email = ? AND store_id = ? AND status = 'active' AND email_verified_at IS NOT NULL");
        $stmt->execute([Str::normalizeEmail($email), StoreContext::current()->id()]);
        $id = (int)$stmt->fetchColumn();
        return $id > 0 ? $id : null;
    }

    private static function locale(string $requested): string {
        // A shipped language (lang/<code>.php) the customer's e-mails are written in; else the store's default.
        if (preg_match('/^[a-z]{2}$/', $requested) && is_file(dirname(__DIR__) . '/lang/' . $requested . '.php')) return $requested;
        return StoreContext::current()->defaultLocale();
    }

    /** @return array{ok: false, error: string, detail: string} */
    private static function refusal(string $key, string $detail = ''): array {
        return ['ok' => false, 'error' => $key, 'detail' => $detail];
    }
}

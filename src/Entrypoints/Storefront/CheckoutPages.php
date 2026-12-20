<?php
/** Cart/checkout data presenters and checkout transport. Markup is theme-owned. */
require_once __DIR__ . '/GuestPages.php';

function renderCart(): string {
    global $t;
    $breadcrumbs = [
        ['url' => Template::storeUrl('/'), 'label' => $t('home'), 'current' => false],
        ['url' => '', 'label' => $t('cart'), 'current' => true],
    ];
    // Priced like checkout in the buyer's VAT scenario (default country and a signed-in company's VAT ID).
    $state = CheckoutService::formState([], false);
    ['vat' => $vat, 'cart' => $cartData, 'goods' => $goods] = CheckoutService::previewCart($state['country'], $state['values'], '', $state['billing_different'] ? $state['billing_country'] : ''); // goods: what checkout orders; unavailable lines stay listed
    // "Buy later" lines under the cart: priced the same way, never part of its totals.
    $saved = SavedForLater::view($vat['context'], Template::storeUrl('/?page=cart'), Security::csrfToken());
    if (!$cartData['items']) {
        return Template::render('storefront/cart-empty', [
            'breadcrumbs' => $breadcrumbs, 'title' => $t('cart_title'), 'message' => $t('cart_empty'),
            'home_url' => Template::storeUrl('/'), 'continue_label' => $t('continue_shopping'), 'saved' => $saved, 't' => I18n::all(),
        ]);
    }
    [$price, $cart] = [storefrontCartPrice($cartData), $cartData['items']];
    $subtotal = (int)$cartData['subtotal'];
    // Free shipping thresholds see the goods after automatic promotions, as checkout does (no coupon entered yet).
    $promotion = CheckoutService::discountPreview('', $subtotal, null, $goods, (int)($_SESSION['customer_id'] ?? 0) ?: null)['promotion_discount'];
    $quote = CheckoutService::chargedQuote(ShippingService::cartQuote($goods, $subtotal - min($subtotal, $promotion), $state['country']), $vat, (string)$cartData['currency']);
    [$shipping, $notSoldHere] = [$quote['delivery_price'], CheckoutService::notSoldHereMessage($cart)]; // R73 (review round 31, medium 8): no checkout the order step refuses
    // R72 (review round 31, medium 8): a line not sold here says why, not a price in another currency (20 € showed as "20 Kč").
    $items = array_map(static fn(array $item): array => [
        'id' => (int)$item['product_id'], 'cart_key' => (string)$item['key'],
        'url' => Template::storeUrl('/product/' . rawurlencode((string)$item['slug'])), // canonical product path
        'name' => (string)$item['name'], 'variant_name' => (string)($item['variant_name'] ?? ''), 'sku' => (string)$item['sku'], 'price' => $price((int)$item['price']),
        'quantity' => (int)$item['qty'], 'line_total' => $price((int)$item['total']), 'unavailable' => CheckoutService::unavailableLabel($item),
        'remove_label' => $t('remove'), 'save_label' => $t('save_for_later'),
    ], $cart);

    return Template::render('storefront/cart', [
        'breadcrumbs' => $breadcrumbs, 'title' => $t('cart_title'), 'items' => $items,
        'product_label' => $t('product'), 'price_label' => $t('price'), 'quantity_label' => $t('quantity'), 'total_label' => $t('total'),
        'summary_label' => $t('order_summary'), 'subtotal_label' => $t('subtotal'), 'subtotal' => $price($subtotal), 'shipping_label' => $t('shipping'),
        'shipping' => ['free' => $shipping === 0, 'free_label' => $t('free_shipping'), 'price' => $price($shipping), 'unavailable' => $goods === [] ? '—' : (($quote['deliverable'] ?? true) ? '' : $t('shipping_unavailable'))], // R73 (low 18): nothing to order is not "free shipping"
        'free_over_text' => $shipping > 0 && $quote['free_above'] ? $t('free_over') . ' ' . $price($quote['free_above']) : '',
        'free_shipping_hint' => $quote['hint'],
        'total_price_label' => $t('total_price'), 'total' => $price($subtotal + $shipping), 'checkout_url' => $goods && $notSoldHere === '' ? Template::storeUrl('/?page=checkout') : '', 'nothing_to_order' => $goods ? $notSoldHere : $t('cart.nothing_to_order'),
        'checkout_label' => $t('to_checkout'), 'csrf_token' => Security::csrfToken(), 'cart_url' => Template::storeUrl('/?page=cart'), 'clear_label' => $t('clear_cart'),
        'saved' => $saved, 't' => I18n::all(),
    ]);
}

function renderCheckout(): string {
    global $t;
    $breadcrumbs = [
        ['url' => Template::storeUrl('/'), 'label' => $t('home'), 'current' => false],
        ['url' => Template::storeUrl('/?page=cart'), 'label' => $t('cart'), 'current' => false],
        ['url' => '', 'label' => $t('checkout_title'), 'current' => true],
    ];
    $cartData = Cart::enriched();
    if (!$cartData['items']) {
        // The order was already created (cart cleared): a resubmit or a return from the
        // gateway continues that payment instead of reporting an empty cart.
        $pending = CheckoutSession::pendingPayment();
        if ($pending) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['checkout']) && Security::formActionAllows((string)$pending['url'])) {
                header('Location: ' . $pending['url']);
                exit;
            }
            return renderPendingPayment($pending, false);
        }
        return Template::render('storefront/checkout-empty', [
            'breadcrumbs' => $breadcrumbs, 'message' => $t('cart_empty'), 'home_url' => Template::storeUrl('/'), 'continue_label' => $t('continue_shopping'),
            't' => I18n::all(),
        ]);
    }
    if (CheckoutService::availableItems($cartData['items']) === [] || ($notSoldHere = CheckoutService::notSoldHereMessage($cartData['items'])) !== '') return Template::render('storefront/checkout-error', ['home_url' => Template::storeUrl('/?page=cart'), 'home_label' => $t('cart'), 'error_label' => $t('checkout_error_title'), 'message' => $notSoldHere ?? $t('checkout.error.no_available_items')]); // R72 (medium 8): nothing sold here (another currency only, sold out) — was a 500 from the VAT preview of no lines; R73 (medium 8): a line not sold here is named, as the order step refuses it
    // The coupon, saved-address and country buttons submit the whole checkout form (no JS needed) to re-price
    // or refill it, not to place the order. A refused order re-renders the form with every value kept.
    $posted = $_SERVER['REQUEST_METHOD'] === 'POST';
    $couponAction = $posted && is_string($_POST['coupon_action'] ?? null) ? $_POST['coupon_action'] : '';
    $formAction = $couponAction !== '' || ($posted && (isset($_POST['address_action']) || !empty($_POST['checkout_refresh'])));
    $csrfOk = $posted && Security::csrfValidate(); // also gates the checkout draft (formState)
    if ($formAction && !$csrfOk) return Template::render('storefront/checkout-error', ['home_url' => Template::storeUrl('/'), 'home_label' => $t('home'), 'error_label' => $t('checkout_error_title'), 'message' => $t('checkout_csrf_error')]);
    $placed = !$formAction && $posted && !empty($_POST['checkout']) ? processCheckout() : ['error' => ''];
    if (isset($placed['page'])) return $placed['page'];
    $checkoutError = $placed['error'];
    if ($checkoutError !== '') {
        // A refusal can drop sold-out lines from the cart: show what is left (re-read below), or only the reason.
        $cart = Cart::enriched()['items'];
        if (!$cart) return Template::render('storefront/checkout-error', ['home_url' => Template::storeUrl('/'), 'home_label' => $t('home'), 'error_label' => $t('checkout_error_title'), 'message' => $checkoutError]);
    }
    $state = CheckoutService::formState($_POST, $posted, $csrfOk);
    $form = static fn(string $key): string => $posted && is_string($_POST[$key] ?? null) ? mb_substr(trim($_POST[$key]), 0, 64) : '';
    $country = $state['country'];
    // Priced in the order's VAT scenario: reverse charge and export show (and reach thresholds with) the net amounts charged.
    ['vat' => $vat, 'cart' => $cartData, 'goods' => $goods] = CheckoutService::previewCart($country, $state['values'], Security::clean($form('shipping_method')), $state['billing_different'] ? $state['billing_country'] : '', $form('residence_country')); // goods: what execute() orders
    [$price, $cart] = [storefrontCartPrice($cartData), $cartData['items']];
    $subtotal = (int)$cartData['subtotal'];
    $customerId = (int)($_SESSION['customer_id'] ?? 0);

    // Same discount rules as CheckoutService::execute: coupon + automatic promotions, capped at the subtotal. A reload (GET) keeps the accepted coupon.
    $couponCode = $couponAction === 'remove' ? '' : ($posted ? $form('coupon_code') : CheckoutService::acceptedCoupon());
    $couponThrottled = !CheckoutService::formCouponAllowed($couponCode);
    $preview = CheckoutService::discountPreview($couponThrottled ? '' : $couponCode, $subtotal, Security::email($state['values']['email']) ?? null, $goods, $customerId ?: null);
    $couponDiscount = $preview['coupon_discount'];
    $couponError = $couponThrottled ? $t('coupon_too_many_attempts') : ($preview['coupon_error'] === null ? '' : sprintf($t($preview['coupon_error']), $couponCode));
    if ($couponError !== '') $couponCode = '';
    CheckoutService::rememberCoupon($preview['coupon_applied'] ? $couponCode : ''); // accepted: re-pricing it is free
    $discount = min($subtotal, $couponDiscount + $preview['promotion_discount']);

    // As at checkout: free shipping thresholds and payment fees see the goods after discounts.
    $quote = CheckoutService::chargedQuote(CheckoutService::waiveCarriage(CheckoutService::deliveryQuote($goods, $subtotal - $discount, $country, $_POST['shipping_method'] ?? ''), $preview['free_shipping']), $vat, (string)$cartData['currency']);
    [$shippingRates, $selectedRate] = [$quote['rates'], $quote['selected']];
    $selectedShipping = (string)($selectedRate['method_code'] ?? '');
    $payment = CheckoutService::paymentPreview($goods, $subtotal - $discount, $country, (string)$cartData['currency'], $selectedShipping, $preview['free_shipping'] ? 0 : $quote['price'], $preview['free_shipping'], $form('payment'), $customerId ?: null, $vat);
    [$paymentMethods, $selectedPayment, $shipping] = [$payment['methods'], $payment['selected'], $payment['shipping']];
    $invoiceOverLimit = CheckoutService::invoiceOverLimitNotice($paymentMethods, $customerId ?: null, $country, (string)$cartData['currency'], $selectedShipping, $subtotal - $discount + $shipping, $price);
    $paymentFee = $selectedPayment ? (int)$selectedPayment['fee'] : 0;
    $shownVat = CheckoutService::shownVat($vat, $goods, $subtotal, $preview, $shipping, $paymentFee, $customerId ?: null);
    // R37: lines that keep their net abroad (Cart::keepsNetAbroad()) change their gross when the sale that passes the OSS
    // threshold is decided on the totals: shown as execute() charges them (CheckoutService::thresholdVat()).
    if ((bool)$shownVat['context']['seller_oss_enabled'] !== (bool)$vat['context']['seller_oss_enabled'] && Cart::keepsNetAbroad()) {
        $cartData = Cart::enriched($shownVat['context']);
        [$cart, $subtotal] = [$cartData['items'], (int)$cartData['subtotal']];
        // R49 (low): a percentage discount follows the re-priced goods, as checkoutExecute() charges it.
        if ($discount > 0) {
            $repriced = CheckoutService::discountPreview($couponThrottled ? '' : $couponCode, $subtotal, Security::email($state['values']['email']) ?? null, CheckoutService::availableItems($cart), $customerId ?: null);
            $couponDiscount = $repriced['coupon_discount'];
            $discount = min($subtotal, $couponDiscount + $repriced['promotion_discount']);
        }
    }
    [$freeLabel, $freeFeeLabel] = [$t('free_shipping'), $t('free')]; // a free payment fee is not "free shipping"
    if (in_array($placed['error_code'] ?? '', ['checkout.error.total_changed', 'checkout.error.vat_changed', 'checkout.error.cod_unavailable'], true)) $checkoutError .= ' ' . $t('total_price') . ': ' . $price($subtotal - $discount + $shipping + $paymentFee); // R35: on a phone the new total is far below the message; R36: also after a refused cash on delivery (pickup)
    return Template::render('storefront/checkout', [
        'breadcrumbs' => $breadcrumbs, 'title' => $t('checkout_title'), 'csrf_token' => Security::csrfToken(), 'address_required' => !$quote['digital'], 'phone_required' => !$quote['digital'] && CheckoutService::phoneRequired(),
        'refresh_label' => $t('checkout.refresh'), 'recalculate_label' => $t('checkout.recalculate'), 'consents' => CheckoutService::consentsView($country, $cart, $posted ? ($_POST['consents'] ?? null) : null),
        'contact_label' => $t('contact'), 'name_label' => $t('name'), 'email_label' => $t('email'), 'phone_label' => $t('phone'),
        'address_label' => $t('address'), 'street_label' => $t('street'), 'city_label' => $t('city'), 'zip_label' => $t('zip'),
        'shipping_label' => $t('shipping'), 'shipping_options' => array_map(static fn(array $rate): array => [
            'code' => (string)$rate['method_code'], 'label' => (string)$rate['label'], 'delivery_days' => ShippingService::deliveryLabel($rate['delivery_days'] ?? ''),
            'price' => (int)$rate['price'] === 0 ? $freeLabel : $price((int)$rate['price']), 'price_cents' => (int)$rate['price'],
            'checked' => (string)$rate['method_code'] === $selectedShipping,
        ], $shippingRates),
        'shipping_unavailable' => $shippingRates ? '' : $t('shipping_unavailable'), 'free_shipping_hint' => $quote['hint'], 'payment_label' => $t('payment'),
        'payment_options' => array_map(static fn(array $method): array => [
            'code' => (string)$method['code'], 'label' => (string)$method['label'], 'description' => (string)($method['description'] ?? ''),
            'fee' => (int)$method['fee'] === 0 ? $freeFeeLabel : $price((int)$method['fee']), 'checked' => (string)$method['code'] === (string)($selectedPayment['code'] ?? ''),
            'online' => !empty($method['requires_online']),
        ], $paymentMethods, array_keys($paymentMethods)),
        'invoice_over_limit' => $invoiceOverLimit, 'submitting_label' => $t('checkout_submitting'), 'redirecting_label' => $t('checkout_redirecting'),
        'payment_unavailable' => $paymentMethods ? '' : CheckoutService::paymentUnavailableMessage($goods, $subtotal - $discount, $country, (string)$cartData['currency'], $selectedShipping, $customerId ?: null), 'notes_label' => $t('notes'), 'notes_placeholder' => $t('notes_placeholder'),
        'submit_label' => $t('submit_order'), 'your_order_label' => $t('your_order'),
        'items' => array_map(static fn(array $item): array => ['name' => (string)$item['name'] . (($item['variant_name'] ?? '') !== '' ? ' (' . $item['variant_name'] . ')' : ''), 'quantity' => (int)$item['qty'], 'total' => $price((int)$item['total'])], CheckoutService::availableItems($cart)), // R73 (medium 8): what is ordered (was: a sold-out line at 0 Kč)
        'subtotal_cents' => $subtotal, 'vat_scenario' => (string)$shownVat['scenario']['scenario'], 'billing_reprices' => CheckoutService::hasDownload($goods), 'subtotal_label' => $t('subtotal'), 'subtotal' => $price($subtotal),
        'shipping' => !$shippingRates && !$quote['digital'] ? '—' : ($shipping === 0 ? $freeLabel : $price($shipping)), 'payment_fee' => $paymentFee === 0 ? $freeFeeLabel : $price($paymentFee),
        'discount_cents' => $discount, 'discount_label' => $t('discount'), 'discount' => $discount > 0 ? $price(-$discount) : '',
        'total_price_label' => $t('total_price'), 'total' => $price($subtotal - $discount + $shipping + $paymentFee), 'total_cents' => $subtotal - $discount + $shipping + $paymentFee,
        'values' => $state['values'], 'checkout_error' => $checkoutError, 'saved_addresses' => $state['addresses'],
        // R72 (review round 31, low 16): the refused contact or address field is marked invalid and gets the focus.
        'invalid' => CheckoutService::invalidFields($placed),
        'saved_address_label' => $t('checkout_saved_address'), 'saved_address_use_label' => $t('checkout_saved_address_use'),
        'country_label' => $t('country'), 'country_options' => array_map(static fn(string $code, string $name): array => ['code' => $code, 'name' => $name, 'selected' => $code === $country],
            array_keys($state['countries']), $state['countries']),
        'coupon_label' => $t('coupon_code'), 'coupon_apply_label' => $t('coupon_apply'), 'coupon_remove_label' => $t('coupon_remove'),
        'coupon_code' => $couponCode, 'coupon_error' => $couponError,
        'coupon_applied' => $couponDiscount > 0 ? sprintf($t('coupon_applied'), $couponCode, $price($couponDiscount)) : ($preview['coupon_applied'] ? sprintf($t('coupon_applied_free_shipping'), $couponCode) : ''),
        't' => I18n::all(),
    ] + CheckoutService::legalView() + CheckoutService::pickupView($shippingRates, $selectedRate, $country, $state['values']['zip'], $form('pickup_point'), $form('pickup_search'), (int)($quote['weight_g'] ?? 0), $form('pickup_point_label')) + CheckoutService::companyLabels()
        + CheckoutService::billingView($state, $placed) + CheckoutService::residenceView($shownVat, $vat, $state['countries'], $form('residence_country'), $placed) + checkoutAccountView($customerId, (bool)$quote['digital'], $state['addresses'] === [], $posted));
}

/**
 * Formatter for cart amounts: they are in the cart's (product) currency, which in a store sharing another store's
 * catalog is not the store currency. Also hands that currency to the storefront runtime config (Layout.php).
 */
function storefrontCartPrice(array $cartData): Closure {
    $currency = isset($cartData['currency']) ? (string)$cartData['currency'] : null; // absent for an empty cart
    if ($currency !== null) $GLOBALS['storefront_currency'] = $currency;
    return static fn(int $cents): string => I18n::price($cents, $currency);
}

/**
 * Places the order and redirects. Returns ['page' => html] when the created order must be paid through a
 * link instead, or ['error' => reason] when no order was created.
 * @return array{page: string}|array{error: string, error_code?: string, field?: string}
 */
function processCheckout(): array {
    global $t;
    if (!Security::csrfValidate()) return ['error' => $t('checkout_csrf_error')];
    if (!Security::checkoutAllowed()) return ['error' => $t('checkout_too_many_attempts')];

    $input = $_POST;
    $input['consents'] = array_map(static fn($value): bool => $value === '1', is_array($input['consents'] ?? null) ? $input['consents'] : []);
    $paymentInput = $input['payment'] ?? 'cod';
    $input['payment_method'] = Security::clean(is_string($paymentInput) ? $paymentInput : 'cod');
    $result = CheckoutService::execute($input, require AppConfig::path(dirname(__DIR__, 3)));
    if (!empty($result['success'])) {
        CheckoutService::rememberCoupon(''); // used by this order; the next checkout starts without it
        $customerId = (int)($_SESSION['customer_id'] ?? 0);
        if ($customerId > 0 && ($input['save_address'] ?? '') === '1') GuestCheckoutAccount::rememberAddress($customerId, $input);
        // A redirect outside form-action is dropped silently by the browser; offer a link instead.
        $pending = !empty($result['payment_url']) && !Security::formActionAllows((string)$result['payment_url'])
            ? CheckoutSession::pendingPayment() : null;
        if ($pending) {
            Logger::phpLog('Checkout payment origin missing from CSP form-action: ' . (string)parse_url((string)$result['payment_url'], PHP_URL_HOST));
            return ['page' => renderPendingPayment($pending, false)];
        }
        $target = !empty($result['payment_url'])
            ? (string)$result['payment_url']
            : Template::withOrderLang(Template::storeUrl('/?page=order-done&order=' . rawurlencode((string)$result['order_number'])
                . '&confirmation_token=' . rawurlencode((string)$result['confirmation_token'])), Orders::byNumber((string)$result['order_number']) ?? []);
        header('Location: ' . $target);
        exit;
    }

    if (!empty($result['consent_errors'])) return ['error' => $t('checkout.consent_required')];
    $reference = (string)($result['correlation_id'] ?? '') !== '' ? ' ' . I18n::format('checkout.error_reference', ['id' => (string)$result['correlation_id']]) : ''; // R63 (low f, open in R71): the PHP log's reference (was: dropped)
    return ['error' => ((string)($result['error'] ?? '') ?: $t('checkout_failed')) . $reference, 'error_code' => (string)($result['error_code'] ?? ''), 'field' => (string)($result['field'] ?? '')]; // R33: code + field → aria-invalid
}

function renderOrderDone(string $orderNum): string {
    global $t;
    $order = $orderNum !== '' ? Orders::byNumber($orderNum) : null;
    $confirmationInput = $_GET['confirmation_token'] ?? '';
    $confirmationToken = Security::clean(is_string($confirmationInput) ? $confirmationInput : '');
    if ($order && !CheckoutSession::verifyConfirmation((int)$order['id'], $confirmationToken, CheckoutSession::browserSessionId())) $order = null;
    // Never echo an unverified ?order= value back: only a confirmed order shows its number.
    if (!$order) return Template::render('storefront/status-message', ['message' => $t('order_done_unverified')]);
    $accountOutcome = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_account' ? requestGuestAccount($order) : [];
    $payUrl = '';
    $snapshot = json_decode((string)($order['payment_method_snapshot'] ?? '{}'), true) ?: [];
    // A session opened after an earlier failure, paid but not yet confirmed, is pending, not failed.
    $status = PaymentLink::returnStatus($order);
    // Back from the gateway: a declined payment can be retried; otherwise the payment is
    // done or being confirmed by the webhook and must not be offered again.
    $pending = CheckoutSession::pendingPayment();
    if ($pending && (int)$pending['order_id'] === (int)$order['id'] && $status === 'failed') {
        $payUrl = (string)$pending['url'];
    } else {
        CheckoutSession::forgetPendingPayment((int)$order['id']);
    }
    $transactions = PaymentService::transactionsForOrder((int)$order['id']);
    $lastTransaction = $transactions ? end($transactions) : null;
    $payment = [
        'status_class' => preg_replace('/[^a-z0-9_-]/i', '', $status), 'status' => OrderStatusLabels::payment($status),
        'heading' => $t('payment'), 'status_label' => $t('order_payment.status'),
        'method_label' => $t('order_payment.method'), 'reference_label' => $t('order_payment.reference'),
        'label' => (string)($snapshot['label'] ?? $snapshot['name'] ?? $order['payment_method'] ?? ''),
        'reference' => $lastTransaction ? (string)($lastTransaction['provider_ref'] ?? '') : '',
    ];
    // An online payment that failed with no way to retry here (e.g. the gateway could not start it): say so, the
    // confirmation e-mail only follows a payment.
    $paymentFailed = $status === 'failed' && $payUrl === '' && OrderWorkflow::confirmedAtPayment($order);
    // R10 UX3: a payable order gets a fresh payment link (the shopper confirms on ?page=pay) instead of "write to us".
    $retry = $paymentFailed && PaymentLink::payable($order);
    if ($retry) $payUrl = PaymentLink::issue($order);
    return Template::render('storefront/order-done', [
        'title' => $t('order_sent'), 'order_number_label' => $t('order_num'), 'order_number' => (string)$order['order_number'],
        'payment' => $payment, 'pay_url' => $payUrl, 'pay_label' => $t('checkout_pay_now'),
        'payment_error' => $paymentFailed ? str_replace('{order}', (string)$order['order_number'], $t($retry ? 'order_done.payment_retry' : 'order_done.payment_failed')) : '',
        'bank_transfer_html' => BankTransferInstructions::html($order), 'summary' => AccountViewModel::orderDoneSummary($order, CheckoutSession::confirmsPlacedOrder((int)$order['id'], $confirmationToken, CheckoutSession::browserSessionId())),
        'email_message' => $paymentFailed ? '' : $t('order_email'), 'home_url' => Template::storeUrl('/'), 'continue_label' => $t('continue_shopping'),
        'account_offer' => guestAccountOfferView($order, $accountOutcome),
    ]);
}

/** Created but unpaid order of this browser, with a link back to its hosted payment page. */
function renderPendingPayment(array $pending, bool $cancelled): string {
    global $t;
    return Template::render('storefront/checkout-pending', [
        'breadcrumbs' => [
            ['url' => Template::storeUrl('/'), 'label' => $t('home'), 'current' => false],
            ['url' => '', 'label' => $t('checkout_title'), 'current' => true],
        ],
        'cancelled_message' => $cancelled ? $t('checkout_payment_cancelled') : '',
        'message' => str_replace('{order}', (string)$pending['order_number'], $t('checkout_pending_payment')),
        'order_number' => (string)$pending['order_number'], 'pay_url' => (string)$pending['url'], 'pay_label' => $t('checkout_pay_now'),
        'home_url' => Template::storeUrl('/'), 'continue_label' => $t('continue_shopping'), 't' => I18n::all(),
    ]);
}

/** Gateway cancel_url (also served at /checkout/cancel): the order stays and can still be paid. */
function renderCheckoutCancel(): string {
    global $t;
    $pending = CheckoutSession::pendingPayment();
    if ($pending) return renderPendingPayment($pending, true);
    return Template::render('storefront/status-message', ['message' => $t('checkout_payment_cancelled')]);
}

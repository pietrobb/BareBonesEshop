<?php
/**
 * Round 8: pre-contractual and confirmation information for consumers (Directive 2011/83/EU art. 6 and 8(7)):
 * the seller's identity, the withdrawal period and how to withdraw, the 24-month legal guarantee, the out-of-court
 * dispute body (ADR) and the terms on a durable medium. One source for the legal pages and the order confirmation.
 * The texts are a technical baseline for a lawyer to review; the ADR body defaults by the seller's country and
 * stores.json legal.adr_name / legal.adr_url override it.
 */
final class ConsumerNotice {
    public const WITHDRAWAL_DAYS = 14;
    public const LIABILITY_MONTHS = 24;
    public const LEGAL_PAGES = ['privacy', 'terms', 'cookies', 'accessibility', 'imprint'];

    /** Consumer ADR body per seller country (the EU ODR platform closed on 20 July 2025). */
    private const ADR = [
        'SK' => ['Slovenská obchodná inšpekcia', 'https://www.soi.sk'],
        'CZ' => ['Česká obchodní inspekce', 'https://adr.coi.cz'],
        'PL' => ['Inspekcja Handlowa', 'https://polubowne.uokik.gov.pl'],
        'HU' => ['Budapesti Békéltető Testület', 'https://bekeltet.bkik.hu'],
        'DE' => ['Universalschlichtungsstelle des Bundes', 'https://www.universalschlichtungsstelle.de'],
        'AT' => ['Schlichtung für Verbrauchergeschäfte', 'https://www.verbraucherschlichtung.at'],
    ];

    /** ['name' => ..., 'url' => ...] of the seller's ADR body ('' when none is known). */
    public static function adr(array $legal): array {
        $default = self::ADR[strtoupper(trim((string)($legal['country'] ?? '')))] ?? ['', ''];
        return [
            'name' => trim((string)($legal['adr_name'] ?? '')) ?: $default[0],
            'url' => trim((string)($legal['adr_url'] ?? '')) ?: $default[1],
        ];
    }

    /**
     * Placeholders of the legal templates: the legal block plus the ADR body. The accessibility statement names the
     * market surveillance authority only when the store sets legal.accessibility_authority (it differs per country).
     */
    public static function legalVars(array $legal): array {
        $adr = self::adr($legal);
        $phone = trim((string)($legal['phone'] ?? ''));
        $authority = trim((string)($legal['accessibility_authority'] ?? ''));
        return array_map('strval', array_filter($legal, 'is_scalar')) + [
            'adr_name' => $adr['name'], 'adr_url' => $adr['url'],
            'phone_sep' => $phone === '' ? '' : ', ' . $phone,
            'accessibility_authority_sep' => $authority === '' ? '' : ': ' . $authority,
        ];
    }

    private const UPDATED_MARKER = '/<!--\s*legal-updated:\s*(\d{4}-\d{2}-\d{2})\s*-->\n?/';

    /** The file of the text in effect: the store's own (saved in the admin), else the shipped one of $locale, else English. */
    public static function legalTemplatePath(string $page, string $locale, ?string $storeId = null): string {
        $dir = dirname(__DIR__) . '/templates/legal/';
        $tpl = $dir . $locale . '/' . $page . '.html';
        if (!preg_match('/^[a-z]{2}$/', $locale) || !is_file($tpl)) $tpl = $dir . 'en/' . $page . '.html';
        return DataOverrides::legalPath($page, $locale, $storeId) ?? $tpl;
    }

    /**
     * The merchant's text as saved: its <!-- legal-updated --> marker set to today when the wording differs from the
     * text in effect, else kept at that text's date (saving it unchanged is no change). The editor shows the shipped
     * text with the shipped date, so without this an edited text kept announcing the old date.
     */
    public static function stampLegalText(string $page, string $locale, string $html, ?string $storeId = null): string {
        // An empty text resets to the shipped one; an unknown page or language is refused by DataOverrides::saveLegal.
        if (trim($html) === '' || !DataOverrides::validLegal($page, $locale, $storeId ?? 'default')) return $html;
        $tpl = self::legalTemplatePath($page, $locale, $storeId);
        $current = (string)@file_get_contents($tpl);
        $wording = static fn(string $text): string => trim((string)preg_replace(self::UPDATED_MARKER, '', str_replace("\r\n", "\n", $text)));
        $date = $wording($current) === $wording($html) ? self::textDate($current, $tpl) : date('Y-m-d');
        return "<!-- legal-updated: {$date} -->\n" . ltrim((string)preg_replace(self::UPDATED_MARKER, '', str_replace("\r\n", "\n", $html)));
    }

    /** A legal page (privacy / terms / cookies) of $locale (else English) of a store (null = current) filled with the seller's data, as HTML. */
    public static function renderLegal(string $page, string $locale, array $legal, ?string $storeId = null): string {
        $tpl = self::legalTemplatePath($page, $locale, $storeId);
        $html = (string)file_get_contents($tpl);
        $vars = [];
        foreach (self::legalVars($legal) as $key => $value) $vars['{{' . $key . '}}'] = esc($value);
        // The date the page last changed — never "today": the later of the text's own date and the store's
        // legal.updated_at (set when the seller details the pages print are changed in the admin).
        $updated = self::textDate($html, $tpl);
        $storeDate = (string)($legal['updated_at'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $storeDate) && $storeDate > $updated) $updated = $storeDate;
        $vars['{{updated_at}}'] = esc(I18n::date($updated, $locale));
        // R61 (review round 26, low 13): a date format ending in a dot (hu "Y. m. d.") takes the sentence's full stop.
        // Was: "Utolsó frissítés: 2026. 11. 26.."
        if (str_ends_with($vars['{{updated_at}}'], '.')) $html = str_replace('{{updated_at}}.', '{{updated_at}}', $html);
        // <!-- if:key -->…<!-- /if --> keeps its text (a label with the value) only when the store sets that key.
        $html = (string)preg_replace_callback('/<!--\s*if:([a-z_]+)\s*-->(.*?)<!--\s*\/if\s*-->/s',
            static fn(array $m): string => ($vars['{{' . $m[1] . '}}'] ?? '') !== '' ? $m[2] : '', $html);
        // R50 (low): an empty field of a list ("…, IČ DPH: {{ic_dph}}." / "Kontakt: {{email}}, {{phone}}.") goes with its
        // label and comma, never "IČ DPH: ." or "Kontakt: info@…, ." (also in a text the merchant saved before).
        preg_match_all('/\{\{[a-z_]+\}\}/', $html, $placeholders);
        foreach (array_unique($placeholders[0]) as $tag) {
            if (($vars[$tag] ?? '') !== '') continue;
            $q = preg_quote($tag, '/');
            $html = (string)preg_replace(['/,[ \t]*[^,:;<>{}\n]{1,40}:[ \t]*' . $q . '/u', '/,[ \t]*' . $q . '/', '/' . $q . ',[ \t]*/'], '', $html);
        }
        // A key the store's legal block does not set is left out, never printed as a placeholder.
        return (string)preg_replace('/\{\{[a-z_]+\}\}/', '', strtr($html, $vars));
    }

    /** The text's <!-- legal-updated: YYYY-MM-DD --> marker, else its file's mtime. */
    private static function textDate(string $html, string $file): string {
        return preg_match(self::UPDATED_MARKER, $html, $m) ? $m[1] : date('Y-m-d', (int)@filemtime($file));
    }

    /** The seller of $order: its identity from the invoicing seller, ADR and other legal keys from the store. */
    public static function sellerLegal(array $order): array {
        return InvoiceService::sellerIdentity($order) + (StoreContext::hasCurrent() ? StoreContext::current()->sellerLegal() : []);
    }

    /** Variables of the order confirmation e-mail. */
    public static function mailVars(array $order): array {
        $legal = self::sellerLegal($order);
        $adr = self::adr($legal);
        [$ico, $icDph] = [trim((string)($legal['ico'] ?? '')), trim((string)($legal['ic_dph'] ?? ''))];
        $dic = SellerLegal::distinctTaxNumber(trim((string)($legal['dic'] ?? '')), $icDph);
        $address = trim(implode(', ', array_filter([
            (string)($legal['street'] ?? ''), trim(OrderAddress::displayPostcode((string)($legal['zip'] ?? ''), (string)($legal['country'] ?? '')) . ' ' . (string)($legal['city'] ?? '')), (string)($legal['country'] ?? ''),
        ])));
        return [
            'seller_name' => (string)($legal['name'] ?? ''), 'seller_address' => $address,
            'seller_ico' => $ico, 'seller_dic' => $dic, 'seller_ic_dph' => $icDph,
            // R29: a shop without some of the IDs printed "IČO: , DIČ:"; the templates show only the IDs it has, joined by these.
            'seller_ids' => $ico !== '' || $dic !== '' || $icDph !== '' ? '1' : '',
            'seller_dic_sep' => $ico !== '' && $dic !== '' ? ', ' : '',
            'seller_ic_dph_sep' => $icDph !== '' && ($ico !== '' || $dic !== '') ? ', ' : '',
            'seller_email' => (string)($legal['email'] ?? ''), 'seller_phone' => (string)($legal['phone'] ?? ''),
            'seller_register_note' => (string)($legal['register_note'] ?? ''),
            'adr_name' => $adr['name'], 'adr_url' => $adr['url'],
            'withdrawal_days' => (string)self::WITHDRAWAL_DAYS, 'liability_months' => (string)self::LIABILITY_MONTHS,
            // In the order's language: a Spanish order in an English store links to the Spanish pages.
            'withdrawal_url' => Template::withOrderLang(self::absoluteUrl('/?page=withdrawal&order=' . rawurlencode((string)($order['order_number'] ?? ''))), $order),
            'terms_url' => Template::withOrderLang(self::absoluteUrl('/?page=terms'), $order),
            'complaint_url' => Template::withOrderLang(self::absoluteUrl('/?page=complaint'), $order),
            // R50 (review round 20, medium): the confirmation names the chosen payment and delivery method and, for
            // digital content, repeats the consent to lose the right of withdrawal as given (art. 8(7)(b)).
            'payment_method' => PaymentService::orderLabel($order),
            // R69 (review round 28, low): a cash-on-delivery refund goes by bank transfer, not "by the same means".
            'cash_on_delivery' => OrderWorkflow::isCashOnDelivery($order) ? '1' : '',
            'shipping_method' => self::shippingMethod($order),
            'digital_consent' => self::digitalConsent((int)($order['id'] ?? 0)),
            // R70 (review round 29, medium 6): a business purchase gets no withdrawal function, model form or delivery refund.
            // Set only for it, so a rendering without these variables still shows the consumer information.
            'business_purchase' => Withdrawal::businessPurchase($order) ? '1' : '',
        ];
    }

    /** The delivery method as the customer chose it ('' for an order with nothing to deliver). */
    public static function shippingMethod(array $order): string {
        $code = (string)($order['shipping_method'] ?? '');
        if ($code === '') return '';
        $rate = json_decode((string)($order['shipping_rate_snapshot'] ?? ''), true);
        $rate = is_array($rate) ? $rate : [];
        // R58 (review round 23, low): a shipping.json method by its name in the reader's language (the admin's in the order
        // list and detail, `'locale' => ''`). Was: the label frozen in the customer's ("Standardversand" in a Slovak admin).
        if (($rate['provider'] ?? null) === 'legacy' && in_array($code, Shipping::CHECKOUT_METHODS, true)
            && ($name = Shipping::methodName($code, (string)($order['locale'] ?? '') ?: I18n::locale())) !== null) return $name;
        return MethodLabels::name('shipping', $code, (string)(($rate['label'] ?? '') ?: ($rate['name'] ?? '')) ?: ucfirst(str_replace('_', ' ', $code)),
            (string)($order['locale'] ?? '') ?: null);
    }

    /** The text of the digital-content consent recorded with the order ('' when none was given). */
    private static function digitalConsent(int $orderId): string {
        foreach (ConsentService::forOrder($orderId) as $row) {
            if ($row['consent_key'] === ConsentService::DIGITAL_KEY && (int)$row['accepted'] === 1) return (string)$row['consent_text'];
        }
        return '';
    }

    /** The terms valid when the order was confirmed, attached to the confirmation (durable medium). */
    public static function termsAttachment(array $order, string $locale): array {
        $html = '<!doctype html><html lang="' . esc($locale) . '"><head><meta charset="utf-8"></head><body>'
            . self::renderLegal('terms', $locale, self::sellerLegal($order)) . '</body></html>';
        return ['filename' => 'terms-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string)($order['order_number'] ?? '')) . '.html', 'content_type' => 'text/html; charset=utf-8', 'data' => $html];
    }

    /** $path of the active store as an absolute URL (the configured app_url, else the store-relative path). */
    private static function absoluteUrl(string $path): string {
        $link = Template::storeUrl($path);
        $appUrl = Security::configuredAppUrl();
        return $appUrl === null ? $link : Security::storeAppUrl($appUrl, StoreContext::current()->config()) . Template::seoPath($link);
    }
}

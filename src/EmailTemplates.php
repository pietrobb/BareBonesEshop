<?php
/**
 * A15.8: e-mail templates — the file defaults in templates/emails/<locale>/ plus per store + locale overrides
 * edited in the admin. An override may use only the variables the template's default files use, and its HTML
 * may not carry scripts, event handlers, javascript: links, forms or embedded frames.
 * Write methods return ['ok' => bool, 'id' => 0, 'message' => flash text] in the admin language.
 */
class EmailTemplates {
    public const FALLBACK_LOCALE = 'en';
    public const MAX_SUBJECT = 500;
    public const MAX_BODY = 100000;

    /** Sample order data for the admin preview: every variable any default template uses. */
    public const SAMPLE = [
        'customer_name' => 'Jana Nováková', 'customer_email' => 'jana.novakova@example.com', 'shop_name' => 'BareBones Shop',
        'order_number' => 'SK-2026-000123', 'order_status' => 'pending', 'order_total' => '59,90 €',
        'items' => [
            ['name' => 'Tričko Basic', 'sku' => 'TS-001', 'quantity' => 2, 'unit_price' => '19,90 €', 'total' => '39,80 €'],
            ['name' => 'Šiltovka Classic', 'sku' => 'CAP-002', 'quantity' => 1, 'unit_price' => '20,10 €', 'total' => '20,10 €'],
        ],
        'bank_transfer' => true, 'bank_beneficiary' => 'BareBones s.r.o.', 'bank_iban' => 'SK31 1200 0000 1987 4263 7541',
        'bank_bic' => 'TATRSKBX', 'bank_amount' => '59,90 €', 'bank_vs' => '2026000123', 'bank_message' => 'SK-2026-000123', 'bank_due_date' => '2026-10-27',
        'carrier' => 'Packeta', 'without_carrier' => false, 'tracking_number' => 'Z 123 4567 890', 'tracking_url' => 'https://tracking.example.com/Z1234567890',
        'invoice_number' => '2026000045', 'issued_at' => '2026-10-13', 'due_date' => '2026-10-27', 'total_gross_formatted' => '59,90 €', 'invoice_due' => true, 'invoice_paid' => false,
        'invoice_download_url' => 'https://shop.example.com/account.php?p=invoice&id=45', 'seller_name' => 'BareBones s.r.o.',
        'verify_url' => 'https://shop.example.com/account.php?p=verify&token=sample', 'reset_url' => 'https://shop.example.com/account.php?p=reset&token=sample',
        'expires_in' => '60', 'cart_total' => '59,90 €', 'cart_url' => 'https://shop.example.com/cart.php?restore=sample',
        'unsubscribe_url' => 'https://shop.example.com/account.php?p=unsubscribe&token=sample',
        'download_links' => [['url' => 'https://shop.example.com/download.php?token=sample', 'label' => 'E-kniha (PDF)', 'validity' => '2026-11-12']],
        'payment_method' => 'Bankový prevod', 'payment_status' => 'Čaká na platbu', 'payment_id' => 'pi_sample_123', 'awaiting_payment' => true,
        'admin_url' => 'https://shop.example.com/admin.php?p=order&id=123',
        'host' => 'shop.example.com', 'count' => 1, 'files' => [['kind' => 'modified', 'path' => 'src/Cart.php']], 'recorded_at' => '2026-10-13 08:00:00',
        'alert' => false, 'digest' => true,
        'out_items' => [['name' => 'Tričko Basic', 'sku' => 'TS-001', 'available' => 0, 'reserved' => 2, 'threshold' => 3, 'admin_url' => 'https://shop.example.com/admin.php?p=product&id=1']],
        'critical_items' => [['name' => 'Šiltovka Classic', 'sku' => 'CAP-002', 'available' => 1, 'reserved' => 0, 'threshold' => 2, 'admin_url' => 'https://shop.example.com/admin.php?p=product&id=2']],
        'low_items' => [], 'worst_out' => true, 'worst_critical' => false, 'worst_low' => false,
        'first_name' => 'Tričko Basic', 'first_available' => 0, 'more_count' => 1,
        'received_at' => '14. 10. 2026 10:30 CEST', 'reason' => 'Nesedí veľkosť', 'withdrawal_total' => '20,10 €', 'seller_email' => 'info@barebones.example',
        'complaint_number' => 'REK-45-A1B2C3', 'item_name' => 'Tričko Basic', 'defect' => 'Po prvom praní sa rozpáral šev.', 'remedy' => 'Výmena za nový tovar',
        'decide_by' => '2026-11-13', 'status' => 'Uznaná', 'decision_note' => 'Vadu uznávame, nový kus sme odoslali.',
        'pay_url' => 'https://shop.example.com/?page=pay&token=sample', 'valid_days' => '7',
        'claim_url' => 'https://shop.example.com/?page=account-claim&token=sample', 'valid_hours' => '24',
        'totals' => [['label' => 'Medzisúčet', 'amount' => '56,00 €'], ['label' => 'Doprava', 'amount' => '3,90 €']],
        'refund_amount' => '19,90 €',
        'delivery_address' => ['Jana Nováková', 'Hlavná 12', '811 01 Bratislava', 'Slovensko'],
        'billing_address' => ['BareBones Klient s.r.o.', 'IČO: 12345678', 'Obchodná 5', '811 06 Bratislava', 'Slovensko'],
        'product_name' => 'Tričko Basic', 'product_url' => 'https://shop.example.com/p/tricko-basic',
        'confirm_url' => 'https://shop.example.com/?page=stock-notify&confirm=sample',
        'rma_number' => 'RMA-123-A1B2C3', 'has_iban' => true, 'iban_masked' => 'SK31 **** 7541', 'goods_back' => false, // R68
        'iban_url' => 'https://shop.example.com/?page=refund-account&t=sample', 'cash_on_delivery' => false, // R69
        'business_purchase' => false, 'partial_withdrawal' => false, // R70
    ];

    /** Template names that have a default HTML file in any locale. */
    public static function templates(): array {
        $names = [];
        foreach (glob(PathPattern::quote(self::dir()) . '/*/*.html') ?: [] as $file) $names[basename($file, '.html')] = true;
        $names = array_keys($names);
        sort($names);
        return $names;
    }

    /** Locales an override can be written for: the active store's languages. */
    public static function locales(): array {
        $context = StoreContext::current();
        $languages = $context->config()['languages'] ?? [];
        $languages = is_array($languages) ? array_values(array_filter($languages, 'is_string')) : [];
        return $languages ?: [$context->defaultLocale()];
    }

    /** Variable names allowed in a template: every name its default files use, in any locale and part (incl. {{#each}} row fields). */
    public static function allowedVariables(string $template): array {
        $names = [];
        // R65 (review round 25, low): one pattern per part, not GLOB_BRACE, which on Windows expands braces in the quoted path.
        $files = [];
        foreach (['html', 'subject.txt', 'txt'] as $part) {
            foreach (glob(PathPattern::quote(self::dir()) . '/*/' . PathPattern::quote($template) . '.' . $part) ?: [] as $file) $files[] = $file;
        }
        foreach ($files as $file) {
            foreach (self::tokens((string)file_get_contents($file)) as $token) {
                if ($token !== 'else' && preg_match('~^(?:#(?:if|each) )?(\w+)$~', $token, $m)) $names[$m[1]] = true;
            }
        }
        $names = array_keys($names);
        sort($names);
        return $names;
    }

    /** The template parts from the files (locale, then the fallback locale, per part); null for a missing part. */
    public static function fileSource(string $template, string $locale): array {
        $parts = ['subject' => null, 'html' => null, 'text' => null];
        if (!self::validName($template)) return $parts;
        foreach (array_unique([$locale, self::FALLBACK_LOCALE]) as $loc) {
            if (!preg_match('/^[a-z]{2}(?:[_-][A-Za-z]{2})?$/', $loc)) continue;
            foreach (['subject' => '.subject.txt', 'html' => '.html', 'text' => '.txt'] as $part => $suffix) {
                $file = self::dir() . "/{$loc}/{$template}{$suffix}";
                if ($parts[$part] === null && is_file($file)) $parts[$part] = (string)file_get_contents($file);
            }
        }
        if ($parts['subject'] !== null) $parts['subject'] = trim($parts['subject']);
        return $parts;
    }

    /** The active store's override for exactly this template + locale, or null. */
    public static function override(string $template, string $locale): ?array {
        if (!StoreContext::hasCurrent()) return null;
        $stmt = Db::get()->prepare('SELECT subject, html, body_text, updated_by, updated_at FROM email_template_overrides
            WHERE store_id = :store AND template = :template AND locale = :locale');
        $stmt->execute([':store' => StoreContext::current()->id(), ':template' => $template, ':locale' => $locale]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? ['subject' => (string)$row['subject'], 'html' => (string)$row['html'], 'text' => (string)$row['body_text'],
            'updated_by' => (string)$row['updated_by'], 'updated_at' => (string)$row['updated_at']] : null;
    }

    /**
     * Security notices to the merchant (core file drift, operational incidents): only the file default is sent, so an
     * admin allowed to edit templates cannot rewrite an alert into an "all is fine" message.
     */
    public const LOCKED_TEMPLATES = ['core_drift_alert', 'merchant_incident'];

    /**
     * Variables an override's HTML must keep: the order confirmation carries the pre-contractual information on a
     * durable medium (seller, withdrawal function, terms) — a v2.0.0 customisation predates them.
     */
    public const REQUIRED_VARIABLES = ['order_confirmation' => ['seller_name', 'seller_address', 'withdrawal_url', 'terms_url']];

    /** What MailService renders: the store override (an empty text part is derived from its HTML), else the files. */
    public static function source(string $template, string $locale): array {
        $override = in_array($template, self::LOCKED_TEMPLATES, true) ? null : self::override($template, $locale);
        // R72 capability review: an override saved under an older, weaker guard is checked again before it is sent; one that
        // could carry a token elsewhere than a link is not sent (the file template is).
        if ($override !== null && self::secretLeaks((string)$override['subject'], (string)$override['html'], (string)$override['text']) !== []) {
            Logger::warning('mail.template_override_refused', ['template' => $template, 'locale' => $locale, 'reason' => 'secret_link']);
            $override = null;
        }
        if ($override !== null) return ['subject' => $override['subject'], 'html' => $override['html'], 'text' => $override['text'] === '' ? null : $override['text']];
        return self::fileSource($template, $locale);
    }

    /** Problems of a draft (empty = valid), in the admin language. */
    public static function validate(string $template, string $subject, string $html, string $text): array {
        $errors = [];
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT || preg_match('/[\x00-\x1F\x7F]/', $subject)) {
            $errors[] = I18n::format('admin.email.msg.subject', ['max' => self::MAX_SUBJECT]);
        }
        if (trim($html) === '' || strlen($html) > self::MAX_BODY || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $html)) {
            $errors[] = I18n::format('admin.email.msg.html', ['max' => self::MAX_BODY]);
        }
        if (strlen($text) > self::MAX_BODY || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
            $errors[] = I18n::format('admin.email.msg.text', ['max' => self::MAX_BODY]);
        }
        $allowed = array_flip(self::allowedVariables($template));
        $unknown = $malformed = [];
        foreach (['subject' => $subject, 'html' => $html, 'text' => $text] as $part) {
            $depth = ['if' => 0, 'each' => 0];
            foreach (self::tokens($part) as $token) {
                if (preg_match('~^/(if|each)$~', $token, $m)) {
                    if (--$depth[$m[1]] < 0) $malformed['{{' . $token . '}}'] = true;
                } elseif ($token === 'else') {
                    // R69: {{else}} belongs inside an {{#if}} block; outside one it would print nothing.
                    if ($depth['if'] <= 0) $malformed['{{else}}'] = true;
                } elseif (preg_match('~^(?:#(if|each) )?(\w+)$~', $token, $m)) {
                    if ($m[1] !== '') $depth[$m[1]]++;
                    if (!isset($allowed[$m[2]])) $unknown[$m[2]] = true;
                } else {
                    $malformed['{{' . $token . '}}'] = true;
                }
            }
            if ($depth['if'] > 0 || $depth['each'] > 0) $errors[] = I18n::t('admin.email.msg.unbalanced');
        }
        // Only where the customer sees them: printed (not merely tested by an {{#if}}), outside any {{#if}}/{{#each}}
        // block that may leave them out, not in a comment, a hidden element or a non-link attribute, and in a custom text part as well.
        $usedHtml = self::printedNames(self::visibleHtml($html));
        $usedText = trim($text) === '' ? null : self::printedNames($text);
        $missing = array_values(array_filter(self::REQUIRED_VARIABLES[$template] ?? [],
            static fn(string $name): bool => !isset($usedHtml[$name]) || ($usedText !== null && !isset($usedText[$name]))));
        if ($missing) $errors[] = I18n::format('admin.email.msg.required_vars', ['vars' => implode(', ', $missing)]);
        if ($unknown) $errors[] = I18n::format('admin.email.msg.unknown_vars', ['vars' => implode(', ', array_keys($unknown)), 'allowed' => implode(', ', array_keys($allowed))]);
        if ($malformed) $errors[] = I18n::format('admin.email.msg.malformed', ['tags' => implode(' ', array_keys($malformed))]);
        $unsafe = self::unsafeHtml($html);
        if ($unsafe) $errors[] = I18n::format('admin.email.msg.unsafe', ['what' => implode(', ', $unsafe)]);
        $leaks = self::secretLeaks($subject, $html, $text);
        if ($leaks) $errors[] = I18n::format('admin.email.msg.secret_link', ['vars' => implode(', ', $leaks)]);
        if (self::hasLiteralIban($html) || self::hasLiteralIban($text)) $errors[] = I18n::t('admin.email.msg.iban_literal');
        return array_values(array_unique($errors));
    }

    /**
     * Variables carrying a one-time token (password reset, e-mail verification, unsubscribe, cart restore,
     * download link, the invoice link with its token): they may only be a whole link (href="{{x}}") or stand alone
     * in the text, never part of another URL or attribute (an image or link that would send the token to a foreign server).
     */
    // R72 (review round 31, high 1): claim_url (guest account claim) and confirm_url (back-in-stock confirmation) carry tokens too.
    public const SECRET_VARIABLES = ['reset_url', 'verify_url', 'unsubscribe_url', 'cart_url', 'url', 'invoice_download_url', 'pay_url', 'iban_url', 'claim_url', 'confirm_url']; // R68: iban_url (refund_account)

    /** Secret variables used anywhere else than as a whole href or a stand-alone text value. */
    public static function secretLeaks(string $subject, string $html, string $text): array {
        $needles = [];
        foreach (self::SECRET_VARIABLES as $name) $needles[$name] = '{{' . $name . '}}';
        return self::leaks($subject, $html, $text, $needles, true);
    }

    /**
     * R72 capability review run 780: the secrets of a mail as it is sent (MailService::render: each secret value replaced by
     * its marker, everything else rendered with the real values), read tag by tag as the mail client reads it. Catches
     * what the source check cannot see: a variable that renders empty, an {{#if}} branch left out.
     * @param array{subject:string,html:string,text:string} $rendered @param array<string,string> $markers name => marker
     */
    public static function renderedLeaks(array $rendered, array $markers): array {
        return self::leaks($rendered['subject'], $rendered['html'], $rendered['text'], $markers, false);
    }

    /** @return array<string,string> a unique marker (letters and digits, unchanged by escaping) for each non-empty secret of $vars */
    public static function secretMarkers(array $vars): array {
        $markers = [];
        foreach (self::SECRET_VARIABLES as $name) {
            if (is_scalar($vars[$name] ?? null) && (string)$vars[$name] !== '') $markers[$name] = 'bbesecret' . bin2hex(random_bytes(12));
        }
        return $markers;
    }

    /** @param array<string,string> $needles secret name => what stands for its value in $html @param bool $source $html is a template */
    private static function leaks(string $subject, string $html, string $text, array $needles, bool $source): array {
        $leaks = [];
        $tagSpans = self::tagSpans($html);
        // A style sheet loads url(...) images: a token there reaches a foreign server like an <img src>.
        preg_match_all('~<style\b.*?(?:</style\s*>|$)~is', $html, $styleMatches, PREG_OFFSET_CAPTURE);
        $styleSpans = array_map(static fn(array $m): array => [$m[1], $m[1] + strlen($m[0])], $styleMatches[0]);
        $shiftsTags = $source && self::shiftsTags($html, $tagSpans);
        foreach ($needles as $name => $tag) {
            if (str_contains($subject, $tag)) $leaks[$name] = true;
            foreach (self::offsets($text, $tag) as $at) {
                if (!self::standsAlone($text, $at, strlen($tag))) $leaks[$name] = true;
            }
            foreach (self::offsets($html, $tag) as $at) {
                // R72 (review round 31, high 1): inside a style sheet always a leak (also in what looks like a tag there), inside a
                // tag only as the whole value of an <a>'s href, read attribute by attribute. Was: the text before it only had to end
                // in " href='", so <img src="https://x/?c= href='{{reset_url}}'"> sent the token to a foreign server.
                $span = self::spanAt($tagSpans, $at);
                $ok = !$shiftsTags && self::spanStart($styleSpans, $at) === null && ($span !== null
                    ? self::isLinkHref(substr($html, $span[0], $span[1] - $span[0]), $at - $span[0], strlen($tag))
                    : self::standsAlone($html, $at, strlen($tag)));
                if (!$ok) $leaks[$name] = true;
            }
        }
        return array_keys($leaks);
    }

    /**
     * R72 capability review: the check reads the source, the mail client the rendered HTML. A block tag inside any tag or right
     * after "<" can drop or add a quote, ">" or "<" when rendered (<img src='x{{#if reset_url}}{{else}}'{{/if}}> keeps the src
     * open over a following link). Run 780: so can a plain {{var}} that renders empty or as a tag name — right after "<" or
     * "</" (<{{iban_masked}}img src='…<a href="{{iban_url}}">…'>) or in a tag outside a quoted value (src={{rma_number}}'…).
     * With a secret in the HTML none may sit there (a secret's own placeholder is checked as itself).
     * @param list<array{0:int,1:int}> $tagSpans
     */
    private static function shiftsTags(string $html, array $tagSpans): bool {
        preg_match_all('~\{\{([^}]*)\}\}~', $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($matches as [[, $at], [$token]]) {
            $afterOpen = ($at > 0 && $html[$at - 1] === '<') || ($at > 1 && substr($html, $at - 2, 2) === '</');
            $span = self::spanAt($tagSpans, $at);
            if ($afterOpen) return true;
            if ($span === null) continue;
            if (preg_match('~^\s*(?:[#/]|else\b)~', $token) === 1) return true;
            if (!in_array(trim($token), self::SECRET_VARIABLES, true) && !self::inQuotedValue(substr($html, $span[0], $span[1] - $span[0]), $at - $span[0])) return true;
        }
        return false;
    }

    /** Whether offset $at of this tag lies inside a quoted attribute value (a quote opens one only right after "=", as in tagSpans()). */
    private static function inQuotedValue(string $tag, int $at): bool {
        $lastSignificant = '';
        for ($i = 1, $size = strlen($tag); $i < $size; $i++) {
            $char = $tag[$i];
            if (($char === '"' || $char === "'") && $lastSignificant === '=') {
                $close = strpos($tag, $char, $i + 1);
                $close = $close === false ? $size : $close;
                if ($at > $i && $at < $close) return true;
                [$i, $lastSignificant] = [$close, $char];
                continue;
            }
            if (!ctype_space($char)) $lastSignificant = $char;
        }
        return false;
    }

    /**
     * Whether the bytes at $at..$at+$length of this tag are the whole value of its first href and the tag is an <a> (a link
     * the customer clicks, nothing a mail client loads by itself). Attributes are read as a browser reads them; a block tag
     * ({{#if}}, {{else}}, {{/if}}, {{#each}}) inside the tag could move the value into another attribute when rendered, so none may be there.
     */
    private static function isLinkHref(string $tag, int $at, int $length): bool {
        if (preg_match('~^<a(?=[\s/>]|$)~i', $tag) !== 1 || preg_match('~\{\{\s*(?:[#/]|else\b)~', $tag) === 1) return false;
        $size = strlen($tag);
        $seen = [];
        $i = 2;
        while ($i < $size) {
            while ($i < $size && (ctype_space($tag[$i]) || $tag[$i] === '/')) $i++;
            if ($i >= $size || $tag[$i] === '>') return false;
            $nameStart = $i++;
            while ($i < $size && !ctype_space($tag[$i]) && !in_array($tag[$i], ['/', '>', '='], true)) $i++;
            $name = strtolower(substr($tag, $nameStart, $i - $nameStart));
            $valueStart = $valueEnd = -1;
            $j = $i;
            while ($j < $size && ctype_space($tag[$j])) $j++;
            if ($j < $size && $tag[$j] === '=') {
                for ($j++; $j < $size && ctype_space($tag[$j]); $j++);
                if ($j < $size && ($tag[$j] === '"' || $tag[$j] === "'")) {
                    $close = strpos($tag, $tag[$j], $j + 1);
                    [$valueStart, $valueEnd, $i] = [$j + 1, $close === false ? $size : $close, $close === false ? $size : $close + 1];
                } else {
                    for ($valueStart = $j; $j < $size && !ctype_space($tag[$j]) && $tag[$j] !== '>'; $j++);
                    [$valueEnd, $i] = [$j, $j];
                }
            }
            $first = !isset($seen[$name]);
            $seen[$name] = true;
            if ($at < $i) return $name === 'href' && $first && $valueStart === $at && $valueEnd === $at + $length;
        }
        return false;
    }

    /** @param list<array{0:int,1:int}> $spans @return array{0:int,1:int}|null the span containing $at */
    private static function spanAt(array $spans, int $at): ?array {
        foreach ($spans as $span) {
            if ($at > $span[0] && $at < $span[1]) return $span;
        }
        return null;
    }

    /**
     * A hard-coded bank account (bank details must come from {{bank_iban}}, the store's configured account): an IBAN
     * in any letter case and grouping (spaces, hyphens, dots, underscores, slashes), or a Czech/Slovak domestic number "prefix-number/bank".
     * Candidates must pass the IBAN (mod 97) or domestic (mod 11) check digits, so dates and order numbers do not count.
     */
    public static function hasLiteralIban(string $source): bool {
        $visible = preg_replace('~\{\{.*?\}\}~s', ' ', $source);
        $visible = html_entity_decode(strip_tags((string)$visible), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $visible = strtoupper((string)preg_replace('/\p{Cf}+/u', '', $visible));
        // Any grouping, also inside the country code and check digits ("S K 3 1", "SK31_1200/0000").
        $gap = '[\s\x{00A0}._\/\\\\|,:;\-]*';
        preg_match_all("/(?<![A-Z0-9])[A-Z]{$gap}[A-Z]{$gap}\\d{$gap}\\d(?:{$gap}[A-Z0-9]){11,64}/u", $visible, $ibans);
        foreach ($ibans[0] as $candidate) {
            $compact = (string)preg_replace('/[^A-Z0-9]/', '', $candidate);
            // Every start, so a decoy group in front ("XX00 SK31 …") does not hide the account behind it.
            for ($start = 0; $start + 15 <= strlen($compact); $start++) {
                if (!preg_match('/^[A-Z]{2}\d{2}/', substr($compact, $start, 4))) continue;
                $length = self::IBAN_LENGTHS[substr($compact, $start, 2)] ?? 0;
                if ($length > 0 && $start + $length <= strlen($compact) && self::ibanChecksumOk(substr($compact, $start, $length))) return true;
            }
        }
        preg_match_all('~(?<![\d/\-])(?:(\d{1,6})\s*-\s*)?(\d{2,10})\s*/\s*(\d{4})(?![\d/])~', $visible, $domestic, PREG_SET_ORDER);
        foreach ($domestic as $m) {
            if (self::domesticChecksumOk($m[1], $m[2]) && (int)ltrim($m[2], '0') > 0 && ($m[1] !== '' || strlen(ltrim($m[2], '0')) >= 6)) return true;
        }
        return false;
    }

    /** IBAN length per country (SWIFT IBAN registry). */
    private const IBAN_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20, 'BE' => 16, 'BG' => 22, 'BH' => 22, 'BR' => 29, 'BY' => 28,
        'CH' => 21, 'CR' => 22, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DK' => 18, 'DO' => 28, 'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18,
        'FO' => 18, 'FR' => 27, 'GB' => 22, 'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27, 'GT' => 28, 'HR' => 21, 'HU' => 28, 'IE' => 22,
        'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28, 'LC' => 32, 'LI' => 21, 'LT' => 20,
        'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NL' => 18, 'NO' => 15,
        'PK' => 24, 'PL' => 28, 'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'SA' => 24, 'SC' => 31, 'SE' => 24, 'SI' => 19,
        'SK' => 24, 'SM' => 27, 'ST' => 25, 'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26, 'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20,
    ];

    private static function ibanChecksumOk(string $iban): bool {
        $digits = '';
        foreach (str_split(substr($iban, 4) . substr($iban, 0, 4)) as $char) $digits .= ctype_digit($char) ? $char : (string)(ord($char) - 55);
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) $rest = (int)(($rest . $chunk)) % 97;
        return $rest === 1;
    }

    /** Czech/Slovak domestic account check digits: weighted digit sums of prefix and number divisible by 11. */
    private static function domesticChecksumOk(string $prefix, string $number): bool {
        $weights = [6, 3, 7, 9, 10, 5, 8, 4, 2, 1];
        foreach ([[str_pad($prefix, 10, '0', STR_PAD_LEFT), $weights], [str_pad($number, 10, '0', STR_PAD_LEFT), $weights]] as [$digits, $w]) {
            $sum = 0;
            foreach (str_split($digits) as $i => $digit) $sum += (int)$digit * $w[$i];
            if ($sum % 11 !== 0) return false;
        }
        return true;
    }

    /**
     * Byte spans of the HTML tags, read as a browser reads them: a quote opens an attribute value only right
     * after "=" (alt=a' is a plain apostrophe, so ">" inside alt=">" does not end the tag and a stray "'" does
     * not hide the rest of the tag). An unclosed tag or value runs to the end.
     * @return list<array{0:int,1:int}>
     */
    private static function tagSpans(string $html): array {
        $spans = [];
        $length = strlen($html);
        for ($at = 0; $at < $length; $at++) {
            if ($html[$at] !== '<' || $at + 1 >= $length || !preg_match('~[a-zA-Z/!?]~', $html[$at + 1])) continue;
            $start = $at;
            $lastSignificant = '';
            for ($at++; $at < $length && $html[$at] !== '>'; $at++) {
                $char = $html[$at];
                if (($char === '"' || $char === "'") && $lastSignificant === '=') {
                    $close = strpos($html, $char, $at + 1);
                    $at = $close === false ? $length - 1 : $close;
                    $lastSignificant = $char;
                    continue;
                }
                if (!ctype_space($char)) $lastSignificant = $char;
            }
            $spans[] = [$start, min($at + 1, $length)];
        }
        return $spans;
    }

    /** @param list<array{0:int,1:int}> $spans @return int|null start of the span containing $at */
    private static function spanStart(array $spans, int $at): ?int {
        foreach ($spans as [$start, $end]) {
            if ($at > $start && $at < $end) return $start;
        }
        return null;
    }

    /** @return list<int> byte offsets of every occurrence */
    private static function offsets(string $haystack, string $needle): array {
        $offsets = [];
        for ($at = strpos($haystack, $needle); $at !== false; $at = strpos($haystack, $needle, $at + 1)) $offsets[] = $at;
        return $offsets;
    }

    /** Not glued to URL characters on either side (a mail client would otherwise linkify a foreign URL with the token). */
    private static function standsAlone(string $source, int $at, int $length): bool {
        $before = $at > 0 ? $source[$at - 1] : ' ';
        return preg_match('~[\s>]~', $before) === 1
            && preg_match('~^[.,;!?)]?(?:\s|<|$)~', substr($source, $at + $length, 2)) === 1;
    }

    public static function save(string $template, string $locale, mixed $post): array {
        if (!self::editable($template, $locale)) return self::result(false, I18n::t('admin.email.msg.unknown'));
        $fields = self::scalars($post, ['subject', 'html', 'text']);
        if ($fields === null) return self::result(false, I18n::t('admin.msg.invalid_form'));
        $fields = array_map(static fn(string $v): string => str_replace("\r\n", "\n", $v), $fields);
        $errors = self::validate($template, $fields['subject'], $fields['html'], $fields['text']);
        if ($errors) return self::result(false, implode(' ', $errors));
        $old = self::override($template, $locale);
        $row = [':store' => StoreContext::current()->id(), ':template' => $template, ':locale' => $locale, ':subject' => trim($fields['subject']),
            ':html' => $fields['html'], ':text' => trim($fields['text']) === '' ? '' : $fields['text'],
            ':by' => mb_substr(Security::adminUser(), 0, 191), ':at' => gmdate('Y-m-d H:i:s')];
        $db = Db::get();
        $db->beginTransaction();
        try {
            $update = $db->prepare('UPDATE email_template_overrides SET subject = :subject, html = :html, body_text = :text, updated_by = :by, updated_at = :at
                WHERE store_id = :store AND template = :template AND locale = :locale');
            $update->execute($row);
            if ($update->rowCount() === 0 && $old === null) {
                $db->prepare('INSERT INTO email_template_overrides (store_id, template, locale, subject, html, body_text, updated_by, updated_at)
                    VALUES (:store, :template, :locale, :subject, :html, :text, :by, :at)')->execute($row);
            }
            $new = ['subject' => $row[':subject'], 'html' => $row[':html'], 'text' => $row[':text']];
            AuditLog::log('email_template', 0, $old === null ? null : self::auditRow($template, $locale, $old),
                self::auditRow($template, $locale, $new) + self::auditDiff($old ?? self::fileSource($template, $locale), $new), 'Admin e-mail template override');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::error('email template save failed', ['template' => $template, 'locale' => $locale, 'error' => $e->getMessage()]);
            return self::result(false, I18n::t('admin.email.msg.save_failed'));
        }
        return self::result(true, I18n::format('admin.email.msg.saved', ['template' => self::label($template), 'locale' => $locale]));
    }

    /** R19: the template in the admin's words ("order confirmation"), its code only when there is no text for it. */
    public static function label(string $template): string {
        $key = 'admin.email.tpl.' . $template;
        $text = I18n::t($key);
        return $text === $key || $text === '' ? $template : $text;
    }

    /**
     * Upgrade from v2.0.0, where a shop customised templates/emails/ files in place: every part in $customDir that
     * differs from the same file in $baseDir (the untouched release the shop ran) becomes the active store's override;
     * parts the shop did not change take the current default. Overrides pass validate() like an admin save, so a
     * customised order confirmation without the consumer information is refused until it is merged by hand.
     * Returns one row per changed template + locale: status imported | would_import | refused | skipped.
     */
    public static function importCustomised(string $customDir, string $baseDir, bool $dryRun): array {
        $suffixes = ['subject' => '.subject.txt', 'html' => '.html', 'text' => '.txt'];
        $read = static fn(string $file): ?string => is_file($file) ? str_replace("\r\n", "\n", (string)file_get_contents($file)) : null;
        // A wrong --base (the installed templates, another directory, another release) made every file look customised,
        // and importing them froze all templates: no later default (new consumer information, fixes) would ever be sent.
        if (realpath($baseDir) !== false && realpath($baseDir) === realpath(self::dir())) {
            throw new InvalidArgumentException('--base must be the untouched release the shop ran (e.g. git archive v2.0.0), not the installed templates/emails');
        }
        $changed = [];
        $compared = $same = 0;
        $missing = [];
        foreach (glob(PathPattern::quote(rtrim($customDir, '/\\')) . '/*/*') ?: [] as $file) {
            $locale = basename(dirname($file));
            foreach ($suffixes as $part => $suffix) {
                if (!str_ends_with(basename($file), $suffix)) continue;
                $template = substr(basename($file), 0, -strlen($suffix));
                $custom = $read($file);
                $base = $read(rtrim($baseDir, '/\\') . "/{$locale}/" . basename($file));
                if ($custom === null) break;
                if ($base === null) {
                    // Not in the release the shop ran: whether the shop changed it cannot be told, so it is not imported.
                    $missing[$template][$locale][] = $part;
                } elseif ($custom !== $base) {
                    $compared++;
                    $changed[$template][$locale][$part] = $custom;
                } else {
                    $compared++;
                    $same++;
                }
                break; // '.subject.txt' is tested before '.txt'
            }
        }
        if ($compared === 0 || $same === 0) {
            throw new InvalidArgumentException($compared === 0
                ? '--base has none of the template files of --custom: it is not a templates/emails directory of the release the shop ran'
                : 'no template in --custom equals its file in --base: --base is not the release the shop ran (every template would be frozen)');
        }
        ksort($changed);
        $rows = [];
        ksort($missing);
        foreach ($missing as $template => $locales) {
            foreach ($locales as $locale => $parts) {
                $rows[] = ['template' => (string)$template, 'locale' => (string)$locale, 'parts' => $parts, 'status' => 'skipped',
                    'message' => 'not in --base: cannot tell whether the shop changed it'];
            }
        }
        foreach ($changed as $template => $locales) {
            ksort($locales);
            foreach ($locales as $locale => $parts) {
                $row = ['template' => (string)$template, 'locale' => (string)$locale, 'parts' => array_keys($parts)];
                if (!self::editable((string)$template, (string)$locale)) {
                    $rows[] = $row + ['status' => 'skipped', 'message' => in_array($template, self::LOCKED_TEMPLATES, true)
                        ? 'locked template: only the file default is sent' : 'unknown template or a language the store does not use'];
                    continue;
                }
                if (self::override((string)$template, (string)$locale) !== null) {
                    $rows[] = $row + ['status' => 'skipped', 'message' => 'the store already has an override; merge by hand in the admin'];
                    continue;
                }
                $draft = array_map(static fn(?string $value): string => (string)$value, self::fileSource((string)$template, (string)$locale));
                $draft = array_replace($draft, $parts);
                $errors = self::validate((string)$template, $draft['subject'], $draft['html'], $draft['text']);
                if ($errors) {
                    $rows[] = $row + ['status' => 'refused', 'message' => implode(' ', $errors)];
                } elseif ($dryRun) {
                    $rows[] = $row + ['status' => 'would_import', 'message' => ''];
                } else {
                    $saved = self::save((string)$template, (string)$locale, $draft);
                    $rows[] = $row + ['status' => $saved['ok'] ? 'imported' : 'refused', 'message' => $saved['message']];
                }
            }
        }
        return $rows;
    }

    /** Drop the active store's override: the file default applies again. */
    public static function reset(string $template, string $locale): array {
        if (!self::editable($template, $locale)) return self::result(false, I18n::t('admin.email.msg.unknown'));
        $old = self::override($template, $locale);
        if ($old === null) return self::result(true, I18n::format('admin.email.msg.reset', ['template' => self::label($template), 'locale' => $locale]));
        $db = Db::get();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM email_template_overrides WHERE store_id = :store AND template = :template AND locale = :locale')
                ->execute([':store' => StoreContext::current()->id(), ':template' => $template, ':locale' => $locale]);
            // The diff (override → restored file default) rides on the old row: a delete has no new row.
            AuditLog::log('email_template', 0, self::auditRow($template, $locale, $old) + self::auditDiff($old, self::fileSource($template, $locale)),
                null, 'Admin e-mail template reset');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            Logger::error('email template reset failed', ['template' => $template, 'locale' => $locale, 'error' => $e->getMessage()]);
            return self::result(false, I18n::t('admin.email.msg.save_failed'));
        }
        return self::result(true, I18n::format('admin.email.msg.reset', ['template' => self::label($template), 'locale' => $locale]));
    }

    /** Rendered sample message for the preview; null parts take the stored template (override or file). */
    public static function preview(string $template, string $locale, ?array $draft = null): array {
        $source = $draft ?? self::source($template, $locale);
        $html = MailService::renderString((string)($source['html'] ?? "<p>{$template}</p>"), self::SAMPLE);
        $subject = trim(str_replace(["\r", "\n"], ' ', MailService::renderString((string)($source['subject'] ?? $template), self::SAMPLE, false)));
        $text = (string)($source['text'] ?? '') !== '' ? MailService::renderString((string)$source['text'], self::SAMPLE, false) : MailService::textFromHtml($html);
        return ['subject' => $subject, 'html' => $html, 'text' => $text];
    }

    public static function editable(string $template, string $locale): bool {
        return !in_array($template, self::LOCKED_TEMPLATES, true) && in_array($template, self::templates(), true) && in_array($locale, self::locales(), true);
    }

    /** Names of HTML constructs that may not appear in a template override (empty = safe). */
    public static function unsafeHtml(string $html): array {
        $found = [];
        if (preg_match_all('~<\s*/?\s*(script|iframe|frame|frameset|object|embed|applet|form|input|button|textarea|select|meta|link|base|svg|math|template|portal)\b~i', $html, $m)) {
            foreach ($m[1] as $tag) $found['<' . strtolower($tag) . '>'] = true;
        }
        if (preg_match('~<[^>]*?[\s/"\']on[a-z]+\s*=~i', $html)) $found['on*='] = true;
        if (preg_match('~<[^>]*?\ssrcdoc\s*=~i', $html)) $found['srcdoc'] = true;
        // Entity-encoded or whitespace-split schemes ("jav&#x61;script:", "java\tscript:") count as well.
        $decoded = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        foreach (['javascript:', 'vbscript:', 'data:text/html', 'expression(', '@import'] as $needle) {
            if (stripos((string)$decoded, $needle) !== false) $found[$needle] = true;
        }
        return array_keys($found);
    }

    /**
     * The HTML a reader sees: without comments, <head>/<title>/<style>, and elements hidden by the hidden attribute,
     * an inline style or a class/id a <style> rule hides (display:none, visibility:hidden, zero size or opacity…),
     * and text whose colour cannot be told from its background (EmailLegibility).
     * Visible tags are kept with their attributes, so a link's href="{{x}}" counts.
     */
    private static function visibleHtml(string $html): string {
        $html = (string)preg_replace('~<!--.*?(?:-->|$)~s', '', $html);
        $hiddenNames = [];
        if (preg_match_all('~<style\b[^>]*>(.*?)(?:</style\s*>|$)~is', $html, $styles)) {
            foreach ($styles[1] as $css) {
                preg_match_all('~([^{}]+)\{([^{}]*)\}~', self::normalizedCss($css), $rules, PREG_SET_ORDER);
                foreach ($rules as [, $selectors, $declarations]) {
                    if (!self::hidesContent($declarations)) continue;
                    foreach (explode(',', $selectors) as $selector) {
                        // A rule hiding by element, attribute or "*" can hide any part of the message: nothing counts as seen.
                        if (!preg_match_all('~[.#]([\w-]+)~', $selector, $m)) return '';
                        foreach ($m[1] as $name) $hiddenNames[strtolower($name)] = true;
                    }
                }
            }
        }
        $void = array_flip(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
        $neverShown = array_flip(['head', 'title', 'style', 'script', 'template']);
        preg_match_all('~<(/?)([a-zA-Z][\w-]*)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        // Text in a colour too close to its background (white on white, <font color>, …) is not seen either; a nested
        // element can make its own text readable again, so this applies to each run of text, not to the subtree.
        $legibility = new EmailLegibility($html);
        $root = $legibility->rootFrames();
        $rootFrames = array_column($root, 1);
        $rootUnreadable = $root[1][0];
        $visible = '';
        $stack = [];
        $hidden = 0;
        $pos = 0;
        foreach ($tags as $tag) {
            [$whole, $at] = $tag[0];
            $unreadable = $stack ? end($stack)[3] : $rootUnreadable;
            if ($hidden === 0 && !$unreadable) $visible .= substr($html, $pos, $at - $pos);
            $pos = $at + strlen($whole);
            $name = strtolower($tag[2][0]);
            $attrs = $tag[3][0];
            if ($tag[1][0] === '/') {
                $i = count($stack) - 1;
                while ($i >= 0 && $stack[$i][0] !== $name) $i--;
                if ($i < 0) continue;
                while (count($stack) > $i) $hidden -= array_pop($stack)[1] ? 1 : 0;
                if ($hidden === 0) $visible .= $whole;
                continue;
            }
            // A closed <details> shows only its <summary>.
            $hides = isset($neverShown[$name]) || preg_match('~(?:^|\s)hidden(?:\s|=|/|$)~i', $attrs)
                || ($name === 'details' && !preg_match('~(?:^|\s)open(?:\s|=|/|$)~i', $attrs))
                || (preg_match('~\sstyle\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attrs, $style) && self::hidesContent($style[1] . ($style[2] ?? '')));
            if (!$hides && $hiddenNames && preg_match_all('~\s(?:class|id)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attrs, $refs, PREG_SET_ORDER)) {
                foreach ($refs as $ref) {
                    foreach (preg_split('/\s+/', strtolower($ref[1] . ($ref[2] ?? ''))) ?: [] as $ref1) if (isset($hiddenNames[$ref1])) $hides = true;
                }
            }
            $frame = $stack ? end($stack)[2] : end($rootFrames);
            $unreadable = $stack ? end($stack)[3] : $rootUnreadable;
            if ($hidden === 0 && !$hides) {
                [$unreadable, $frame] = $legibility->frame($name, $attrs, [...$rootFrames, ...array_column($stack, 2)]);
            }
            // Of the attributes only a link target is seen (a title or alt text is not the information itself), and
            // only if the link text can be read.
            if ($hidden === 0 && !$hides && !$unreadable) {
                $visible .= '<' . $name . (preg_match('~\shref\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', $attrs, $href) ? $href[0] : '') . '>';
            }
            if (isset($void[$name]) || str_ends_with(rtrim($attrs), '/')) continue;
            $stack[] = [$name, (bool)$hides, $frame, $unreadable];
            if ($hides) $hidden++;
        }
        if ($hidden === 0 && !($stack ? end($stack)[3] : $rootUnreadable)) $visible .= substr($html, $pos);
        return $visible;
    }

    /**
     * Declarations that keep text from being read: not displayed, invisible, transparent, zero or tiny size, clipped,
     * scaled to nothing or moved off the screen. Read as the browser reads them (entities, CSS escapes, comments).
     */
    private static function hidesContent(string $css): bool {
        $css = self::normalizedCss($css);
        $zero = '-?(?:0+(?:\.0*)?|\.0+)(?:px|pt|em|rem|ex|ch|%|vh|vw|in|cm|mm|pc)?';
        return preg_match('~(?:^|[;{])(?:display:none|visibility:(?:hidden|collapse)|content-visibility:hidden|mso-hide:all|color:transparent'
            . '|(?:opacity|font-size|max-height|max-width|height|width|line-height):' . $zero . '(?:!important)?(?:;|$)'
            . '|font-size:(?:[0-5](?:\.\d+)?px|[0-3](?:\.\d+)?pt|0?\.[0-4]\d*(?:em|rem))(?:!important)?(?:;|$)'
            . '|opacity:0?\.0\d*|clip(?:-path)?:|transform:[^;]*scale[xy3d]*\(' . $zero . '[,)]'
            . '|text-indent:-|(?:left|top|right|bottom|margin-left|margin-top):-\d{3,})~i', $css) === 1;
    }

    /** CSS as the browser applies it: HTML entities and CSS escapes decoded, comments and whitespace removed, lower case. */
    private static function normalizedCss(string $css): string {
        $css = html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $css = (string)preg_replace('~/\*.*?(?:\*/|$)~s', '', $css);
        $css = (string)preg_replace_callback('~\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)~su',
            static fn(array $m): string => $m[1] !== '' ? mb_chr((int)hexdec($m[1]), 'UTF-8') : $m[2], $css);
        return strtolower((string)preg_replace('/\s+/', '', $css));
    }

    /**
     * Variables printed as {{name}} outside every {{#if}}/{{#each}} block (always rendered). @return array<string, true>
     * R70 (review round 29, medium 6): the {{else}} branch of {{#if business_purchase}} counts as always rendered — it is
     * left out only for a business purchase, which the consumer information does not concern. Its first branch does not.
     */
    private static function printedNames(string $source): array {
        $names = [];
        // One entry per open block: [is {{#if business_purchase}}, its current branch counts as rendered].
        $open = [];
        foreach (self::tokens($source) as $token) {
            $token = trim($token);
            if (preg_match('~^#(?:if|each) ~', $token)) $open[] = [$token === '#if business_purchase', false];
            elseif (preg_match('~^/(?:if|each)$~', $token)) array_pop($open);
            elseif ($token === 'else') { if ($open !== []) $open[count($open) - 1][1] = $open[count($open) - 1][0]; }
            elseif (!in_array(false, array_column($open, 1), true) && preg_match('~^\w+$~', $token)) $names[$token] = true;
        }
        return $names;
    }

    /** Contents of every {{…}} placeholder. */
    private static function tokens(string $source): array {
        preg_match_all('~\{\{(.*?)\}\}~s', $source, $m);
        return $m[1];
    }

    private static function auditRow(string $template, string $locale, array $parts): array {
        return ['template' => $template, 'locale' => $locale, 'subject' => $parts['subject'], 'html_sha256' => hash('sha256', $parts['html']),
            'text_sha256' => hash('sha256', (string)$parts['text'])];
    }

    /** What changed, readable in the audit log: subject before/after and a line diff of the HTML and text parts. */
    private static function auditDiff(array $before, array $after): array {
        return [
            'subject_before' => (string)($before['subject'] ?? ''),
            'html_diff' => self::lineDiff((string)($before['html'] ?? ''), (string)($after['html'] ?? '')),
            'text_diff' => self::lineDiff((string)($before['text'] ?? ''), (string)($after['text'] ?? '')),
        ];
    }

    /** Lines between the common head and tail: "-" removed, "+" added (not minimal, but exact and linear). */
    public static function lineDiff(string $before, string $after): string {
        $a = explode("\n", str_replace("\r\n", "\n", $before));
        $b = explode("\n", str_replace("\r\n", "\n", $after));
        if ($a === $b) return '';
        $head = 0;
        while ($head < count($a) && $head < count($b) && $a[$head] === $b[$head]) $head++;
        $tail = 0;
        while ($tail < count($a) - $head && $tail < count($b) - $head && $a[count($a) - 1 - $tail] === $b[count($b) - 1 - $tail]) $tail++;
        $lines = ['@@ line ' . ($head + 1)];
        foreach (array_slice($a, $head, count($a) - $head - $tail) as $line) $lines[] = '-' . $line;
        foreach (array_slice($b, $head, count($b) - $head - $tail) as $line) $lines[] = '+' . $line;
        return implode("\n", $lines);
    }

    private static function validName(string $template): bool {
        return preg_match('/^[a-z0-9_-]{1,80}$/i', $template) === 1;
    }

    private static function dir(): string {
        return dirname(__DIR__) . '/templates/emails';
    }

    private static function result(bool $ok, string $message): array {
        return ['ok' => $ok, 'id' => 0, 'message' => $message];
    }

    /** The posted fields as strings (missing = ''), or null when the post or a field is not scalar. */
    private static function scalars(mixed $post, array $names): ?array {
        if (!is_array($post)) return null;
        $fields = [];
        foreach ($names as $name) {
            $value = $post[$name] ?? '';
            if (!is_scalar($value)) return null;
            $fields[$name] = (string)$value;
        }
        return $fields;
    }
}

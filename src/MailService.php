<?php
/**
 * BareBones Shop — MailService (orchestration)
 *
 * Responsibilities:
 *   1. Pick the configured MailAdapter (LogMail / SmtpMail / SesMail).
 *   2. Load a template for the requested locale (with fallback order).
 *   3. Render placeholders: {{var}}, {{#if var}}...{{else}}...{{/if}} (nestable),
 *      {{#each items}}...{{/each}}.
 *   4. Build a final message (From, subject, html + text parts).
 *   5. Write an email_log row BEFORE sending, then update status.
 *   6. Return a structured result for worker / admin callers.
 *
 * Template layout on disk:
 *   templates/emails/{locale}/{template}.subject.txt  (one line)
 *   templates/emails/{locale}/{template}.html
 *   templates/emails/{locale}/{template}.txt          (optional; derived from HTML if missing)
 *
 * Fallback chain for missing template: {locale} -> en.
 */
class MailService {
    private static ?MailAdapter $adapterOverride = null;
    /**
     * Mail variables carrying a bearer link => the query parameter of its token ('' when it rides in the URL fragment).
     * R73 (review round 31, low 11): Security::bearerQueryKeys() is derived from this, so a new secret link is kept out of
     * Referer headers too (was: a list of its own, without `confirm`).
     */
    public const SECRET_LINK_VARS = ['reset_url' => 'token', 'verify_url' => 'token', 'cart_url' => 'cart_recover',
        'unsubscribe_url' => 'cart_unsubscribe', 'download_links' => 'token', 'invoice_download_url' => '', 'pay_url' => 'token',
        'claim_url' => 'token', 'iban_url' => 't', 'confirm_url' => 'confirm'];
    /** Marketing mail: carries List-Unsubscribe / List-Unsubscribe-Post (RFC 2369 / RFC 8058) from its unsubscribe_url. */
    public const MARKETING_TEMPLATES = ['cart_reminder'];
    /** Rate-limited order mail is retried at most this many times by the worker. */
    public const RATE_LIMIT_MAX_RETRIES = 3;
    /** Sender when MAIL_FROM is unset and app_url names no public domain; the doctors warn about it (UpgradeChecks::mailSender). */
    public const DEFAULT_FROM = 'noreply@localhost.invalid';
    /** Domains no mailbox can exist on (RFC 2606 / 6761). */
    public const RESERVED_DOMAIN = '/(^|\.)(invalid|localhost|local|test|example|example\.(com|net|org))$/';

    /**
     * The From address: MAIL_FROM, else noreply@ the configured app_url's domain (R17: a shop on a host where no
     * environment variable can be set sent every e-mail from noreply@localhost.invalid), else DEFAULT_FROM. Never
     * the request's host name. $config: the shop's config.php when it is not this tree's (the updater's --installed).
     */
    public static function sender(?array $config = null): string {
        $from = strtolower(trim((string)(getenv('MAIL_FROM') ?: '')));
        if ($from !== '') return $from;
        // R23: the sender saved in Admin → E-mail delivery (or the web installer).
        $saved = MailSettings::from($config);
        if ($saved !== '') return $saved;
        $host = strtolower((string)parse_url((string)(($config ?? Security::config())['app_url'] ?? ''), PHP_URL_HOST));
        if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) || preg_match(self::RESERVED_DOMAIN, $host)) {
            return self::DEFAULT_FROM;
        }
        $address = 'noreply@' . preg_replace('/^www\./', '', $host);
        return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : self::DEFAULT_FROM;
    }

    /** For tests: inject a specific adapter (bypasses env). */
    public static function useAdapter(?MailAdapter $a): void {
        self::$adapterOverride = $a;
    }

    /** Resolve the active MailAdapter. Priority: override → stable registry code → log. */
    public static function adapter(?string $providerCode = null): MailAdapter {
        if (self::$adapterOverride) return self::$adapterOverride;

        return Adapters::mail($providerCode ?? self::providerCode());
    }

    /**
     * The mail provider configured now (Adapters::defaultProviderCode()). R25: one MAIL_ADAPTER names that is not installed
     * writes the mail to the log (it reaches nobody) and raises an incident, instead of failing it. R26: so does one of an
     * invalid format ("smtp.") — it threw past that fallback — and every mail, not only an order's: a password reset, an
     * e-mail verification failed with an exception. $fellBack tells the caller the mail was not sent as configured.
     */
    public static function providerCode(?array $order = null, ?bool &$fellBack = null): string {
        $fellBack = false;
        try {
            return Adapters::defaultProviderCode('mail');
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $fellBack = true;
            Logger::error('mail provider misconfigured; mail written to the log', ['error' => $e->getMessage()]);
            IncidentMonitor::report('mail.provider_invalid', 'mail', 'critical', $order ? ['order_id' => (int)$order['id']] : []);
            return 'log';
        }
    }

    /**
     * Send an email identified by template + locale + vars.
     *
     * @param string   $template Template name (e.g. "order_confirmation")
     * @param string   $to       Recipient address
     * @param string   $locale   Preferred locale (sk/en/de/…)
     * @param array    $vars     Template variables
     * @param int|null $orderId  Optional order link (for audit + resend)
     *
     * @return array {
     *   status:  'sent' | 'failed' | 'skipped' | 'rate_limited',
     *            rate_limited: the recipient/template budget is spent; retry after retry_after seconds
     *   log_id:  int,
     *   subject: string,
     *   adapter: string,
     *   error:   string,
     * }
     */
    public static function send(
        string $template,
        string $to,
        string $locale = '',
        array $vars = [],
        ?int $orderId = null,
        array $attachments = [],
        ?string $providerCode = null
    ): array {
        $to = strtolower(trim($to));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'skipped', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'invalid recipient'];
        }
        if (!preg_match('/^[a-z0-9_-]{1,80}$/i', $template)) {
            return ['status' => 'skipped', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'invalid template'];
        }
        $adapter = self::adapter($providerCode);
        $window = self::recipientWindow($to, $template, $orderId, $adapter->adapterId());
        if ($window !== null) {
            // Not 'skipped': the caller can retry once the window has passed (see deferRateLimited()).
            return ['status' => 'rate_limited', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'recipient rate limit', 'retry_after' => $window + 60];
        }
        if (self::unconfirmedTriesSpent($to, $template, $orderId, $adapter->adapterId())) {
            // R76: probably delivered already; deferRateLimited() drops it instead of sending a copy every day.
            return ['status' => 'rate_limited', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'unconfirmed tries spent', 'unconfirmed_spent' => true,
                'retry_after' => self::UNCONFIRMED_TRIES_WINDOW + 60];
        }
        $locale = $locale !== '' ? $locale : self::defaultLocale();

        $rendered = self::render($template, $locale, $vars);

        $from = self::sender();
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'skipped', 'log_id' => 0, 'subject' => '', 'adapter' => $adapter->adapterId(), 'error' => 'invalid sender'];
        }
        $replyTo = strtolower(trim((string)(getenv('MAIL_REPLY_TO') ?: '')));
        if ($replyTo !== '' && !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $replyTo = '';
        // R18 UX: the From address is a noreply; a customer's reply goes to the store's contact address, and the
        // From line names the store ("Woodle <noreply@woodle.sk>") instead of a bare address.
        $brand = StoreContext::hasCurrent() ? Template::branding() : [];
        if ($replyTo === '') {
            $contact = strtolower(trim((string)($brand['contact']['email'] ?? '')));
            $replyTo = filter_var($contact, FILTER_VALIDATE_EMAIL) ? $contact : '';
        }

        // Log row BEFORE send attempt (so failures are visible).
        $logId = self::logInsert($to, $template, $locale, $rendered['subject'], $adapter->adapterId(), $orderId, $vars);

        $msg = [
            'to'          => $to,
            'from'        => $from,
            'from_name'   => trim((string)($brand['name'] ?? '')),
            'subject'     => $rendered['subject'],
            'html'        => $rendered['html'],
            'text'        => $rendered['text'],
            'reply_to'    => $replyTo,
            'attachments' => self::normalizeAttachments($attachments),
            'headers'  => [
                'X-Mailer'   => 'BareBonesShop',
                'X-Template' => $template,
                'X-Locale'   => $locale,
            ] + self::unsubscribeHeaders($template, $vars),
        ];

        try {
            $result = $adapter->send($msg);
        } catch (Throwable $e) {
            $result = ['status' => 'failed', 'message' => 'Mail adapter failed'];
        }
        $unconfirmed = ($result['status'] ?? 'failed') !== 'sent' && !empty($result['unconfirmed']);
        self::logUpdate($logId, $result['status'] ?? 'failed', ($unconfirmed ? self::UNCONFIRMED_MARK : '') . ($result['message'] ?? ''));
        if (($result['status'] ?? '') !== 'sent' && $template !== 'merchant_incident') {
            IncidentMonitor::report('mail.delivery_failed', 'mail', 'critical', $orderId !== null ? ['order_id' => $orderId] : []);
        }

        return [
            'status'  => $result['status'] ?? 'failed',
            'log_id'  => $logId,
            'subject' => $rendered['subject'],
            'adapter' => $adapter->adapterId(),
            'error'   => $result['message'] ?? '',
        ] + ($unconfirmed ? ['unconfirmed' => true] : []);
    }

    /**
     * R25: whether a send() result only wrote the mail to the log (the log provider): 'sent' for the job and the retry
     * logic, but it reached nobody, so nothing tells the customer or the merchant it was sent.
     */
    public static function logged(array $result): bool {
        return ($result['status'] ?? '') === 'sent' && ($result['adapter'] ?? '') === 'log';
    }

    /** R25: the status an e-mail result reads as for people: 'logged' when the log provider only wrote it down. */
    public static function shownStatus(array $result): string {
        return self::logged($result) ? 'logged' : (string)($result['status'] ?? 'failed');
    }

    /**
     * Re-send an existing email_log row (same template / recipient / vars).
     * Creates a NEW email_log entry — the original row stays immutable.
     */
    public static function resend(int $logId, ?int $orderId = null): array {
        $sql = "SELECT * FROM email_log WHERE id = :id AND store_id = :store";
        $params = [':id' => $logId, ':store' => StoreContext::current()->id()];
        if ($orderId !== null) {
            $sql .= " AND order_id = :order_id";
            $params[':order_id'] = $orderId;
        }
        $stmt = Db::get()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        if (!$row) {
            return ['status' => 'skipped', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'log entry not found'];
        }
        $vars = json_decode((string)($row['payload'] ?? '{}'), true) ?: [];
        if (!empty($vars['_redacted'])) {
            return ['status' => 'skipped', 'log_id' => 0, 'subject' => '', 'adapter' => '', 'error' => 'one-time links are not stored; trigger a fresh email instead'];
        }
        return self::send(
            (string)$row['template'],
            (string)$row['recipient'],
            (string)$row['locale'],
            $vars,
            $row['order_id'] !== null ? (int)$row['order_id'] : null
        );
    }

    /**
     * Render a template for the given locale (with fallback).
     * Returns ['subject' => ..., 'html' => ..., 'text' => ...].
     */
    public static function render(string $template, string $locale, array $vars): array {
        // The active store's admin override for this exact locale wins; otherwise the files with their locale fallback.
        $source  = EmailTemplates::source($template, $locale);
        // R72 capability review run 780: checked as it is sent — each secret value as a marker, the rest with the real values,
        // read tag by tag. A mail that would carry a token elsewhere than a link (a variable rendering empty right after "<")
        // is not sent from this source; the file template is.
        $markers = EmailTemplates::secretMarkers($vars);
        if ($markers !== [] && EmailTemplates::renderedLeaks(self::renderSource($template, $source, array_replace($vars, $markers)), $markers) !== []) {
            Logger::warning('mail.template_override_refused', ['template' => $template, 'locale' => $locale, 'reason' => 'secret_link_rendered']);
            $source = EmailTemplates::fileSource($template, $locale);
        }
        $mail = self::renderSource($template, $source, $vars);
        if ((string)($source['text'] ?? '') === '') $mail['text'] = self::textFromHtml($mail['html']);
        return $mail;
    }

    /** Render order: each → if/else → vars. An empty text part stays '' here (render() derives it from the HTML). */
    private static function renderSource(string $template, array $source, array $vars): array {
        $text = (string)($source['text'] ?? '');
        return [
            // Subject and plain-text body are not HTML: values go in verbatim (no &amp; in links).
            'subject' => trim(str_replace(["\r", "\n"], ' ', self::renderString($source['subject'] ?? $template, $vars, false))),
            'html' => self::renderString($source['html'] ?? "<p>{$template}</p>", $vars),
            'text' => $text !== '' ? self::renderString($text, $vars, false) : '',
        ];
    }

    /** Plain-text part derived from rendered HTML; the HTML escaping is decoded so links survive (p=reset&token=..., not &amp;token=). */
    public static function textFromHtml(string $html): string {
        $decode = static fn(string $s): string => html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Source whitespace collapses as in HTML; structure (cells, rows, paragraphs, links) becomes text.
        $html = (string)preg_replace(['#<(head|style|script|title)\b.*?</\1\s*>#is', '/[ \t\r\n]+/'], ['', ' '], $html);
        $html = (string)preg_replace_callback('#<a\b[^>]*?\shref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#is', static function (array $m) use ($decode): string {
            $url = trim($m[2]);
            return $url === '' || trim($decode(strip_tags($m[3]))) === $decode($url) ? $m[3] : $m[3] . ' (' . $url . ')';
        }, $html);
        $html = (string)preg_replace(['#</t[dh]\s*>#i', '#<br\s*/?>|</(?:tr|li|div)\s*>#i', '#</(?:p|h[1-6]|table|ul|ol)\s*>#i'], ["\t", "\n", "\n\n"], $html);
        $text = $decode(strip_tags($html));
        $text = (string)preg_replace(['/[ \t]*\t[ \t]*/', '/ {2,}/', '/^[ \t]+|[ \t]+$/m', '/\n{3,}/'], ["\t", ' ', '', "\n\n"], $text);
        return trim($text);
    }

    /**
     * Expand {{#each}} / {{#if}}…{{else}}…{{/if}} (nestable) / {{var}}. Every placeholder
     * is replaced in one pass over the template, so a value that itself contains "{{other}}"
     * (a customer name, an item name) is output literally, never expanded.
     * R70 (review round 29, low): a pass PCRE gives up on (backtrack or JIT limit) throws a RuntimeException, so the
     * mail job fails and is retried. Was: the {{#if}} pass stopped and the {{var}} pass blanked its tags, so both
     * branches went out; a failed pass cast to '' sent an empty message.
     */
    public static function renderString(string $tpl, array $vars, bool $html = true): string {
        $value = static fn($v): string => $html ? htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8') : (string)$v;
        $checked = static function (?string $result): string {
            if ($result === null) throw new RuntimeException('E-mail template could not be rendered: ' . preg_last_error_msg());
            return $result;
        };
        // Per-call seal marker: a value (e.g. a guest's name) cannot forge a sealed row value it cannot predict.
        $seal = "\x00" . bin2hex(random_bytes(16));
        // {{#each key}}...{{/each}}
        $tpl = $checked(preg_replace_callback('/\{\{#each\s+(\w+)\}\}(.*?)\{\{\/each\}\}/s', function ($m) use ($vars, $value, $seal, $checked) {
            $items = $vars[$m[1]] ?? [];
            if (!is_array($items)) return '';
            $out = '';
            foreach ($items as $item) {
                $values = is_array($item) ? $item : ['this' => $item];
                // Row placeholders without a value stay for the outer pass ({{currency}} inside a row).
                $out .= $checked(preg_replace_callback('/\{\{([A-Za-z0-9_.-]+)\}\}/', static function (array $r) use ($values, $value, $seal): string {
                    if (!array_key_exists($r[1], $values)) return $r[0];
                    return is_scalar($values[$r[1]]) ? $seal . base64_encode($value($values[$r[1]])) . "\x01" : '';
                }, $m[2]));
            }
            return $out;
        }, $tpl));

        // {{#if key}}...{{else}}...{{/if}}, innermost block first so a nested block pairs with its own {{/if}} (R69: the
        // R68 templates use {{else}}, the order confirmation nests {{#if bank_account}} in {{#if bank_transfer}}).
        $innermost = '/\{\{#if\s+(\w+)\}\}((?:(?!\{\{#if\s|\{\{\/if\}\}).)*+)\{\{\/if\}\}/s';
        do {
            $expanded = preg_replace_callback($innermost, static function (array $m) use ($vars): string {
                $branches = explode('{{else}}', $m[2], 2);
                return !empty($vars[$m[1]]) ? $branches[0] : ($branches[1] ?? '');
            }, $tpl, -1, $count);
            $tpl = $checked($expanded);
        } while ($count > 0);

        // {{var}} — one pass over the template: values are never rescanned, unknown or non-scalar
        // placeholders become empty. Row values from {{#each}} were sealed above and are unsealed last.
        $tpl = $checked(preg_replace_callback('/\{\{([^}]+)\}\}/', static function (array $m) use ($vars, $value): string {
            $v = $vars[$m[1]] ?? null;
            return is_scalar($v) ? $value($v) : '';
        }, $tpl));
        return $checked(preg_replace_callback('/' . preg_quote($seal, '/') . '([A-Za-z0-9+\/=]*)\x01/', static fn(array $m): string => (string)base64_decode($m[1]), $tpl));
    }

    /**
     * Worker retry for a rate_limited order mail: queue the same email_send job again, due after the
     * limit window, at most RATE_LIMIT_MAX_RETRIES times. Mail without an order (cart reminders) is
     * deduplication, not lost mail, and is not retried. Returns whether a retry was queued. R74 (review round 32, medium 6):
     * job $type queued again (every customer mail job through WorkerJobs::retryCustomerMail(); was: email_send only).
     */
    public static function deferRateLimited(array $payload, array $result, string $type = 'email_send'): bool {
        $retries = (int)($payload['_rate_limit_retries'] ?? 0);
        if (!empty($result['unconfirmed_spent'])) {
            // R76 (review round 34, low 14): its tries the server may have delivered are spent; another copy a day is not sent.
            Logger::warning('mail.unconfirmed_dropped', ['template' => (string)($payload['template'] ?? ''), 'job_type' => $type]);
            IncidentMonitor::report('mail.unconfirmed_dropped', 'mail', 'warning', isset($payload['order_id']) ? ['order_id' => (int)$payload['order_id']] : []);
            return false;
        }
        if (empty($payload['order_id']) || $retries >= self::RATE_LIMIT_MAX_RETRIES) {
            Logger::warning('mail.rate_limited_dropped', ['template' => (string)($payload['template'] ?? ''), 'attempts' => $retries]);
            IncidentMonitor::report('mail.rate_limited_dropped', 'mail', 'warning', isset($payload['order_id']) ? ['order_id' => (int)$payload['order_id']] : []);
            return false;
        }
        $payload['_rate_limit_retries'] = $retries + 1;
        JobQueue::pushDelayed($type, $payload, max(60, (int)($result['retry_after'] ?? 3660)), 5);
        return true;
    }

    /** @return array<string,string> List-Unsubscribe headers for marketing templates with an absolute https unsubscribe link */
    private static function unsubscribeHeaders(string $template, array $vars): array {
        $url = (string)($vars['unsubscribe_url'] ?? '');
        if (!in_array($template, self::MARKETING_TEMPLATES, true) || !preg_match('#^https?://[^\s<>"]+$#i', $url)) return [];
        // One-click (RFC 8058): the link also answers a POST "List-Unsubscribe=One-Click".
        return ['List-Unsubscribe' => '<' . $url . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
    }

    // ─── Internal helpers ────────────────────────────────────────
    /**
     * Seconds of the spent rate-limit window, or null when the mail may go out. Mail linked to an
     * order (confirmation, invoice, digital delivery) is limited per order, not per recipient:
     * a B2B buyer with many orders, or someone placing orders with another person's address,
     * cannot exhaust the budget of a different order's transactional mail.
     */
    private static function recipientWindow(string $recipient, string $template, ?int $orderId, string $adapterId): ?int {
        $limits = [
            'account_password_reset' => [3, 3600],
            'account_email_verification' => [3, 3600],
            'account_welcome' => [2, 86400],
            'account_offer' => [3, 3600],
            'cart_reminder' => [1, 86400],
            // Configured merchant inbox, deduplicated per order: a busy hour must not drop orders.
            'merchant_order_created' => [1000, 3600],
            'merchant_order_paid' => [1000, 3600],
            // Crossing-only alerts are already deduplicated per SKU; a busy hour must not drop them.
            'merchant_stock_low' => [1000, 3600],
        ];
        [$max, $window] = $limits[$template] ?? [10, 3600];
        $since = gmdate('Y-m-d H:i:s', time() - $window);
        $params = [':recipient' => $recipient, ':template' => $template, ':since' => $since];
        $orderScope = '';
        if ($orderId !== null) {
            $orderScope = ' AND order_id = :order';
            $params[':order'] = $orderId;
        }
        // R27: for a mail a real provider sends, copies only written to the log reached nobody and do not count (retries
        // of mail written to the log while the provider was misconfigured used up the budget, and the real mail was
        // refused once it was fixed). With the log provider configured on purpose they count as before.
        $logScope = $adapterId !== 'log' ? " AND adapter <> 'log'" : '';
        // R74 (review round 32, medium 6): nor do tries the mail server refused (status failed): a job retrying through an SMTP
        // outage used up its own budget, its 11th try was rate_limited and the job ended as done, the mail never sent.
        $stmt = Db::get()->prepare(
            "SELECT COUNT(*) FROM email_log
             WHERE recipient = :recipient AND template = :template AND created_at >= :since AND status <> 'failed'{$logScope}{$orderScope}"
        );
        $stmt->execute($params);
        return (int)$stmt->fetchColumn() >= $max ? $window : null;
    }

    /**
     * R75 (review round 33, low 13): a server that stores the mail and drops the connection after DATA reads as failed every
     * time, and a job retrying it (3 + 12 requeues x 3) mailed 39 copies. R76 (review round 34, medium 5, 6, low 14): only
     * such tries count (the adapter's 'unconfirmed', logged with UNCONFIRMED_MARK), UNCONFIRMED_TRIES_MAX a day; a refused try
     * delivered nothing (R75 counted it: an SMTP outage left every mail rate_limited for a day, download links and merchant
     * notices failed until their jobs died). The merchant's incident mail has no such cap (it is not mailed by a job).
     */
    private static function unconfirmedTriesSpent(string $recipient, string $template, ?int $orderId, string $adapterId): bool {
        if ($template === 'merchant_incident') return false;
        $params = [':recipient' => $recipient, ':template' => $template, ':since' => gmdate('Y-m-d H:i:s', time() - self::UNCONFIRMED_TRIES_WINDOW),
            ':mark' => self::UNCONFIRMED_MARK . '%'];
        $orderScope = '';
        if ($orderId !== null) {
            $orderScope = ' AND order_id = :order';
            $params[':order'] = $orderId;
        }
        $logScope = $adapterId !== 'log' ? " AND adapter <> 'log'" : '';
        $stmt = Db::get()->prepare(
            "SELECT COUNT(*) FROM email_log
             WHERE recipient = :recipient AND template = :template AND created_at >= :since AND status = 'failed' AND error LIKE :mark{$logScope}{$orderScope}"
        );
        $stmt->execute($params);
        return (int)$stmt->fetchColumn() >= self::UNCONFIRMED_TRIES_MAX;
    }

    /** R76: email_log.error prefix of a try the server may have delivered (MailAdapter result 'unconfirmed'). */
    private const UNCONFIRMED_MARK = 'unconfirmed: ';
    private const UNCONFIRMED_TRIES_MAX = 3;
    private const UNCONFIRMED_TRIES_WINDOW = 86400;

    private static function defaultLocale(): string {
        $stores = DataOverrides::readStores() ?? [];
        return (string)($stores['default_locale'] ?? 'en');
    }

    /**
     * Normalize attachments into a uniform shape:
     *   [{ 'filename' => 'X.pdf', 'content_type' => 'application/pdf', 'data' => <bytes> }, ...]
     *
     * Accepted input items:
     *   - string  : absolute file path (loaded from disk)
     *   - array   : { 'path' => '...' }  OR  { 'filename' => '...', 'data' => '...', 'content_type' => '...' }
     */
    private static function normalizeAttachments(array $attachments): array {
        $out = [];
        foreach ($attachments as $att) {
            if (is_string($att)) {
                $att = ['path' => $att];
            }
            if (!is_array($att)) continue;
            if (!empty($att['path']) && is_file($att['path'])) {
                $data = (string)file_get_contents($att['path']);
                $out[] = [
                    'filename'     => (string)($att['filename'] ?? basename($att['path'])),
                    'content_type' => (string)($att['content_type'] ?? self::guessContentType($att['path'])),
                    'data'         => $data,
                ];
                continue;
            }
            if (isset($att['data'])) {
                $out[] = [
                    'filename'     => (string)($att['filename'] ?? 'attachment.bin'),
                    'content_type' => (string)($att['content_type'] ?? 'application/octet-stream'),
                    'data'         => (string)$att['data'],
                ];
            }
        }
        return $out;
    }

    private static function guessContentType(string $path): string {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf'  => 'application/pdf',
            'png'  => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'txt'  => 'text/plain',
            'html', 'htm' => 'text/html',
            'csv'  => 'text/csv',
            'xml'  => 'application/xml',
            'zip'  => 'application/zip',
            default => 'application/octet-stream',
        };
    }

    private static function logInsert(string $to, string $tpl, string $locale, string $subject, string $adapterId, ?int $orderId, array $vars): int {
        $stmt = Db::get()->prepare("
            INSERT INTO email_log (order_id, recipient, template, locale, subject, adapter, status, payload, store_id, correlation_id)
            VALUES (:order_id, :recipient, :template, :locale, :subject, :adapter, 'pending', :payload, :store, :correlation)
        ");
        $stmt->execute([
            ':order_id'  => $orderId,
            ':recipient' => $to,
            ':template'  => $tpl,
            ':locale'    => $locale,
            ':subject'   => $subject,
            ':adapter'   => $adapterId,
            ':payload'   => json_encode(self::loggableVars($vars), JSON_UNESCAPED_UNICODE),
            ':store'     => StoreContext::current()->id(),
            ':correlation' => Logger::correlationId(),
        ]);
        return (int)Db::get()->lastInsertId();
    }

    /**
     * Bearer links (password reset, cart recovery/opt-out, downloads) must not outlive the
     * mail: their tokens are stored hashed, so the log keeps only a redaction marker.
     */
    private static function loggableVars(array $vars): array {
        $redacted = false;
        foreach (array_keys(self::SECRET_LINK_VARS) as $key) {
            if (!array_key_exists($key, $vars)) continue;
            $redacted = true;
            $vars[$key] = is_array($vars[$key])
                ? array_map(static fn($item) => is_array($item) && array_key_exists('url', $item) ? ['url' => '[redacted]'] + $item : '[redacted]', $vars[$key])
                : '[redacted]';
        }
        if ($redacted) $vars['_redacted'] = true;
        return $vars;
    }

    private static function logUpdate(int $id, string $status, string $error): void {
        $sentAt = $status === 'sent' ? (Db::isSqlite() ? "datetime('now')" : 'NOW()') : 'NULL';
        $stmt = Db::get()->prepare("
            UPDATE email_log
               SET status = :status,
                   error  = :error,
                   sent_at = {$sentAt}
             WHERE id = :id
        ");
        $stmt->execute([
            ':status' => $status,
            ':error'  => $error,
            ':id'     => $id,
        ]);
    }
}

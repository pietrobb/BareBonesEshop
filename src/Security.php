<?php
/**
 * BareBones Shop — Centralized security
 * CSRF, rate limiting, input sanitization, HTTP headers, admin auth.
 */
class Security {
    // ============================================================
    // Config cache — avoid re-reading config.php on every call
    // ============================================================
    private static ?array $cfg = null;

    private static function cfg(): array {
        if (!self::$cfg) {
            self::$cfg = require AppConfig::path(dirname(__DIR__));
        }
        return self::$cfg;
    }

    public static function config(): array {
        return self::cfg();
    }

    /** Non-reversible key for the current session; raw session IDs never go into the database. */
    public static function sessionKey(): string {
        $id = session_id();
        return $id === '' ? '' : hash('sha256', $id);
    }

    // ============================================================
    // Session — secure cookie params + start
    // ============================================================
    public static function sessionStart(): void {
        if (session_status() === PHP_SESSION_NONE) {
            $configuredHttps = strtolower((string)parse_url((string)(self::cfg()['app_url'] ?? ''), PHP_URL_SCHEME)) === 'https';
            // Never adopt a client-chosen, uninitialized session ID (session fixation).
            ini_set('session.use_strict_mode', '1');
            $path = '/';
            if (StagingGuard::settings(self::cfg()) !== null) {
                // R66 (review 26, medium 7): a staging copy under /test on live's host shared live's PHPSESSID (path /) and
                // PHP's session files, so a session made on staging was a session on live. Its own cookie name, path and files.
                session_name(StagingGuard::SESSION_NAME);
                $path = rtrim((string)parse_url((string)(self::cfg()['app_url'] ?? ''), PHP_URL_PATH), '/') . '/';
                $sessions = rtrim((string)(self::cfg()['private_runtime_dir'] ?? ''), '/\\') . '/sessions';
                if (ini_get('session.save_handler') === 'files' && $sessions !== '/sessions' && (is_dir($sessions) || @mkdir($sessions, 0700, true))) {
                    session_save_path($sessions);
                }
            }
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => $path,
                'httponly' => true,
                'secure'   => self::requestIsHttps() || $configuredHttps,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    // ============================================================
    // CSP nonce — one random nonce per request, shared by headers()
    // and every inline <script nonce="..."> in the templates.
    // ============================================================
    private static ?string $cspNonce = null;
    /** Bearer query parameters of pages no e-mail links to (the order confirmation); the mailed ones: bearerQueryKeys(). */
    private const BEARER_QUERY_KEYS = ['confirmation_token' => true];

    /**
     * Query parameters that carry a bearer token. R72 (review round 31, low 11): and `t`, the refund-account link's.
     * R73 (review round 31, low 11): derived from MailService::SECRET_LINK_VARS (was: its own list, without the
     * back-in-stock `confirm`).
     * @return array<string, true>
     */
    public static function bearerQueryKeys(): array {
        return self::BEARER_QUERY_KEYS + array_fill_keys(array_values(array_filter(MailService::SECRET_LINK_VARS)), true);
    }

    public static function cspNonce(): string {
        if (self::$cspNonce === null) {
            self::$cspNonce = base64_encode(random_bytes(16));
        }
        return self::$cspNonce;
    }

    // ============================================================
    // HTTP headers — call once at the beginning of every request
    // ============================================================
    public static function headers(): void {
        // R64: a staging copy answers only with its password (before any worker or page work).
        StagingGuard::enforce();
        // Every web entrypoint passes here: on hosting without cron each of them may run the background worker.
        WebWorker::afterResponse();
        header("X-Content-Type-Options: nosniff");
        header("X-Frame-Options: DENY");
        header("X-XSS-Protection: 1; mode=block");
        // A page opened by a bearer link (reset, e-mail verification, invoice, download, cart recovery, order confirmation)
        // sends no Referer at all: its stylesheets and images would carry the token into this server's own access log.
        header('Referrer-Policy: ' . (array_intersect_key($_GET, self::bearerQueryKeys()) !== [] ? 'no-referrer' : 'strict-origin-when-cross-origin'));
        // R68 (review round 27, low): geolocation only for Packeta's widget frame while the widget is on (its "find my location").
        header('Permissions-Policy: camera=(), microphone=(), geolocation=' . PacketaSettings::geolocationPolicy());
        // Behind a TLS-terminating proxy PHP sees plain http: trust X-Forwarded-Proto from trusted_proxies, or an https
        // app_url (browsers ignore HSTS received over http, so sending it there is harmless).
        if (self::requestIsHttps() || strtolower((string)parse_url((string)(self::cfg()['app_url'] ?? ''), PHP_URL_SCHEME)) === 'https') {
            header("Strict-Transport-Security: max-age=31536000; includeSubDomains; preload");
        }
        $reportUrl = self::cspReportUrl();
        if ($reportUrl !== null) header('Reporting-Endpoints: csp-endpoint="' . $reportUrl . '"');
        header('Content-Security-Policy: ' . self::contentSecurityPolicy());
    }

    /** Absolute CSP report endpoint; null without a valid configured app_url. */
    public static function cspReportUrl(): ?string {
        if (!is_file(dirname(__DIR__) . '/config.php')) return null;
        try {
            return self::appUrl(self::cfg()) . ApiRoute::PREFIX . '/csp-report';
        } catch (\RuntimeException $e) {
            return null;
        }
    }

    public static function contentSecurityPolicy(): string {
        $nonce = self::cspNonce();
        // The Packeta pick-up point widget (its library, frame and calls) only while it is enabled (PacketaSettings).
        $packeta = array_map(static fn(array $hosts): string => $hosts === [] ? '' : ' ' . implode(' ', $hosts), PacketaSettings::cspSources());
        return "default-src 'self'; "
            . "script-src 'self' 'nonce-$nonce' https://js.stripe.com{$packeta['script']}; "
            . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com; "
            . "img-src 'self' data: https:; "
            . "connect-src 'self' https://api.stripe.com{$packeta['connect']}; "
            . "frame-src https://js.stripe.com{$packeta['frame']}; "
            . "object-src 'none'; "
            . "base-uri 'self'; "
            . "form-action " . implode(' ', array_merge(["'self'"], self::paymentRedirectOrigins())) . "; "
            . "frame-ancestors 'none';"
            // Violations (a blocked gateway redirect above all) reach OperationalMetrics.
            . (($reportUrl = self::cspReportUrl()) !== null ? " report-uri {$reportUrl}; report-to csp-endpoint;" : '');
    }

    /**
     * Origins the checkout form POST may redirect to, declared by the hosted-checkout payment
     * adapters this store's active online payment methods use (PaymentService::onlineProviderCodes);
     * a registered but unused gateway is not allowed. Browsers apply form-action to the redirect that
     * follows a form submission, so a missing origin silently blocks payment
     * (P0 2026-10-13: card checkout dead since 1.9.0). Any CSP change needs the
     * browser E2E payment-redirect test in tests/e2e/commerce.spec.js.
     * @return list<string>
     */
    public static function paymentRedirectOrigins(): array {
        if (!is_file(dirname(__DIR__) . '/config.php')) return [];
        try {
            $codes = array_intersect(PaymentService::onlineProviderCodes(), array_map('strval', array_keys(Adapters::registry('payment'))));
        } catch (\Throwable $e) {
            Logger::phpLog('CSP payment origins unavailable: ' . $e->getMessage());
            return [];
        }
        $origins = [];
        foreach ($codes as $code) {
            try {
                $adapter = Adapters::provider('payment', (string)$code);
            } catch (\RuntimeException $e) {
                continue; // disabled mock provider or a provider whose class is not installed
            } catch (\Throwable $e) {
                Logger::phpLog("CSP payment origins: provider {$code} failed to load: " . $e->getMessage());
                continue;
            }
            if (!$adapter instanceof HostedCheckoutAdapter) continue;
            foreach ($adapter->redirectOrigins() as $origin) {
                // https only; plain http just for a loopback test gateway.
                if (is_string($origin) && preg_match('#^(?:https://[a-z0-9.-]+|http://(?:127\.0\.0\.1|localhost))(?::[0-9]{1,5})?$#i', $origin)) {
                    $origins[] = strtolower($origin);
                }
            }
        }
        return array_values(array_unique($origins));
    }

    /** Whether a redirect answering a same-origin form POST passes this request's form-action. */
    public static function formActionAllows(string $url): bool {
        $parts = parse_url($url);
        if (!is_array($parts)) return false;
        if (!isset($parts['host'])) return !isset($parts['scheme']) && !str_starts_with($url, '//');
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $origin = $scheme . '://' . strtolower((string)$parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $self = (self::requestIsHttps() ? 'https' : 'http') . '://' . strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return $origin === $self || in_array($origin, self::paymentRedirectOrigins(), true);
    }

    // ============================================================
    // CSRF — token generation and validation
    // ============================================================
    public static function csrfToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function csrfValidate(): bool {
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (!is_string($sessionToken) || $sessionToken === '') return false; // no token ever generated = reject
        $submitted = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        // csrf_token[]=… arrives as an array: reject it instead of a TypeError (HTTP 500).
        return is_string($submitted) && hash_equals($sessionToken, $submitted);
    }

    public static function rotateCsrfToken(): string {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }

    public static function formTrapToken(string $bucket, int $ttl = 3600): string {
        $key = 'form_trap_tokens_' . md5($bucket);
        $now = time();
        $_SESSION[$key] = array_filter(
            $_SESSION[$key] ?? [],
            static fn($ts) => is_int($ts) && $ts >= $now - $ttl
        );
        $token = bin2hex(random_bytes(16));
        $_SESSION[$key][$token] = $now;
        return $token;
    }

    public static function formTrapValidate(string $bucket, string $token, string $honeypot = '', int $minAge = 4, int $ttl = 3600): bool {
        $key = 'form_trap_tokens_' . md5($bucket);
        $issuedAt = (int)($_SESSION[$key][$token] ?? 0);
        unset($_SESSION[$key][$token]);
        if (trim($honeypot) !== '' || $issuedAt <= 0) return false;
        $age = time() - $issuedAt;
        return $age >= $minAge && $age <= $ttl;
    }

    /**
     * Sanitize a user-supplied redirect target to a safe same-site path.
     * Blocks open-redirect vectors: absolute URLs (scheme://), protocol-relative
     * (//host, /\host), backslash tricks, and header-injection chars. Returns the
     * original value only if it is a plain local path, otherwise $fallback.
     */
    public static function safeLocalPath(mixed $path, string $fallback = '/'): string {
        $path = trim(self::str($path));
        if ($path === '') return $fallback;
        // Any scheme prefix (http:, https:, javascript:, data:, …) → reject.
        if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $path)) return $fallback;
        // Protocol-relative or backslash-smuggled host → reject.
        if ($path[0] === '\\') return $fallback;
        if ($path[0] === '/' && isset($path[1]) && ($path[1] === '/' || $path[1] === '\\')) return $fallback;
        // Whitelist of safe path chars (also blocks CR/LF header injection).
        if (!preg_match('~^/?[A-Za-z0-9_\-./?=&%#]+$~', $path)) return $fallback;
        return $path;
    }

    public static function appUrl(array $cfg): string {
        $url = rtrim(trim((string)($cfg['app_url'] ?? '')), '/');
        if ($url === '' || str_contains($url, "\\") || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new RuntimeException('app_url must be a valid absolute HTTP(S) URL');
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('app_url must be a valid absolute HTTP(S) URL');
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        $validHost = filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || !$validHost
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535))) {
            throw new RuntimeException('app_url must be a valid absolute HTTP(S) URL');
        }

        return $url;
    }

    /**
     * A validated app_url moved to the store's own domain: a store with configured domains is served
     * there (StoreContext resolves it by host), so its links take the first domain and keep the
     * app_url scheme and path. A store without a valid domain gets the app_url.
     */
    public static function storeAppUrl(string $appUrl, array $store): string {
        $appUrl = rtrim($appUrl, '/');
        $domains = $store['domains'] ?? [];
        if (is_string($domains)) $domains = [$domains];
        $domain = is_array($domains) ? rtrim(strtolower(trim((string)($domains[0] ?? ''))), '.') : '';
        if ($domain === '' || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) return $appUrl;
        $parts = parse_url($appUrl);
        // R55 (review round 20, low): and its port (a shop behind :8443 linked its store domains without it).
        return (string)($parts['scheme'] ?? 'https') . '://' . $domain . (isset($parts['port']) ? ':' . (int)$parts['port'] : '') . rtrim((string)($parts['path'] ?? ''), '/');
    }

    /** Validated public base URL, or null when app_url is not configured. Never derived from the Host header. */
    public static function configuredAppUrl(): ?string {
        try {
            return self::appUrl(self::cfg());
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * The current store's public base URL: the configured app_url moved to the store's own domain (storeAppUrl),
     * null when app_url is not configured. For robots.txt, the sitemap and marketing feeds of a store served on its
     * own domain (they carried the global app_url, a host the store's crawlers and feed consumers do not belong to).
     */
    public static function currentStoreAppUrl(): ?string {
        $appUrl = self::configuredAppUrl();
        return $appUrl === null ? null : self::storeAppUrl($appUrl, StoreContext::current()->config());
    }

    /**
     * Neutralize CSV/spreadsheet formula injection. Prefixes a single quote to
     * any cell that a spreadsheet would interpret as a formula (=, +, -, @, or a
     * leading tab/CR), while leaving plain numbers (e.g. "-500") untouched.
     */
    public static function csvCell($value): string {
        $s = (string)$value;
        if ($s === '') return $s;
        $first = $s[0];
        $danger = ($first === '=' || $first === '@' || $first === "\t" || $first === "\r")
               || (($first === '+' || $first === '-') && !is_numeric($s));
        return $danger ? "'" . $s : $s;
    }

    // ============================================================
    // Rate limiting — dedicated SQLite DB
    // ============================================================
    private static ?PDO $rateDb = null;
    private static int $rateDbLastCleanup = 0;
    private static bool $rateDbFailureReported = false;

    private static function privateCacheDir(array $cfg): string {
        $dir = (string)($cfg['private_cache_dir'] ?? dirname(__DIR__, 2) . '/bareboneseshop-private/cache');
        $absolute = str_starts_with($dir, '/') || str_starts_with($dir, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $dir) === 1;
        if (!$absolute || (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir))) {
            throw new RuntimeException('private_cache_dir must be an absolute writable directory outside the application root');
        }
        $realDir = realpath($dir);
        $appRoot = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
        if ($realDir === false) throw new RuntimeException("Cannot resolve private_cache_dir: {$dir}");
        $normalizedDir = rtrim(str_replace('\\', '/', $realDir), '/');
        $normalizedRoot = rtrim(str_replace('\\', '/', $appRoot), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedDir = strtolower($normalizedDir);
            $normalizedRoot = strtolower($normalizedRoot);
        }
        if ($normalizedDir === $normalizedRoot || str_starts_with($normalizedDir, $normalizedRoot . '/')) {
            throw new RuntimeException('private_cache_dir must be outside the application root');
        }
        return $realDir;
    }

    private static function rateDb(): PDO {
        if (!self::$rateDb) {
            $cfg = self::cfg();
            $cacheDir = self::privateCacheDir($cfg);

            self::$rateDb = new PDO('sqlite:' . $cacheDir . '/rate_limit.sqlite');
            self::$rateDb->exec('PRAGMA synchronous = OFF');
            self::$rateDb->exec('PRAGMA journal_mode = MEMORY');
            self::$rateDb->exec('CREATE TABLE IF NOT EXISTS hits (
                key TEXT NOT NULL, ts INTEGER NOT NULL
            )');
            self::$rateDb->exec('CREATE INDEX IF NOT EXISTS idx_hits ON hits(key, ts)');
            self::$rateDbLastCleanup = time();
            self::$rateDb->exec("DELETE FROM hits WHERE ts < " . (time() - 86400));
        } elseif (time() - self::$rateDbLastCleanup > 60) {
            self::$rateDbLastCleanup = time();
            self::$rateDb->exec("DELETE FROM hits WHERE ts < " . (time() - 86400));
        }
        return self::$rateDb;
    }

    public static function setRateDbForTesting(PDO $db): void {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('CREATE TABLE IF NOT EXISTS hits (key TEXT NOT NULL, ts INTEGER NOT NULL)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_hits ON hits(key, ts)');
        self::$rateDb = $db;
        self::$rateDbLastCleanup = time();
        self::$rateDbFailureReported = false;
    }

    /**
     * Check-only variant of rateLimit(): true while fewer than $maxHits hits were recorded in the
     * window. Records nothing, so a refused attempt never extends a block (pair with rateLimitRecord()
     * after the guarded action succeeded).
     * @phpstan-impure
     */
    public static function rateLimitAllows(string $action, int $maxHits, int $windowSeconds, bool $bindIp = true, bool $failClosed = false): bool {
        $windowSeconds = max(1, min(86400, $windowSeconds));
        return self::withRateDb(static function (PDO $db) use ($action, $maxHits, $windowSeconds, $bindIp): bool {
            $stmt = $db->prepare("SELECT COUNT(*) FROM hits WHERE key = :key AND ts > :window");
            $stmt->execute([':key' => self::rateKey($action, $bindIp), ':window' => time() - $windowSeconds]);
            return (int)$stmt->fetchColumn() < max(0, $maxHits);
        }, $failClosed);
    }

    /**
     * R51 (low): takes one of $maxHits slots of $action atomically for an action that may still fail — the hit is
     * inserted and counted under SQLite's write lock (as rateLimit()), so concurrent requests cannot both take the last
     * slot, as rateLimitAllows() followed by rateLimitRecord() let them. Returns the hit to give back with
     * rateLimitRelease() when the action failed, 0 when the limiter storage failed (allowed, nothing taken; refused with
     * $failClosed), or null when no slot is left.
     * @phpstan-impure
     */
    public static function rateLimitReserve(string $action, int $maxHits, int $windowSeconds, bool $bindIp = true, bool $failClosed = false): ?int {
        $windowSeconds = max(1, min(86400, $windowSeconds));
        $hit = 0;
        $allowed = self::withRateDb(static function (PDO $db) use ($action, $maxHits, $windowSeconds, $bindIp, &$hit): bool {
            $key = self::rateKey($action, $bindIp);
            $now = time();
            $open = !$db->inTransaction() && $db->beginTransaction();
            try {
                $db->prepare("INSERT INTO hits (key, ts) VALUES (:key, :ts)")->execute([':key' => $key, ':ts' => $now]);
                $id = (int)$db->lastInsertId();
                $stmt = $db->prepare("SELECT COUNT(*) FROM hits WHERE key = :key AND ts > :window");
                $stmt->execute([':key' => $key, ':window' => $now - $windowSeconds]);
                $allowed = (int)$stmt->fetchColumn() <= max(0, $maxHits);
                if (!$allowed) $db->prepare("DELETE FROM hits WHERE rowid = :id")->execute([':id' => $id]);
                if ($open) $db->commit();
                $hit = $allowed ? $id : 0;
                return $allowed;
            } catch (Throwable $e) {
                if ($open) $db->rollBack();
                throw $e;
            }
        }, $failClosed);
        return $allowed ? $hit : null;
    }

    /** Gives back a hit rateLimitReserve() took (the guarded action failed). */
    public static function rateLimitRelease(int $hit): void {
        if ($hit <= 0) return;
        self::withRateDb(static function (PDO $db) use ($hit): bool {
            $db->prepare("DELETE FROM hits WHERE rowid = :id")->execute([':id' => $hit]);
            return true;
        });
    }

    /** Records one hit for $action (see rateLimitAllows()). */
    public static function rateLimitRecord(string $action, bool $bindIp = true): void {
        self::withRateDb(static function (PDO $db) use ($action, $bindIp): bool {
            $db->prepare("INSERT INTO hits (key, ts) VALUES (:key, :ts)")
                ->execute([':key' => self::rateKey($action, $bindIp), ':ts' => time()]);
            return true;
        });
    }

    /**
     * Runs a rate-limit query. When the limiter's storage fails (read-only or full disk, unwritable private cache)
     * the request is allowed rather than answered with a 500: checkout, API and payment webhooks keep working, and
     * the outage is raised once per request as a critical incident. Credential checks (logins, password resets and
     * changes) pass $failClosed: without a working limiter they are refused, so a full disk cannot open unlimited
     * password guessing.
     * @param callable(PDO): bool $query
     */
    private static function withRateDb(callable $query, bool $failClosed = false): bool {
        try {
            return $query(self::rateDb());
        } catch (Throwable $e) {
            self::reportRateDbFailure($e);
            return !$failClosed;
        }
    }

    private static function reportRateDbFailure(Throwable $e): void {
        if (self::$rateDbFailureReported) return;
        self::$rateDbFailureReported = true;
        Logger::error('security.rate_limit_storage_failed', ['exception_type' => get_class($e), 'message' => $e->getMessage()]);
        IncidentMonitor::report('security.rate_limit_storage_failed', 'security', 'critical', ['exception' => $e]);
    }

    /**
     * AdminLoginThrottle::reserve() over the limiter storage; when that storage fails the attempt is refused
     * (fail-closed, 60 s) instead of crashing the login page or allowing unthrottled guessing.
     */
    private static function reserveAdminLogin(string $user, string $ip): array {
        try {
            $throttle = new AdminLoginThrottle(self::rateDb());
            return [$throttle, $throttle->reserve($user, $ip)];
        } catch (Throwable $e) {
            self::reportRateDbFailure($e);
            return [null, 60];
        }
    }

    private static function rateKey(string $action, bool $bindIp): string {
        return hash('sha256', $action . '|' . ($bindIp ? self::rateLimitSubject() : 'global'));
    }

    /**
     * The client a per-IP limit counts: the IPv4 address, or the /64 network of an IPv6 address. R18: one IPv6
     * customer line (and any server) gets a whole /64, so a limit per address let it rotate through 2^64 of them.
     * R73 (R71 #18 remainder): $ipv6Bits 48 for counting distinct reporters of an alert — a customer line commonly
     * gets a /48 or /56, so six /64s of one /48 were six reporters (was: one sender raised a browser-error incident).
     */
    public static function rateLimitSubject(?string $ip = null, int $ipv6Bits = 64): string {
        $ip ??= self::clientIp();
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) return $ip;
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) return (string)inet_ntop(substr($packed, 12)); // ::ffff:a.b.c.d
        $bytes = intdiv($ipv6Bits, 8);
        return inet_ntop(substr($packed, 0, $bytes) . str_repeat("\0", 16 - $bytes)) . '/' . ($bytes * 8);
    }

    /**
     * Checkout throttling shared by the HTML and JSON transports: per IP, per session, and the optional shop-wide
     * cap checkout_global_limit (attempts per minute, 0 = off). The cap was a hard-coded 200 that every attempt
     * counted towards, refused ones included: twenty addresses held it and locked every shopper out. It now
     * counts only attempts that passed the per-IP and per-session limits, and never records a refused one.
     */
    public static function checkoutAllowed(): bool {
        if (!self::rateLimit('checkout', 10)
            || !self::rateLimit('checkout_session_' . hash('sha256', session_id()), 5, 900, false)) {
            return false;
        }
        $cap = max(0, (int)(self::cfg()['checkout_global_limit'] ?? 0));
        if ($cap === 0) return true;
        if (!self::rateLimitAllows('checkout_global', $cap, 60, false)) {
            http_response_code(429);
            header('Retry-After: 60');
            return false;
        }
        self::rateLimitRecord('checkout_global', false);
        return true;
    }

    /**
     * JSON API throttle: 120 requests per minute per action and IP, plus one total per IP (api_ip_limit, default
     * 600 per minute, 0 = off). With only the per-action limit one address could send 120 × every action.
     * Provider webhooks are signed and come from a few shared provider addresses, so only their own limit applies.
     */
    public static function apiAllowed(string $action): bool {
        if (!in_array($action, ['webhook_payment', 'webhook_shipping'], true)) {
            $cap = max(0, (int)(self::cfg()['api_ip_limit'] ?? 600));
            if ($cap > 0 && !self::rateLimit('api_ip_total', $cap)) return false;
        }
        return self::rateLimit('api_' . $action, 120);
    }

    public static function rateLimit(string $action, int $maxHits = 60, int $windowSeconds = 60, bool $bindIp = true, bool $failClosed = false): bool {
        $windowSeconds = max(1, min(86400, $windowSeconds));
        $key = self::rateKey($action, $bindIp);
        // Idea #9: only an allowed attempt is recorded. Recording refused ones too let a third party that keeps sending
        // hold a limit not bound to its address (bindIp=false, e.g. a customer's e-mail) closed for as long as it liked.
        // The hit is inserted first and taken back when it is one too many, in one transaction: the insert takes SQLite's
        // write lock before the count, so concurrent requests cannot both take the last slot.
        $allowed = self::withRateDb(static function (PDO $db) use ($key, $windowSeconds, $maxHits): bool {
            $now = time();
            $own = !$db->inTransaction();
            $open = false;
            if ($own) $open = $db->beginTransaction();
            try {
                $db->prepare("INSERT INTO hits (key, ts) VALUES (:key, :ts)")->execute([':key' => $key, ':ts' => $now]);
                $stmt = $db->prepare("SELECT COUNT(*) FROM hits WHERE key = :key AND ts > :window");
                $stmt->execute([':key' => $key, ':window' => $now - $windowSeconds]);
                $allowed = (int)$stmt->fetchColumn() <= max(0, $maxHits);
                if ($open && $allowed) {
                    $db->commit();
                    $open = false;
                } elseif ($open) {
                    $db->rollBack();
                    $open = false;
                } elseif (!$allowed) {
                    $db->prepare("DELETE FROM hits WHERE rowid = (SELECT MAX(rowid) FROM hits WHERE key = :key)")->execute([':key' => $key]);
                }
                return $allowed;
            } catch (Throwable $e) {
                if ($open) $db->rollBack();
                throw $e;
            }
        }, $failClosed);

        if (!$allowed) {
            // A check after the response (WebWorker::defer, e.g. a throttled confirmation mail) has no headers left to set.
            if (!headers_sent()) {
                http_response_code(429);
                header('Retry-After: ' . $windowSeconds);
            }
            return false;
        }
        return true;
    }

    // ============================================================
    // Input sanitization
    // ============================================================
    public static function clean(mixed $input): string {
        return trim(strip_tags(self::str($input)));
    }

    /**
     * Text a person typed, shown elsewhere as plain text: without the Unicode bidi controls (U+202E RIGHT-TO-LEFT
     * OVERRIDE and the other embeddings, overrides, isolates and marks) and the C1 controls. "Ján\u{202E}gnp.exe"
     * reversed how a name or review read in the admin, e-mails and labels. Text that is not UTF-8 is returned as it is,
     * for the caller to refuse.
     */
    public static function plainText(string $text): string {
        if (!mb_check_encoding($text, 'UTF-8')) return $text;
        return (string)preg_replace('/[\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $text);
    }

    /**
     * R55 (review round 20, low): plainText() of a field whose caller refuses an empty value, trimmed: text that is not
     * UTF-8 is empty (refused as missing). Was: reviews, returns and complaints stored it with its bidi controls, and
     * esc() then showed it empty.
     * R56 (review round 21, low): trimmed of Unicode spaces and invisible format characters too (U+00A0, U+200B, U+FEFF,
     * U+2028, Hangul fillers, the braille blank): a name of them alone passed as a name and showed blank.
     * R57 (review round 22, low): and of control characters (a trailing NUL was stored since trim() was replaced); text of
     * combining marks alone (U+0301…) is empty too. The checkout, profile, B2B and CSV import names use this one check.
     */
    public static function typedText(string $text): string {
        if (!mb_check_encoding($text, 'UTF-8')) return '';
        $blank = '[\s\p{Z}\p{Cf}\p{Cc}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]+';
        $text = (string)preg_replace("/^{$blank}|{$blank}$/u", '', self::plainText($text));
        // R60 (review round 25, low): Private Use characters alone (U+E000…, planes 15-16) show nothing either.
        return preg_match('/^[\p{M}\s\p{Z}\p{Cf}\p{Cc}\p{Co}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]*$/u', $text) === 1 ? '' : $text;
    }

    /**
     * R58 (review round 23, low N4): a one-line text (a product name) with a control character inside — C0 and C1
     * controls, ESC, DEL — or a line or paragraph separator (U+2028, U+2029). typedText() trims them only at the ends:
     * "\x01", ESC sequences and U+2028 inside a name were stored and reached feeds, e-mails and invoices.
     */
    public static function hasControlCharacters(string $text): bool {
        return preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $text) === 1;
    }

    /**
     * Scalar request value as a string. PHP turns name[]=x into an array; string-typed code
     * must see the default instead of crashing with a TypeError (HTTP 500).
     */
    public static function str(mixed $value, string $default = ''): string {
        if (is_string($value)) return $value;
        if (is_int($value) || is_float($value)) return (string)$value;
        return $default;
    }

    public static function sanitizeRichHtml(string $html): string {
        $html = trim($html);
        if ($html === '') return '';
        if (!class_exists('DOMDocument')) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="bb-rich-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $root = $doc->getElementById('bb-rich-root');
        if (!$root) return '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            self::sanitizeRichNode($child);
        }

        $safe = '';
        foreach ($root->childNodes as $child) {
            $safe .= $doc->saveHTML($child);
        }
        return trim($safe);
    }

    private static function sanitizeRichNode(DOMNode $node): void {
        if ($node->nodeType === XML_COMMENT_NODE) {
            $node->parentNode?->removeChild($node);
            return;
        }
        if (!$node instanceof DOMElement) return;

        foreach (iterator_to_array($node->childNodes) as $child) {
            self::sanitizeRichNode($child);
        }

        $tag = strtolower($node->tagName);
        $allowed = ['p', 'br', 'strong', 'em', 'b', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'code', 'pre', 'a'];
        if (!in_array($tag, $allowed, true)) {
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math'], true)) {
                $node->parentNode?->removeChild($node);
                return;
            }
            $parent = $node->parentNode;
            if ($parent) {
                while ($node->firstChild) $parent->insertBefore($node->firstChild, $node);
                $parent->removeChild($node);
            }
            return;
        }

        foreach (iterator_to_array($node->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            if ($tag !== 'a' || !in_array($name, ['href', 'title'], true)) {
                $node->removeAttribute($attribute->name);
            }
        }
        if ($tag === 'a' && $node->hasAttribute('href')) {
            $href = self::richUrl($node->getAttribute('href'));
            if ($href === null) {
                $node->removeAttribute('href');
            } else {
                $node->setAttribute('href', $href);
            }
        }
    }

    /**
     * Rich-text link target by prefix allow-list (parse_url finds no scheme in "javascript:80/x"): http(s)://,
     * mailto:, tel:, /path (not //), #, ? or a relative path without ':' before its first '/', '?' or '#'.
     * Whitespace and control characters, which browsers drop inside URLs, are removed before the check.
     */
    private static function richUrl(string $url): ?string {
        $url = (string)preg_replace('/[\x00-\x20\x7F]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '' || str_contains($url, '\\')) return null; // browsers read "\" as "/" ("/\host" is protocol-relative)
        return preg_match('~^(?:https?://|mailto:|tel:|/(?!/)|[#?]|[^:/?#]+(?:[/?#]|$))~i', $url) ? $url : null;
    }

    public static function slug(mixed $input): string {
        return Str::slug(self::str($input));
    }

    /** R29: a payment or shipping code as the code knows it ("bank_transfer"); a slug turned it into "bank-transfer" on save. */
    public static function code(mixed $input): string {
        return trim(implode('_', array_map(static fn(string $part): string => Str::slug($part), explode('_', self::str($input)))), '_');
    }

    public static function int($input, int $default = 0): int {
        return filter_var($input, FILTER_VALIDATE_INT) !== false
            ? (int)$input : $default;
    }

    /** Positive ids of a posted list (name[]): a non-array, nested or non-numeric entry yields nothing, never a TypeError. */
    public static function intList(mixed $input): array {
        if (!is_array($input)) return [];
        $ids = array_map(static fn($id): int => is_scalar($id) ? self::int($id) : 0, $input);
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    public static function email(mixed $input): ?string {
        $email = filter_var(trim(self::str($input)), FILTER_VALIDATE_EMAIL);
        return $email ?: null;
    }

    // ============================================================
    // IP address — behind proxy/load balancer
    // ============================================================
    /** Whether the client reached us over https: directly, or via a trusted proxy that says so in X-Forwarded-Proto. */
    public static function requestIsHttps(): bool {
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') return true;
        if (!self::fromTrustedProxy()) return false;
        $proto = explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        return strtolower(trim(end($proto))) === 'https';
    }

    /** R40: whether the request came from one of the configured trusted_proxies (only they may set forwarded headers). */
    public static function fromTrustedProxy(): bool {
        return self::isTrustedProxy((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    /**
     * R41 (low 8): whether $ip is one of trusted_proxies — an address, or a CIDR range ("173.245.48.0/20", "2400:cb00::/32"),
     * as a CDN publishes them. A range never matched, so behind Cloudflare the IP country header was dropped silently.
     */
    public static function isTrustedProxy(string $ip): bool {
        if ($ip === '') return false;
        $binary = self::ipBinary($ip);
        if ($binary === null) return false;
        foreach ((array)(self::cfg()['trusted_proxies'] ?? []) as $entry) {
            $range = self::proxyRange(trim((string)$entry));
            // R42 (low 5): a range wider than MIN_PROXY_PREFIX (0.0.0.0/0, ::/0) trusts every client: never matched.
            if ($range === null || self::tooWide($range)) continue;
            if (self::inRange($binary, $range)) return true;
        }
        return false;
    }

    /** @param array{0: string, 1: int} $range */
    private static function inRange(string $binary, array $range): bool {
        [$network, $bits] = $range;
        if (strlen($network) !== strlen($binary)) return false;
        $bytes = intdiv($bits, 8);
        if (substr($binary, 0, $bytes) !== substr($network, 0, $bytes)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($binary[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * The shortest prefix a public trusted_proxies range may have, by address length. R42 (low 5): IPv4 /8, IPv6 /7.
     * R44 (low 7): IPv4 /16, IPv6 /32 (what a CDN publishes per network; a wider one is listed as several).
     */
    public const MIN_PROXY_PREFIX = [4 => 16, 16 => 32];
    /** R44 (low 7): private blocks a range may cover whole: no client on the internet has such an address (RFC 1918, 6598, 4193). */
    public const PRIVATE_PROXY_BLOCKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '127.0.0.0/8', 'fc00::/7'];

    /** @param array{0: string, 1: int} $range */
    private static function tooWide(array $range): bool {
        if ($range[1] >= self::MIN_PROXY_PREFIX[strlen($range[0])]) return false;
        foreach (self::PRIVATE_PROXY_BLOCKS as $block) {
            $private = self::proxyRange($block);
            if ($private !== null && $range[1] >= $private[1] && self::inRange($range[0], $private)) return false;
        }
        return true;
    }

    /**
     * R42 (low 5): the binary address of $ip; an IPv4-mapped IPv6 address (::ffff:a.b.c.d, as a dual-stack server reports
     * IPv4 clients) as its IPv4 address. Single IPv6 addresses were compared as text ("2001:db8::1" vs "2001:DB8:0::1").
     */
    private static function ipBinary(string $ip): ?string {
        $binary = @inet_pton($ip);
        if ($binary === false) return null;
        return strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff") ? substr($binary, 12) : $binary;
    }

    /** @return array{0: string, 1: int}|null a trusted_proxies entry as [binary network, prefix bits]; an address is /32 or /128 */
    private static function proxyRange(string $entry): ?array {
        $bits = null;
        if (preg_match('~^([0-9a-fA-F:.]+)/(\d{1,3})$~', $entry, $m)) [$entry, $bits] = [$m[1], (int)$m[2]];
        $raw = @inet_pton($entry);
        if ($raw === false) return null;
        $bits ??= strlen($raw) * 8;
        if ($bits > strlen($raw) * 8) return null;
        $network = self::ipBinary($entry);
        if (strlen($network) !== strlen($raw)) {
            // ::ffff:a.b.c.d/N is the IPv4 range /N-96.
            if ($bits < 96) return [$raw, $bits];
            $bits -= 96;
        }
        return [$network, $bits];
    }

    /** R41: trusted_proxies entries that are neither an IP address nor a CIDR range (never matched; the setup doctor names them). */
    public static function invalidTrustedProxies(array $config): array {
        $invalid = [];
        foreach ((array)($config['trusted_proxies'] ?? []) as $entry) {
            $entry = trim((string)$entry);
            if (self::proxyRange($entry) === null) $invalid[] = $entry;
        }
        return $invalid;
    }

    /** R42 (low 5): trusted_proxies ranges wider than MIN_PROXY_PREFIX (0.0.0.0/0, ::/0): never matched, the doctor fails. */
    public static function tooWideTrustedProxies(array $config): array {
        $wide = [];
        foreach ((array)($config['trusted_proxies'] ?? []) as $entry) {
            $range = self::proxyRange(trim((string)$entry));
            if ($range !== null && self::tooWide($range)) $wide[] = trim((string)$entry);
        }
        return $wide;
    }

    public static function clientIp(): string {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        if (self::isTrustedProxy($remoteAddr)) {
            $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            if ($forwarded === '') return $remoteAddr;
            $ips = array_map('trim', explode(',', $forwarded));
            // Walk right-to-left, skipping our own trusted proxies. The first
            // address that is NOT a trusted proxy is the real client. Anything
            // further left is appended by the client and therefore spoofable —
            // taking the leftmost value let attackers forge their rate-limit IP.
            for ($i = count($ips) - 1; $i >= 0; $i--) {
                $candidate = $ips[$i];
                if ($candidate === '' || self::isTrustedProxy($candidate)) continue;
                return filter_var($candidate, FILTER_VALIDATE_IP) ? $candidate : $remoteAddr;
            }
            return $remoteAddr;
        }
        return $remoteAddr;
    }

    // ============================================================
    // Admin authentication — with brute-force protection + roles
    // ============================================================

    /**
     * Role definitions: permissions for each role. Money-moving actions have their own
     * permissions: orders.payments (confirm/change payment), orders.refund (refunds, RMA
     * credit notes), payments.manage / shipping.manage (methods and fees), rma.manage.
     */
    private static array $rolePermissions = [
        'owner'       => ['*'],
        'manager'     => ['products.*', 'categories.edit', 'orders.*', 'customers.view', 'customers.edit', 'reports.view', 'gdpr.view', 'import', 'cache',
                          'payments.manage', 'shipping.manage', 'rma.manage', 'pricing.manage', 'emails.manage'],
        'editor'      => ['products.edit', 'products.view', 'categories.edit', 'media.upload'],
        // orders.status moves an order along its workflow; orders.edit (items, prices, manual orders, cancelling,
        // payment links, invoices) is not warehouse work. orders.payments.confirm books a bank transfer that arrived
        // (the amount owed, nothing else); setting other payment states and refunds stay with orders.payments/refund.
        'fulfillment' => ['orders.view', 'orders.status', 'orders.ship', 'orders.print', 'orders.payments.confirm'],
        'viewer'      => ['products.view', 'orders.view', 'reports.view'],
    ];

    public static function adminAuth(): bool {
        $cfg = self::cfg();

        // Session fast-path: DB identities use revocable server-side sessions;
        // legacy config/JSON identities retain the existing idle timeout.
        self::sessionStart();
        // R70 (capability review run 772): an admin restore left its window failed, maybe with the database it replaced empty
        // or partial: the admin who ran it signs in with the record kept outside that database (AdminRecoveryLogin).
        $recovery = MaintenanceMode::recovery() !== [] && AdminRecoveryLogin::present(dirname(__DIR__), $cfg);
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_logout']) && self::csrfValidate()) {
            if (!$recovery && !empty($_SESSION['admin_session_id'])) AdminIdentity::revokeSession((string)$_SESSION['admin_session_id']);
            self::clearAdminSession();
            session_regenerate_id(true);
        }
        if ($recovery) return self::recoveryAuth($cfg);
        if (!empty($_SESSION['admin_identity_token'])) {
            $identity = AdminIdentity::session((string)$_SESSION['admin_identity_token']);
            if ($identity !== null) {
                $_SESSION['admin_authenticated'] = true;
                $_SESSION['admin_identity_id'] = $identity['account_id'];
                $_SESSION['admin_session_id'] = $identity['session_id'];
                $_SESSION['admin_user'] = $identity['username'];
                $_SESSION['admin_role'] = $identity['role'];
                $_SESSION['admin_store_permissions'] = $identity['store_permissions'];
                return true;
            }
        }
        $legacyMode = self::legacyAdminMode();
        $lastSeen = (int)($_SESSION['admin_last_seen'] ?? 0);
        // A legacy session is re-checked on every request: once a DB account exists it ends.
        if ($legacyMode && empty($_SESSION['admin_identity_id']) && !empty($_SESSION['admin_authenticated']) && $lastSeen >= time() - 1800) {
            $_SESSION['admin_last_seen'] = time();
            return true;
        }
        self::clearAdminSession();

        if (!$legacyMode) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_logout'])) {
                self::renderAdminLogin();
            }
            $isFormLogin = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login']);
            // R66: on a staging copy the Basic credentials are the staging password's (StagingGuard::ownsBasicAuth()).
            $basic = StagingGuard::ownsBasicAuth() ? ['', ''] : [(string)($_SERVER['PHP_AUTH_USER'] ?? ''), (string)($_SERVER['PHP_AUTH_PW'] ?? '')];
            $user = (string)($isFormLogin ? ($_POST['admin_username'] ?? '') : $basic[0]);
            $pass = (string)($isFormLogin ? ($_POST['admin_password'] ?? '') : $basic[1]);
            $mfa = (string)($isFormLogin ? ($_POST['admin_mfa'] ?? '') : ($_SERVER['HTTP_X_ADMIN_MFA'] ?? ''));
            if ($isFormLogin && !self::csrfValidate()) self::renderAdminLogin('admin.login.error_form_expired');
            if ($user !== '' && $pass !== '') {
                $ip = self::clientIp();
                [$throttle, $retryAfter] = self::reserveAdminLogin($user, self::rateLimitSubject($ip));
                if ($retryAfter > 0 || $throttle === null) {
                    header('Retry-After: ' . $retryAfter);
                    self::renderAdminLogin('admin.login.error_throttled', 429);
                }
                $identity = AdminIdentity::authenticate($user, $pass, $mfa, $ip, (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
                if ($identity !== null) {
                    $throttle->recordSuccess($user, self::rateLimitSubject($ip));
                    session_regenerate_id(true);
                    $_SESSION['admin_authenticated'] = true;
                    $_SESSION['admin_identity_token'] = $identity['token'];
                    $_SESSION['admin_identity_id'] = $identity['account_id'];
                    $_SESSION['admin_session_id'] = $identity['session_id'];
                    $_SESSION['admin_user'] = $identity['username'];
                    $_SESSION['admin_role'] = $identity['role'];
                    $_SESSION['admin_store_permissions'] = $identity['store_permissions'];
                    self::rotateCsrfToken();
                    if ($isFormLogin) {
                        header('Location: ' . self::safeLocalPath((string)($_POST['return_to'] ?? '/admin.php'), '/admin.php'));
                        exit;
                    }
                    return true;
                }
            }
            self::renderAdminLogin(($isFormLogin || $user !== '') ? 'admin.login.error_invalid' : null);
        }

        $user = StagingGuard::ownsBasicAuth() ? '' : ($_SERVER['PHP_AUTH_USER'] ?? '');
        $pass = StagingGuard::ownsBasicAuth() ? '' : ($_SERVER['PHP_AUTH_PW'] ?? '');
        $ip = self::clientIp();
        [$throttle, $retryAfter] = $user !== '' ? self::reserveAdminLogin($user, self::rateLimitSubject($ip)) : [null, 0];
        if ($retryAfter > 0) {
            http_response_code(429);
            header('Retry-After: ' . $retryAfter);
            exit('Too many login attempts. Try again later.');
        }

        $authenticated = false;
        $role = 'owner';

        // Try multi-user auth from admin-roles.json first
        $rolesFile = __DIR__ . '/../admin-roles.json';
        if (file_exists($rolesFile)) {
            $roles = json_decode(file_get_contents($rolesFile), true);
            $users = $roles['users'] ?? [];
            if (isset($users[$user]) && !empty($users[$user]['password'])
                && password_verify($pass, $users[$user]['password'])) {
                $authenticated = true;
                $role = $users[$user]['role'] ?? 'viewer';
            }
        }

        // Fallback: single-user from config.php
        if (!$authenticated && !empty($cfg['admin_password'])
            && $user === ($cfg['admin_user'] ?? 'admin')
            && password_verify($pass, $cfg['admin_password'])) {
            $authenticated = true;
            $role = 'owner';
        }

        if ($authenticated) {
            $throttle?->recordSuccess($user, $ip);
            session_regenerate_id(true);
            $_SESSION['admin_authenticated'] = true;
            $_SESSION['admin_user'] = $user;
            $_SESSION['admin_role'] = $role;
            $_SESSION['admin_last_seen'] = time();
            return true;
        }

        if (empty($cfg['admin_password'])) {
            // No password configured at all — check if roles file has users
            $rolesFile = __DIR__ . '/../admin-roles.json';
            if (!file_exists($rolesFile) || empty(json_decode(file_get_contents($rolesFile), true)['users'] ?? [])) {
                http_response_code(503);
                exit('Service unavailable.');
            }
        }

        header('WWW-Authenticate: Basic realm="Shop Admin"');
        http_response_code(401);
        exit('Unauthorized');
    }

    /** R70 (capability review run 772): adminAuth() in a restore's failed window with an admin restore's record; no database. */
    private static function recoveryAuth(array $cfg): bool {
        $root = dirname(__DIR__);
        $identity = AdminRecoveryLogin::session($root, $cfg);
        $isFormLogin = false;
        if ($identity === null) {
            self::clearAdminSession();
            $isFormLogin = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_login']);
            if ($isFormLogin && !self::csrfValidate()) self::renderAdminLogin('admin.login.error_form_expired');
            $user = (string)($isFormLogin ? ($_POST['admin_username'] ?? '') : '');
            $pass = (string)($isFormLogin ? ($_POST['admin_password'] ?? '') : '');
            if ($user !== '' && $pass !== '') {
                $ip = self::clientIp();
                [$throttle, $retryAfter] = self::reserveAdminLogin($user, self::rateLimitSubject($ip));
                if ($retryAfter > 0 || $throttle === null) {
                    header('Retry-After: ' . $retryAfter);
                    self::renderAdminLogin('admin.login.error_throttled', 429);
                }
                $identity = AdminRecoveryLogin::signIn($root, $user, $pass, (string)($_POST['admin_mfa'] ?? ''), $cfg);
                if ($identity !== null) {
                    $throttle->recordSuccess($user, self::rateLimitSubject($ip));
                    session_regenerate_id(true);
                    self::rotateCsrfToken();
                }
            }
            if ($identity === null) self::renderAdminLogin($isFormLogin ? 'admin.login.error_invalid' : null);
        }
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_recovery'] = $identity['nonce'];
        if ($identity['account_id'] > 0) $_SESSION['admin_identity_id'] = $identity['account_id'];
        $_SESSION['admin_user'] = $identity['username'];
        $_SESSION['admin_role'] = $identity['role'];
        $_SESSION['admin_store_permissions'] = $identity['store_permissions'];
        $_SESSION['admin_last_seen'] = time();
        if ($isFormLogin) {
            header('Location: ' . self::safeLocalPath((string)($_POST['return_to'] ?? '/admin.php'), '/admin.php'));
            exit;
        }
        return true;
    }

    /**
     * Legacy sign-in (config admin_password, admin-roles.json) applies only while the database verifiably
     * holds no admin account. A database error fails closed (503): reading it as "no account" would let
     * the old config password in without MFA.
     */
    private static function legacyAdminMode(): bool {
        try {
            return AdminIdentity::accountCount() === 0;
        } catch (Throwable $e) {
            Logger::error('admin.identity_unavailable', ['error' => $e->getMessage()]);
            http_response_code(503);
            header('Retry-After: 30');
            exit('Service unavailable.');
        }
    }

    /** Ends a legacy session after it created the first DB account: from now on only DB identities sign in. */
    public static function endLegacyAdminSession(): void {
        self::clearAdminSession();
        session_regenerate_id(true);
    }

    private static function clearAdminSession(): void {
        unset(
            $_SESSION['admin_authenticated'], $_SESSION['admin_identity_token'],
            $_SESSION['admin_identity_id'], $_SESSION['admin_session_id'],
            $_SESSION['admin_store_permissions'], $_SESSION['admin_user'],
            $_SESSION['admin_role'], $_SESSION['admin_last_seen'], $_SESSION['admin_store'], $_SESSION['admin_recovery']
        );
    }

    /**
     * Sign-in page (templates/admin/login.php) in the admin's last chosen language, else the system default.
     * $errorKey is an admin.login.error_* i18n key; null renders the plain form.
     */
    private static function renderAdminLogin(?string $errorKey = null, int $status = 0): never {
        self::headers();
        http_response_code($status ?: ($errorKey === null ? 401 : 403));
        $sessionLocale = $_SESSION['admin_locale'] ?? null;
        $locale = is_string($sessionLocale) && preg_match('/^[a-z]{2}(?:[_-][A-Za-z]{2})?$/', $sessionLocale) ? $sessionLocale : I18n::sysDefault();
        I18n::setLocale($locale);
        $view = [
            'locale' => $locale,
            'nonce' => self::cspNonce(),
            'csrf' => self::csrfToken(),
            'return_to' => self::safeLocalPath((string)($_SERVER['REQUEST_URI'] ?? '/admin.php'), '/admin.php'),
            'error' => $errorKey === null ? null : I18n::t($errorKey),
        ];
        require __DIR__ . '/../templates/admin/login.php';
        exit;
    }

    /** Get the current admin user's role */
    public static function adminRole(): string {
        return $_SESSION['admin_role'] ?? 'owner';
    }

    /** Get the current admin username */
    public static function adminUser(): string {
        return $_SESSION['admin_user'] ?? 'admin';
    }

    private static ?array $cachedRolesData = null;

    /** Test hook: stands in for admin-roles.json (custom role permissions). */
    public static function setRolesForTesting(?array $rolesData): void {
        self::$cachedRolesData = $rolesData;
    }

    /** Permissions of a role: built-in definition, overridden by admin-roles.json (cached per request). */
    public static function adminRolePermissions(string $role): array {
        $perms = self::$rolePermissions[$role] ?? [];
        if (self::$cachedRolesData === null) {
            $rolesFile = __DIR__ . '/../admin-roles.json';
            self::$cachedRolesData = file_exists($rolesFile)
                ? (json_decode(file_get_contents($rolesFile), true) ?: [])
                : [];
        }
        if (isset(self::$cachedRolesData['roles'][$role]['permissions'])) {
            $perms = self::$cachedRolesData['roles'][$role]['permissions'];
            if (!is_array($perms)) return [];
        }
        return array_values(array_filter($perms, 'is_string'));
    }

    /**
     * True when the current admin holds every permission of $role (wildcards included), so
     * delegated admins.manage cannot create or take over an account more powerful than itself.
     */
    public static function adminCanAssumeRole(string $role): bool {
        if (self::adminRole() === 'owner') return true;
        if ($role === 'owner') return false;
        foreach (self::adminRolePermissions($role) as $perm) {
            if (!self::adminCan($perm)) return false;
        }
        return true;
    }

    /**
     * The permission an order status change to $to needs: moving an order along its workflow takes orders.status
     * (fulfillment) or orders.edit; cancelling takes orders.edit, as it releases the goods and the payment of an order
     * the customer is waiting for.
     */
    public static function orderStatusPermission(string $to): string {
        return $to !== 'cancelled' && self::adminCan('orders.status') ? 'orders.status' : 'orders.edit';
    }

    /** "Transfer received" (OfflinePaymentQueue::confirm): orders.payments, or only that action with orders.payments.confirm. */
    public static function adminCanConfirmPayment(): bool {
        return self::adminCan('orders.payments') || self::adminCan('orders.payments.confirm');
    }

    /** Check if current admin has a permission */
    public static function adminCan(string $permission): bool {
        if (!empty($_SESSION['admin_identity_id'])) {
            $storeId = StoreContext::current()->id();
            $grants = is_array($_SESSION['admin_store_permissions'] ?? null) ? $_SESSION['admin_store_permissions'] : [];
            if (!AdminIdentity::storeAllows($grants, $storeId, $permission)) return false;
        }
        $perms = self::adminRolePermissions(self::adminRole());

        foreach ($perms as $perm) {
            if ($perm === '*') return true;
            if ($perm === $permission) return true;
            // Wildcard: products.* matches products.edit, products.view, etc.
            if (str_ends_with($perm, '.*')) {
                $prefix = substr($perm, 0, -2);
                if (str_starts_with($permission, $prefix . '.') || $permission === $prefix) return true;
            }
        }
        return false;
    }

    /** The first admin menu page the current admin may open (the landing page after login), or null. */
    public static function adminLandingPage(): ?string {
        foreach (require __DIR__ . '/Entrypoints/Admin/Navigation.php' as [$navPage, $navPerm]) {
            if (self::adminCan($navPerm)) return $navPage;
        }
        return null;
    }

    /** Require permission — return 403 if denied */
    public static function adminRequire(string $permission): void {
        if (!self::adminCan($permission)) {
            http_response_code(403);
            exit('Forbidden: insufficient permissions');
        }
    }
}

// ============================================================
// Global helper — used everywhere for XSS prevention
// ============================================================
function esc(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

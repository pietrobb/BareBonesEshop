<?php
declare(strict_types=1);

/**
 * R64: a staging copy of a shop (cli/staging-clone.php, config `staging`) is never public: every page asks for the
 * staging password (HTTP Basic, the user and a password_hash() in config) and is marked noindex; robots.txt disallows
 * everything. Customers and search engines never land on a copy that takes test payments and mails nobody.
 */
final class StagingGuard
{
    /** The staging copy's session cookie (live keeps PHP's PHPSESSID): a session never crosses between them. */
    public const SESSION_NAME = 'BBESTAGINGSID';

    /** The staging settings of $config when this install is a staging copy, else null. */
    public static function settings(array $config): ?array
    {
        $staging = $config['staging'] ?? null;
        if (!is_array($staging) || ($staging['enabled'] ?? false) !== true) return null;
        return ['user' => (string)($staging['user'] ?? 'staging'), 'password_hash' => (string)($staging['password_hash'] ?? ''),
            'expires_at' => (string)($staging['expires_at'] ?? ''), 'cloned_at' => (string)($staging['cloned_at'] ?? '')];
    }

    /**
     * R66 (review 26, medium 7): why a staging copy no longer runs (null = it does). It holds live's customers as they
     * were at the clone: past its retention (StagingClone::RETENTION_DAYS; a copy from before R66: its clone date plus
     * that) it serves no page and runs no job until it is refreshed, and --maintain deletes its database.
     */
    public static function expiredRefusal(array $settings, ?int $now = null): ?string
    {
        $expires = strtotime($settings['expires_at'] !== '' ? $settings['expires_at'] : ($settings['cloned_at'] !== '' ? $settings['cloned_at'] . ' +' . StagingClone::RETENTION_DAYS . ' days' : ''));
        if ($expires !== false && ($now ?? time()) < $expires) return null;
        return 'This staging copy holds personal data past its retention' . ($expires !== false ? ' (' . gmdate('Y-m-d', $expires) . ')' : '')
            . ': refresh it from the live shop (php cli/staging-clone.php --refresh …).';
    }

    public static function active(): bool
    {
        return is_file(AppConfig::path(dirname(__DIR__))) && self::settings(Security::config()) !== null;
    }

    /** Web requests only: 401 without the staging password (an unset hash lets nobody in). */
    public static function enforce(): void
    {
        if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) || !is_file(AppConfig::path(dirname(__DIR__)))) return;
        $settings = self::settings(Security::config());
        if ($settings === null) return;
        if (!headers_sent()) header('X-Robots-Tag: noindex, nofollow');
        if (($expired = self::expiredRefusal($settings)) !== null) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo "Staging: {$expired}\n";
            exit;
        }
        // R66 (review 26, low): a password checked once is remembered for PASS_SECONDS in a cookie only the staging
        // password's hash can sign, and checks of the password are limited per address. Was: bcrypt on every request,
        // as many guesses as a client cared to send.
        if (self::passValid($settings, (string)($_COOKIE[self::PASS_COOKIE] ?? ''))) return;
        $attempt = self::attempt($settings, $_SERVER);
        if ($attempt === 'limited') {
            if (!headers_sent()) {
                http_response_code(429);
                header('Retry-After: ' . self::ATTEMPT_WINDOW);
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
            }
            echo "Staging: too many password attempts, try again later.\n";
            exit;
        }
        if ($attempt === 'ok') {
            if (!headers_sent()) {
                $path = rtrim((string)parse_url((string)(Security::config()['app_url'] ?? ''), PHP_URL_PATH), '/') . '/';
                setcookie(self::PASS_COOKIE, self::pass($settings, time() + self::PASS_SECONDS), ['expires' => 0, 'path' => $path, 'httponly' => true,
                    'secure' => Security::requestIsHttps(), 'samesite' => 'Lax']);
            }
            return;
        }
        if (!headers_sent()) {
            http_response_code(401);
            header('WWW-Authenticate: Basic realm="Staging", charset="UTF-8"');
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo "Staging: password required.\n";
        exit;
    }

    public const PASS_COOKIE = 'BBESTAGINGPASS';
    public const PASS_SECONDS = 43200;
    /** Password checks (bcrypt) per client address and window. */
    public const ATTEMPTS = 30;
    public const ATTEMPT_WINDOW = 300;

    /** A pass valid until $until, signed with the staging password's hash (a new password ends every pass). */
    public static function pass(array $settings, int $until): string
    {
        return $until . '.' . hash_hmac('sha256', $until . '|' . $settings['user'], 'staging-pass|' . $settings['password_hash']);
    }

    public static function passValid(array $settings, string $pass, ?int $now = null): bool
    {
        if ($settings['password_hash'] === '' || !preg_match('/^(\d{1,12})\.[0-9a-f]{64}$/D', $pass, $m)) return false;
        return (int)$m[1] > ($now ?? time()) && (int)$m[1] <= ($now ?? time()) + self::PASS_SECONDS && hash_equals(self::pass($settings, (int)$m[1]), $pass);
    }

    /**
     * R66 (review 26, low): on a staging copy the browser's Basic credentials are the staging password's, so the admin
     * never reads them as an admin login (was: every page logged a failed admin login of user "staging"). Its admins
     * sign in with the login form.
     */
    public static function ownsBasicAuth(): bool
    {
        return self::active();
    }

    /**
     * One check of the request's Basic credentials: 'none' (none sent), 'ok', 'wrong' or 'limited' (too many wrong ones
     * from this address: not checked). R68 (review round 27, low L2): only a wrong password counts against the limit; a
     * right one gives its slot back (was: every check counted, so a team behind one address, or a client without the pass
     * cookie, was locked out by its own successful logins). The slot is taken before bcrypt runs, atomically.
     */
    public static function attempt(array $settings, array $server): string
    {
        if (self::credentials($server)[0] === null) return 'none';
        $hit = Security::rateLimitReserve('staging_basic', self::ATTEMPTS, self::ATTEMPT_WINDOW);
        if ($hit === null) return 'limited';
        if (!self::allows($settings, $server)) return 'wrong';
        Security::rateLimitRelease($hit);
        return 'ok';
    }

    /** Whether the request's Basic credentials ($_SERVER) match the staging user and password. */
    public static function allows(array $settings, array $server): bool
    {
        if ($settings['password_hash'] === '') return false;
        [$user, $password] = self::credentials($server);
        return $user !== null && hash_equals($settings['user'], $user) && password_verify((string)$password, $settings['password_hash']);
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function credentials(array $server): array
    {
        if (isset($server['PHP_AUTH_USER'])) return [(string)$server['PHP_AUTH_USER'], (string)($server['PHP_AUTH_PW'] ?? '')];
        // PHP-FPM/CGI: the header reaches PHP only through the .htaccess SetEnvIf (REDIRECT_ after a rewrite).
        $header = (string)($server['HTTP_AUTHORIZATION'] ?? ($server['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (!preg_match('/^Basic\s+([A-Za-z0-9+\/=]{1,1024})$/D', trim($header), $m)) return [null, null];
        $decoded = base64_decode($m[1], true);
        if ($decoded === false || !str_contains($decoded, ':')) return [null, null];
        [$user, $password] = explode(':', $decoded, 2);
        return [$user, $password];
    }
}

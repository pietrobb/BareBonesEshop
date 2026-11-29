<?php
declare(strict_types=1);

/**
 * R64: a staging copy of a shop (cli/staging-clone.php, config `staging`) is never public: every page asks for the
 * staging password (HTTP Basic, the user and a password_hash() in config) and is marked noindex; robots.txt disallows
 * everything. Customers and search engines never land on a copy that takes test payments and mails nobody.
 */
final class StagingGuard
{
    /** The staging settings of $config when this install is a staging copy, else null. */
    public static function settings(array $config): ?array
    {
        $staging = $config['staging'] ?? null;
        if (!is_array($staging) || ($staging['enabled'] ?? false) !== true) return null;
        return ['user' => (string)($staging['user'] ?? 'staging'), 'password_hash' => (string)($staging['password_hash'] ?? '')];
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
        if (self::allows($settings, $_SERVER)) return;
        if (!headers_sent()) {
            http_response_code(401);
            header('WWW-Authenticate: Basic realm="Staging", charset="UTF-8"');
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo "Staging: password required.\n";
        exit;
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

<?php
declare(strict_types=1);

/**
 * R66 (review 26, medium 7): environment variables that carry credentials for something outside the server (payment
 * gateways, SMTP/SES, carriers, ERP, Telegram). A staging copy (cli/staging-clone.php) runs on the same server, often in
 * the same PHP-FPM pool or Apache vhost, so it saw live's PAY_GOPAY_GOID or MAIL_ADAPTER=smtp and charged real cards or
 * mailed real customers, whatever its config said. On a staging copy these read as unset; putenv() cannot do that (the
 * SAPI's own variables — fastcgi_param, SetEnv — win over it), so every reader goes through get().
 */
final class Env
{
    private const OUTBOUND = '/^(?:PAY_|STRIPE_|SHIP_|SMTP_|SES_|MAIL_|ERP_|TELEGRAM_)/';
    /**
     * Not credentials: a mock switch (MAIL_FROM/MAIL_REPLY_TO only name the sender). R68 (review round 27, high H1):
     * SHIP_PACKETA_POINTS_DIR is no longer kept: it is live's directory, and the copy wrote its branch-*.json and
     * carriers-home.json there; unset on the copy, Packeta keeps them in the copy's private cache directory.
     */
    private const KEPT = ['SHIP_MOCK_LABELS', 'MAIL_FROM', 'MAIL_REPLY_TO'];
    private static ?bool $staging = null;

    /** getenv($name) ($_ENV first, as the carrier adapters read it), false on a staging copy for an outbound one. */
    public static function get(string $name): string|false
    {
        if (self::hidden($name)) return false;
        if (isset($_ENV[$name]) && is_string($_ENV[$name])) return $_ENV[$name];
        return getenv($name);
    }

    public static function hidden(string $name): bool
    {
        return preg_match(self::OUTBOUND, $name) === 1 && !in_array($name, self::KEPT, true) && self::stagingCopy();
    }

    /** The outbound variables set in this process (names only), for the staging clone's notice. @return list<string> */
    public static function outboundNames(): array
    {
        $names = array_unique(array_merge(array_keys(getenv()), array_keys($_ENV)));
        return array_values(array_filter(array_map('strval', $names), static fn(string $n): bool => preg_match(self::OUTBOUND, $n) === 1 && !in_array($n, self::KEPT, true)));
    }

    /** A staging copy: its marker file, or a config with staging.enabled (either is enough). */
    public static function stagingCopy(): bool
    {
        if (self::$staging === null) {
            $root = dirname(__DIR__);
            self::$staging = is_file($root . '/' . StagingClone::MARKER)
                || (is_file(AppConfig::path($root)) && StagingGuard::settings(Security::config()) !== null);
        }
        return self::$staging;
    }

    /** Tests only: forget the cached answer (null) or force one. */
    public static function resetForTesting(?bool $staging = null): void
    {
        self::$staging = $staging;
    }
}

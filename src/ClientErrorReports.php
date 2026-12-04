<?php
declare(strict_types=1);

/**
 * R64: JavaScript errors in customers' browsers (POST /api/v1/storefront/client_error, sent by storefront.js).
 * A shop script that throws (a theme that no longer fits the core after an upgrade) breaks the cart or checkout
 * without any server error: only the browser knows. Only errors in the shop's own scripts count — browser add-ons
 * and third-party scripts are dropped — and only the script file name and line are kept (never the message, which
 * may quote page content, nor the page URL). IncidentMonitor alerts them as a digest (incident_alerts.browser_errors).
 *
 * R66 (review round 26, medium 8): the endpoint is public, so a report proves nothing. The shop's hosts come from its
 * configuration (app_url and the store's domains), never from the request's Host header, which the sender chooses.
 * One reporter (an IPv4 address or IPv6 /48, R73) counts once per alert window, so the digest needs that many different
 * clients and one sender cannot reach it alone; a store records at most STORE_HOURLY_CAP reports an hour, so a botnet
 * cannot grow the incident table without bound either (RetentionCleanup purges it, IncidentMonitor::purge()).
 */
final class ClientErrorReports
{
    public const MAX_BODY_BYTES = 4096;
    public const STORE_HOURLY_CAP = 120;

    /**
     * @param list<string> $shopHosts hosts the shop's own scripts are served from (shopHosts())
     * @return bool whether the report was recorded
     */
    public static function ingest(string $body, array $shopHosts, ?string $reporter = null): bool
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) return false;
        $payload = json_decode($body, true);
        if (!is_array($payload)) return false;
        $location = self::location($payload['source'] ?? null, $payload['line'] ?? null, $shopHosts);
        if ($location === null) return false;
        $store = StoreContext::current()->id();
        $subject = Security::rateLimitSubject($reporter ?? Security::clientIp(), 48);
        // The store cap is checked before the reporter takes its slot (a capped report does not use it up), and taken
        // only after it: a reporter already counted in this window does not consume the store's budget.
        if (!Security::rateLimitAllows('client_error_store|' . $store, self::STORE_HOURLY_CAP, 3600, false)) return false;
        if (!Security::rateLimit('client_error_reporter|' . $store . '|' . $subject, 1, IncidentMonitor::windowSeconds(), false)) return false;
        Security::rateLimitRecord('client_error_store|' . $store, false);
        IncidentMonitor::report('storefront.js_error', 'browser', 'error', ['location' => $location]);
        return true;
    }

    /**
     * The hosts of the current store from configuration: the app_url host and the store's own domains.
     * @return list<string>
     */
    public static function shopHosts(): array
    {
        $hosts = [];
        $appUrl = Security::configuredAppUrl();
        if ($appUrl !== null) $hosts[] = (string)parse_url($appUrl, PHP_URL_HOST);
        $domains = StoreContext::current()->config()['domains'] ?? [];
        foreach (is_array($domains) ? $domains : [$domains] as $domain) $hosts[] = rtrim(trim((string)$domain), '.');
        return array_values(array_unique(array_filter(array_map('strtolower', $hosts), static fn(string $host): bool => $host !== '')));
    }

    /**
     * "storefront.js:123" for a script served by this shop, null for anything else.
     * @param list<string> $shopHosts
     */
    public static function location(mixed $source, mixed $line, array $shopHosts): ?string
    {
        if (!is_string($source) || strlen($source) > 2048 || !is_int($line) || $line < 1 || $line > 9999999) return null;
        $parts = parse_url($source);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || !in_array($host, array_map('strtolower', $shopHosts), true)) return null;
        $file = basename((string)($parts['path'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{1,76}\.m?js$/D', $file)) return null;
        return $file . ':' . $line;
    }
}

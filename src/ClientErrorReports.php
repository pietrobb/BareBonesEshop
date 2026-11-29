<?php
declare(strict_types=1);

/**
 * R64: JavaScript errors in customers' browsers (POST /api/v1/storefront/client_error, sent by storefront.js).
 * A shop script that throws (a theme that no longer fits the core after an upgrade) breaks the cart or checkout
 * without any server error: only the browser knows. Only errors in the shop's own scripts count — browser add-ons
 * and third-party scripts are dropped — and only the script file name and line are kept (never the message, which
 * may quote page content, nor the page URL). IncidentMonitor alerts them as a digest (incident_alerts.browser_errors).
 */
final class ClientErrorReports
{
    public const MAX_BODY_BYTES = 4096;

    /** @return bool whether the report was recorded */
    public static function ingest(string $body, string $shopHost): bool
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) return false;
        $payload = json_decode($body, true);
        if (!is_array($payload)) return false;
        $location = self::location($payload['source'] ?? null, $payload['line'] ?? null, $shopHost);
        if ($location === null) return false;
        IncidentMonitor::report('storefront.js_error', 'browser', 'error', ['location' => $location]);
        return true;
    }

    /** "storefront.js:123" for a script served by this shop, null for anything else. */
    public static function location(mixed $source, mixed $line, string $shopHost): ?string
    {
        if (!is_string($source) || strlen($source) > 2048 || !is_int($line) || $line < 1 || $line > 9999999) return null;
        $parts = parse_url($source);
        if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) return null;
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || $shopHost === '' || $host !== strtolower($shopHost)) return null;
        $file = basename((string)($parts['path'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{1,76}\.m?js$/D', $file)) return null;
        return $file . ':' . $line;
    }
}

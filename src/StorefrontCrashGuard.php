<?php
declare(strict_types=1);

/**
 * R64: a storefront page that dies (an uncaught exception or a fatal error) is reported to the merchant as a
 * critical incident (IncidentMonitor: e-mail + Telegram) and the customer gets a plain 500 page instead of a blank
 * or half-rendered one. Was: only the PHP log knew, so a broken page after an upgrade went unnoticed until a
 * customer complained. The report carries the exception type and code location only, never its message.
 */
final class StorefrontCrashGuard
{
    private const FATAL = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    private static bool $installed = false;
    private static bool $reported = false;
    /** Output buffers below this level survive the error page (only a test harness raises it). */
    private static int $baseLevel = 0;

    public static function install(): void
    {
        if (self::$installed) return;
        self::$installed = true;
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleException(Throwable $e): void
    {
        self::report($e);
        try {
            Logger::phpLog('Storefront crash: ' . get_debug_type($e) . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        } catch (Throwable) {
            // The incident above is recorded; the page below is still sent.
            Logger::safeWrite('error', 'storefront.crash_log_failed', ['phase' => 'storefront']);
        }
        self::respond();
    }

    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error === null || !in_array($error['type'], self::FATAL, true)) return;
        // After an exhausted memory limit the report and the page need headroom, or they die the same way.
        @ini_set('memory_limit', (string)(memory_get_usage(true) + 32 * 1024 * 1024));
        self::report(new ErrorException('fatal', 0, (int)$error['type'], (string)$error['file'], (int)$error['line']));
        self::respond();
    }

    private static function report(Throwable $e): void
    {
        if (self::$reported) return;
        self::$reported = true;
        IncidentMonitor::report('storefront.crashed', 'storefront', 'critical', ['exception' => $e, 'http_status' => 500]);
    }

    private static function respond(): void
    {
        while (ob_get_level() > self::$baseLevel) @ob_end_clean();
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        try {
            $message = I18n::t('storefront.error.page_failed');
        } catch (Throwable) {
            Logger::phpLog('Storefront crash page: translation unavailable');
            $message = 'The page could not be displayed. Please try again in a moment.';
        }
        echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="robots" content="noindex"><title>500</title></head><body><h1>500</h1><p>'
            . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
    }
}

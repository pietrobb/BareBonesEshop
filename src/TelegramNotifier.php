<?php
declare(strict_types=1);

/**
 * Incident alerts to a Telegram chat (incident_alerts.telegram: bot_token + chat_id), next to the alert e-mail.
 * The text carries only the incident's safe fields (code, phase, severity, count, time, correlation id): no
 * customer data. The bot token is part of the request path only; it never reaches an exception or a log line.
 */
final class TelegramNotifier
{
    private const API = 'https://api.telegram.org';

    /** The configured bot token and chat, or null when Telegram alerts are off or misconfigured. */
    public static function target(array $settings): ?array
    {
        $telegram = (array)($settings['telegram'] ?? []);
        $token = trim((string)($telegram['bot_token'] ?? ''));
        $chat = trim((string)($telegram['chat_id'] ?? ''));
        if ($token === '' && $chat === '') return null;
        if (!preg_match('/^\d{3,20}:[A-Za-z0-9_-]{20,80}$/D', $token) || !preg_match('/^(?:-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/D', $chat)) {
            Logger::safeWrite('error', 'monitoring.telegram_misconfigured', ['phase' => 'notification']);
            return null;
        }
        return ['token' => $token, 'chat_id' => $chat];
    }

    /** @throws RuntimeException with a stable message (never the token) when Telegram does not accept the message */
    public static function send(array $target, string $text): void
    {
        try {
            $result = JsonHttpClient::request(self::API, '/bot' . $target['token'] . '/sendMessage', 'POST', [
                'chat_id' => $target['chat_id'],
                'text' => mb_substr($text, 0, 4000),
                'disable_web_page_preview' => true,
            ], [], 10);
        } catch (Throwable $e) {
            throw new RuntimeException('Telegram notification failed');
        }
        if (($result['ok'] ?? false) !== true) throw new RuntimeException('Telegram notification was not accepted');
    }

    /** Plain text (no parse mode: nothing in the incident can turn into markup). */
    public static function incidentText(array $incident, string $shop): string
    {
        $lines = [
            '[' . ($shop !== '' ? $shop : 'BareBones') . '] ' . strtoupper((string)$incident['severity']) . ' incident',
            'Code: ' . $incident['code'],
            'Phase: ' . $incident['phase'],
            'Store: ' . $incident['store_id'],
            ...((string)($incident['order_number'] ?? '') !== '' ? ['Order: ' . $incident['order_number']] : []),
            ...((string)($incident['awb'] ?? '') !== '' ? ['Parcel: ' . $incident['awb']] : []),
            'Occurrences: ' . $incident['count'],
            'Since: ' . $incident['occurred_at'],
            'Correlation: ' . $incident['correlation_id'],
        ];
        if ((string)($incident['hint'] ?? '') !== '') $lines[] = 'What to do: ' . $incident['hint'];
        return implode("\n", $lines);
    }
}

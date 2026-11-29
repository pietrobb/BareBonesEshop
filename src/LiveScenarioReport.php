<?php
declare(strict_types=1);

/**
 * R64: the result of the post-upgrade browser scenarios (cli/live-scenarios.php) from Playwright's JSON report: failed
 * scenarios with their first error line and screenshots, skipped ones, and the theme contract warnings.
 */
final class LiveScenarioReport
{
    /**
     * @return array{passed: int, skipped: int, failed: list<array{title: string, project: string, error: string, screenshots: list<string>}>,
     *     warnings: list<string>, skips: list<string>}
     */
    public static function summarize(array $results): array
    {
        $summary = ['passed' => 0, 'skipped' => 0, 'failed' => [], 'warnings' => [], 'skips' => []];
        $walk = static function (array $suite, array $path) use (&$walk, &$summary): void {
            $title = (string)($suite['title'] ?? '');
            if ($title !== '' && !str_ends_with($title, '.js')) $path[] = $title;
            foreach ((array)($suite['suites'] ?? []) as $child) if (is_array($child)) $walk($child, $path);
            foreach ((array)($suite['specs'] ?? []) as $spec) {
                if (!is_array($spec)) continue;
                $name = implode(' › ', array_merge($path, [(string)($spec['title'] ?? '')]));
                foreach ((array)($spec['tests'] ?? []) as $test) {
                    if (!is_array($test)) continue;
                    $project = (string)($test['projectName'] ?? '');
                    $result = (array)(end($test['results']) ?: []);
                    $status = (string)($result['status'] ?? ($test['status'] ?? ''));
                    foreach (array_merge((array)($test['annotations'] ?? []), (array)($result['annotations'] ?? [])) as $note) {
                        if (($note['type'] ?? '') === 'theme-contract-warning') $summary['warnings'][] = (string)($note['description'] ?? '');
                        if (($note['type'] ?? '') === 'skip' && $status === 'skipped') $summary['skips'][] = "{$name} [{$project}]: " . (string)($note['description'] ?? '');
                    }
                    if ($status === 'passed') { $summary['passed']++; continue; }
                    if ($status === 'skipped') { $summary['skipped']++; continue; }
                    $error = (string)($result['error']['message'] ?? ($result['errors'][0]['message'] ?? $status));
                    $screenshots = [];
                    foreach ((array)($result['attachments'] ?? []) as $attachment) {
                        if (($attachment['contentType'] ?? '') === 'image/png' && isset($attachment['path'])) $screenshots[] = (string)$attachment['path'];
                    }
                    $summary['failed'][] = ['title' => $name, 'project' => $project, 'error' => self::firstLine($error), 'screenshots' => $screenshots];
                }
            }
        };
        foreach ((array)($results['suites'] ?? []) as $suite) if (is_array($suite)) $walk($suite, []);
        foreach ((array)($results['errors'] ?? []) as $error) {
            $summary['failed'][] = ['title' => 'Playwright', 'project' => '', 'error' => self::firstLine((string)($error['message'] ?? 'error')), 'screenshots' => []];
        }
        $summary['warnings'] = array_values(array_unique($summary['warnings']));
        $summary['skips'] = array_values(array_unique($summary['skips']));
        return $summary;
    }

    public static function markdown(string $url, array $summary): string
    {
        $lines = ['# Browser scenarios: ' . $url, '', gmdate('Y-m-d H:i') . ' UTC — ' . ($summary['failed'] ? 'FAILED' : 'passed')
            . sprintf(' (%d passed, %d failed, %d skipped)', $summary['passed'], count($summary['failed']), $summary['skipped']), ''];
        if ($summary['failed']) {
            $lines[] = '## Failed';
            foreach ($summary['failed'] as $failure) {
                $lines[] = "- **{$failure['title']}**" . ($failure['project'] !== '' ? " [{$failure['project']}]" : '') . ": {$failure['error']}";
                foreach ($failure['screenshots'] as $shot) $lines[] = "  - screenshot: {$shot}";
            }
            $lines[] = '';
        }
        if ($summary['warnings']) {
            $lines[] = '## Theme contract warnings';
            foreach ($summary['warnings'] as $warning) $lines[] = "- {$warning}";
            $lines[] = '';
        }
        if ($summary['skips']) {
            $lines[] = '## Skipped';
            foreach ($summary['skips'] as $skip) $lines[] = "- {$skip}";
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    /** Plain text for Telegram: the shop, and which scenarios failed (test titles and the assertion only). */
    public static function telegram(string $url, array $summary): string
    {
        $lines = ['[' . ((string)parse_url($url, PHP_URL_HOST) ?: 'shop') . '] browser scenarios FAILED: ' . count($summary['failed']), $url];
        foreach (array_slice($summary['failed'], 0, 8) as $failure) {
            $lines[] = '- ' . $failure['title'] . ($failure['project'] !== '' ? " [{$failure['project']}]" : '') . ': ' . mb_substr($failure['error'], 0, 160);
        }
        return implode("\n", $lines);
    }

    /**
     * Alert on failed scenarios: the shop's own channels first (cli/monitor.php --scenarios-failed, locally or over
     * ssh), then Telegram directly unless the shop confirmed it delivered on Telegram itself. Only the monitor's
     * "delivered=" line counts — R64 capability review: was its exit code, which is 2 on any critical status and on
     * its own crash, so a shop whose upgrade broke the database or the queue skipped the direct Telegram and nobody
     * was alerted. Returns the channels that took the alert and the lines to print.
     *
     * @param array{bot_token: string, chat_id: string} $telegram
     * @return array{channels: list<string>, lines: list<string>}
     */
    public static function alert(string $url, array $summary, string $alertShop, string $alertSsh, array $telegram): array
    {
        $channels = [];
        $lines = [];
        if ($alertShop !== '') {
            $monitor = [$alertSsh === '' ? PHP_BINARY : 'php', rtrim($alertShop, '/\\') . '/cli/monitor.php', '--scenarios-failed=' . count($summary['failed'])];
            if ($alertSsh !== '') $monitor = ['ssh', '-o', 'BatchMode=yes', $alertSsh, implode(' ', array_map('escapeshellarg', $monitor))];
            $process = proc_open($monitor, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($process)) {
                fclose($pipes[0]);
                stream_get_contents($pipes[1]);
                $errors = (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                if (preg_match('/^deploy\.scenarios_failed delivered=((?:mail|telegram)(?:,(?:mail|telegram))?)\r?$/m', $errors, $m)) $channels = explode(',', $m[1]);
            }
            $lines[] = $channels !== [] ? 'Alert delivered by the shop: ' . implode(', ', $channels) . '.' : 'The shop did not deliver the alert.';
        }
        if ($telegram['bot_token'] !== '' || $telegram['chat_id'] !== '') {
            $target = TelegramNotifier::target(['telegram' => $telegram]);
            try {
                if ($target === null) throw new RuntimeException('Telegram bot token or chat id is malformed');
                if (!in_array('telegram', $channels, true)) {
                    TelegramNotifier::send($target, self::telegram($url, $summary));
                    $channels[] = 'telegram';
                    $lines[] = 'Telegram alert sent.';
                }
            } catch (Throwable $e) {
                $lines[] = 'Telegram alert failed: ' . $e->getMessage();
            }
        }
        if ($channels === []) $lines[] = 'NO ALERT WAS DELIVERED: tell the merchant yourself (report above).';
        return ['channels' => $channels, 'lines' => $lines];
    }

    private static function firstLine(string $message): string
    {
        // Playwright colours its messages for a terminal.
        $plain = (string)preg_replace('/\e\[[0-9;]*m/', '', $message);
        foreach (preg_split('/\R/', $plain) ?: [] as $line) {
            if (trim($line) !== '') return mb_substr(trim($line), 0, 300);
        }
        return 'failed';
    }
}

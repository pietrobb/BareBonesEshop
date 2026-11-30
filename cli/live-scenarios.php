<?php
require_once __DIR__ . '/cli-only.php';
/**
 * R64: post-upgrade browser scenarios against a deployed shop — staging or live — with its own theme and data
 * (tests/live, Playwright: desktop Chromium and WebKit on an iPhone). Catalog, product page, add-to-cart with every
 * cart counter refreshed without a reload, cart, checkout page, checkout up to the payment gateway (synthetic order,
 * only with the token), search, account, language versions, sitemap; the theme's contract with the core scripts.
 * A JavaScript or console error, a CSP violation or a 5xx on the shop fails the scenario. Nothing is rolled back: a
 * failure writes a report with screenshots and alerts the merchant (e-mail and Telegram through the shop's own
 * IncidentMonitor, and/or Telegram directly from here).
 *
 * Usage:
 *   php cli/live-scenarios.php --url=https://shop.example[/test] [--project=chromium-desktop|webkit-iphone]
 *       [--product=/product/slug] [--category=/category/slug] [--search=term] [--report-dir=DIR]
 *       [--alert-shop=/path/to/shop [--alert-ssh=user@host]]
 * Environment (secrets are never read from the command line):
 *   BAREBONES_SYNTHETIC_TOKEN  the shop's monitoring.synthetic_token: enables the checkout-to-gateway scenario
 *   LIVE_BASIC_AUTH            user:password of a password-protected staging
 *   LIVE_ACCOUNT_EMAIL, LIVE_ACCOUNT_PASSWORD   a test customer account to sign in with
 *   BBE_ALERT_TELEGRAM_BOT_TOKEN, BBE_ALERT_TELEGRAM_CHAT_ID   Telegram directly (also when the shop cannot alert)
 *   LIVE_TRACE=1               keep a Playwright trace of each failure (it holds the passwords, token and cookies)
 * The report goes to <private_runtime_dir>/live-reports/<time>-<random>/ (0700), never under the shop or the web root.
 * Exit: 0 all scenarios passed, 1 a scenario failed, 2 usage/configuration error.
 */
require_once __DIR__ . '/../src/autoload.php';

$options = cli_long_options($argv ?? [], ['url:', 'project:', 'product:', 'category:', 'search:', 'report-dir:', 'alert-shop:', 'alert-ssh:']);
$url = rtrim((string)($options['url'] ?? ''), '/');
if (!preg_match('#^https?://[^/?\#\s]+(/[^?\#\s]*)?$#i', $url)) {
    fwrite(STDERR, "Usage: php cli/live-scenarios.php --url=https://shop.example [--alert-shop=/path/to/shop] (see the file header)\n");
    exit(2);
}
$project = (string)($options['project'] ?? '');
if ($project !== '' && !in_array($project, ['chromium-desktop', 'webkit-iphone'], true)) {
    fwrite(STDERR, "--project must be chromium-desktop or webkit-iphone\n");
    exit(2);
}
// The shop path and host go into a remote shell command line: plain path and host characters only.
$alertShop = (string)($options['alert-shop'] ?? '');
$alertSsh = (string)($options['alert-ssh'] ?? '');
if (($alertShop !== '' && !preg_match('#^[A-Za-z0-9._/~:\\\\-]{1,300}$#D', $alertShop)) || ($alertSsh !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}@[A-Za-z0-9.-]{1,253}$/D', $alertSsh))
    || ($alertSsh !== '' && $alertShop === '')) {
    fwrite(STDERR, "--alert-shop must be a plain path; --alert-ssh=user@host needs --alert-shop\n");
    exit(2);
}
$token = (string)(getenv('BAREBONES_SYNTHETIC_TOKEN') ?: '');
if ($token !== '' && strlen($token) < 32) {
    fwrite(STDERR, "BAREBONES_SYNTHETIC_TOKEN is shorter than 32 characters: the shop would not treat the checkout as synthetic\n");
    exit(2);
}
$root = dirname(__DIR__);
// R66 (review 26, high 2): the report holds the staging password, the token and cookies: never under the web root, 0700.
$shopConfigFile = AppConfig::path($root);
$shopConfig = is_file($shopConfigFile) ? (static fn(string $f): mixed => require $f)($shopConfigFile) : null;
umask(0077);
try {
    $reportDir = LiveScenarioReport::reportDir($root, isset($options['report-dir']) && $options['report-dir'] !== false ? (string)$options['report-dir'] : null,
        is_array($shopConfig) ? $shopConfig : null);
    LiveScenarioReport::createReportDir($reportDir);
} catch (InvalidArgumentException|RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
$reportDir = (string)realpath($reportDir);
$trace = getenv('LIVE_TRACE') === '1';
$cli = $root . '/node_modules/@playwright/test/cli.js';
if (!is_file($cli)) {
    fwrite(STDERR, "Playwright is not installed: run npm ci && npx playwright install chromium webkit\n");
    exit(2);
}

$env = getenv();
unset($env['LIVE_SYNTHETIC_TOKEN']);
$env = array_merge($env, ['LIVE_BASE_URL' => $url, 'LIVE_REPORT_DIR' => $reportDir, 'LIVE_TRACE' => $trace ? '1' : '0']);
if ($token !== '') $env['LIVE_SYNTHETIC_TOKEN'] = $token;
foreach (['product' => 'LIVE_PRODUCT_PATH', 'category' => 'LIVE_CATEGORY_PATH', 'search' => 'LIVE_SEARCH_TERM'] as $option => $name) {
    if (isset($options[$option]) && $options[$option] !== false) $env[$name] = (string)$options[$option];
}
$command = ['node', $cli, 'test', '-c', $root . '/tests/live/playwright.config.js'];
if ($project !== '') array_push($command, '--project', $project);
echo "Browser scenarios against {$url}" . ($token === '' ? ' (no synthetic token: the checkout is not submitted)' : '') . "\n";
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $root, $env);
if (!is_resource($process)) {
    fwrite(STDERR, "Playwright could not be started\n");
    exit(2);
}
fclose($pipes[0]);
$playwrightExit = proc_close($process);
$basicAuth = (string)(getenv('LIVE_BASIC_AUTH') ?: '');
LiveScenarioReport::redact($reportDir, [$token, $basicAuth, explode(':', $basicAuth, 2)[1] ?? '',
    (string)(getenv('LIVE_ACCOUNT_PASSWORD') ?: '')]);
if ($trace) fwrite(STDERR, "LIVE_TRACE=1: the Playwright traces in {$reportDir} hold the staging password, the token and session cookies; delete them when done\n");

$results = is_file($reportDir . '/results.json') ? json_decode((string)file_get_contents($reportDir . '/results.json'), true) : null;
$summary = LiveScenarioReport::summarize(is_array($results) ? $results : []);
if (!is_array($results)) $summary['failed'][] = ['title' => 'Playwright run', 'project' => '', 'error' => "no results (exit {$playwrightExit})", 'screenshots' => []];
file_put_contents($reportDir . '/report.md', LiveScenarioReport::markdown($url, $summary));
$failed = count($summary['failed']);
echo sprintf("\n%d passed, %d failed, %d skipped, %d theme contract warnings. Report: %s\n",
    $summary['passed'], $failed, $summary['skipped'], count($summary['warnings']), $reportDir . DIRECTORY_SEPARATOR . 'report.md');
if ($failed === 0) exit(0);

// Alert: the shop's own channels (e-mail + Telegram), Telegram directly unless the shop confirmed it (LiveScenarioReport::alert).
$alert = LiveScenarioReport::alert($url, $summary, $alertShop, $alertSsh,
    ['bot_token' => (string)(getenv('BBE_ALERT_TELEGRAM_BOT_TOKEN') ?: ''), 'chat_id' => (string)(getenv('BBE_ALERT_TELEGRAM_CHAT_ID') ?: '')]);
foreach ($alert['lines'] as $line) fwrite($alert['channels'] === [] || str_starts_with($line, 'Telegram alert failed') ? STDERR : STDOUT, $line . "\n");
exit(1);

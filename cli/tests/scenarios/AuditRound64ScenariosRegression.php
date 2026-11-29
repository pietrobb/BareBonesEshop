<?php

// R64: post-upgrade browser scenarios against a deployed shop (cli/live-scenarios.php, tests/live). The Playwright
// specs need a real shop and run outside this suite; here: the report the runner writes and alerts with, its input
// checks (a host and a path go into an ssh command line), the shop-side alert, and the scenario contract itself.

$r64cResults = [
    'suites' => [[
        'title' => 'shop.spec.js',
        'specs' => [
            ['title' => 'product detail page', 'tests' => [
                ['projectName' => 'chromium-desktop', 'annotations' => [['type' => 'theme-contract-warning', 'description' => 'product page: [data-product-price]']],
                    'results' => [['status' => 'passed']]],
                ['projectName' => 'webkit-iphone', 'annotations' => [['type' => 'theme-contract-warning', 'description' => 'product page: [data-product-price]']],
                    'results' => [['status' => 'passed']]],
            ]],
            ['title' => 'add to cart refreshes every cart counter without a reload', 'tests' => [
                ['projectName' => 'webkit-iphone', 'results' => [['status' => 'failed',
                    'error' => ['message' => "\e[31mError: cart link 2 shows the count\e[39m\n\nExpected substring: \"1\"\nReceived string: \"Košík\""],
                    'attachments' => [['name' => 'screenshot', 'contentType' => 'image/png', 'path' => '/tmp/r64/test-failed-1.png'],
                        ['name' => 'trace', 'contentType' => 'application/zip', 'path' => '/tmp/r64/trace.zip']]]]],
            ]],
            ['title' => 'checkout reaches the payment gateway (synthetic order)', 'tests' => [
                ['projectName' => 'chromium-desktop', 'annotations' => [['type' => 'skip', 'description' => 'LIVE_SYNTHETIC_TOKEN not set']],
                    'results' => [['status' => 'skipped']]],
            ]],
        ],
        'suites' => [['title' => 'nested', 'specs' => [['title' => 'search', 'tests' => [
            ['projectName' => 'chromium-desktop', 'results' => [['status' => 'timedOut', 'errors' => [['message' => "Test timeout of 60000ms exceeded."]]]]],
        ]]]]],
    ]],
    'errors' => [],
];
$r64cSummary = LiveScenarioReport::summarize($r64cResults);
assert_equals([2, 1, 2], [$r64cSummary['passed'], $r64cSummary['skipped'], count($r64cSummary['failed'])], 'R64 scenarios: passed, skipped and failed (a timeout fails) are counted');
$r64cFailed = array_column($r64cSummary['failed'], null, 'title');
$r64cCart = $r64cFailed['add to cart refreshes every cart counter without a reload'] ?? ['error' => '', 'screenshots' => []];
assert_equals('Error: cart link 2 shows the count', $r64cCart['error'], 'R64 scenarios: a failure keeps its first line, without terminal colours');
assert_equals(['/tmp/r64/test-failed-1.png'], $r64cCart['screenshots'], 'R64 scenarios: the screenshot of a failure is in the report (not the trace)');
assert_equals('Test timeout of 60000ms exceeded.', $r64cFailed['nested › search']['error'] ?? null, 'R64 scenarios: a scenario in a describe block is named with it');
assert_equals(['product page: [data-product-price]'], $r64cSummary['warnings'], 'R64 scenarios: a theme contract warning is listed once for both browsers');
$r64cMd = LiveScenarioReport::markdown('https://shop.example/test', $r64cSummary);
assert_true(str_contains($r64cMd, 'FAILED (2 passed, 2 failed, 1 skipped)') && str_contains($r64cMd, '**add to cart refreshes every cart counter without a reload** [webkit-iphone]')
    && str_contains($r64cMd, 'screenshot: /tmp/r64/test-failed-1.png') && str_contains($r64cMd, '## Theme contract warnings') && str_contains($r64cMd, 'LIVE_SYNTHETIC_TOKEN not set'),
    "R64 scenarios: the report names the failures, screenshots, warnings and skips\n{$r64cMd}");
$r64cTelegram = LiveScenarioReport::telegram('https://shop.example/test', $r64cSummary);
assert_true(str_starts_with($r64cTelegram, '[shop.example] browser scenarios FAILED: 2') && str_contains($r64cTelegram, 'cart link 2 shows the count'),
    "R64 scenarios: the Telegram alert names the shop and the failed scenarios\n{$r64cTelegram}");
$r64cMany = ['passed' => 0, 'skipped' => 0, 'warnings' => [], 'skips' => [], 'failed' => array_fill(0, 20, ['title' => 't', 'project' => '', 'error' => str_repeat('e', 500), 'screenshots' => []])];
assert_true(count(explode("\n", LiveScenarioReport::telegram('https://shop.example', $r64cMany))) === 10 && mb_strlen(LiveScenarioReport::telegram('https://shop.example', $r64cMany)) < 4000,
    'R64 scenarios: a long failure list is cut for Telegram');
$r64cBroken = LiveScenarioReport::summarize(['errors' => [['message' => "Error: LIVE_BASE_URL is required\n    at support.js:7"]]]);
assert_equals('Error: LIVE_BASE_URL is required', $r64cBroken['failed'][0]['error'] ?? null, 'R64 scenarios: a run that cannot start (config error) is a failure');

// The runner refuses what would run anything else: a host or a path with shell characters (they go into ssh's command
// line), a short synthetic token (the shop would take the checkout as a real order), a bad URL.
$r64cRun = static function (array $args, array $env = []): array {
    $proc = proc_open([PHP_BINARY, TEST_CLI_DIR . '/live-scenarios.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), $output];
};
foreach ([
    'no URL' => [[], []],
    'a URL with a query' => [['--url=https://shop.example/?x=1'], []],
    'an ssh host with a command' => [['--url=https://shop.example', '--alert-shop=/srv/shop', '--alert-ssh=u@h;touch /tmp/x'], []],
    'a shop path with a command' => [['--url=https://shop.example', '--alert-shop=/srv/shop$(id)'], []],
    'ssh without a shop path' => [['--url=https://shop.example', '--alert-ssh=u@host'], []],
    'an unknown browser project' => [['--url=https://shop.example', '--project=firefox'], []],
    'a short synthetic token' => [['--url=https://shop.example'], ['BAREBONES_SYNTHETIC_TOKEN' => 'short']],
] as $r64cCase => [$r64cArgs, $r64cEnv]) {
    [$r64cCode, $r64cOut] = $r64cRun($r64cArgs, $r64cEnv);
    assert_equals(2, $r64cCode, "R64 scenarios: the runner refuses {$r64cCase}\n{$r64cOut}");
}

// The shop records the alert as a critical incident: e-mail and Telegram through its own channels (no rollback).
$r64cMonitor = (string)file_get_contents(TEST_CLI_DIR . '/monitor.php');
assert_true(str_contains($r64cMonitor, "IncidentMonitor::report('deploy.scenarios_failed', 'deploy', 'critical', ['count' => (int)\$m[1]])"),
    'R64 scenarios: cli/monitor.php --scenarios-failed=N reports a critical incident with the count');
$r64cBefore = (int)Db::get()->query("SELECT COUNT(*) FROM operational_incidents WHERE code = 'deploy.scenarios_failed'")->fetchColumn();
$r64cMon = static function (string $arg): void {
    $proc = proc_open([PHP_BINARY, TEST_CLI_DIR . '/monitor.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, getenv());
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
};
$r64cMon('--scenarios-failed=0');
$r64cMon('--scenarios-failed=abc');
$r64cMon('--scenarios-failed=3');
// The children wrote this suite's SQLite database. A statement an earlier scenario left unfinished keeps the suite's
// connection on its old WAL snapshot, and its next write would then fail with "database is locked" (the whole suite
// aborted in the next scenario): end those reads first (as CustomersOperationsScenario does before its migration).
foreach ($GLOBALS as $r64cOpenStatement) if ($r64cOpenStatement instanceof PDOStatement) $r64cOpenStatement->closeCursor();
$r64cRows = Db::get()->query("SELECT severity, phase, context_json FROM operational_incidents WHERE code = 'deploy.scenarios_failed' ORDER BY occurred_at")->fetchAll(PDO::FETCH_ASSOC);
// Only when the child process sees this suite's database (it reads the deployment config).
if (count($r64cRows) > $r64cBefore) {
    assert_equals(1, count($r64cRows) - $r64cBefore, 'R64 scenarios: only a positive count records an incident');
    $r64cLast = end($r64cRows);
    assert_equals(['critical', 'deploy', ['count' => 3]], [$r64cLast['severity'], $r64cLast['phase'], json_decode($r64cLast['context_json'], true)],
        'R64 scenarios: the incident is critical (alerted at once) and carries the failure count');
}

// R64 capability review: the runner counts the alert as delivered only on the monitor's "delivered=" line, set after
// the shop really sent it now (not queued for a worker that the upgrade may have broken). Was: monitor.php's exit code
// 0/2, which is 2 on any critical status and on its own crash, so a shop with a broken database or queue printed
// "Alert recorded by the shop", the direct Telegram was skipped and nobody was alerted.
assert_true(str_contains($r64cMonitor, "IncidentMonitor::deliverNow('deploy.scenarios_failed', 'deploy')") && str_contains($r64cMonitor, "'deploy.scenarios_failed delivered='"),
    'R64 scenarios: cli/monitor.php delivers the scenario alert at once and says on which channels');
assert_equals([], IncidentMonitor::deliverNow('deploy.never_reported', 'deploy'), 'R64 scenarios: an incident that was not recorded and queued is not reported as delivered');
$r64cShops = sys_get_temp_dir() . '/barebones-r64-alert-' . getmypid() . '-' . bin2hex(random_bytes(4));
$r64cSent = [];
JsonHttpClient::setFixtureTransport(static function (string $method, string $url, string $body) use (&$r64cSent): array {
    $r64cSent[] = json_decode($body, true);
    return ['status' => 200, 'body' => '{"ok":true}', 'headers' => []];
});
$r64cTg = ['bot_token' => '123456789:AAbbCCddEEffGGhhIIjjKKllMMnn', 'chat_id' => '-1001234567890'];
$r64cFailures = ['passed' => 3, 'skipped' => 0, 'warnings' => [], 'skips' => [], 'failed' => [['title' => 'add to cart', 'project' => 'chromium-desktop', 'error' => 'boom', 'screenshots' => []]]];
foreach ([
    // A shop whose database broke in the upgrade: the monitor crashes (exit 2, as a critical status would).
    'the monitor crashes' => ['fwrite(STDERR, "monitoring.collection_failed\n"); exit(2);', [], true],
    'the shop recorded nothing' => ['fwrite(STDERR, "deploy.scenarios_failed delivered=none\n"); exit(2);', [], true],
    'the shop sent only the e-mail' => ['fwrite(STDERR, "deploy.scenarios_failed delivered=mail\n"); exit(2);', ['mail', 'telegram'], false],
    'the shop sent e-mail and Telegram' => ['fwrite(STDERR, "deploy.scenarios_failed delivered=mail,telegram\n"); exit(2);', ['mail', 'telegram'], false],
] as $r64cCase => [$r64cScript, $r64cChannels, $r64cNone]) {
    $r64cShop = $r64cShops . '/' . md5($r64cCase);
    mkdir($r64cShop . '/cli', 0777, true);
    file_put_contents($r64cShop . '/cli/monitor.php', '<?php ' . $r64cScript);
    $r64cSent = [];
    $r64cAlert = LiveScenarioReport::alert('https://shop.example', $r64cFailures, $r64cShop, '', $r64cTg);
    $r64cDirect = $r64cCase !== 'the shop sent e-mail and Telegram';
    assert_equals([$r64cDirect ? 1 : 0, $r64cChannels === [] ? ['telegram'] : $r64cChannels], [count($r64cSent), $r64cAlert['channels']],
        "R64 scenarios: {$r64cCase} — the direct Telegram " . ($r64cDirect ? 'goes out' : 'is not sent twice') . "\n" . implode("\n", $r64cAlert['lines']));
    if ($r64cNone) assert_true(in_array('The shop did not deliver the alert.', $r64cAlert['lines'], true), "R64 scenarios: {$r64cCase} — the runner does not claim the shop alerted");
}
JsonHttpClient::setFixtureTransport(static fn(): array => throw new RuntimeException('down'));
$r64cAlert = LiveScenarioReport::alert('https://shop.example', $r64cFailures, $r64cShops . '/' . md5('the monitor crashes'), '', $r64cTg);
assert_true($r64cAlert['channels'] === [] && in_array('NO ALERT WAS DELIVERED: tell the merchant yourself (report above).', $r64cAlert['lines'], true),
    "R64 scenarios: with the shop broken and Telegram down the runner says loudly that nobody was alerted\n" . implode("\n", $r64cAlert['lines']));
JsonHttpClient::setFixtureTransport(null);
foreach (glob($r64cShops . '/*/cli/monitor.php') ?: [] as $r64cFile) {
    unlink($r64cFile);
    rmdir(dirname($r64cFile));
    rmdir(dirname($r64cFile, 2));
}
@rmdir($r64cShops);

// The scenarios: every customer path the operator named, both browsers, failures on errors, the token kept on the shop.
$r64cSpec = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/tests/live/shop.spec.js');
$r64cSupport = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/tests/live/support.js');
$r64cConfig = (string)file_get_contents(dirname(TEST_CLI_DIR) . '/tests/live/playwright.config.js');
foreach (['home page and catalog', 'product detail page', 'add to cart refreshes every cart counter without a reload', 'cart page lists the product',
    'checkout page fits the core checkout script', 'checkout reaches the payment gateway (synthetic order)', 'search finds the product',
    'account sign-in page', 'every language version answers', 'sitemap and robots answer'] as $r64cTitle) {
    assert_true(str_contains($r64cSpec, "test('{$r64cTitle}"), "R64 scenarios: tests/live has the scenario \"{$r64cTitle}\"");
}
assert_true(str_contains($r64cSpec, "test.skip(syntheticToken.length < 32"), 'R64 scenarios: without the synthetic token the checkout is never submitted (a real order)');
assert_true(str_contains($r64cSpec, "icons.nth(i), `cart link \${i + 1} shows the count`"), 'R64 scenarios: every cart link must show the new count (the Aeon bug)');
assert_true(str_contains($r64cSupport, "page.on('pageerror'") && str_contains($r64cSupport, "message.type() !== 'error'") && str_contains($r64cSupport, 'response.status() >= 500')
    && str_contains($r64cSupport, 'securitypolicyviolation'), 'R64 scenarios: a script error, console error, 5xx or CSP violation on the shop fails a scenario');
assert_true(str_contains($r64cSupport, "if (!onShop(request.url())) return route.continue();"), 'R64 scenarios: the synthetic token goes to the shop only, never to the gateway');
assert_true(str_contains($r64cConfig, "devices['Desktop Chrome']") && str_contains($r64cConfig, "devices['iPhone 13']") && str_contains($r64cConfig, "screenshot: 'only-on-failure'"),
    'R64 scenarios: desktop Chromium and WebKit on an iPhone, with screenshots of failures');

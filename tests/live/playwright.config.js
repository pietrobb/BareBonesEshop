const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { defineConfig, devices } = require('@playwright/test');

// R64: post-upgrade browser scenarios against a deployed shop (cli/live-scenarios.php). No local server: the
// shop under LIVE_BASE_URL is tested as it is, with its theme, extensions and data.
// R66: cli/live-scenarios.php passes a private 0700 directory; never one under the shop (it may be served).
const reportDir = process.env.LIVE_REPORT_DIR || fs.mkdtempSync(path.join(os.tmpdir(), 'bbe-live-report-'));
const auth = process.env.LIVE_BASIC_AUTH || '';
const separator = auth.indexOf(':');
const httpCredentials = separator > 0 ? { username: auth.slice(0, separator), password: auth.slice(separator + 1) } : undefined;

module.exports = defineConfig({
  testDir: __dirname,
  // One customer at a time: a live shop is not a load test.
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  outputDir: path.join(reportDir, 'artifacts'),
  reporter: [['list'], ['json', { outputFile: path.join(reportDir, 'results.json') }]],
  use: {
    baseURL: process.env.LIVE_BASE_URL,
    httpCredentials,
    screenshot: 'only-on-failure',
    // A trace records every request header (the staging Basic password, the synthetic token, cookies) and typed
    // password: only on request (LIVE_TRACE=1), never by default.
    trace: process.env.LIVE_TRACE === '1' ? 'retain-on-failure' : 'off',
  },
  projects: [
    { name: 'chromium-desktop', use: { ...devices['Desktop Chrome'] } },
    { name: 'webkit-iphone', use: { ...devices['iPhone 13'] } },
  ],
});

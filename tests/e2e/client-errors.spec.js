const { execFileSync } = require('node:child_process');
const { test, expect } = require('./support');

// R64: an error in one of the shop's own scripts is reported from the customer's browser (file and line only),
// so a page a theme broke after an upgrade reaches the merchant's alerts. Foreign scripts are not reported.

test.beforeEach(() => {
  execFileSync('php', ['tests/e2e/reset-rate-limits.php'], { cwd: process.cwd(), encoding: 'utf8' });
});

const isReport = request => request.method() === 'POST'
  && new URL(request.url()).pathname === '/api/v1/storefront/client_error';

const incidents = () => JSON.parse(execFileSync('php', ['tests/e2e/order-facts.php', '--incidents=storefront.js_error'], { cwd: process.cwd(), encoding: 'utf8' }));

test('a shop-script error is reported without its message, a foreign one is not', async ({ page }) => {
  const before = incidents();
  const reports = [];
  page.on('request', request => { if (isReport(request)) reports.push(request); });
  await page.goto('/');
  await expect(page.locator('.cart-icon').first()).toBeAttached();

  const accepted = page.waitForResponse(response => isReport(response.request()));
  await page.evaluate(() => {
    window.dispatchEvent(new ErrorEvent('error', {
      message: 'Jana Novakova jana@example.test', lineno: 42, colno: 7,
      filename: `${window.location.origin}/themes/default/assets/storefront.js?v=1`,
    }));
    window.dispatchEvent(new ErrorEvent('error', { message: 'foreign', lineno: 3, filename: 'https://cdn.example.net/widget.js' }));
    window.dispatchEvent(new ErrorEvent('error', { message: 'add-on', lineno: 3, filename: 'chrome-extension://abc/content.js' }));
  });
  expect((await accepted).status()).toBe(202);
  await page.waitForTimeout(500);
  expect(reports).toHaveLength(1);
  // The server kept the file and line only (a beacon body is not readable from Playwright in every engine).
  const after = incidents();
  expect(after.length).toBe(before.length + 1);
  expect(after[0]).toEqual({ location: 'storefront.js:42' });
});

test('one page reports at most three errors', async ({ page }) => {
  const reports = [];
  page.on('request', request => { if (isReport(request)) reports.push(request); });
  await page.goto('/');
  await expect(page.locator('.cart-icon').first()).toBeAttached();
  await page.evaluate(() => {
    for (let line = 1; line <= 6; line++) {
      window.dispatchEvent(new ErrorEvent('error', { message: 'loop', lineno: line, filename: `${window.location.origin}/themes/default/assets/storefront.js` }));
    }
  });
  await page.waitForTimeout(1000);
  expect(reports).toHaveLength(3);
});

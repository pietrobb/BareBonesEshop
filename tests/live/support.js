const base = require('@playwright/test');
const { expect } = base;

// R64: browser scenarios against a deployed shop (staging or live) with its own theme and data, after every
// upgrade. Run by cli/live-scenarios.php; see docs/OPERATIONS_RUNBOOK.md "Post-upgrade browser scenarios".
const shopBase = (() => {
  const raw = process.env.LIVE_BASE_URL || '';
  if (!/^https?:\/\//i.test(raw)) throw new Error('LIVE_BASE_URL (https://shop.example or https://shop.example/test) is required');
  return new URL(raw.replace(/\/*$/, '/'));
})();
const shopOrigin = shopBase.origin;
const syntheticToken = process.env.LIVE_SYNTHETIC_TOKEN || '';

/** Absolute URL under the shop base (keeps a /test prefix): shopUrl('?page=cart'). */
function shopUrl(path = '') {
  return new URL(String(path).replace(/^\/+/, ''), shopBase).toString();
}

function onShop(url) {
  try { return new URL(url).origin === shopOrigin; } catch { return false; }
}

// Anything the customer would hit counts as a failure: a script error, a console error, a CSP violation or a
// 5xx/failed request on the shop's own origin. A hosted payment page (another origin) is not ours to judge.
const test = base.test.extend({
  shopProblems: [async ({ page }, use, testInfo) => {
    const problems = [];
    await page.exposeBinding('__bbeLiveCsp', (_source, text, documentURI) => {
      if (onShop(documentURI)) problems.push(`CSP: ${text}`);
    });
    await page.addInitScript(() => {
      document.addEventListener('securitypolicyviolation', (event) => {
        window.__bbeLiveCsp(`${event.violatedDirective} blocked ${event.blockedURI}`, event.documentURI);
      });
    });
    page.on('pageerror', (error) => { if (onShop(page.url())) problems.push(`JavaScript error: ${error.message}`); });
    page.on('console', (message) => {
      if (message.type() !== 'error') return;
      const where = message.location().url || page.url();
      if (onShop(where) || onShop(page.url())) problems.push(`Console error: ${message.text()} (${where})`);
    });
    page.on('response', (response) => {
      if (response.status() >= 500 && onShop(response.url())) problems.push(`HTTP ${response.status()}: ${response.url()}`);
    });
    page.on('requestfailed', (request) => {
      const failure = request.failure()?.errorText || '';
      // A navigation that replaces the document aborts its pending requests: not a shop failure.
      if (onShop(request.url()) && !/ERR_ABORTED|cancelled|NS_BINDING_ABORTED|Load request cancelled/i.test(failure)) {
        problems.push(`Request failed: ${request.url()} (${failure})`);
      }
    });
    // The synthetic token goes to the shop's own origin only, never to the payment gateway or a CDN.
    if (syntheticToken !== '') {
      await page.route('**/*', (route) => {
        const request = route.request();
        if (!onShop(request.url())) return route.continue();
        return route.continue({ headers: { ...request.headers(), 'x-barebones-synthetic': syntheticToken } });
      });
    }
    await use(problems);
    if (problems.length) await testInfo.attach('shop-problems.txt', { body: problems.join('\n'), contentType: 'text/plain' });
    expect(problems, `errors on the shop while the scenario ran: ${problems.slice(0, 3).join(' | ')}`).toEqual([]);
  }, { auto: true }],
});

/** Theme contract findings: required ones fail the test, optional ones are annotated as warnings. */
function contract(testInfo, findings) {
  const missing = findings.filter((f) => !f.ok);
  for (const f of missing.filter((m) => !m.required)) testInfo.annotations.push({ type: 'theme-contract-warning', description: f.what });
  const required = missing.filter((m) => m.required).map((m) => m.what);
  expect(required, `theme contract (the core storefront.js and checkout need it): ${required.join('; ')}`).toEqual([]);
}

async function dismissConsent(page) {
  for (const selector of ['#cc-reject', '#cc-accept']) {
    const button = page.locator(selector);
    if (await button.isVisible().catch(() => false)) {
      await button.click();
      return;
    }
  }
}

/** Every element a theme may show the cart count in (core storefront.js refreshes all of them). */
const CART_COUNTERS = '.cart-icon, .cart-badge:not([data-cart-badge]), [data-cart-count]';

module.exports = { test, expect, shopUrl, shopOrigin, onShop, syntheticToken, contract, dismissConsent, CART_COUNTERS };

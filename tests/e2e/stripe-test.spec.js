// @ts-check
// Layer 3 of the checkout critical path (P0 2026-10-13): the real Stripe Checkout in TEST mode.
// The mock gateway proves the browser may leave the shop; this proves the real adapter creates a
// real session and the customer's browser lands on checkout.stripe.com. Runs only with
// E2E_STRIPE_TEST_SECRET_KEY=sk_test_... or a restricted rk_test_... (prepare.php + seed.php add the
// "card_stripe_test" method). A restricted key needs write access to Checkout Sessions.
const { execFileSync } = require('node:child_process');
const { test, expect, state } = require('./support');

const STRIPE = 'https://checkout.stripe.com';

test.beforeEach(() => {
  execFileSync('php', ['tests/e2e/reset-rate-limits.php'], { cwd: process.cwd(), encoding: 'utf8' });
});

test('HTML card checkout opens a real Stripe test-mode Checkout session', async ({ page, cspViolations }, testInfo) => {
  test.skip(!state.stripe_test, 'Set E2E_STRIPE_TEST_SECRET_KEY=sk_test_... or rk_test_... before tests/e2e/prepare.php and seed.php');
  await page.goto('/');
  const rejectConsent = page.locator('#cc-reject');
  if (await rejectConsent.isVisible()) await rejectConsent.click();
  await page.locator('[data-storefront-action="cart-add"]').first().click();
  await expect(page.locator('.cart-badge')).toHaveText(/^[1-9]/);

  await page.goto('/?page=checkout');
  await page.locator('input[name="name"]').fill('Stripe Test Customer');
  await page.locator('input[name="email"]').fill('stripe-test-e2e@example.test');
  await page.locator('input[name="phone"]').fill('+421900000013');
  await page.locator('input[name="street"]').fill('Gateway 3');
  await page.locator('input[name="city"]').fill('Bratislava');
  await page.locator('input[name="zip"]').fill('81101');
  await page.locator('input[name="payment"][value="card_stripe_test"]').check();

  await Promise.all([
    page.waitForURL(url => url.origin === STRIPE, { timeout: 30_000 }),
    page.locator('form.checkout-form button.btn-checkout').click(),
  ]);
  // Every engine, iPhone Safari (WebKit) above all — the client that could not pay in 1.9.0: the browser
  // landed on a real test-mode session and the shop's own CSP blocked nothing on the way.
  expect(page.url()).toMatch(/^https:\/\/checkout\.stripe\.com\/[a-z]\/pay\/cs_test_/);
  expect(cspViolations, 'Content-Security-Policy violations on shop documents').toEqual([]);
  if (testInfo.project.name === 'webkit-iphone') {
    // Playwright's Linux WebKit build trips over Stripe's own CSP and Stripe shows "Something went wrong";
    // that page is Stripe's, not the shop's, so rendering is asserted in Chromium and Firefox only.
    testInfo.annotations.push({ type: 'stripe-render-not-asserted', description: 'Stripe hosted page does not render in Playwright WebKit (Stripe CSP); redirect + shop CSP asserted above' });
    return;
  }
  // Stripe rendered its hosted page with the order's EUR amount, not an error page. With Adaptive Pricing Stripe
  // shows a US runner the amount in dollars and puts the EUR amount in its currency picker, which is an iframe.
  await expect.poll(async () => {
    for (const frame of page.frames()) {
      const text = await frame.locator('body').innerText({ timeout: 1_000 }).catch(() => '');
      if (/€|EUR/.test(text)) return true;
    }
    return false;
  }, { timeout: 30_000, message: 'Stripe hosted page (or its currency picker) shows the EUR amount' }).toBe(true);
});

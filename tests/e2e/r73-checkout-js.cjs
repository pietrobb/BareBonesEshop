// Run by AuditRound73StorefrontUxRegression.php (R73, review round 31, lows 18 and 21) with the server-rendered checkout.
/* global fixture, console, URL, process */
// `fixture` is prepended on stdin (page HTML, storefront.js source, Playwright module path).
(async () => {
  const { chromium, expect } = require(fixture.playwright);
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  let rates = { methods: [] };
  const bank = { code: 'bank_transfer', label: 'Bank transfer', fee: 0 };
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname.endsWith('/shipping_rates')) return route.fulfill({ json: rates });
    if (url.pathname.endsWith('/payment_methods')) {
      const over = url.searchParams.get('shipping_method') === 'r73-courier' ? fixture.notice : '';
      return route.fulfill({ json: { methods: [bank], invoice_over_limit: over } });
    }
    if (url.pathname.endsWith('/storefront.js')) return route.fulfill({ contentType: 'application/javascript', body: fixture.source });
    if (request.isNavigationRequest()) return route.fulfill({ contentType: 'text/html', body: fixture.page });
    return route.fulfill({ body: '' });
  });
  try {
    // Low 18: goods to send and no delivery method for the country: "—", not "Free shipping".
    await page.goto('https://shop.example/index.php?page=checkout');
    await expect(page.locator('#shipping-options .shipping-empty')).toHaveCount(1);
    await expect(page.locator('#summary-shipping')).toHaveText('—');

    // Low 21: over the company's credit the payment step says why purchase on invoice is missing, and stops saying it
    // for a delivery that keeps the order within the credit.
    rates = { methods: [
      { method_code: 'r73-courier', label: 'Courier', price: 390 },
      { method_code: 'r73-pickup', label: 'Pickup', price: 0 },
    ] };
    await page.goto('https://shop.example/index.php?page=checkout');
    await expect(page.locator('#payment-options input')).toHaveCount(1);
    await expect(page.locator('.checkout-invoice-limit')).toHaveText(fixture.notice);
    await expect(page.locator('.checkout-invoice-limit')).toBeVisible();
    await page.locator('input[name="shipping_method"][value="r73-pickup"]').check();
    await expect(page.locator('.checkout-invoice-limit')).toBeHidden();
    await page.locator('input[name="shipping_method"][value="r73-courier"]').check();
    await expect(page.locator('.checkout-invoice-limit')).toBeVisible();
    expect(errors).toEqual([]);
    console.log('PASS Chromium: no delivery method reads "—"; the invoice credit notice follows the payment methods');
  } finally {
    if (errors.length) console.error('page errors:', errors);
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });

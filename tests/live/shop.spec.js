const { test, expect, shopUrl, onShop, syntheticToken, contract, dismissConsent, CART_COUNTERS } = require('./support');

// R64: the common customer paths on a deployed shop with its own theme and data. Read-only except the cart (a
// session) and, only with LIVE_SYNTHETIC_TOKEN, one synthetic checkout the shop closes and later deletes itself.
const CART_ADD = '[data-storefront-action="cart-add"]';

async function open(page, path) {
  const response = await page.goto(shopUrl(path));
  expect(response, `GET ${path}`).not.toBeNull();
  expect(response.status(), `GET ${path}`).toBeLessThan(400);
  await dismissConsent(page);
  return response;
}

/** Same-origin links of the page, absolute, without fragments. */
async function links(page, selector = 'a[href]') {
  const hrefs = await page.locator(selector).evaluateAll((anchors) => anchors.map((a) => a.href));
  return [...new Set(hrefs.map((href) => href.split('#')[0]).filter((href) => onShop(href)))];
}

/** The core's JSON-LD of a page (theme-independent): [{'@type': 'Product', ...}, ...]. */
function jsonLd(html) {
  const blocks = [...html.matchAll(/<script[^>]+application\/ld\+json[^>]*>([\s\S]*?)<\/script>/gi)];
  return blocks.map((m) => { try { return JSON.parse(m[1]); } catch { return null; } }).filter(Boolean);
}

// Found once per worker: a purchasable product (core Product JSON-LD and an add-to-cart button) linked from the
// home page, and its category from the core BreadcrumbList. LIVE_PRODUCT_PATH / LIVE_CATEGORY_PATH override.
let discovered = null;
async function discover(page) {
  if (discovered) return discovered;
  const candidates = [];
  if (process.env.LIVE_PRODUCT_PATH) candidates.push(shopUrl(process.env.LIVE_PRODUCT_PATH));
  else {
    await open(page, '');
    const home = page.url().split('#')[0];
    candidates.push(...(await links(page, 'main a[href], body a[href]')).filter((href) => href !== home && !/[?&](page|lang)=|\.php/.test(href)));
  }
  for (const href of candidates.slice(0, 25)) {
    const response = await page.request.get(href);
    if (response.status() !== 200) continue;
    const html = await response.text();
    const ld = jsonLd(html);
    const product = ld.find((item) => item['@type'] === 'Product');
    if (!product || !/data-storefront-action=["']cart-add["']/.test(html)) continue;
    const trail = (ld.find((item) => item['@type'] === 'BreadcrumbList')?.itemListElement || []).filter((item) => item.item);
    const category = process.env.LIVE_CATEGORY_PATH ? shopUrl(process.env.LIVE_CATEGORY_PATH) : (trail.length > 1 ? trail[trail.length - 1].item : null);
    discovered = { product: href, name: String(product.name || ''), category };
    return discovered;
  }
  throw new Error('No purchasable product linked from the home page (Product JSON-LD and an add-to-cart button): set LIVE_PRODUCT_PATH');
}

async function productUrl(page) {
  return (await discover(page)).product;
}

/** Clicks add-to-cart and returns the count the shop answered; proves the page did not reload. */
async function addToCart(page) {
  const button = page.locator(CART_ADD).first();
  await expect(button, 'add-to-cart button ([data-storefront-action="cart-add"])').toBeVisible();
  await page.evaluate(() => { window.__bbeLiveNoReload = true; });
  const added = page.waitForResponse((response) => response.request().method() === 'POST'
    && response.request().headers()['x-requested-with'] === 'XMLHttpRequest' && onShop(response.url()));
  await button.click();
  const response = await added;
  expect(response.status(), 'add-to-cart request').toBe(200);
  const result = await response.json();
  expect(result.ok, 'add-to-cart answer').toBe(true);
  expect(await page.evaluate(() => window.__bbeLiveNoReload === true), 'add-to-cart must not reload the page').toBe(true);
  return String(result.count);
}

test('home page and catalog', async ({ page }) => {
  await open(page, '');
  await expect(page.locator('html')).toHaveAttribute('lang', /^[a-z]{2}/i);
  await expect(page).toHaveTitle(/\S/);
  const { product, category } = await discover(page);
  expect(category, "the product's category (core BreadcrumbList, or set LIVE_CATEGORY_PATH)").toBeTruthy();
  await open(page, category);
  await expect(page.locator('h1').first()).not.toHaveText('');
  // The category lists products: the discovered one, or at least some product link or buy button.
  const productPath = new URL(product).pathname;
  const listed = await page.locator(`a[href$="${productPath}"], ${CART_ADD}, a.btn-cart`).count();
  expect(listed, `category ${category} lists products`).toBeGreaterThan(0);
});

test('product detail page', async ({ page }) => {
  const url = await productUrl(page);
  await open(page, url);
  await expect(page.locator('h1').first()).not.toHaveText('');
  const ld = await page.locator('script[type="application/ld+json"]').allTextContents();
  contract(test.info(), [
    { ok: await page.locator(CART_ADD).count() > 0, required: true, what: 'product page: add-to-cart button [data-storefront-action="cart-add"]' },
    { ok: await page.locator(`${CART_ADD}[data-product-id]`).count() > 0, required: true, what: 'product page: add-to-cart button data-product-id' },
    { ok: ld.some((text) => text.includes('"Product"')), required: false, what: 'product page: schema.org Product JSON-LD' },
    { ok: await page.locator('[data-product-price]').count() > 0, required: false, what: 'product page: [data-product-price] (variant price refresh)' },
  ]);
});

test('add to cart refreshes every cart counter without a reload', async ({ page }) => {
  await open(page, await productUrl(page));
  const counters = page.locator(CART_COUNTERS);
  contract(test.info(), [
    { ok: await counters.count() > 0, required: true, what: 'header: a cart counter (.cart-icon, .cart-badge or [data-cart-count])' },
  ]);
  const count = await addToCart(page);
  // Every place the theme shows the count, visible (desktop) or not (mobile bar), shows the new one.
  const slots = page.locator('.cart-badge:not([data-cart-badge]), [data-cart-count]');
  await expect(slots.first()).toBeAttached();
  for (let i = 0; i < await slots.count(); i++) await expect(slots.nth(i)).toHaveText(count);
  // Aeon 2026-11-29: a desktop and a mobile cart link; only the first one got the count until a reload.
  const icons = page.locator('.cart-icon');
  for (let i = 0; i < await icons.count(); i++) await expect(icons.nth(i), `cart link ${i + 1} shows the count`).toContainText(count);
});

test('cart page lists the product and leads to the checkout', async ({ page }) => {
  const { product, name } = await discover(page);
  await open(page, product);
  await addToCart(page);
  await open(page, '?page=cart');
  await expect(page.locator('body')).toContainText(name.slice(0, 25));
  // The theme may alias the checkout URL (/pokladna): the link is followed, and must open the checkout form.
  const checkoutLink = page.locator('a.btn-checkout, a[href*="checkout"]').first();
  contract(test.info(), [
    { ok: await checkoutLink.count() > 0, required: true, what: 'cart page: a link to the checkout (a.btn-checkout)' },
  ]);
  await open(page, await checkoutLink.evaluate((a) => a.href));
  await expect(page.locator('form[data-checkout-form]'), 'the cart link opens the checkout').toHaveCount(1);
});

test('checkout page fits the core checkout script', async ({ page }) => {
  await open(page, await productUrl(page));
  await addToCart(page);
  await open(page, '?page=checkout');
  const form = page.locator('form[data-checkout-form]');
  contract(test.info(), [
    { ok: await form.count() === 1, required: true, what: 'checkout: form[data-checkout-form]' },
    { ok: await form.locator('button.btn-checkout').count() > 0, required: true, what: 'checkout: submit button.btn-checkout' },
  ]);
  const fields = [];
  for (const field of ['name', 'email', 'street', 'city', 'zip']) {
    fields.push({ ok: await form.locator(`[name="${field}"]`).count() > 0, required: true, what: `checkout: field ${field}` });
  }
  await expect(form.locator('input[name="payment"]').first()).toBeAttached({ timeout: 15_000 });
  fields.push({ ok: await form.locator('input[name="payment"][data-online]').count() > 0, required: false,
    what: 'checkout: online payment radio marked data-online (the card redirect and the post-deploy smoke need it)' });
  fields.push({ ok: await form.locator('input[name="shipping_method"]').count() > 0, required: true, what: 'checkout: shipping_method options' });
  contract(test.info(), fields);
});

test('checkout reaches the payment gateway (synthetic order)', async ({ page }) => {
  test.skip(syntheticToken.length < 32, 'LIVE_SYNTHETIC_TOKEN (monitoring.synthetic_token) not set: submitting would create a real order');
  await open(page, await productUrl(page));
  await addToCart(page);
  await open(page, '?page=checkout');
  const form = page.locator('form[data-checkout-form]');
  const values = { name: 'Live Scenario', email: process.env.LIVE_EMAIL || `live-scenario+${Date.now()}@example.com`,
    phone: '+421900000000', street: 'Scenario 1', city: 'Bratislava', zip: '81101' };
  for (const [field, value] of Object.entries(values)) {
    const input = form.locator(`input[name="${field}"]`);
    if (await input.count()) await input.first().fill(value);
  }
  const shipping = process.env.LIVE_SHIPPING ? form.locator(`input[name="shipping_method"][value="${process.env.LIVE_SHIPPING}"]`)
    : form.locator('input[name="shipping_method"]:checked, input[name="shipping_method"]').first();
  await expect(shipping.first()).toBeAttached({ timeout: 15_000 });
  await shipping.first().check({ force: true });
  const payment = process.env.LIVE_PAYMENT ? form.locator(`input[name="payment"][value="${process.env.LIVE_PAYMENT}"]`)
    : form.locator('input[name="payment"][data-online]');
  // R66 (review 26, medium 10): a shop with only offline payments (bank transfer, cash on delivery) has no gateway to
  // reach: skipped, not failed (was: a failed scenario and a critical alert after every upgrade of such a shop).
  await expect(form.locator('input[name="payment"]').first(), 'a payment method').toBeAttached({ timeout: 15_000 });
  test.skip(!process.env.LIVE_PAYMENT && await payment.count() === 0,
    'the shop offers no online payment (no input[name="payment"][data-online]): there is no gateway to reach');
  await expect(payment.first(), 'an online payment method').toBeAttached({ timeout: 15_000 });
  await payment.first().check({ force: true });
  for (const box of await form.locator('input[type="checkbox"][required]').all()) await box.check({ force: true });
  await form.locator('button.btn-checkout').first().click();
  await page.waitForURL((url) => !onShop(url.toString()), { timeout: 30_000 });
  expect(onShop(page.url()), 'the checkout redirected to the payment gateway').toBe(false);
});

test('search finds the product', async ({ page }) => {
  const { product: url, name } = await discover(page);
  const words = name.split(/[^\p{L}\p{N}]+/u).filter((word) => word.length >= 4);
  const term = process.env.LIVE_SEARCH_TERM || words[0] || name;
  await open(page, '');
  const input = page.locator('form input[name="q"]').first();
  contract(test.info(), [
    { ok: await page.locator('form input[name="q"]').count() > 0, required: true, what: 'header: search form with input[name="q"]' },
    { ok: await page.locator('input[data-search-suggest]').count() > 0, required: false, what: 'header: search suggestions input[data-search-suggest]' },
  ]);
  if (!await input.isVisible()) {
    // Mobile themes may fold the search box; the results page itself is what is checked.
    await open(page, `?page=search&q=${encodeURIComponent(term)}`);
  } else {
    await input.fill(term);
    await Promise.all([page.waitForURL(/[?&]q=/), input.press('Enter')]);
  }
  const path = new URL(url).pathname;
  await expect(page.locator(`a[href*="${path.split('/').pop()}"]`).first(), `search "${term}" lists ${path}`).toBeAttached();
});

test('account sign-in page', async ({ page }) => {
  await open(page, 'account.php');
  await expect(page.locator('input[type="password"]').first()).toBeVisible();
  const email = process.env.LIVE_ACCOUNT_EMAIL; const password = process.env.LIVE_ACCOUNT_PASSWORD;
  if (!email || !password) {
    test.info().annotations.push({ type: 'note', description: 'LIVE_ACCOUNT_EMAIL / LIVE_ACCOUNT_PASSWORD not set: sign-in not tried' });
    return;
  }
  const form = page.locator('form:has(input[type="password"])').first();
  await form.locator('input[type="email"], input[name="email"]').first().fill(email);
  await form.locator('input[type="password"]').first().fill(password);
  await Promise.all([page.waitForLoadState('load'), form.locator('[type="submit"]').first().click()]);
  await expect(page.locator('input[type="password"]'), 'signed in (no sign-in form any more)').toHaveCount(0);
});

test('every language version answers', async ({ page }) => {
  await open(page, '');
  const alternates = await page.locator('link[rel="alternate"][hreflang]').evaluateAll((nodes) =>
    nodes.filter((n) => n.getAttribute('hreflang') !== 'x-default').map((n) => n.href));
  for (const href of [...new Set(alternates)].slice(0, 10)) {
    const response = await page.request.get(href);
    expect(response.status(), `GET ${href}`).toBeLessThan(400);
  }
  const switches = await links(page, 'a[href*="lang="]');
  if (switches[0]) await open(page, switches[0]);
});

test('sitemap and robots answer', async ({ page }) => {
  for (const path of ['sitemap.xml', 'robots.txt']) {
    const response = await page.request.get(shopUrl(path));
    expect(response.status(), `GET ${path}`).toBeLessThan(400);
  }
  expect(await (await page.request.get(shopUrl('sitemap.xml'))).text()).toContain('<loc>');
});

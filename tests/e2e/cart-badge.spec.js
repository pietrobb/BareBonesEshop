const { execFileSync } = require('node:child_process');
const { test, expect } = require('./support');

// Aeon (2026-11-29): a theme with two cart links (a hidden mobile bar first in the DOM, then the
// desktop header link) showed the new count only after a reload — add-to-cart updated the first
// .cart-badge on the page, the hidden one. Every cart link must be refreshed in place.

test.beforeEach(() => {
  execFileSync('php', ['tests/e2e/reset-rate-limits.php'], { cwd: process.cwd(), encoding: 'utf8' });
});

async function dismissConsent(page) {
  const rejectConsent = page.locator('#cc-reject');
  if (await rejectConsent.isVisible()) {
    const consentResponse = page.waitForResponse(response => response.url().includes('/api/v1/storefront/cookie_consent'));
    await rejectConsent.click();
    expect((await consentResponse).status()).toBe(200);
  }
}

async function addToCartWithoutReload(page) {
  const button = page.locator('[data-storefront-action="cart-add"]').first();
  await expect(button).toBeVisible();
  const added = page.waitForResponse(response => response.request().method() === 'POST'
    && response.request().headers()['x-requested-with'] === 'XMLHttpRequest');
  await button.click();
  const response = await added;
  expect(response.ok()).toBe(true);
  const result = await response.json();
  expect(result.ok).toBe(true);
  return String(result.count);
}

test('add-to-cart refreshes every cart link of a multi-link theme without a reload', async ({ page }) => {
  await page.goto('/');
  await dismissConsent(page);
  await expect(page.locator('.cart-icon').first()).toBeAttached();
  // Shape the default header like Aeon: a hidden mobile cart link with a badge comes first, the desktop
  // icon has no badge yet (empty cart), and a labelled link carries an explicit [data-cart-count] slot.
  await page.evaluate(() => {
    const mobile = document.createElement('nav');
    mobile.id = 'e2e-mobile-bar';
    mobile.style.display = 'none';
    mobile.innerHTML = '<a href="#" class="cart-icon" id="e2e-mobile-cart"><span class="cart-badge">0</span></a>';
    document.body.prepend(mobile);
    const labelled = document.createElement('a');
    labelled.href = '#';
    labelled.id = 'e2e-labelled-cart';
    labelled.className = 'cart-badge';
    labelled.setAttribute('data-cart-badge', '');
    labelled.innerHTML = 'Cart (<span data-cart-count>0</span>)';
    document.body.append(labelled);
    window.__e2eNoReload = true;
  });
  const desktopIcon = page.locator('.cart-icon:not(#e2e-mobile-cart)').first();
  await expect(desktopIcon.locator('.cart-badge')).toHaveCount(0);

  await addToCartWithoutReload(page);

  await expect(desktopIcon.locator('.cart-badge')).toHaveText(/^[1-9]\d*$/);
  const count = (await desktopIcon.locator('.cart-badge').textContent()).trim();
  await expect(page.locator('#e2e-mobile-cart .cart-badge')).toHaveText(count);
  await expect(page.locator('#e2e-labelled-cart [data-cart-count]')).toHaveText(count);
  // The labelled link keeps its label: only the count slot inside it changes.
  await expect(page.locator('#e2e-labelled-cart')).toHaveText(`Cart (${count})`);
  await expect(desktopIcon.locator('.cart-badge')).toHaveCount(1);
  expect(await page.evaluate(() => window.__e2eNoReload)).toBe(true);
});

test('a second add-to-cart updates the existing badges instead of adding new ones', async ({ page }) => {
  await page.goto('/');
  await dismissConsent(page);
  const first = await addToCartWithoutReload(page);
  const badges = page.locator('.cart-icon .cart-badge');
  await expect(badges.first()).toHaveText(first);
  const before = await badges.count();
  await expect(page.locator('[data-storefront-action="cart-add"]').first()).toBeEnabled({ timeout: 5000 });
  const second = await addToCartWithoutReload(page);
  for (let i = 0; i < before; i++) await expect(badges.nth(i)).toHaveText(second);
  await expect(badges).toHaveCount(before);
});

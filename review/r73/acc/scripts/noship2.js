// R72 #9 re-check: checkout summary "Doprava" with no delivery method, with JS and without JS
const L = require('./lib.js'); const PFX = process.env.PFX || '/cz'; const SLUG = process.argv[2] || 'cierne-tricko-classic';
(async () => { const b = await L.chromium.launch();
 for (const js of [false, true]) { const ctx = await b.newContext({ baseURL: L.BASE, javaScriptEnabled: js }); const p = await ctx.newPage();
  await p.goto(PFX + '/product/' + SLUG); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
  await Promise.all([p.waitForLoadState(), p.locator('button.btn-cart, form[id^=cart-add] button').first().click()]); await p.waitForTimeout(800);
  await p.goto(PFX + '/?page=checkout'); await p.waitForTimeout(1500);
  console.log('JS=' + js, 'shipping-options:', (await p.locator('#shipping-options').innerText()).replace(/\s+/g, ' '), '| summary-shipping:', await p.locator('#summary-shipping').innerText(), '| summary-payment:', await p.locator('#summary-payment').innerText().catch(()=>'-'));
  await p.screenshot({ path: L.S + '/shots/noship-js' + js + '.png', fullPage: true }); await ctx.close(); }
 await b.close(); })();

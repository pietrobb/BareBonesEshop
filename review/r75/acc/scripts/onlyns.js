// R73 #18b: a cart with nothing to order (only a line not sold here) shows no "free shipping". node onlyns.js PFX slug [js]
const L = require('./lib.js'); const [PFX, SLUG, JS] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, javaScriptEnabled: JS !== '0' }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/product/' + SLUG); await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(600);
 await p.goto(PFX + '/?page=cart'); console.log(PFX, SLUG, 'JS', JS !== '0', '|', (await p.locator('.cart-summary').innerText()).replace(/\s+/g, ' '));
 const r = await p.goto(PFX + '/?page=checkout'); console.log(' checkout', r.status(), (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 200));
 const j = await p.request.get(PFX + '/api/v1/storefront/cart_enriched'); console.log(' cart_enriched', j.status(), (await j.text()).slice(0, 300));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage();
 for (const slug of process.argv.slice(2)) { await p.goto('/product/' + slug); console.log(slug, p.url(), await p.locator('form[id^=cart-add] button.btn-cart').count());
   await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(800); console.log((await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,200)); }
 for (const u of ['/?page=cart', '/cs/?page=cart']) { await p.goto(u); console.log(u, (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500)); }
 await b.close(); })();

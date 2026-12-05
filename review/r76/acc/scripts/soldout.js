// R73 #8c: checkout summary lists only what is ordered (a sold-out line is not shown at 0)
const L = require('./lib.js'); const PFX = process.env.PFX ?? '';
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, viewport: {width: 375, height: 740} }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 for (const s of ['max-vankus-nike-26', 'eco-kosela-nike-17']) { await p.goto('/product/' + s); await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); }
 L.sql("update products set stock=0 where id=26");
 try {
 await p.goto(PFX + '/?page=cart'); console.log('CART', (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 500), '| links', await p.locator('main a.btn-checkout').count());
 await p.goto(PFX + '/?page=checkout'); await p.waitForTimeout(1000); console.log('SUMMARY', (await p.locator('.cart-summary').innerText()).replace(/\s+/g, ' '));
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 } finally { L.sql("update products set stock=42 where id=26"); }
 if (log.length) console.log(log.join('\n')); await b.close(); })();

// R73 #8 at 375 px: the reason sits under the product name (the price column is hidden); then save-for-later and order the rest
const L = require('./lib.js'); const PFX = process.env.PFX || '/cs';
const SLUGS = process.argv.slice(2).length ? process.argv.slice(2) : ['vintage-telefon-samsung-7', 'eco-kosela-nike-17'];
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:740}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const slug of SLUGS) { await p.goto('/product/' + slug); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(800); }
 for (const lang of ['cs', 'sk', 'en', 'es']) { await p.goto(PFX + '/?page=cart&lang=' + lang); await p.waitForTimeout(500);
   const vis = await p.locator('.cart-unavailable').evaluateAll(es => es.map(e => { const r = e.getBoundingClientRect(); return (r.width > 0 && getComputedStyle(e).display !== 'none' ? 'VISIBLE ' : 'HIDDEN ') + e.closest('td').className + ': ' + e.innerText; }));
   console.log(lang, 'OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p)), '| reasons:', JSON.stringify(vis), '| note:', JSON.stringify(await p.locator('.cart-nothing-to-order').allInnerTexts()), '| checkout links', await p.locator('main a.btn-checkout').count());
   await p.screenshot({path: L.S + '/shots/mix375-' + lang + '.png', fullPage: true}); }
 // save the phone for later: now the rest is orderable
 await p.goto(PFX + '/?page=cart'); const row = p.locator('tr:has(.cart-unavailable)'); await Promise.all([p.waitForLoadState(), row.locator('.btn-save-later').click()]);
 console.log('AFTER SAVE', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,600), '| checkout links', await p.locator('main a.btn-checkout').count());
 await p.goto(PFX + '/?page=checkout'); console.log('CHECKOUT summary', (await p.locator('.cart-summary, .checkout-summary').first().innerText().catch(()=>'?')).replace(/\s+/g,' ').slice(0,300));
 console.log('checkout OVERFLOW', JSON.stringify(await L.overflow(p)));
 console.log(log.join('\n')); await b.close(); })();

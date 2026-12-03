// Repro: item added in the SK (EUR) store that has no CZK price, then the CZ store's checkout
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/product/' + (process.argv[2]||'cierne-tricko-classic')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(800);
 for (const u of ['/cs/?page=cart', '/cs/?page=checkout']) { const r = await p.goto(u); console.log(u, r.status(), (await p.locator('body').innerText()).replace(/\s+/g,' ').slice(0,900)); await p.screenshot({path:L.S+'/shots/cz500'+u.replace(/\W+/g,'_')+'.png', fullPage:true}); }
 console.log(log.join('\n')); await b.close(); })();

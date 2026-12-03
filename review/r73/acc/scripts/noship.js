const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/product/biele-tricko-classic'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(800);
 await p.goto('/?page=checkout'); const f = p.locator('form:has(.btn-checkout)');
 await f.locator('[name=country]').selectOption(process.argv[2]); await p.waitForTimeout(1500);
 
 console.log('CHECKOUT', (await p.locator('main').innerText()).replace(/\s+/g,' ').replace(/Země.*?Aktualizovat|Krajina.*?Aktualizovať/,'…').slice(0,1600));
 await p.goto('/?page=cart'); console.log('CART', (await p.locator('.cart-summary').innerText()).replace(/\s+/g,' '));
 await p.screenshot({path:L.S+'/shots/sk-cart-noship-'+process.argv[2]+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

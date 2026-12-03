const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto((process.env.PFX||'/cz')+'/product/' + (process.argv[2]||'cierne-tricko-classic') + ''); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 console.log('PDP price', await p.locator('[data-product-price]').innerText(), JSON.stringify(await p.locator('fieldset.product-variants label').allInnerTexts()));
 await p.fill('input[name=quantity]', (process.argv[3]||'1')); await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(1000); console.log('ADD', await L.flash(p));
 await p.goto((process.env.PFX||'/cz')+'/?page=cart'); console.log('CART', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,600));
 await p.goto((process.env.PFX||'/cz')+'/?page=checkout'); console.log('CHECKOUT', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,1500));
 await p.screenshot({path:L.S+'/shots/czco-'+(process.argv[2]||'x')+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

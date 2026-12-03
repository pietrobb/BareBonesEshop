const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.goto('/product/zelena-mikina-lahka');
 const st = async (l) => console.log(l, '| price:', (await p.locator('[data-product-price]').innerText()).replace(/\s+/g,' '), '| stock:', (await p.locator('main').innerText()).split('\n').filter(x=>/^(Skladom|Vypredan)/.test(x)).join('/'), '| btn disabled:', await p.locator('button.btn-cart, form[id^=cart-add] button').first().isDisabled().catch(()=>'?'));
 await st('S');
 await p.locator('input[name=variant-9]').nth(2).check(); await p.waitForTimeout(300); await st('L');
 
 // try adding M anyway
 await p.locator('form[id^=cart-add] button[type=submit], button.btn-cart').first().click({force:true}).catch(e=>console.log('click err', e.message.slice(0,80))); await p.waitForTimeout(1000);
 console.log('after M add:', await L.flash(p), p.url());
 await p.goto('/product/zelena-mikina-lahka'); await p.locator('input[name=variant-9]').nth(2).check(); await p.fill('input[name=quantity]', '5');
 await p.locator('form[id^=cart-add] button[type=submit], button.btn-cart').first().click(); await p.waitForTimeout(1200);
 console.log('after L x5 add:', await L.flash(p), p.url());
 await p.goto('/?page=cart'); console.log('CART:', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,900));
 console.log(await p.locator('main form').evaluateAll(fs=>fs.map(f=>f.getAttribute('action')+' '+[...f.elements].filter(e=>e.name).map(e=>e.name+'='+e.value.slice(0,20)).join(',')).join('\n')));
 await p.screenshot({path:L.S+'/shots/sk-cart.png', fullPage:true});
 await ctx.storageState({path:L.S+'/tmp/cartstate.json'});
 console.log(log.join('\n')); await b.close(); })();

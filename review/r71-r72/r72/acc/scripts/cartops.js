const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const s of ['biele-tricko-classic','modre-dzinsy-slim']) { await p.goto('/product/'+s); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); } await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(700); }
 const show = async l => { await p.goto('/?page=cart'); console.log(l, '|', (await p.locator('main').innerText()).replace(/\s+/g,' ').replace(/^.*Nákupný košík/,'').slice(0,380), '| badge', await p.locator('header [class*=badge], header .cart-count').first().innerText().catch(()=>'-')); };
 await show('2 items');
 await p.locator('form:has([name=cart_action][value=save_for_later]) button').first().click(); await p.waitForLoadState(); await show('after save-for-later');
 const mv = p.locator('main form button').filter({hasText:/košík/i}).first(); if (await mv.count()) { await mv.click(); await p.waitForLoadState(); await show('after move back'); }
 await p.locator('form:has([name=cart_action][value=remove]) button').first().click(); await p.waitForLoadState(); await show('after remove');
 await p.locator('form:has([name=cart_action][value=clear]) button').first().click(); await p.waitForLoadState(); await show('after clear');
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/product/biele-tricko-classic'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(800);
 await p.goto('/?page=checkout'); await p.locator('input[name=shipping_method][value=pickup]').check(); await p.waitForTimeout(1200);
 const t = (await p.locator('main').innerText()); const i = t.indexOf('Doprava'); console.log(t.slice(i, i+500).replace(/\s+/g,' '));
 const f = p.locator('form:has(.btn-checkout)'); await f.locator('[name=name]').fill('Test Pick'); await f.locator('[name=email]').fill('pick@example.com'); await f.locator('[name=phone]').fill('+421905000111'); await f.locator('[name=street]').fill('A 1'); await f.locator('[name=city]').fill('Nitra'); await f.locator('[name=zip]').fill('94901');
 await Promise.all([p.waitForLoadState(), p.locator('.btn-checkout').click()]); await p.waitForTimeout(800); console.log('SUBMIT ->', p.url(), JSON.stringify(await p.locator('[role=alert], .error, .field-error').allInnerTexts()));
 console.log(log.join('\n')); await b.close(); })();

// R73 #18 JS: a heavy cart, the delivery list emptied by a country change: summary shipping must read "—", then back
const L = require('./lib.js'); const [SLUG = 'eco-kosela-nike-17', QTY = '2', COUNTRIES = 'CZ,SK,PL,DE'] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/product/' + SLUG); await p.locator('input[name=quantity]').first().fill(QTY); await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]);
 await p.goto('/?page=checkout'); await p.waitForTimeout(1200);
 const st = async (l) => console.log(l, '| ship:', (await p.locator('#shipping-options').innerText()).replace(/\s+/g, ' ').slice(0, 160), '| checked', await p.locator('input[name=shipping_method]:checked').count(), '| summary-shipping:', await p.locator('#summary-shipping').innerText(), '| payment box:', (await p.locator('#payment-options').innerText()).replace(/\s+/g, ' ').slice(0, 80), '| fee:', await p.locator('#summary-payment').innerText(), '| total:', await p.locator('#summary-total').innerText());
 await st('INIT');
 for (const c of COUNTRIES.split(',')) { await p.locator('[name=country]').selectOption(c); await p.waitForTimeout(2200); await st('country=' + c); }
 if (log.length) console.log(log.join('\n')); await b.close(); })();

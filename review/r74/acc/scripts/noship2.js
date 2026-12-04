// R73 #18: checkout summary "Doprava" with no delivery method, with JS and without JS. PFX=/cs node noship2.js [slug]
const L = require('./lib.js'); const PFX = process.env.PFX ?? '/cs'; const SLUG = process.argv[2] || 'eco-kosela-nike-17';
(async () => { const b = await L.chromium.launch();
 for (const js of [false, true]) { const ctx = await b.newContext({ baseURL: L.BASE, javaScriptEnabled: js }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
  await p.goto(PFX + '/product/' + SLUG); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
  await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(800);
  await p.goto(PFX + '/?page=cart'); const cs = (await p.locator('.cart-summary').innerText()).replace(/\s+/g, ' ');
  await p.goto(PFX + '/?page=checkout'); await p.waitForTimeout(1500);
  console.log(PFX, 'JS=' + js, '| cart:', cs.slice(0, 160), '| shipping-options:', (await p.locator('#shipping-options').innerText().catch(()=>'-')).replace(/\s+/g, ' ').slice(0, 200), '| checked:', await p.locator('input[name=shipping_method]:checked').count(), '| summary-shipping:', await p.locator('#summary-shipping').innerText().catch(()=>'-'), '| summary-payment:', await p.locator('#summary-payment').innerText().catch(()=>'-'), '| total:', await p.locator('#summary-total').innerText().catch(()=>'-'));
  if (js && process.env.COUNTRY) { await p.locator('[name=country]').selectOption(process.env.COUNTRY); await p.waitForTimeout(2000);
    console.log('  after country', process.env.COUNTRY, '| shipping-options:', (await p.locator('#shipping-options').innerText()).replace(/\s+/g, ' ').slice(0,200), '| summary-shipping:', await p.locator('#summary-shipping').innerText(), '| total:', await p.locator('#summary-total').innerText()); }
  await p.screenshot({ path: L.S + '/shots/noship' + PFX.replace('/', '-') + '-js' + js + '.png', fullPage: true }); if (log.length) console.log(log.join('\n')); await ctx.close(); }
 await b.close(); })();

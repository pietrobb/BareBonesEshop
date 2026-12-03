// over-limit notice when the shipping choice (JS) moves the total over the remaining credit
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage();
 await p.goto('/?page=checkout'); await p.waitForTimeout(1500);
 for (const ship of ['pickup', 'gls']) { await p.locator(`input[name=shipping_method][value=${ship}]`).check(); await p.waitForTimeout(1500);
   console.log(ship, 'total', await p.locator('#summary-total').innerText(), '| PAY', JSON.stringify(await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))), '| notice:', JSON.stringify(await p.locator('.checkout-invoice-limit').allInnerTexts())); }
 await b.close(); })();

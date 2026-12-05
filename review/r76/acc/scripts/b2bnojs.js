// R73 #21 without JS: express + Recalculate shows the over-limit notice server-side
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const q = await (await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json', javaScriptEnabled:false})).newPage();
 await q.goto('/?page=checkout'); const f = q.locator('form[data-checkout-form]');
 for (const [k,v] of Object.entries({phone:'+421905000111', street:'Dlhá 7', city:'Nitra', zip:'94901'})) { const el = f.locator(`[name=${k}]`); if (await el.inputValue() === '') await el.fill(v); }
 await q.locator('input[name=shipping_method][value=express]').check(); await Promise.all([q.waitForLoadState(), q.locator('[data-checkout-recalc]').first().click()]);
 console.log('NOJS express | PAY', JSON.stringify(await q.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))), '| notice:', JSON.stringify(await q.locator('.checkout-invoice-limit').allInnerTexts()));
 await b.close(); })();

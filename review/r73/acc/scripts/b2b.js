// R72 #16: purchase on invoice over the company credit limit is explained at checkout
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/product/' + (process.argv[2] || 'cierne-tricko-classic')); if (process.argv[3]) await p.locator('input[name=quantity]').first().fill(process.argv[3]);
 await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(800);
 await p.goto('/?page=checkout'); const f = p.locator('form:has(.btn-checkout)');
 for (const [k,v] of Object.entries({phone:'+421905000111', street:'Dlhá 7', city:'Nitra', zip:'94901'})) { const el = f.locator(`[name=${k}]`); if (await el.inputValue() === '') await el.fill(v); }
 await p.waitForTimeout(1200); await p.locator('input[name=shipping_method][value=gls]').check(); await p.waitForTimeout(1500);
 console.log('PAY', JSON.stringify(await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))), '| notice:', (await p.locator('#payment-options').innerText()).replace(/\s+/g,' ').slice(0,400));
 console.log('invoice_over_limit elements:', JSON.stringify(await p.locator('.checkout-invoice-limit').allInnerTexts()));
 const ctxNoJs = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json', javaScriptEnabled:false}); const q = await ctxNoJs.newPage(); await q.goto('/?page=checkout');
 console.log('NOJS payment box:', (await q.locator('#payment-options').innerText().catch(()=>'-')).replace(/\s+/g,' ').slice(0,300), '| over-limit:', JSON.stringify(await q.locator('.checkout-invoice-limit').allInnerTexts()));
 console.log(log.join('\n')); await b.close(); })();

// R73 #21: the invoice credit-limit notice follows the delivery choice in JS (JSON payment_methods carries it). node b2b.js [slug] [qty]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=cart'); const clr = p.locator('form:has([name=cart_action][value=clear]) button'); if (await clr.count()) await Promise.all([p.waitForLoadState(), clr.first().click()]);
 await p.goto('/product/' + (process.argv[2] || 'eco-kosela-nike-17')); if (process.argv[3]) await p.locator('input[name=quantity]').first().fill(process.argv[3]);
 await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(600);
 await p.goto('/?page=checkout'); const f = p.locator('form[data-checkout-form]');
 for (const [k,v] of Object.entries({name:'Ján Firma', phone:'+421905000111', street:'Dlhá 7', city:'Nitra', zip:'94901'})) { const el = f.locator(`[name=${k}]`); if (await el.count() && await el.inputValue() === '') await el.fill(v); }
 await p.waitForTimeout(1200);
 const ships = await p.locator('input[name=shipping_method]').evaluateAll(es => es.map(e => e.value));
 const state = async (lbl) => console.log(lbl, '| total', await p.locator('#summary-total').innerText(), '| PAY', JSON.stringify(await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))), '| notice:', JSON.stringify(await p.locator('.checkout-invoice-limit').evaluateAll(es=>es.map(e=>(e.hidden?'[hidden] ':'')+e.textContent+' role='+e.getAttribute('role')))));
 await state('INITIAL');
 for (const s of [...ships, ...ships.slice().reverse()]) { await p.locator(`input[name=shipping_method][value="${s}"]`).check(); await p.waitForTimeout(1500); await state('ship=' + s); }
 const tok = await p.locator('input[name=csrf_token]').first().inputValue();
 for (const s of ships) { const r = await p.request.get('/api/v1/storefront/payment_methods?country=SK&shipping_method=' + s); const j = await r.json(); console.log('JSON', s, 'amount', j.amount, 'methods', j.methods.map(m=>m.code).join(','), '| invoice_over_limit:', JSON.stringify(j.invoice_over_limit)); }
 const q = await (await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json', javaScriptEnabled:false})).newPage(); await q.goto('/?page=checkout');
 console.log('NOJS checked ship', await q.locator('input[name=shipping_method]:checked').getAttribute('value'), '| PAY', JSON.stringify(await q.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))), '| notice:', JSON.stringify(await q.locator('.checkout-invoice-limit').allInnerTexts()));
 await p.screenshot({path: L.S + '/shots/b2b.png', fullPage: true});
 console.log(log.join('\n')); await b.close(); })();

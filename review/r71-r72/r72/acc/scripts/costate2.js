const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: process.argv[2]}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=checkout');
 const dump = async l => console.log(l, JSON.stringify(await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value+(e.disabled?'(disabled)':'')+(e.offsetParent?'':'(hidden)')))), (await p.locator('.cart-summary').innerText()).replace(/\s+/g,' '));
 await dump('initial');
 for (const s of await p.locator('input[name=shipping_method]').evaluateAll(es=>es.map(e=>e.value))) { await p.locator(`input[name=shipping_method][value=${s}]`).check(); await p.waitForTimeout(1000); await dump(s); }
 const notes = await p.locator('[class*=payment] .note, [class*=payment] small, [data-cod-note], .payment-unavailable').allInnerTexts(); console.log('NOTES', JSON.stringify(notes));
 await p.screenshot({path:L.S+'/shots/sk-checkout-bigcart.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

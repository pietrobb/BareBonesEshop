const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: process.argv[2]}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=checkout'); console.log('SHIP/PAY', JSON.stringify(await p.locator('.shipping-option, .payment-option').evaluateAll(es=>es.map(e=>e.innerText.replace(/\s+/g,' ').trim()))));
 console.log(log.join('\n')); await b.close(); })();

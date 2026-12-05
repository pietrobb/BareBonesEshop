// open the refund-account link, confirm the IBAN shown (or type argv[3])
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE }); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(process.argv[2]); console.log('PAGE', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,600));
 const f = p.locator('main form').first(); if (process.argv[3]) await f.locator('[name=refund_iban], [name=iban]').first().fill(process.argv[3]);
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').first().click()]);
 console.log('AFTER', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500));
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState:L.S+'/cust-'+L.INST+'.json'}); const p = await ctx.newPage();
 await p.goto('/account.php?p=orders'); console.log(JSON.stringify(await p.locator('main details').evaluateAll(ds=>ds.map(d=>d.textContent.replace(/\s+/g,' '))))); await b.close(); })();

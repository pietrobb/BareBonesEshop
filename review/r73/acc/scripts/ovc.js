const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:800}, storageState:L.S+'/cust-'+L.INST+'.json'}); const p = await ctx.newPage();
 for (const u of process.argv.slice(2)) { await p.goto(u); console.log(L.INST, u, 'OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p))); } await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php'); console.log(L.INST, (await p.innerText('main')).slice(0,300).replace(/\s+/g,' ')); await b.close(); })();

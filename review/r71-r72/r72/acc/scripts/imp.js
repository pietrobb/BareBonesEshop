const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=import'); console.log((await p.innerText('main')).slice(0,2500));
 console.log(await p.locator('main form').evaluateAll(fs=>fs.map(f=>f.getAttribute('action')+' '+[...f.elements].map(e=>e.name+':'+e.type).join(',')).join('\n')));
 console.log(log.join('\n')); await b.close(); })();

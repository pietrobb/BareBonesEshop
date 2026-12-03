const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const u of process.argv.slice(2)) { const r = await p.goto('/'+u); console.log(r.status(), u, (await p.innerText('main').catch(()=>'')).replace(/\s+/g,' ').slice(0,150)); }
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, {viewport:{width:375,height:800}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const u of process.argv.slice(2)) { await p.goto(u); console.log(L.INST, u, 'OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p))); if (process.env.SHOT) await p.screenshot({path:L.S+'/shots/'+L.INST+'-'+u.replace(/[^a-z0-9]+/gi,'_')+'.png', fullPage:true}); }
 console.log(log.join('\n')); await b.close(); })();

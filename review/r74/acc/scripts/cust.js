const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: process.env.CS || (L.S + '/cust-' + L.INST + '.json'), viewport:{width:+(process.env.W||1280),height:800}}); 
 for (const u of process.argv.slice(2)) { const p = await ctx.newPage(); const log=[]; L.watch(p,log); await p.goto(u);
  console.log('==', u, (await p.locator('main').innerText()).replace(/[ \t]+/g,' ').replace(/\n\s*\n+/g,'\n').slice(0, +(process.env.N||1200)));
  console.log('selects:', JSON.stringify(await p.locator('main select').evaluateAll(ss=>ss.map(s=>s.name+':'+[...s.options].map(o=>o.value+'='+o.text).join(',')))));
  if (process.env.W) console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
  if (log.length) console.log(log.join('\n')); await p.close(); }
 await b.close(); })();

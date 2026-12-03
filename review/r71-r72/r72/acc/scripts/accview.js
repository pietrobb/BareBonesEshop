const L = require('./lib.js');
(async () => { const [u] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState:L.S+'/cust-'+L.INST+'.json', ...(process.env.W?{viewport:{width:+process.env.W,height:800}}:{})}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(u); console.log((await p.innerText('main')).slice(0, Number(process.env.LEN||2500)));
 console.log('LINKS', JSON.stringify(await p.locator('main a').evaluateAll(as=>as.map(a=>a.innerText.trim().replace(/\s+/g,' ')+' -> '+a.getAttribute('href')).filter(x=>/invoice|pdf|CN|download|faktúr|dobropis|doklad|számla|Rechnung|Gutschrift/i.test(x)))));
 if (process.env.W) { console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); if (process.env.SHOT) await p.screenshot({path:L.S+'/shots/'+process.env.SHOT+'.png', fullPage:true}); }
 console.log('RAW', JSON.stringify(await L.rawKeys(p)));
 console.log(log.join('\n')); await b.close(); })();

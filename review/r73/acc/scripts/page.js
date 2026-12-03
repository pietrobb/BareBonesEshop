const L = require('./lib.js');
(async () => { const [u, sel] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b, process.env.W?{viewport:{width:+process.env.W,height:800}}:{}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/' + u); const t = await p.locator(sel||'main').first().innerText(); const g = process.env.GREP; 
 console.log(g ? t.split('\n').filter(l=>new RegExp(g,'i').test(l)).join('\n') : t.slice(0, Number(process.env.LEN||3000)));
 if (process.env.W) { console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); if (process.env.SHOT) await p.screenshot({path:L.S+'/shots/'+process.env.SHOT+'.png', fullPage:true}); }
 console.log('RAW', JSON.stringify(await L.rawKeys(p)));
 console.log(log.join('\n')); await b.close(); })();

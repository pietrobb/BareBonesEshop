const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, process.env.W ? {viewport:{width:+process.env.W, height:800}} : {}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=rma'); console.log((await p.innerText('main')).slice(0, Number(process.env.LEN||3000)));
 console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>[...f.elements].filter(e=>e.name&&e.type==='hidden'&&e.name!=='csrf_token').map(e=>e.name+'='+e.value).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()+(x.dataset.rmaKeepAmount?'{keep='+x.dataset.rmaKeepAmount+'}':'')).join('/')))));
 if (process.env.W) { console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); await p.screenshot({path: L.S+'/shots/rma-'+L.INST+'-'+process.env.W+'.png', fullPage:true}); }
 console.log('RAW', JSON.stringify(await L.rawKeys(p)));
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php?p=rma');
 console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>[...f.elements].filter(e=>e.name&&e.type!=='hidden'||e.name==='rma_id'||e.name==='status').map(e=>e.name+'='+e.value).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/')))).replace(/","/g,'"\n"'));
 console.log((await p.innerText('main')).replace(/\s+/g,' ').slice(0, Number(process.env.LEN||600))); await b.close(); })();

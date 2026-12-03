const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/'+process.argv[2]);
 console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>(f.getAttribute('action')||'')+' :: '+[...f.elements].filter(e=>e.name&&e.name!=='csrf_token').map(e=>e.name+'='+(e.type==='hidden'?e.value:'['+e.type+']')).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/')))).replace(/","/g,'"\n"')); await b.close(); })();

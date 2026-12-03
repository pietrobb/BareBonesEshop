// INST=sk node aorder.js orderId -> print order detail forms/buttons
const L = require('./lib.js');
(async () => { const [id] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=order&id=' + id);
 console.log((await p.innerText('main')).slice(0, Number(process.env.LEN||3000)));
 console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>(f.getAttribute('action')||'')+' :: '+[...f.elements].filter(e=>e.name).map(e=>e.name+'='+(e.type==='hidden'?e.value:'['+e.type+']')).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/')))));
 console.log(log.join('\n')); await b.close(); })();

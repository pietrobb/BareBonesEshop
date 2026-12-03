const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=customers'); const links = await p.locator('main a[href*="p=customer"]').evaluateAll(a=>a.map(x=>x.getAttribute('href')+' '+x.innerText.trim()).slice(0,10)); console.log(JSON.stringify(links));
 for (const href of (process.env.URLS||'').split(',').filter(Boolean)) { const r = await p.goto(href); console.log('==', href, r.status()); console.log((await p.innerText('main')).replace(/\s+/g,' ').slice(0, Number(process.env.LEN||900)));
   console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>(f.getAttribute('action')||'')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/')))));
   const ex = p.locator('form[action*="action=export"]'); if (await ex.count()) { const r2 = await p.evaluate(async () => { const f = document.querySelector('form[action*="action=export"]'); const res = await fetch(f.action, {method:'POST', body:new URLSearchParams(new FormData(f))}); return res.status+' '+res.headers.get('content-type')+' '+res.headers.get('content-disposition')+' '+(await res.text()).slice(0,150); }); console.log('EXPORT', r2); } }
 console.log(log.join('\n')); await b.close(); })();

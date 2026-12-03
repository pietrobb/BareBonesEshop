const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/'); await p.screenshot({path:L.S+'/shots/'+L.INST+'-fresh-home.png',fullPage:true}); console.log((await p.innerText('body')).slice(0,1500));
 const a = await L.adminContext(b); const q = await a.newPage(); L.watch(q,log); await q.goto('/admin.php'); await q.screenshot({path:L.S+'/shots/'+L.INST+'-fresh-dash.png',fullPage:true});
 console.log('=====ADMIN', (await q.innerText('body')).slice(0,4000));
 const links = await q.locator('a[href*="admin.php?p="]').evaluateAll(as => [...new Set(as.map(a => a.getAttribute('href')))]); console.log(links.join(' '));
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=mail'); console.log((await p.innerText('main')).slice(0,1500));
 console.log(await p.locator('main form').evaluateAll(fs=>fs.map(f=>f.getAttribute('action')+' '+[...f.elements].map(e=>e.name+':'+e.type+'='+e.value).join(',')).join('\n')));
 if (process.argv[2]) { await p.fill('[name=port]', '18909'); await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]); console.log('SAVED', await L.flash(p)); }
 console.log(log.join('\n')); await b.close(); })();

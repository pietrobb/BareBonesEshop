const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log); p.on('dialog', d=>{console.log('DIALOG', d.message()); d.accept();});
 await p.goto('/admin.php?p=gdpr&email=' + encodeURIComponent(process.argv[2]));
 const f = p.locator('form[action*="action=anonymize"]').first(); const [r] = await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'), f.locator('button').click()]); await p.waitForLoadState();
 console.log('POST', r.status(), p.url()); console.log('FLASH', await L.flash(p)); console.log((await p.innerText('main')).replace(/\s+/g,' ').slice(0,500));
 console.log(log.join('\n')); await b.close(); })();

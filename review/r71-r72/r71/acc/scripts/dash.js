const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, process.env.W?{viewport:{width:+process.env.W,height:800}}:{}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php'); const c = p.locator('#setup-checklist');
 console.log('HTMLLANG', await p.getAttribute('html','lang'));
 console.log(JSON.stringify(await c.locator('li').evaluateAll(ls=>ls.map(l=>l.dataset.check+' | '+l.innerText.replace(/\s+/g,' ').slice(0,400)+' | links='+[...l.querySelectorAll('a')].map(a=>a.getAttribute('href')).join(',')+' | detail='+(l.querySelector('details')?l.querySelector('details').textContent.replace(/\s+/g,' ').slice(0,500):'')))).replace(/","/g,'"\n"'));
 if (process.env.W) { console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); }
 const fix = c.locator(`li[data-check="${process.env.CHECK||'shipping.file_edited'}"] a`); if (await fix.count()) { await fix.first().click(); await p.waitForLoadState(); console.log('FIX ->', p.url()); const w = p.locator('[data-shipping-file-edited]'); console.log('WARN', await w.count() ? await w.innerText() : 'none'); }
 console.log(log.join('\n')); await b.close(); })();

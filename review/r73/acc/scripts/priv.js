const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState:L.S+'/cust-'+L.INST+'.json'}); const p = await ctx.newPage(); const log=[]; L.watch(p,log); p.setDefaultTimeout(10000);
 p.on('dialog', d=>{console.log('DIALOG', d.message()); d.accept();});
 await p.goto('/account.php?p=privacy'); console.log((await p.innerText('main')).replace(/\s+/g,' ').slice(0,1200));
 console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>[...f.elements].filter(e=>e.name).map(e=>e.name+'='+(e.type==='hidden'?e.value.slice(0,20):'['+e.type+']')).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/')))));
 if (process.env.ACT) { const f = p.locator(`main form:has([value="${process.env.ACT}"])`).first(); for (const c of await f.locator('input[type=checkbox]').all()) await c.check(); const pw = f.locator('input[type=password]'); if (await pw.count()) await pw.fill('Zuzana-Passw0rd-2026'); const t = f.locator('textarea'); if (await t.count()) await t.fill('Bitte löschen'); const cf = f.locator('[name=confirm]'); if (await cf.count()) await cf.fill('DELETE');
   const r = p.waitForResponse(r=>r.request().method()==='POST'); await f.locator('button').first().click(); const rr = await r; await p.waitForLoadState(); console.log('POST status', rr.status(), p.url()); console.log('AFTER', (await p.innerText('main').catch(()=>p.innerText('body'))).replace(/\s+/g,' ').slice(0,700)); }
 console.log(log.join('\n')); await b.close(); })();

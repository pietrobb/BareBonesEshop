const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage();
 await p.goto('/account.php?p=privacy'); const f = p.locator('form:has(button:has-text("vymazať"))').last();
 console.log(JSON.stringify(await f.locator('input').evaluateAll(es=>es.map(e=>e.name+':'+e.type))));
 await f.locator('input[type=text], input:not([type])').first().fill(process.argv[2]); await f.locator('input[type=password]').fill('Zuzana-Passw0rd-2026');
 p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]); console.log(process.argv[2], '->', p.url(), (await L.flash(p)) || (await p.innerText('main')).replace(/\s+/g,' ').slice(0,300)); await b.close(); })();

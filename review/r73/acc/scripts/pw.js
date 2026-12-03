const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState:L.S+'/cust-sk.json'}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/account.php?p=change-password'); const f = p.locator('main form:has(input[type=password])').first();
 console.log(JSON.stringify(await f.locator('input').evaluateAll(es=>es.map(e=>e.name+':'+e.type+':'+(e.labels&&e.labels[0]?e.labels[0].innerText:'NOLABEL')+':'+e.autocomplete))));
 for (const [cur, n1, n2] of JSON.parse(process.argv[2])) { await p.goto('/account.php?p=change-password'); const f = p.locator('main form:has(input[type=password])').first(); const ins = f.locator('input[type=password]');
  await ins.nth(0).fill(cur); await ins.nth(1).fill(n1); if (await ins.count() > 2) await ins.nth(2).fill(n2);
  await f.evaluate(x=>x.noValidate=true); await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]); await p.waitForTimeout(400);
  console.log(JSON.stringify([cur,n1,n2]), '->', p.url(), '|', (await p.locator('main').innerText()).replace(/\s+/g,' ').replace(/^.*Súkromie a dáta/,'').slice(0,250)); }
 await ctx.storageState({path:L.S+'/cust-sk.json'}); console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const [o, e] of JSON.parse(process.argv[2])) { await p.goto('/?page=order-status'); const f = p.locator('main form').first();
  const ins = f.locator('input:not([type=hidden])'); console.log('fields', JSON.stringify(await ins.evaluateAll(es=>es.map(x=>x.name))));
  await f.locator('input[name=order_number], input[name=order]').first().fill(o); await f.locator('input[type=email], input[name=email]').first().fill(e);
  await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]); console.log(o, e, '->', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,400)); }
 console.log(log.join('\n')); await b.close(); })();

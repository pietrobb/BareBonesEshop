const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const q of JSON.parse(process.argv[2])) { const r = await p.goto('/?page=search&q=' + encodeURIComponent(q));
  const names = await p.locator('main .product-card h2, main .product-card h3, main .product-card .product-name, main [class*=product] a[href*="/product/"]').evaluateAll(es=>[...new Set(es.map(e=>e.textContent.trim()).filter(Boolean))]);
  const h = (await p.locator('main h1').first().innerText().catch(()=>'')); const msg = (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,200);
  console.log(JSON.stringify(q), r.status(), 'H1=', h, '|', names.length, JSON.stringify(names.slice(0,6)), names.length? '' : '| MAIN: '+msg); }
 console.log(log.join('\n')); await b.close(); })();

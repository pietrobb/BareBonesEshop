// R72 #15: product form category pickers by name path (main, extra categories), attribute page, products filter. node catsel.js [productId]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 for (const u of ['/admin.php?p=product', '/admin.php?p=product&id=' + (process.argv[2] || 17)]) { await p.goto(u);
  for (const sel of ['[name=category_id]', '#extra-categories']) console.log(u, sel, JSON.stringify(await p.locator(sel).evaluate(s => [...s.options].slice(0, 9).map(o => o.text.trim() + (o.selected ? '*' : '')))));
 }
 await p.goto('/admin.php?p=attributes'); const a = p.locator('a[href*="p=attribute&id="]').first(); if (await a.count()) { await a.click(); await p.waitForLoadState();
  console.log('ATTR', JSON.stringify(await p.locator('label.cat-item').evaluateAll(ls => ls.slice(0, 8).map(l => l.innerText.replace(/\s+/g, ' ').trim() + ' |search=' + l.dataset.search)))); }
 await p.goto('/admin.php?p=products'); console.log('FILTER', JSON.stringify(await p.locator('main select').evaluateAll(ss => ss.map(s => s.name + ':' + [...s.options].slice(0, 6).map(o => o.text.trim()).join(',')))));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

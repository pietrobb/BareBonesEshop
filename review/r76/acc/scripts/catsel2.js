// R75 #14: product form main category: selected option = DB category, label path by names; save keeps it. node catsel2.js productId
const L = require('./lib.js'); const id = process.argv[2] || 17;
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/admin.php?p=product&id=' + id + '&lang=en'); const sel = p.locator('[name=category_id]');
 console.log('selected', JSON.stringify(await sel.evaluate(s => [s.value, s.options[s.selectedIndex].text])), 'count', await sel.evaluate(s => s.options.length), 'deepest', JSON.stringify(await sel.evaluate(s => [...s.options].map(o => o.text).sort((a, b) => b.split('›').length - a.split('›').length)[0])));
 console.log('DB', L.sql(`select p.category_id, c.name, c.slug from products p join categories c on c.id=p.category_id where p.id=${id}`).split('\n')[1]);
 console.log('a11y label', await sel.evaluate(s => (s.labels[0] && s.labels[0].innerText) || s.getAttribute('aria-label')));
 const opts = await sel.evaluate(s => [...s.options].map(o => o.value + '=' + o.text));
 await sel.selectOption({ index: 3 }); const want = await sel.inputValue();
 await Promise.all([p.waitForLoadState(), p.locator('form:has([name=category_id]) button[type=submit]').first().click()]); console.log('saved:', await L.flash(p));
 await p.goto('/admin.php?p=product&id=' + id + '&lang=en'); console.log('after save selected', JSON.stringify(await p.locator('[name=category_id]').evaluate(s => [s.value, s.options[s.selectedIndex].text])), 'wanted', want);
 if (log.length) console.log(log.join('\n')); await b.close(); })();

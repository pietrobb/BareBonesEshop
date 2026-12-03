// registration / checkout field errors without browser validation (novalidate)
const L = require('./lib.js');
(async () => { const [email, name, lang] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage();
 await p.goto('/account.php?p=register' + (lang ? '&lang=' + lang : '')); await p.waitForTimeout(3500);
 const f = p.locator('form:has([name=action][value=register])'); await f.evaluate(e => e.setAttribute('novalidate', ''));
 await f.locator('[name=name]').fill(name); await f.locator('[name=email]').fill(email); await f.locator('[name=password]').fill('Zuzana-Passw0rd-2026');
 await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]);
 console.log(email, '|', name, '->', (await L.flash(p)) || (await p.innerText('main')).slice(0,300).replace(/\s+/g,' '), '| aria-invalid:', JSON.stringify(await p.locator('[aria-invalid=true]').evaluateAll(es=>es.map(e=>e.name))), 'focus:', await p.evaluate(()=>document.activeElement?.name||document.activeElement?.tagName)); await b.close(); })();

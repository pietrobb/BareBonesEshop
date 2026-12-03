const L = require('./lib.js');
(async () => { const [pid, vs] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const v of JSON.parse(vs)) { await p.goto('/admin.php?p=product&id=' + pid);
  for (const [k, val] of Object.entries(v)) { const el = p.locator(`[name="variants[new][${k}]"]`); const tag = await el.evaluate(e=>e.tagName); if (tag==='SELECT') await el.selectOption(val); else await el.fill(val); }
  await Promise.all([p.waitForLoadState(), p.locator('form[action*=variants_save] button[type=submit]').click()]); console.log('FLASH', await L.flash(p)); }
 const t = await p.locator('form[action*=variants_save]').innerText(); console.log(t.slice(0,1500));
 console.log(log.join('\n')); await b.close(); })();

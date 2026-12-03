// INST=sk node addstore.js id name prefix locale currency
const L = require('./lib.js');
(async () => { const [id,name,pre,loc,cur] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=stores'); const f = p.locator('form[action$="action=add"]');
 await f.locator('[name=id]').fill(id); await f.locator('[name=name]').fill(name); await f.locator('[name=url_prefix]').fill(pre);
 for (const [k,v] of [['default_locale',loc],['currency',cur]]) { const el=f.locator(`[name=${k}]`); if (await el.evaluate(e=>e.tagName)==='SELECT') await el.selectOption(v); else await el.fill(v); }
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]); console.log('FLASH', await L.flash(p));
 console.log((await p.locator('main').innerText()).replace(/\s+/g,' ').match(/.{0,200}${name}.{0,400}/)?.[0]);
 await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage();
 await p.goto('/account.php?p=addresses'); const f = p.locator('main form:has([name=street])').last();
 console.log(JSON.stringify(await f.locator('input,select').evaluateAll(es=>es.map(e=>e.name+':'+e.type+(e.tagName==='SELECT'?'['+[...e.options].map(o=>o.value).slice(0,5)+']':'')))));
 const vals = {name:'Mila Šťastná', street:'Dlhá 7', city:'Nitra', zip:'94901', phone:'+421905000111'}; for (const [k,v] of Object.entries(vals)) { const el=f.locator(`[name=${k}]`); if (await el.count()) await el.fill(v); }
 const t = f.locator('select[name=type]'); if (await t.count()) await t.selectOption({index: +(process.argv[2]||0)});
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]); console.log((await L.flash(p)), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500)); await b.close(); })();

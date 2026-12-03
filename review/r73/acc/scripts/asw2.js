// INST=sk node asw2.js storeId : switch admin store, saves state
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php'); const f = p.locator('form:has(select[name=store])').first(); await f.locator('select[name=store]').selectOption(process.argv[2]);
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]); console.log('SWITCHED', p.url(), await L.flash(p));
 await ctx.storageState({ path: L.S + '/admin-state-' + L.INST + '.json' }); await b.close(); })();

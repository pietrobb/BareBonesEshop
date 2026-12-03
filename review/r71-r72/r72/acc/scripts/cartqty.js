const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE,storageState:process.argv[2]}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=cart'); const q = p.locator('input[name=quantity]').first(); console.log('before', await q.inputValue());
 for (const v of process.argv.slice(3)) { await q.fill(v); await q.press('Enter'); await p.waitForLoadState(); await p.waitForTimeout(800);
   console.log('set', v, '->', await p.locator('input[name=quantity]').first().inputValue().catch(()=>'(gone)'), '|', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,260)); }
 await ctx.storageState({path:process.argv[2]}); console.log(log.join('\n')); await b.close(); })();

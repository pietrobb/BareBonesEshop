// INST=sk node rmaact.js rmaId status  -> click the RMA status button
const L = require('./lib.js');
(async () => { const [id, st] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await p.goto('/admin.php?p=rma'); const f = p.locator(`form:has(input[name=rma_id][value="${id}"]):has(input[name=status][value="${st}"])`).first();
 if (!await f.count()) { console.log('NO BUTTON for', st); console.log((await p.innerText('main')).slice(-800)); await b.close(); return; }
 await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]); await p.waitForTimeout(500);
 console.log('FLASH', await L.flash(p)); console.log(log.join('\n')); await b.close(); })();

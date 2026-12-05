// admin Returns page: walk return RMA through approved/received/refunded; prints flashes and (after Refunded) the page it lands on.
// INST=sq node rmaui.js RMA_ID [lang]
const L = require('./lib.js');
(async () => { const [rma, lg] = [process.argv[2], process.argv[3] || 'en']; const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 for (const st of ['approved', 'received', 'refunded']) { await p.goto(`/admin.php?p=rma&lang=${lg}`);
   const f = p.locator(`form:has(input[name=rma_id][value="${rma}"]):has(input[name=status][value=${st}])`).first();
   if (!(await f.count())) { console.log(' no form for', st, (await p.locator(`tr:has(input[name=rma_id][value="${rma}"])`).first().innerText().catch(()=>'')).replace(/\s+/g,' ').slice(0,300)); continue; }
   await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').first().click()]); await p.waitForLoadState(); console.log(' rma', st, '->', await L.flash(p)); }
 await b.close(); })();

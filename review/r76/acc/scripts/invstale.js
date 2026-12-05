// R76 #8: stale Awaiting payments tab: order listed (owes), then its return is credited in full in another tab; "Mark as paid" in the stale tab.
// INST=sq node invstale.js ORDER_ID RMA_ID [lang]
const L = require('./lib.js');
(async () => { const [id, rma, lang] = [process.argv[2], process.argv[3], process.argv[4] || 'en']; const b = await L.chromium.launch(); const ctx = await L.adminContext(b);
 const a = await ctx.newPage(); a.on('dialog', d => d.accept()); await a.goto('/admin.php?p=awaiting_payment&lang=' + lang);
 const form = a.locator(`form:has(input[name=id][value="${id}"])`); console.log('listed before:', await form.count(), (await a.locator(`tr:has(input[name=id][value="${id}"])`).innerText().catch(()=>'')).replace(/\s+/g,' '));
 const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 for (const [bt, extra] of [['Approve', {}], ['Received', { disposition: 'restock' }], ['Refunded', {}]]) {
   await p.goto('/admin.php?p=rma&lang=en'); const f = p.locator(`form:has(input[name=rma_id][value="${rma}"]):has(button:has-text("${bt}"))`).first();
   for (const [k, v] of Object.entries(extra)) { const el = f.locator(`[name="${k}"]`).first(); if (await el.count()) await el.selectOption(v).catch(() => el.fill(v)); }
   await Promise.all([p.waitForLoadState(), f.locator('button', { hasText: bt }).first().click()]); await p.waitForLoadState(); console.log(bt, '->', await L.flash(p)); }
 await Promise.all([a.waitForLoadState(), form.locator('button[type=submit]').click()]); await a.waitForLoadState();
 console.log('stale Mark as paid ->', await L.flash(a)); console.log('listed after:', await a.locator(`form:has(input[name=id][value="${id}"])`).count());
 await b.close(); })();

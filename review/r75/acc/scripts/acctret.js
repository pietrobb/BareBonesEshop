// account returns page: request a return (order number, "itemIndex:qty,..."), with IBAN. node acctret.js STATEFILE ORDERNUM "0:1" IBAN
const L = require('./lib.js'); const [SF, ON, SEL, IBAN] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, storageState: SF, viewport: {width: 375, height: 740} }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/account.php?p=returns'); console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 const f = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`); const nums = f.locator('input[type=number]');
 for (const s of SEL.split(',')) { const [i, q] = s.split(':'); await nums.nth(+i).fill(q); }
 await f.locator('textarea[name=reason]').fill('Nesedí veľkosť'); if (await f.locator('[name=refund_iban]').count()) await f.locator('[name=refund_iban]').fill(IBAN || '');
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]);
 console.log('AFTER', (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

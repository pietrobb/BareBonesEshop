// R75: account returns form: domestic account (iban_converted), reload clears, 375px, aria-describedby target exists. node acctiban2.js STATEFILE ORDERNUM ACCOUNT
const L = require('./lib.js'); const [SF, ON, ACC] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, storageState: SF, viewport: { width: 375, height: 740 } }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/account.php?p=returns' + (process.env.LANGQ || '')); const f = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`);
 await f.locator('input[type=number]').first().fill('2'); await f.locator('textarea[name=reason]').fill('Zlá veľkosť <b>x</b>'); await f.locator('[name=refund_iban]').fill(ACC);
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]);
 const g = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`); const ib = g.locator('[name=refund_iban]');
 console.log('URL', p.url(), '| flash:', (await L.flash(p)).slice(0, 250));
 console.log('iban', JSON.stringify(await ib.inputValue()), 'aria-invalid', await ib.getAttribute('aria-invalid'), 'describedby', await ib.getAttribute('aria-describedby'),
  'qty', await g.locator('input[type=number]').first().inputValue(), 'reason', JSON.stringify(await g.locator('textarea').inputValue()), 'focus', await p.evaluate(() => document.activeElement && (document.activeElement.name || document.activeElement.tagName)));
 const ids = (await ib.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean); for (const id of ids) console.log('  describedby #' + id, await p.locator('#' + id).count() ? JSON.stringify((await p.locator('#' + id).innerText()).slice(0, 120)) : 'MISSING');
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); await p.screenshot({ path: L.S + '/shots/acctiban2-' + L.INST + '.png', fullPage: true });
 await p.reload(); const h = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`);
 console.log('after reload: iban', JSON.stringify(await h.locator('[name=refund_iban]').inputValue()), 'qty', await h.locator('input[type=number]').first().inputValue(), 'aria-invalid', await h.locator('[name=refund_iban]').getAttribute('aria-invalid'));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

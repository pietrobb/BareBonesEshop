// sibling of R73 #23: the account returns form after a refused IBAN (aria-invalid, focus, kept values). node acctiban.js STATEFILE ORDERNUM
const L = require('./lib.js'); const [SF, ON] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, storageState: SF }); const p = await ctx.newPage();
 await p.goto('/account.php?p=returns'); const f = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`);
 await f.locator('input[type=number]').first().fill('1'); await f.locator('textarea[name=reason]').fill('Nesedí'); await f.locator('[name=refund_iban]').fill('SK00 1234');
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]);
 const g = p.locator(`form.rma-form:has(h3:has-text("${ON}"))`);
 console.log('URL', p.url(), '| flash:', (await L.flash(p)).slice(0, 150));
 console.log('after: iban value', JSON.stringify(await g.locator('[name=refund_iban]').inputValue().catch(() => '-')), '| aria-invalid', await g.locator('[name=refund_iban]').getAttribute('aria-invalid').catch(() => '-'), '| qty kept', await g.locator('input[type=number]').first().inputValue().catch(() => '-'), '| reason kept', JSON.stringify(await g.locator('textarea').inputValue().catch(() => '-')), '| focus', await p.evaluate(() => document.activeElement && (document.activeElement.name || document.activeElement.tagName)));
 await b.close(); })();

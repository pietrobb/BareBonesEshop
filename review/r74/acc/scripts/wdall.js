// withdraw from all lines, given IBAN. node wdall.js ORDER EMAIL IBAN
const L = require('./lib.js');
(async () => { const [ord, em, iban] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE }); const p = await ctx.newPage();
 await p.goto((process.env.PFX||'') + '/?page=withdrawal'); await p.fill('#withdrawal-order', ord); await p.fill('#withdrawal-email', em);
 await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]);
 const fm = p.locator('main form:has([name=withdrawal_step][value=confirm])'); console.log('REVIEW', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,400));
 if (await fm.locator('[name=refund_iban]').count()) await fm.locator('[name=refund_iban]').fill(iban || '');
 for (let i = 0; i < 2 && await p.locator('main form:has([name=withdrawal_step][value=confirm])').count(); i++) await Promise.all([p.waitForLoadState(), p.locator('main form:has([name=withdrawal_step][value=confirm]) button[type=submit]').last().click()]);
 console.log('RESULT', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500)); await b.close(); })();

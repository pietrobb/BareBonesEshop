// log the e2e customer in and save its storage state: node clogin.js [email] [password] [outfile]
const L = require('./lib.js');
(async () => { const [em, pw, out] = [process.argv[2] || L.STATE.customer.email, process.argv[3] || L.STATE.customer.password, process.argv[4] || L.S + '/cust-' + L.INST + '.json'];
 const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE }); const p = await ctx.newPage();
 await p.goto('/account.php?p=login'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('#account-login-email', em); await p.fill('#account-login-password', pw);
 await Promise.all([p.waitForLoadState(), p.locator('form:has(#account-login-email) button[type=submit], form:has(#account-login-email) button').first().click()]);
 console.log(p.url(), (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 150)); await ctx.storageState({ path: out }); await b.close(); })();

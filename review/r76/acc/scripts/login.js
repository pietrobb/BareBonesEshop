// node login.js who [secretKey=secret]: fresh sign-in, prints result
const L = require('./lib.js'); const who = process.argv[2]; const key = process.argv[3] || 'secret';
(async () => { const b = await L.chromium.launch(); const p = await (await b.newContext({ baseURL: L.BASE })).newPage(); await p.goto('/admin.php?lang=en');
 await p.fill('input[name="admin_username"]', L.STATE[who].username); await p.fill('input[name="admin_password"]', L.STATE[who].password);
 if (L.STATE[who][key]) await p.fill('input[name="admin_mfa"]', L.totp(L.STATE[who][key], await L.freshStep()));
 await Promise.all([p.waitForLoadState(), p.click('button[type="submit"]')]);
 console.log(who, key, (await p.locator('input[name="admin_username"]').count()) ? 'REFUSED: ' + (await L.flash(p)) : 'SIGNED IN ' + p.url()); await b.close(); })();

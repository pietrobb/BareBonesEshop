// R75: recovery sign-in in a failed restore window: who signs in, the page, backups form (no MFA field), restore with the password. node recov.js who [restore]
const L = require('./lib.js'); const who = process.argv[2];
(async () => { const b = await L.chromium.launch(); const p = await (await b.newContext({ baseURL: L.BASE })).newPage(); const log = []; L.watch(p, log); p.on('dialog', d => d.accept());
 await p.goto('/admin.php?lang=' + (process.env.LG || 'en')); console.log('LOGIN PAGE', (await p.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300));
 await p.fill('input[name="admin_username"]', L.STATE[who].username); await p.fill('input[name="admin_password"]', L.STATE[who].password);
 if (L.STATE[who].secret && await p.locator('input[name="admin_mfa"]').count()) await p.fill('input[name="admin_mfa"]', L.totp(L.STATE[who].secret, await L.freshStep()));
 await Promise.all([p.waitForLoadState(), p.click('button[type="submit"]')]);
 if (await p.locator('input[name="admin_username"]').count()) { console.log(who, 'REFUSED', await L.flash(p)); await b.close(); return; }
 console.log(who, 'SIGNED IN', p.url(), '| nav', JSON.stringify(await p.locator('nav a').allInnerTexts()));
 await p.goto('/admin.php?p=backups&lang=en'); const f = p.locator('form[action$="action=download"]');
 console.log('BACKUPS', (await p.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 900));
 console.log('fields', JSON.stringify(await f.locator('input:not([type=hidden]), button').evaluateAll(es => es.map(e => (e.name || e.innerText.trim()) + ':' + e.type))));
 await p.goto('/admin.php?p=my_account&lang=en'); console.log('MY ACCOUNT ->', p.url(), (await p.locator('body').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 150));
 if (process.argv[3] === 'restore') { await p.goto('/admin.php?p=backups&lang=en'); await f.locator('[name=path]').nth(+(process.env.IDX || 1)).check(); await f.locator('[name=current_password]').fill(L.STATE[who].password); await f.locator('[name=confirm_restore]').check();
   await Promise.all([p.waitForLoadState(), f.locator('button[formaction*=restore]').click()]); console.log('RESTORE ->', p.url(), (await p.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 400)); }
 if (log.length) console.log(log.slice(0, 5).join('\n')); await b.close(); })();

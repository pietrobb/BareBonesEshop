// node enroll.js who: My account "new TOTP" (with the current code when the account has one); saves the new secret in the state file
const L = require('./lib.js'); const who = process.argv[2];
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who }); const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 await p.goto('/admin.php?p=my_account&lang=en'); const f = p.locator('form[action*="action=mfa"]');
 await f.locator('[name=current_password]').fill(L.STATE[who].password); if (await f.locator('[name=current_mfa]').count()) await f.locator('[name=current_mfa]').fill(await L.code(who)); else console.log('no code field (account without MFA)');
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').click()]); console.log('FLASH', await L.flash(p));
 const card = p.locator('[data-my-account-enrollment]'); if (await card.count()) { const secret = (await card.locator('p code').first().innerText()).trim();
  const st = JSON.parse(L.fs.readFileSync(L.S + '/state-' + L.INST + '.json', 'utf8')); st[who].old_secret = st[who].secret; st[who].secret = secret; L.fs.writeFileSync(L.S + '/state-' + L.INST + '.json', JSON.stringify(st, null, 1)); console.log('saved new secret'); }
 await b.close(); L.fs.rmSync(L.S + '/admin-state-' + L.INST + '-' + who + '.json', { force: true }); })();

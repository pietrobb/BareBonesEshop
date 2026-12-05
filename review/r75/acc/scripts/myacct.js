// R75: My account TOTP change needs the current code (R74 medium 1 UI). node myacct.js [who=mfa2]
const L = require('./lib.js'); const who = process.argv[2] || 'mfa2';
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who }); const p = await ctx.newPage(); const log = []; L.watch(p, log); p.on('dialog', d => d.accept());
 const form = () => p.locator('form[action*="action=mfa"]');
 for (const lang of ['sk', 'cs', 'hu', 'en', 'de', 'pl']) { await p.goto('/admin.php?p=my_account&lang=' + lang);
   console.log(lang, JSON.stringify(await form().locator('label').allInnerTexts()), 'inputs', JSON.stringify(await form().locator('input:not([type=hidden])').evaluateAll(es => es.map(e => e.name + (e.required ? '*' : '') + ':' + e.autocomplete))), 'RAW', JSON.stringify(await L.rawKeys(p))); }
 const submit = async (pw, code, strip) => { await p.goto('/admin.php?p=my_account&lang=en'); const f = form();
   if (strip) await f.locator('input').evaluateAll(es => es.forEach(e => e.removeAttribute('required')));
   await f.locator('[name=current_password]').fill(pw); if (await f.locator('[name=current_mfa]').count()) await f.locator('[name=current_mfa]').fill(code);
   await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').click()]); return (await L.flash(p)) + ' | enrollment card: ' + await p.locator('[data-my-account-enrollment]').count(); };
 console.log('password only (required stripped):', await submit(L.STATE[who].password, '', true));
 console.log('wrong code:', await submit(L.STATE[who].password, '000000', false));
 console.log('wrong password + right code:', await submit('nope-nope-nope', await L.code(who), false));
 const r = await submit(L.STATE[who].password, await L.code(who), false); console.log('right code:', r);
 const card = p.locator('[data-my-account-enrollment]');
 if (await card.count()) { const svg = card.locator('svg'); console.log('QR svg', await svg.count(), 'size', JSON.stringify(await svg.first().boundingBox())); await card.screenshot({ path: L.S + '/shots/myacct-qr-' + L.INST + '.png' });
   const secret = (await card.locator('p code').first().innerText()).trim(); const codes = (await card.locator('p.muted code').last().innerText()).trim();
   console.log('new secret', secret.slice(0, 4) + '…', 'recovery codes line', codes.slice(0, 40));
   const st = JSON.parse(L.fs.readFileSync(L.S + '/state-' + L.INST + '.json', 'utf8')); st[who].old_secret = st[who].secret; st[who].secret = secret; L.fs.writeFileSync(L.S + '/state-' + L.INST + '.json', JSON.stringify(st, null, 1)); }
 if (log.length) console.log(log.join('\n')); await b.close(); })();

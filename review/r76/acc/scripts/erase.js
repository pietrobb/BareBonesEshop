// R73 #22: the erase word without diacritics is accepted; the refusal message. node erase.js email word [prefix] [lang]
const L = require('./lib.js'); const [EM, WORD, PFX = '', LANG = ''] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage();
 await p.goto(PFX + '/account.php?p=login' + (LANG ? '&lang=' + LANG : '')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('#account-login-email', EM); await p.fill('#account-login-password', 'Erase-Passw0rd-2026'); await Promise.all([p.waitForLoadState(), p.locator('form:has(#account-login-email) button').first().click()]);
 await p.goto(PFX + '/account.php?p=privacy' + (LANG ? '&lang=' + LANG : '')); const f = p.locator('main form:has(input[type=password])').last();
 const lab = await f.locator('label').allInnerTexts(); const txt = f.locator('input[type=text], input:not([type])').first();
 await txt.fill(WORD); await f.locator('input[type=password]').fill('Erase-Passw0rd-2026');
 p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit], button').last().click()]);
 console.log(JSON.stringify(WORD), PFX || '/', LANG, '| labels', JSON.stringify(lab), '->', p.url(), '|', ((await L.flash(p)) || (await p.innerText('main')).replace(/\s+/g,' ')).slice(0,250));
 console.log(L.sql(`select id,email,status from customers where email like '%${EM.split('@')[0]}%' or id in (select id from customers where email not like '%@%')`).split('\n').slice(0,3).join(' / '));
 await b.close(); })();

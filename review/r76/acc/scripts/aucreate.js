// R73 medium 1 sibling: creating an admin takes the actor's TOTP code (TOTP actor) or no code (non-TOTP actor). WHO=admin|nomfa node aucreate.js username role [code|good|none]
const L = require('./lib.js'); const WHO = process.env.WHO || 'admin'; const [U, ROLE, MODE = 'good'] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: WHO }); const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 await p.goto('/admin.php?p=admin_users&lang=en'); const f = p.locator('form[action*="action=create"]');
 console.log(WHO, 'create form fields:', JSON.stringify(await f.locator('input:not([type=hidden]), select').evaluateAll(es => es.map(e => e.name + (e.required ? '*' : '') + (e.labels && e.labels.length ? '' : '(nolabel)')))));
 await f.locator('[name=username]').fill(U); await f.locator('[name=role]').selectOption(ROLE); await f.locator('[name=password]').fill('Some-Long-Passw0rd-2026'); await f.locator('[name=current_password]').fill(L.STATE[WHO].password);
 if (await f.locator('[name=current_mfa]').count()) await f.locator('[name=current_mfa]').fill(MODE === 'good' ? await L.code(WHO) : MODE === 'none' ? '' : MODE);
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').click()]);
 console.log(WHO, U, ROLE, MODE, '->', (await p.locator('.flash').allInnerTexts()).join(' | ').replace(/\s+/g, ' ').slice(0, 200), '| row:', await p.locator(`tr:has(td:text-is("${U}"))`).count());
 await b.close(); })();

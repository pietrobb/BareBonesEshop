// restore without the second factor (TOTP admin) is refused; the page keeps working. node rst.js [code]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); p.on('dialog', d => { console.log('DIALOG', d.message().slice(0, 100)); d.accept(); });
 await p.goto('/admin.php?p=backups&lang=en'); const f = p.locator('form[action$="action=download"]'); await f.locator('[name=path]').first().check();
 await f.locator('[name=current_password]').fill(L.STATE.admin.password); await f.locator('[name=current_mfa]').fill(process.argv[2] || ''); await f.locator('[name=confirm_restore]').check();
 const btns = await f.locator('button').evaluateAll(bs => bs.map(b => b.innerText + ' formaction=' + b.getAttribute('formaction')));
 console.log('BUTTONS', JSON.stringify(btns));
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]);
 console.log('FLASH', (await p.locator('.flash').allInnerTexts()).join(' | ').replace(/\s+/g, ' ')); await b.close(); })();

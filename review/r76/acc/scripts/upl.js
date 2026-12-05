// R73 #19 / medium 1 UI: backup upload with/without the second factor; the failure names its reason translated. WHO=admin|nomfa node upl.js FILE [code|good|none] [lang]
const L = require('./lib.js'); const WHO = process.env.WHO || 'admin';
(async () => { const [file, mode = 'good', lang = 'sk'] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: WHO }); const p = await ctx.newPage();
 await p.goto('/admin.php?p=backups&lang=' + lang); const f = p.locator('form[action$="action=upload"]'); await f.locator('[name=bundle]').setInputFiles(file); await f.locator('[name=current_password]').fill(L.STATE[WHO].password);
 if (await f.locator('[name=current_mfa]').count()) await f.locator('[name=current_mfa]').fill(mode === 'good' ? await L.code(WHO) : (mode === 'none' ? '' : mode));
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]);
 console.log(WHO, mode, lang, 'FLASH', (await p.locator('.flash').allInnerTexts()).join(' | ').replace(/\s+/g,' '), '| RAW', JSON.stringify(await L.rawKeys(p)));
 await b.close(); })();

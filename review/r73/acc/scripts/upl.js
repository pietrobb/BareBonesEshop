const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=backups'); const f = p.locator('form[action$="action=upload"]'); await f.locator('[name=bundle]').setInputFiles(process.argv[2]); await f.locator('[name=current_password]').fill('OwnerPassw0rd!2026');
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]); console.log('FLASH', (await p.locator('.flash').allInnerTexts()).join(' | ').replace(/\s+/g,' '));
 console.log(await p.locator('.flash').first().evaluate(e=>e.outerHTML.slice(0,800)).catch(()=>'')); await b.close(); })();

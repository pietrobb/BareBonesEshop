const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=stores'); const f = p.locator('form[action*="action=save&store=default"]');
 for (const l of process.argv[2].split(',')) await f.locator(`input[type=checkbox][name="languages[]"][value=${l}]`).check();
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').first().click()]); console.log('FLASH', (await p.locator('.flash,[role=alert],[role=status]').allInnerTexts()).join('|'));
 console.log(log.join('\n')); await b.close(); })();

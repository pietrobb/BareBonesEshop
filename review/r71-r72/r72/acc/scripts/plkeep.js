const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=price_lists&id=1'); const f = p.locator('form[action*="action=prices"]');
 await f.locator('[name=prices]').fill(process.argv[2]); await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]);
 console.log('FLASH', await p.locator('.flash,[role=alert],[role=status]').allInnerTexts());
 console.log('TEXTAREA AFTER:', JSON.stringify(await p.locator('form[action*="action=prices"] [name=prices]').inputValue()));
 await b.close(); })();

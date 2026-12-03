const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php?p=order&id=' + process.argv[2]);
 console.log(L.INST, 'manual refund amount prefill:', await p.locator('form[data-manual-refund] [name=amount]').inputValue().catch(()=>'none'));
 const tl = p.locator('table:near(h3)').filter({hasText: /Bezahlt|Zaplaten|Fizetve/}); console.log(JSON.stringify(await p.locator('h3').allInnerTexts())); await b.close(); })();

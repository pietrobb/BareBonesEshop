const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); let alerted = false; p.on('dialog', d => { alerted = true; d.dismiss(); });
 await p.goto('/admin.php?p=price_lists&id=1'); const f = p.locator('form[action*="action=prices"]');
 await f.locator('[name=prices]').fill('TSHIRT-BLK-M | 1 | 499\n</textarea><img src=x onerror=alert(1)> | 1 | x');
 await Promise.all([p.waitForLoadState(), f.locator('button').first().click()]); await p.waitForTimeout(500);
 console.log('FLASH', await L.flash(p)); console.log('alert fired:', alerted, '| img injected:', await p.locator('img[src=x]').count());
 console.log('TEXTAREA', JSON.stringify(await p.locator('form[action*="action=prices"] [name=prices]').inputValue()));
 console.log('URL', p.url()); await p.goto('/admin.php?p=price_lists&id=1'); console.log('after GET:', JSON.stringify(await p.locator('form[action*="action=prices"] [name=prices]').inputValue()));
 await b.close(); })();

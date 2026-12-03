const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=shipping'); console.log(JSON.stringify(await p.locator('[data-shipping-file-method]').evaluateAll(fs=>fs.map(f=>f.dataset.shippingFileMethod+': '+[...f.elements].filter(e=>e.name&&e.type!=='hidden').map(e=>e.name+'='+(e.type==='checkbox'?e.checked:e.value)).join(' ')))).replace(/","/g,'"\n"'));
 await b.close(); })();

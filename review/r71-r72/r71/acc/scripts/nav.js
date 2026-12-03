const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php');
 console.log(JSON.stringify(await p.locator('nav a, aside a').evaluateAll(as=>as.map(a=>a.innerText.trim()+'='+a.getAttribute('href')))));
 await b.close(); })();

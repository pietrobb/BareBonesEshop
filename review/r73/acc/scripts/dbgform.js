const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto(process.argv[2]); console.log(await p.locator(process.argv[3]).first().evaluate(e => e.outerHTML.slice(0, 2500))); await b.close(); })();

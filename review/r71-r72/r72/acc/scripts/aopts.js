const L = require('./lib.js');
(async () => { const [id] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php?p=order&id=' + id);
 console.log(JSON.stringify(await p.locator('select[name=new_status] option').evaluateAll(o=>o.map(x=>x.value+'='+x.textContent.trim()))));
 console.log((await p.innerText('main')).match(/(Faktúr|Rechnung|Számla)[^\n]*\n[^\n]*/g)); await b.close(); })();

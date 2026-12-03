const L = require('./lib.js');
(async () => { const [id, st] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=rma'); const csrf = await p.locator('input[name=csrf_token]').first().inputValue();
 const r = await p.evaluate(async ([id, st, csrf]) => { const res = await fetch('admin.php?p=rma&action=status', {method:'POST', body:new URLSearchParams({csrf_token:csrf, rma_id:id, status:st}), redirect:'follow'}); const t = await res.text(); const d = new DOMParser().parseFromString(t,'text/html'); return res.status+' '+[...d.querySelectorAll('.flash, .alert, [role=alert]')].map(e=>e.textContent.trim()).join(' | '); }, [id, st, csrf]);
 console.log('RESULT', r); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto('/admin.php?p=customer&id=2');
 const r = await p.evaluate(async () => { const f = document.querySelector('form[action*="action=export"]'); const res = await fetch(f.action, {method:'POST', body:new URLSearchParams(new FormData(f))}); return res.status+' '+res.headers.get('content-type')+' '+(await res.text()).slice(0,200); });
 console.log(r); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, {viewport:{width:375,height:700}}); const p = await ctx.newPage();
 await p.goto('/admin.php?p=rma'); 
 const info = await p.evaluate(() => { const t = document.querySelector('main table'); let s = t.parentElement; while (s && !/(auto|scroll)/.test(getComputedStyle(s).overflowX)) s = s.parentElement; const r = {tableW: t.scrollWidth, scroller: s ? s.className + ' ' + s.clientWidth + '/' + s.scrollWidth : 'none'}; if (s) s.scrollLeft = s.scrollWidth; const btn = document.querySelector('[data-rma-keep-amount]'); r.btnW = btn ? Math.round(btn.getBoundingClientRect().width) : null; return r; });
 console.log(JSON.stringify(info)); await p.screenshot({path: L.S + '/shots/rma-' + L.INST + '-375-scrolled.png'}); await b.close(); })();

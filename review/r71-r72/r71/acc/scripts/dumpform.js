const L = require('./lib.js');
(async () => { const [url, needle] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto(url);
 console.log(await p.evaluate((n)=>{ const h=document.documentElement.outerHTML; const i=h.indexOf(n); return h.slice(Math.max(0,i-1500), i+1500); }, needle)); await b.close(); })();

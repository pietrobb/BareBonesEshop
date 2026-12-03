const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(process.argv[2]);
 console.log(JSON.stringify(await p.evaluate((sels)=>sels.map(s=>{const e=document.querySelector(s); if(!e) return s+': none'; const c=getComputedStyle(e); return s+': font='+c.fontFamily+' size='+c.fontSize+' display='+c.display+' src='+(e.currentSrc||e.getAttribute('src')||'')+' html='+e.outerHTML.slice(0,200)}), JSON.parse(process.argv[3])), null, 1));
 console.log(await p.evaluate(()=>[...document.styleSheets].map(s=>s.href).join('\n')));
 console.log(log.join('\n')); await b.close(); })();

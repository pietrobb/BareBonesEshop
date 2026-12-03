const L = require('./lib.js');
(async () => { const [url, shot] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:800}}); const p = await ctx.newPage(); await p.goto(url);
 console.log((await p.innerText('body')).replace(/\n+/g,' | ').slice(0,400)); console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); if (shot) await p.screenshot({path:L.S+'/shots/'+shot+'.png', fullPage:true}); await b.close(); })();

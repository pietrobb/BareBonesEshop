const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, javaScriptEnabled:false}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 const r = await p.goto('/' + (process.env.PATHQ||'')); console.log('HOME', r.status());
 const btn = p.locator('#cc-banner button[value=' + (process.env.VAL||'banner_accept_all') + ']').first();
 const [resp] = await Promise.all([p.waitForResponse(r=>r.request().method()==='POST'), btn.click()]); await p.waitForLoadState();
 console.log('POST', resp.status(), resp.url(), '-> now', p.url(), 'banner visible', await p.locator('#cc-banner').isVisible().catch(()=>false));
 console.log((await p.innerText('body')).replace(/\s+/g,' ').slice(0,300));
 console.log('cookies', JSON.stringify((await ctx.cookies()).map(c=>c.name+'='+c.value.slice(0,60))));
 console.log(log.join('\n')); await b.close(); })();

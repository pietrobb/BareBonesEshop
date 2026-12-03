const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, ...(process.env.ST?{storageState:process.env.ST}:{})}); const p = await ctx.newPage(); const reqs=[]; p.on('request', r=>{ if (r.method()==='POST') reqs.push(r.url()+' '+(r.postData()||'').slice(0,200)); });
 await p.goto('/product/pro-atlas-ikea-1'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 const btns = p.locator('form button[type=submit]').filter({hasText: /košík|košíku|cart|Warenkorb|kosár|koszyk/i}); console.log('buttons', await btns.count(), JSON.stringify(await btns.allInnerTexts()));
 await btns.first().click(); await p.waitForTimeout(1500);
 await p.goto('/?page=cart'); console.log((await p.innerText('main')).slice(0,400).replace(/\s+/g,' ')); console.log(reqs.join('\n')); await b.close(); })();

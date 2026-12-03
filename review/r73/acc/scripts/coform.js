const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage();
 await p.goto('/product/' + process.argv[2]); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.locator('form button[type=submit]').filter({hasText: /cart|Warenkorb|kosár|košík/i}).first().click(); await p.waitForTimeout(900);
 await p.goto('/?page=checkout'); console.log(JSON.stringify(await p.locator('form:has(.btn-checkout) input[type=checkbox]').evaluateAll(es=>es.map(e=>e.name+' req='+e.required+' :: '+(e.closest('label')||e.parentElement).innerText.replace(/\s+/g,' ').slice(0,160)))));
 await b.close(); })();

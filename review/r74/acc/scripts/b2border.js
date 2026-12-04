// B2B checkout with JS: order on invoice inside the limit, then the over-limit express choice is refused/hidden. node b2border.js [ship=gls]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: L.S + '/cust-' + L.INST + '.json'}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=checkout'); const f = p.locator('form[data-checkout-form]'); await p.waitForTimeout(1000);
 await p.locator(`input[name=shipping_method][value=${process.argv[2] || 'gls'}]`).check(); await p.waitForTimeout(1500);
 await p.locator('input[name=payment][value=invoice]').check(); await p.waitForTimeout(600);
 for (const c of await p.locator('input[type=checkbox][name^=consents]').all()) await c.check();
 await Promise.all([p.waitForURL(u => !/page=checkout/.test(String(u)), {timeout: 20000}).catch(()=>{}), p.locator('.btn-checkout').click()]); await p.waitForTimeout(1500);
 console.log('AFTER', p.url(), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,300));
 console.log(L.sql("select id,order_number,payment_method,status,payment_status,total from orders order by id desc limit 1"));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

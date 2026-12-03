// Cart with a line not priced in the target store's currency: add in SK (EUR), order in /cz (CZK)
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const slug of ['samsung-galaxy-a55', 'cierne-tricko-classic']) { await p.goto('/product/' + slug); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   await p.locator('button.btn-cart, form[id^=cart-add] button').first().click(); await p.waitForTimeout(900); }
 await p.goto('/cz/product/samsung-galaxy-a55'); console.log('CZ PDP samsung:', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,300));
 await p.goto('/cz/?page=cart'); console.log('CART', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,700));
 console.log('mini-cart count', await p.locator('.cart-count, [data-cart-count]').first().innerText().catch(()=>'?'));
 await p.goto('/cz/?page=checkout'); const f = p.locator('form:has(.btn-checkout)');
 await f.locator('[name=name]').fill('Jana Nováková'); await f.locator('[name=email]').fill('jana.mix@example.com'); await f.locator('[name=phone]').fill('+420601123456');
 await f.locator('[name=street]').fill('Vinohradská 5'); await f.locator('[name=city]').fill('Praha'); await f.locator('[name=zip]').fill('12000');
 await f.locator('[name=country]').selectOption('CZ'); await p.waitForTimeout(1500);
 console.log('YOUR ORDER', (await p.locator('.cart-summary').innerText()).replace(/\s+/g,' '));
 await p.locator('input[name=shipping_method][value=gls]').check(); await p.waitForTimeout(1000);
 const pays = await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value)); console.log('PAY', pays);
 await p.locator('input[name=payment]').first().check(); await p.waitForTimeout(900);
 for (const c of await p.locator('input[type=checkbox][name^=consents]').all()) await c.check();
 console.log('SUMMARY', (await p.locator('.cart-summary').innerText()).replace(/\s+/g,' '));
 await Promise.all([p.waitForLoadState(), p.locator('.btn-checkout').click()]); await p.waitForTimeout(1500);
 console.log('AFTER', p.url(), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,600));
 await p.goto('/cz/?page=cart'); console.log('CART AFTER', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500));
 await p.goto('/?page=cart'); console.log('SK CART AFTER', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,500));
 console.log(L.sql("select o.id,o.order_number,o.store_id,o.currency,o.subtotal,o.total,o.status from orders o order by id desc limit 1", "select order_id,sku,qty,price from order_items where order_id=(select max(id) from orders)"));
 console.log(log.join('\n')); await b.close(); })();

// guest checkout in a store with JS: node guestco.js PFX slug COUNTRY ZIP [W=1280]
const L = require('./lib.js'); const [PFX, SLUG, C, ZIP] = process.argv.slice(2); const W = +(process.env.W || 1280);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, viewport: { width: W, height: 800 } }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto(PFX + '/product/' + SLUG); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]);
 await p.goto(PFX + '/?page=checkout'); const f = p.locator('form[data-checkout-form]');
 await f.locator('[name=name]').fill('Eva Testová'); await f.locator('[name=email]').fill('guest' + Date.now() + '@example.test'); await f.locator('[name=phone]').fill('+420601123456');
 await f.locator('[name=street]').fill('Ulica 5'); await f.locator('[name=city]').fill('Mesto'); await f.locator('[name=zip]').fill(ZIP); await f.locator('[name=country]').selectOption(C); await p.waitForTimeout(1800);
 const ship = await p.locator('input[name=shipping_method]').evaluateAll(es => es.map(e => e.value)); const pick = ship.find(s => !/pickup|packeta$/.test(s)) || ship[0];
 await p.locator(`input[name=shipping_method][value="${pick}"]`).check(); await p.waitForTimeout(1500);
 const pays = await p.locator('input[name=payment]').evaluateAll(es => es.map(e => e.value)); const pay = pays.includes('bank_transfer') ? 'bank_transfer' : pays[0];
 await p.locator(`input[name=payment][value="${pay}"]`).check(); await p.waitForTimeout(600);
 for (const c of await p.locator('input[type=checkbox][name^=consents]').all()) await c.check();
 console.log(PFX, 'ship', pick, 'pay', pay, '| SUMMARY', (await p.locator('.cart-summary').innerText()).replace(/\s+/g, ' '), '| OVERFLOW', JSON.stringify(await L.overflow(p)));
 await Promise.all([p.waitForURL(u => !/page=checkout/.test(String(u)), { timeout: 20000 }).catch(() => {}), p.locator('.btn-checkout').click()]); await p.waitForTimeout(1200);
 console.log('AFTER', p.url().slice(0, 80), (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 200));
 console.log(L.sql("select id,store_id,currency,payment_method,shipping_method,total,locale from orders order by id desc limit 1").split('\n')[1]);
 if (log.length) console.log(log.join('\n')); await b.close(); })();

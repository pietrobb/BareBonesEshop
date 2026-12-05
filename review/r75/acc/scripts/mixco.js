// R73 #8: cart with a line not priced in the target store's currency: add in SK (EUR), order in /cs (CZK).
// node mixco.js [js:1|0] [prefix=/cs] [slugs...]
const L = require('./lib.js');
const JS = process.argv[2] !== '0'; const PFX = process.argv[3] || '/cs';
const SLUGS = process.argv.slice(4).length ? process.argv.slice(4) : ['vintage-telefon-samsung-7', 'eco-kosela-nike-17'];
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, javaScriptEnabled: JS}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const slug of SLUGS) { await p.goto('/product/' + slug); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(900); }
 await p.goto(PFX + '/?page=cart'); console.log('CART', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,900));
 console.log('checkout link count:', await p.locator('main a.btn-checkout').count(), '| nothing_to_order:', JSON.stringify(await p.locator('.cart-nothing-to-order').allInnerTexts()));
 console.log('mini-cart', JSON.stringify(await p.locator('header').innerText().then(t=>t.replace(/\s+/g,' ').slice(0,200))));
 await p.screenshot({path: L.S + '/shots/mixco-cart-js' + JS + '.png', fullPage: true});
 const r = await p.goto(PFX + '/?page=checkout'); console.log('CHECKOUT GET', r.status(), (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,400));
 // direct order POST through the API as the JS checkout does
 await p.goto(PFX + '/?page=cart'); const tok = await p.evaluate(() => (document.querySelector('meta[name=csrf-token]')||{}).content || (document.querySelector('input[name=csrf_token]')||{}).value || '');
 const res = await p.request.post(PFX + '/api/v1/storefront/checkout', { form: { csrf_token: tok, name: 'Jana Nováková', email: 'jana.mix@example.com', phone: '+420601123456', street: 'Vinohradská 5', city: 'Praha', zip: '12000', country: 'CZ', shipping_method: 'gls', payment_method: 'bank_transfer', 'consents[terms]': '1' }, headers: {'X-Requested-With':'XMLHttpRequest', 'Accept':'application/json'} });
 console.log('API checkout', res.status(), (await res.text()).slice(0, 400));
 const nf = await p.request.post(PFX + '/?page=checkout', { form: { csrf_token: tok, name: 'Jana', email: 'jana.mix@example.com', phone: '+420601123456', street: 'Vinohradská 5', city: 'Praha', zip: '12000', country: 'CZ', shipping_method: 'gls', payment_method: 'bank_transfer' } }); console.log('NOJS POST checkout', nf.status(), (await nf.text()).replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').match(/(Chyba.{0,250})/)?.[1]);
 console.log(L.sql("select count(*) n from orders where customer_email='jana.mix@example.com'"));
 console.log(log.join('\n')); await b.close(); })();

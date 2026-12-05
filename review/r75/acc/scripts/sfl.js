// R75 #17: saved-for-later line not sold here: label, price, "move to cart" button state and effect; checkout shipping. node sfl.js notSoldSlug otherSlug [PFX]
const L = require('./lib.js'); const [A, B, PFX = '/cs'] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:740}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const slug of [A, B]) { await p.goto('/product/' + slug); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   await Promise.all([p.waitForLoadState(), p.locator('form[id^=cart-add] button.btn-cart').first().click()]); await p.waitForTimeout(600); }
 await p.goto(PFX + '/?page=cart'); await Promise.all([p.waitForLoadState(), p.locator('tr:has(.cart-unavailable) .btn-save-later').click()]);
 for (const lang of (process.env.LANGS || 'cs,sk,en,de,hu,pl').split(',')) { await p.goto(PFX + '/?page=cart&lang=' + lang);
   const sv = p.locator('.saved-for-later, [data-saved-for-later], section:has(.btn-move-to-cart)').first();
   console.log(lang, 'SAVED', JSON.stringify((await p.locator('main').innerText()).replace(/\s+/g,' ').replace(/^.*?(Koupit později \(|Kúpiť neskôr \(|Save for later \(|Später kaufen \(|\(1\))/, '').slice(0, 260)), 'OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p))); }
 await p.goto(PFX + '/?page=cart&lang=cs'); await p.screenshot({ path: L.S + '/shots/sfl-' + L.INST + '.png', fullPage: true });
 const btns = await p.locator('main form button, main a.btn').evaluateAll(es => es.map(e => e.innerText.trim() + (e.disabled ? '[disabled]' : '') + (e.getAttribute('aria-disabled') ? '[aria-disabled]' : '')));
 console.log('BUTTONS', JSON.stringify(btns));
 const mv = p.locator('main button:has-text("Do košíku"), main button:has-text("Do košíka"), main button:has-text("Kosárba"), main button:has-text("In den Warenkorb"), main button:has-text("Do koszyka")').first();
 if (await mv.count() && !(await mv.isDisabled())) { await Promise.all([p.waitForLoadState(), mv.click()]); console.log('AFTER MOVE', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0, 500), '| checkout links', await p.locator('main a.btn-checkout').count()); }
 await p.goto('/?page=cart'); console.log('DEFAULT STORE', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,700), JSON.stringify(await p.locator('main form button').evaluateAll(es => es.map(e => e.innerText.trim() + (e.disabled ? '[disabled]' : '')))));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

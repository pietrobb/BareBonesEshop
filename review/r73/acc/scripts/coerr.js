// checkout field errors: aria-invalid + focus + keyboard. node coerr.js '{"phone":"abc"}' [js 0|1] [lang]
const L = require('./lib.js');
(async () => { const over = JSON.parse(process.argv[2] || '{}'); const js = process.argv[3] !== '0'; const pfx = process.env.PFX || '';
 const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, javaScriptEnabled: js, viewport: { width: +(process.env.W || 1280), height: 800 } }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto(pfx + '/product/' + (process.env.SLUG || 'cierne-tricko-classic') + (process.argv[4] ? '?lang=' + process.argv[4] : '')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await Promise.all([p.waitForLoadState(), p.locator('button.btn-cart, form[id^=cart-add] button').first().click()]); await p.waitForTimeout(700);
 await p.goto(pfx + '/?page=checkout'); const f = p.locator('form:has(.btn-checkout)'); await f.evaluate(e => e.setAttribute('novalidate', ''));
 const v = Object.assign({ name: 'Jana Kováčová', email: 'jana.co@example.com', phone: '+421905123456', street: 'Hlavná 5', city: 'Košice', zip: '04001' }, over);
 for (const [k, val] of Object.entries(v)) await f.locator(`[name=${k}]`).fill(val);
 if (js) await p.waitForTimeout(1200);
 const ship = p.locator('input[name=shipping_method]'); if (await ship.count()) { await ship.last().check(); await p.waitForTimeout(800); }
 const pay = p.locator('input[name=payment]'); if (await pay.count()) { await pay.first().check(); await p.waitForTimeout(500); }
 for (const c of await p.locator('input[type=checkbox][name^=consents]').all()) await c.check();
 await Promise.all([p.waitForLoadState(), f.locator('.btn-checkout').click()]); await p.waitForTimeout(800);
 const err = (await p.locator('.checkout-error, [role=alert], .form-error, .flash-err').allInnerTexts()).join(' / ').replace(/\s+/g, ' ');
 console.log(JSON.stringify(over), 'JS=' + js, '->', p.url().replace(L.BASE, ''), '| error:', err.slice(0, 250));
 console.log('  aria-invalid:', JSON.stringify(await p.locator('[aria-invalid=true]').evaluateAll(es => es.map(e => e.name + (e.getAttribute('aria-describedby') ? '(desc=' + e.getAttribute('aria-describedby') + ')' : '')))), '| focus:', await p.evaluate(() => document.activeElement?.name || document.activeElement?.id || document.activeElement?.tagName));
 console.log('  values kept:', JSON.stringify(await p.locator('form:has(.btn-checkout) input[name=name], form:has(.btn-checkout) input[name=email], form:has(.btn-checkout) input[name=phone], form:has(.btn-checkout) input[name=street]').evaluateAll(es => es.map(e => e.value))));
 if (process.env.SHOT) await p.screenshot({ path: L.S + '/shots/' + process.env.SHOT + '.png', fullPage: true });
 if (log.length) console.log(log.join('\n')); await b.close(); })();

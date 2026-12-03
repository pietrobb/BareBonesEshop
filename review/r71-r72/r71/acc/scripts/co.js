// INST=xx node co.js '{"items":[["/product/x",1]],"ship":"packeta","pay":"cod","country":"SK","email":"..","name":"..","street":"..","city":"..","zip":"..","phone":"..","point":{"id":"4002","name":"..","street":"..","city":"..","zip":"..","group":""},"extra":{"field":"v"},"dry":0,"shot":"x","w":375,"state":"file","saveState":"file"}'
const L = require('./lib.js');
(async () => { const o = JSON.parse(process.argv[2]); const b = await L.chromium.launch();
 const ctx = await b.newContext({baseURL:L.BASE, ...(o.state && L.fs.existsSync(o.state) ? {storageState:o.state} : {}), ...(o.w?{viewport:{width:o.w,height:800}}:{})});
 await ctx.route('https://widget.packeta.com/**', r => r.fulfill({contentType:'application/javascript', body:`window.Packeta={Widget:{pick:function(k,cb,opt){window.__pkopts=opt;window.__pkkey=k;cb(${JSON.stringify(o.point||null)});}}};`}));
 const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 for (const [url, qty] of o.items) { await p.goto(url + (o.lang?('?lang='+o.lang):'')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
   if (qty && qty>1) await p.locator('input[name=quantity]').first().fill(String(qty));
   await p.locator('form:has([name=quantity]) button[type=submit], form[action*=cart] button[type=submit]').first().click(); await p.waitForTimeout(800); }
 await p.goto('/?page=checkout' + (o.lang?('&lang='+o.lang):''));
 const f = p.locator('form[data-checkout-form]');
 if (!o.loggedIn) { await f.locator('[name=name]').fill(o.name||'Jana Kováčová'); await f.locator('[name=email]').fill(o.email||'jana@example.sk'); }
 await f.locator('[name=phone]').fill(o.phone||'+421905123456').catch(()=>{});
 await f.locator('[name=street]').fill(o.street||'Hlavná 5'); await f.locator('[name=city]').fill(o.city||'Košice'); await f.locator('[name=zip]').fill(o.zip||'04001');
 if (o.country) { await f.locator('[name=country]').selectOption(o.country); await p.waitForTimeout(1500); }
 for (const [k,v] of Object.entries(o.extra||{})) { const el=f.locator(`[name="${k}"]`).first(); if (await el.evaluate(e=>e.type)==='checkbox') { if (v) await el.check(); else await el.uncheck(); } else await el.fill(v); }
 console.log('SHIP OPTS', JSON.stringify(await p.locator('.shipping-option').evaluateAll(es=>es.map(e=>e.innerText.replace(/\s+/g,' ').trim()))));
 await p.locator(`input[name=shipping_method][value=${o.ship}]`).check(); await p.waitForTimeout(1200);
 const pick = p.locator('[data-packeta-pick]');
 if (await pick.isVisible().catch(()=>false)) { console.log('WIDGET button:', await pick.innerText()); if (o.point) { await pick.click(); await p.waitForTimeout(1500); console.log('WIDGET chosen:', await p.locator('[data-packeta-chosen]').innerText(), 'opts', JSON.stringify(await p.evaluate(()=>window.__pkopts))); } }
 else if (await p.locator('#checkout-pickup-point').isVisible().catch(()=>false)) { console.log('POINT LIST', JSON.stringify(await p.locator('#checkout-pickup-point option').allInnerTexts())); if (o.pointSel) await p.locator('#checkout-pickup-point').selectOption(o.pointSel); }
 const pp = (await p.locator('#pickup-point').isVisible().catch(()=>false)) ? await p.locator('#pickup-point').innerText() : ''; if (pp) console.log('PICKUP BOX:', pp.replace(/\s+/g,' ').slice(0,300));
 console.log('PAY OPTS', JSON.stringify(await p.locator('input[name=payment]').evaluateAll(es=>es.map(e=>e.value))));
 if (o.pay) { await p.locator(`input[name=payment][value=${o.pay}]`).check(); await p.waitForTimeout(900); }
 for (const c of await p.locator('.checkout-consents input[type=checkbox], input[type=checkbox][name^=consents]').all()) await c.check().catch(()=>{});
 console.log('SUMMARY', (await p.locator('.cart-summary').innerText()).replace(/\s+/g,' '));
 if (o.w) console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAWKEYS', JSON.stringify(await L.rawKeys(p)));
 if (o.shot) await p.screenshot({path:L.S+'/shots/'+o.shot+'.png', fullPage:true});
 if (o.dry) { console.log(log.join('\n')); await b.close(); return; }
 if (o.beforeSubmit) require('node:child_process').exec(o.beforeSubmit); if (o.beforeSubmit) await p.waitForTimeout(1500);
 await Promise.all([p.waitForLoadState(), p.locator('.btn-checkout').click()]); await p.waitForTimeout(1500);
 console.log('AFTER SUBMIT URL', p.url());
 const errs = await p.locator('.error, .errors, .alert, .flash, [role=alert], .field-error').allInnerTexts(); if (errs.length) console.log('ERRORS', JSON.stringify(errs.map(x=>x.replace(/\s+/g,' ').trim()).filter(Boolean)));
 console.log((await p.innerText('main').catch(()=>p.innerText('body'))).slice(0, o.len||800).replace(/\n+/g,' | '));
 try { console.log('DB LAST ORDER', L.sql("select id,order_number,total,currency,shipping_method,payment_method,status from orders order by id desc limit 1").trim()); } catch(e) {}
 if (o.saveState) await ctx.storageState({path:o.saveState});
 console.log(log.join('\n')); await b.close(); })();

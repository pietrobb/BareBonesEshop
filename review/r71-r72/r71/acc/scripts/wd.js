// INST=xx node wd.js '{"order":"ORD-..","email":"..","name":"","reason":"","items":{"idx":qty|0},"iban":"..","iban2":"..","shot":"x","w":375,"lang":"sk"}'
const L = require('./lib.js');
(async () => { const o = JSON.parse(process.argv[2]); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, ...(o.w?{viewport:{width:o.w,height:800}}:{})}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=withdrawal' + (o.lang?'&lang='+o.lang:'')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 const sec = () => p.innerText('section.withdrawal').then(t=>t.replace(/\n+/g,' | ')).catch(()=>'(no section)');
 console.log('FORM:', (await sec()).slice(0,700));
 if (o.w) console.log('OVERFLOW1', JSON.stringify(await L.overflow(p)));
 await p.fill('#withdrawal-order', o.order); await p.fill('#withdrawal-email', o.email); if (o.name) await p.fill('#withdrawal-name', o.name); if (o.reason) await p.fill('#withdrawal-reason', o.reason);
 await Promise.all([p.waitForLoadState(), p.click('section.withdrawal form button[type=submit]')]);
 console.log('REVIEW:', (await sec()).slice(0,1200));
 if (o.w) { console.log('OVERFLOW2', JSON.stringify(await L.overflow(p))); if (o.shot) await p.screenshot({path:L.S+'/shots/'+o.shot+'-review.png', fullPage:true}); }
 if (!await p.locator('[name=withdrawal_step][value=confirm]').count()) { console.log(log.join('\n')); await b.close(); return; }
 const boxes = p.locator('input[name="items[]"]'); const n = await boxes.count();
 if (o.items) for (let i = 0; i < n; i++) { const q = o.items[i]; if (q === undefined) continue; if (!q) await boxes.nth(i).uncheck(); else { const id = await boxes.nth(i).getAttribute('value'); await p.fill(`[name="qty[${id}]"]`, String(q)); } }
 if (o.iban !== undefined && await p.locator('#withdrawal-iban').count()) await p.fill('#withdrawal-iban', o.iban);
 await Promise.all([p.waitForLoadState(), p.click('section.withdrawal form button[type=submit]')]);
 console.log('AFTER CONFIRM:', (await sec()).slice(0,1200));
 if (o.iban2 !== undefined && await p.locator('[name=withdrawal_step][value=confirm]').count()) { if (await p.locator('#withdrawal-iban').count()) await p.fill('#withdrawal-iban', o.iban2); await Promise.all([p.waitForLoadState(), p.click('section.withdrawal form button[type=submit]')]); console.log('AFTER CONFIRM2:', (await sec()).slice(0,1200)); }
 if (o.shot) await p.screenshot({path:L.S+'/shots/'+o.shot+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

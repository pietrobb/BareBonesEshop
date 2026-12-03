const L = require('./lib.js');
(async () => { const [ord, em] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=complaint'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('[name=order_number]', ord); await p.fill('[name=email]', em); await Promise.all([p.waitForLoadState(), p.locator('main form button').first().click()]);
 console.log('STEP2', (await p.innerText('main')).replace(/\s+/g,' ').slice(0,900));
 console.log(await p.locator('main form').evaluateAll(fs=>fs.map(f=>[...f.elements].filter(e=>e.name).map(e=>`${e.name}:${e.type}=${e.value.slice(0,30)}${e.required?'*':''}`).join(', ')).join('\n')));
 // submit empty to see validation
 const f = p.locator('main form').last(); await f.evaluate(x=>x.noValidate=true);
 await Promise.all([p.waitForLoadState(), f.locator('button').last().click()]); console.log('EMPTY SUBMIT', (await p.innerText('main')).replace(/\s+/g,' ').slice(0,600));
 const f2 = p.locator('main form').last();
 const cb = f2.locator('input[type=checkbox]').first(); if (await cb.count()) await cb.check();
 const q = f2.locator('input[type=number]').first(); if (await q.count()) await q.fill('1');
 const ta = f2.locator('textarea').first(); if (await ta.count()) await ta.fill('Švík na rukáve sa po prvom praní rozpáral. Žiadam opravu alebo výmenu.');
 const sel = f2.locator('select'); for (let i=0;i<await sel.count();i++) { const opts = await sel.nth(i).evaluate(s=>[...s.options].map(o=>o.value).filter(Boolean)); if (opts.length) await sel.nth(i).selectOption(opts[0]); }
 const file = f2.locator('input[type=file]'); if (await file.count()) await file.setInputFiles(L.S+'/tmp/red.jpg');
 await Promise.all([p.waitForLoadState(), f2.locator('button').last().click()]); await p.waitForTimeout(500);
 console.log('SUBMIT', p.url(), (await p.innerText('main')).replace(/\s+/g,' ').slice(0,800));
 await p.screenshot({path:L.S+'/shots/sk-complaint-done.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const [ord, em, empty] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=complaint'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('[name=order_number]', ord); await p.fill('[name=email]', em); await Promise.all([p.waitForLoadState(), p.locator('main form button').first().click()]);
 const sub = async () => { const f = p.locator('main form:has([name=complaint_step][value=submit])'); await f.evaluate(x=>x.noValidate=true); await Promise.all([p.waitForLoadState(), f.locator('button[type=submit], button').last().click()]); await p.waitForTimeout(300); };
 if (empty) { await sub(); console.log('EMPTY ->', JSON.stringify(await p.locator('main [role=alert], main .error, main .field-error, main .alert').allInnerTexts()), 'values kept?', await p.locator('[name=name]').inputValue()); }
 await p.locator('[name=item]').nth(1).check(); await p.fill('[name=defect]', 'Švík na rukáve sa po prvom praní rozpáral.'); await p.selectOption('[name=remedy]', {index: 1});
 await sub(); console.log('SUBMIT', p.url(), (await p.innerText('main')).replace(/\s+/g,' ').slice(0,700));
 console.log(log.join('\n')); await b.close(); })();

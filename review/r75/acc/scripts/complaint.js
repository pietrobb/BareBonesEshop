// R75: storefront complaint form end to end. node complaint.js ORDERNUM EMAIL [pfx] [lang]
const L = require('./lib.js'); const [ON, EM, PFX = '', LG = ''] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const p = await (await b.newContext({ baseURL: L.BASE, viewport: { width: 375, height: 740 } })).newPage(); const log = []; L.watch(p, log);
 await p.goto(PFX + '/?page=complaint' + (LG ? '&lang=' + LG : '')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(() => false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('[name=order_number]', ON); await p.fill('[name=email]', EM); await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]);
 const f = p.locator('main form:has([name=defect])'); await f.locator('[name=item]').first().check().catch(async () => f.locator('[name=item]').first().selectOption({ index: 1 }));
 await f.locator('[name=defect]').fill('Prasknutý obal, nefunguje.'); const rem = f.locator('[name=remedy]'); if ((await rem.first().evaluate(e => e.tagName)) === 'SELECT') await rem.selectOption({ index: 1 }); else await rem.first().check();
 await Promise.all([p.waitForLoadState(), f.locator('button[type=submit]').last().click()]);
 console.log('DONE', (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400)); console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p)));
 if (log.length) console.log(log.join('\n')); await b.close(); })();

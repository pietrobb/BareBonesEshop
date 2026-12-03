// INST=xx node racc.js url iban [shot]
const L = require('./lib.js');
(async () => { const [url, iban, shot, iban2] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({viewport:{width:375,height:800}}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(url); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 const txt = async () => (await p.innerText('main').catch(()=>p.innerText('body'))).replace(/\n+/g,' | ').slice(0,900);
 console.log('PAGE:', await txt()); console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAWKEYS', JSON.stringify(await L.rawKeys(p)));
 if (shot) await p.screenshot({path:L.S+'/shots/'+shot+'.png', fullPage:true});
 const inp = p.locator('main input[name*=iban]'); if (iban && await inp.count()) { await inp.fill(iban); await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]); console.log('AFTER:', await txt()); }
 if (iban2 && await inp.count()) { await inp.fill(iban2); await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]); console.log('AFTER2:', await txt()); }
 console.log(log.join('\n')); await b.close(); })();

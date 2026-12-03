// INST=xx node shot.js url name [width] [admin]
const L = require('./lib.js');
(async () => { const [u, name, w, adm] = process.argv.slice(2); const b = await L.chromium.launch();
 const vp = { viewport: { width: +(w||1280), height: 900 } };
 const ctx = adm ? await L.adminContext(b, vp) : await b.newContext({ baseURL: L.BASE, ...vp, ...(process.env.STATE?{storageState:process.env.STATE}:{}) });
 const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 if (!adm) { await p.goto('/'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); } }
 await p.goto(u); await p.screenshot({ path: L.S + '/shots/' + name + '.png', fullPage: true });
 console.log((await p.innerText(process.env.SEL||'body')).slice(0, +(process.env.LEN||2500)));
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p))); console.log(log.join('\n')); await b.close(); })();

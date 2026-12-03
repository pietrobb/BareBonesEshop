// generic: INST=sk node adm.js '/admin.php?p=...' [shotname]  -> prints main text
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, process.env.W ? {viewport:{width:+process.env.W,height:800}} : {}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 const r = await p.goto(process.argv[2]); console.log('HTTP', r.status(), p.url());
 console.log((await p.locator('main').first().innerText().catch(()=>p.innerText('body'))).replace(/[ \t]+/g,' ').replace(/\n\s*\n+/g,'\n').slice(0, +(process.env.N||4000)));
 if (process.argv[3]) await p.screenshot({path:L.S+'/shots/'+process.argv[3]+'.png', fullPage:true});
 if (process.env.OV) console.log('OVERFLOW', await L.overflow(p));
 console.log(log.join('\n')); await ctx.storageState({ path: L.S + '/admin-state-' + L.INST + '.json' }); await b.close(); })();

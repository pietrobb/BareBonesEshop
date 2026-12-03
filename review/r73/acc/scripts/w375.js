// 375px overflow check of URLs (anon or ADMIN=1). node w375.js url...
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const vp = {viewport:{width:375,height:740}};
 const ctx = process.env.ADMIN ? await L.adminContext(b, vp) : await b.newContext({baseURL:L.BASE, ...vp});
 for (const u of process.argv.slice(2)) { const p = await ctx.newPage(); const log=[]; L.watch(p,log); const r = await p.goto(u); await p.waitForTimeout(300);
  const ov = await L.overflow(p); console.log(u, r.status(), ov.length ? 'OVERFLOW ' + JSON.stringify(ov) : 'ok', '| rawkeys', JSON.stringify(await L.rawKeys(p)), log.length ? log.join(';') : '');
  await p.screenshot({path: L.S + '/shots/w375' + u.replace(/\W+/g,'_').slice(0,60) + '.png', fullPage: true}); await p.close(); }
 await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = process.env.CUST ? await b.newContext({baseURL:L.BASE, storageState:process.env.CUST}) : await L.adminContext(b); 
 for (const u of process.argv.slice(2)) { const r = await ctx.request.get(L.BASE + '/' + u.replace(/^\//,'')); const body = await r.body(); const fn = L.S + '/tmp/dl-' + u.replace(/\W+/g,'_').slice(-40) + (/pdf/.test(r.headers()['content-type']||'')?'.pdf':'.html');
  L.fs.writeFileSync(fn, body); console.log(u, r.status(), r.headers()['content-type'], r.headers()['content-disposition']||'', body.length, fn); }
 await b.close(); })();

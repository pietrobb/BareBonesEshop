// INST=xx [ADMIN=1] [STATE=file] node axe.js url1 url2 ...
const L = require('./lib.js'); const src = L.fs.readFileSync(__dirname + '/axe.min.js', 'utf8');
(async () => { const b = await L.chromium.launch(); const ctx = process.env.ADMIN ? await L.adminContext(b, {bypassCSP:true}) : await b.newContext({baseURL:L.BASE, bypassCSP:true, ...(process.env.STATE?{storageState:process.env.STATE}:{})}); const p = await ctx.newPage();
 if (!process.env.ADMIN) { await p.goto('/'); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); } }
 for (const u of process.argv.slice(2)) { await p.goto(u); await p.addScriptTag({content: src});
  const r = await p.evaluate(async () => { const res = await axe.run(document, { runOnly: ['wcag2a','wcag2aa'] }); return res.violations.map(v => `${v.impact} ${v.id} (${v.nodes.length}): ${v.help} :: ` + v.nodes.slice(0,4).map(n=>n.target.join(' ')+' ['+(n.html||'').slice(0,110)+']').join(' | ')); });
  console.log('== ' + u + '\n' + r.join('\n')); }
 await b.close(); })();

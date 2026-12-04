// INST=sk node fsub2.js url formSelector '{"field":"value", "chk":true}' [btnText]
const L = require('./lib.js');
(async () => { const [url, sel, fj, btn] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: process.env.WHO || 'admin' }); const p = await ctx.newPage(); const log=[]; L.watch(p,log); p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await p.goto(url); const f = p.locator(sel).first();
 for (const [k, v] of Object.entries(JSON.parse(fj))) { const el = f.locator(`[name="${k}"]:not([type=hidden])`).first(); const t = await el.evaluate(e=>e.tagName+':'+e.type);
   if (t.startsWith('SELECT')) await el.selectOption(String(v)); else if (/checkbox|radio/.test(t)) { if (v) await el.check(); else await el.uncheck(); } else await el.fill(String(v)); }
 const bt = btn ? f.locator('button', {hasText: btn}).first() : f.locator('button[type=submit], button:not([type])').first();
 const r = await Promise.all([p.waitForLoadState(), bt.click()]);
 await p.waitForLoadState(); console.log('URL', p.url()); console.log('FLASH', await L.flash(p));
 if (process.env.BODY) console.log((await p.locator('main').innerText()).replace(/[ \t]+/g,' ').replace(/\n\s*\n+/g,'\n').slice(0, +process.env.BODY));
 if (process.env.SHOT) await p.screenshot({path:L.S+'/shots/'+process.env.SHOT+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

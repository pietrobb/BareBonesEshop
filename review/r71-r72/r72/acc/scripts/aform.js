// INST=sk node aform.js 'admin.php?p=order&id=1' 'action=payment_transition' '{"new_payment_status":"paid"}' [buttonText]
const L = require('./lib.js');
(async () => { const [u, act, fj, btn] = process.argv.slice(2); const vals = JSON.parse(fj); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 p.on('dialog', d => d.accept());
 await p.goto('/' + u); const f = p.locator(`form[action*="${act}"]`).first();
 for (const [k, v] of Object.entries(vals)) { const el = f.locator(`[name="${k}"]`).first(); const tag = await el.evaluate(e=>e.tagName+'/'+e.type);
   if (tag.startsWith('SELECT')) await el.selectOption(v); else if (/checkbox|radio/.test(tag)) await el.setChecked(!!v); else await el.fill(String(v)); }
 const bt = btn ? f.getByRole('button', {name: btn}) : f.locator('button[type=submit], button:not([type])').first();
 await Promise.all([p.waitForLoadState(), bt.click()]); await p.waitForTimeout(500);
 console.log('URL', p.url()); console.log('FLASH', await L.flash(p));
 if (process.env.SHOW) console.log((await p.innerText('main')).slice(0, Number(process.env.LEN||2000)));
 console.log(log.join('\n')); await b.close(); })();

// INST=xx node aact.js 'admin.php?p=order&id=5' 'form[action*=payment_transition]' '{"new_payment_status":"paid","amount":"129.70"}'
const L = require('./lib.js');
(async () => { const [u, fsel, vals] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 p.on('dialog', d => { log.push('DIALOG ' + d.message()); d.accept(); });
 await p.goto('/' + u); const f = p.locator(fsel).first();
 for (const [k, v] of Object.entries(JSON.parse(vals||'{}'))) { const el = f.locator(`[name="${k}"]`).first(); const t = await el.evaluate(e=>e.tagName+':'+e.type);
   if (t.startsWith('SELECT')) await el.selectOption(v); else if (/checkbox|radio/.test(t)) { if (v) await el.check(); else await el.uncheck(); } else if (/file/.test(t)) await el.setInputFiles(v); else await el.fill(v); }
 const btn = process.env.BTN ? f.locator(process.env.BTN) : f.locator('button[type=submit], input[type=submit]').first();
 const [dl] = await Promise.all([p.waitForEvent('download', {timeout: 5000}).catch(()=>null), p.waitForLoadState(), btn.click()]); await p.waitForTimeout(800);
 if (dl) { const path = L.S + '/tmp/' + dl.suggestedFilename(); await dl.saveAs(path); console.log('DOWNLOAD', path); }
 console.log('URL', p.url()); console.log('FLASH', (await p.locator('.flash, .alert, [role=alert], [role=status]').allInnerTexts()).map(x=>x.trim()).filter(Boolean).join(' | '));
 if (process.env.TXT) console.log((await p.innerText('main')).slice(0, +process.env.TXT));
 console.log(log.join('\n')); await b.close(); })();

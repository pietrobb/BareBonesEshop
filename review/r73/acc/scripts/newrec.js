// INST=sk node newrec.js page action '{"code":"x","name":"​"}'
const L = require('./lib.js');
(async () => { const [u, act, fj] = process.argv.slice(2); const vals = JSON.parse(fj); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/' + u);
 const h = await p.evaluateHandle((act) => [...document.forms].find(f => (f.getAttribute('action')||'').includes(act) && !f.elements.namedItem('id')), act);
 const f = h.asElement(); await f.evaluate(form => { let e = form; while (e) { if (e.tagName === 'DETAILS') e.open = true; e = e.parentElement; } });
 for (const [k,v] of Object.entries(vals)) { const el = (await f.evaluateHandle((form,k)=>form.elements.namedItem(k), k)).asElement(); const t = await el.evaluate(e=>e.tagName); if (t==='SELECT') await el.selectOption(v); else await el.fill(v); }
 const btn = (await f.evaluateHandle(form => [...form.elements].find(e => e.type==='submit'))).asElement();
 console.log('VALIDITY', await f.evaluate(form => form.checkValidity() ? 'valid' : [...form.elements].filter(e=>!e.checkValidity()).map(e=>e.name+':'+e.validationMessage).join(';')));
 await Promise.all([p.waitForLoadState(), btn.click()]); await p.waitForTimeout(300);
 console.log('FLASH', (await L.flash(p)).slice(0,160)); await b.close(); })();

// INST=sk node uisave.js page action id '{"field":"value"}'  : open details, fill, click the form's primary submit
const L = require('./lib.js');
(async () => { const [u, act, id, fj] = process.argv.slice(2); const vals = JSON.parse(fj||'{}'); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/' + u);
 const h = await p.evaluateHandle(([act,id]) => [...document.forms].find(f => (f.getAttribute('action')||'').includes(act) && f.elements.namedItem('id') && f.elements.namedItem('id').value === id), [act,id]);
 const f = h.asElement(); if (!f) { console.log('NO FORM'); process.exit(1); }
 await f.evaluate(form => { let e = form; while (e) { if (e.tagName === 'DETAILS') e.open = true; if (e.tagName==='DIALOG' && !e.open) e.showModal(); e = e.parentElement; } });
 console.log('BEFORE', JSON.stringify(await f.evaluate(form => [...form.elements].filter(e=>e.name && e.type!=='hidden').map(e=>e.name+'='+JSON.stringify(e.value)).join(' '))).slice(0,600));
 for (const [k,v] of Object.entries(vals)) { const el = (await f.evaluateHandle((form,k)=>form.elements.namedItem(k), k)).asElement(); if (typeof v==='boolean') await el.setChecked(v); else await el.fill(v); }
 const btn = (await f.evaluateHandle(form => [...form.elements].find(e => (e.tagName==='BUTTON'||e.type==='submit') && e.type==='submit'))).asElement(); console.log('BTN', btn ? await btn.evaluate(e=>e.outerHTML.slice(0,150)) : 'none');
 const v = await f.evaluate(form => form.checkValidity() ? 'valid' : [...form.elements].filter(e=>!e.checkValidity()).map(e=>e.name+':'+e.validationMessage).join(';'));
 console.log('VALIDITY', v);
 await Promise.all([p.waitForLoadState(), btn.click()]); await p.waitForTimeout(400);
 console.log('URL', p.url(), 'FLASH', await L.flash(p)); console.log(log.join('\n')); await b.close(); })();

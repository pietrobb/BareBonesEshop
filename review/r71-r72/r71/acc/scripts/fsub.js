// INST=xx node fsub.js url 'form selector' '{"field":"value","chk":true}' [buttonText] -> submit admin form, print flash + main head
const L = require('./lib.js');
(async () => { const [url, sel, fj, btn] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await p.goto(url);
 let sel2 = sel; const m = sel.match(/^(.*)@(\w+)=(.*)$/); // 'form[action*=x]@id=14' : match by form.elements
 if (m) { await p.evaluate(([fs, n, v]) => { for (const f of document.querySelectorAll(fs)) { const e = f.elements[n]; if (e && e.value === v) { f.setAttribute('data-pick','1'); return; } } }, [m[1], m[2], m[3]]); sel2 = 'form[data-pick]'; }
 const f = p.locator(sel2).first(); if (!await f.count()) { console.log('NO FORM', sel); await b.close(); return; }
 for (const [k, v] of Object.entries(JSON.parse(fj||'{}'))) { const el = await f.evaluate((fm,k)=>{ const e = fm.elements[k]; const x = (e && e.length && !e.tagName) ? e[0] : e; if (x) x.setAttribute('data-fld', k); return !!x; }, k) ? p.locator(`[data-fld="${k}"]`).first() : f.locator(`[name="${k}"]`).first(); const t = await el.evaluate(e=>e.tagName+':'+(e.type||''));
   if (t.startsWith('SELECT')) await el.selectOption(String(v)); else if (/checkbox|radio/.test(t)) { if (v) await el.check(); else await el.uncheck(); } else if (/file/.test(t)) await el.setInputFiles(v); else await el.fill(String(v)); }
 await f.evaluate(fm=>{ for (const e of fm.elements) if (e.tagName==='BUTTON'||e.type==='submit') e.setAttribute('data-btn','1'); }); const fid = null; const scope = fid ? p.locator(`form#${fid} button, button[form=${fid}], form#${fid} input[type=submit]`) : p.locator('[data-btn]');
 const button = btn ? scope.filter({hasText: new RegExp(btn,'i')}).first() : scope.first();
 const dl = p.waitForEvent('download', {timeout: 4000}).catch(()=>null);
 await Promise.all([p.waitForLoadState(), button.click()]); await p.waitForTimeout(700);
 const d = await dl; if (d) { const fn = L.S + '/tmp/' + d.suggestedFilename(); await d.saveAs(fn); console.log('DOWNLOAD', fn); }
 console.log('URL', p.url()); console.log('FLASH', await L.flash(p).catch(()=>''));
 if (process.env.LEN) console.log((await p.innerText('main').catch(()=>p.innerText('body'))).slice(0, +process.env.LEN));
 console.log(log.join('\n')); await b.close(); })();

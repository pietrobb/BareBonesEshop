const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, storageState: process.argv[2]}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/?page=checkout'); const vals = {name:'Klávesnica Test', email:'kbd@example.com', phone:'+421905111222', street:'Klávesová 1', city:'Žilina', zip:'01001'};
 const seen = []; let submitted = false;
 for (let i = 0; i < 90 && !submitted; i++) { await p.keyboard.press('Tab'); await p.waitForTimeout(60);
  const a = await p.evaluate(() => { const e = document.activeElement; if (!e || e === document.body) return null; const cs = getComputedStyle(e); const r = e.getBoundingClientRect();
    return { tag: e.tagName, type: e.type||'', name: e.name||'', value: e.value||'', text: (e.innerText||e.getAttribute('aria-label')||'').trim().slice(0,30), checked: e.checked, cls: e.className||'',
      focusVisible: (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0) || (cs.boxShadow && cs.boxShadow !== 'none'), visible: r.width>0 && r.height>0, inView: r.top>=-5 && r.bottom <= innerHeight+5 }; });
  if (!a) continue; seen.push(`${a.tag}[${a.type}] ${a.name}${a.text?' "'+a.text+'"':''}${a.focusVisible?'':' NO-FOCUS-RING'}${a.visible?'':' INVISIBLE'}`);
  if (vals[a.name] !== undefined && a.value === '') await p.keyboard.type(vals[a.name]);
  if (a.name === 'shipping_method' ) { /* arrow to gls */ if (a.value !== 'gls') { await p.keyboard.press('ArrowDown'); await p.waitForTimeout(800); } }
  if (a.type === 'checkbox' && /consent|terms|accept/i.test(a.name) && !a.checked) await p.keyboard.press('Space');
  if (a.cls.includes('btn-checkout')) { await Promise.all([p.waitForLoadState(), p.keyboard.press('Enter')]); await p.waitForTimeout(1500); submitted = true; }
 }
 console.log(seen.join('\n')); console.log('URL', p.url()); console.log('ERR', await L.flash(p)); console.log((await p.locator('main').innerText()).slice(0,500));
 console.log(log.join('\n')); await b.close(); })();

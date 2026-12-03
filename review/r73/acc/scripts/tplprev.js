const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=email_templates'); const tpls = [...new Set((await p.locator('main a[href*="template="]').evaluateAll(as=>as.map(a=>new URL(a.href).searchParams.get('template')))))];
 const out = {};
 for (const loc of (process.env.LOCS||'sk').split(',')) for (const t of tpls) {
  const r = await p.goto(`/admin.php?p=email_templates&template=${t}&locale=${loc}`); 
  const subj = (await p.locator('main').innerText()).split('\n').find(l=>/^(Predmet|Předmět|Tárgy|Betreff|Subject|Temat|Asunto):/.test(l))||'';
  let body = ''; for (const fr of p.frames().slice(1)) body += await fr.evaluate(()=>document.body?document.body.innerText:'').catch(()=>'');
  const probs = [];
  for (const re of [/\{\{[^}]*\}\}/g, /\{[a-z_]+\}/g, /\b(Order|order|Dear|Hello|Thank you|Your|Payment|Shipping|Total|Invoice|Subtotal|Quantity)\b/g, /\b[a-z]+_[a-z_]+\b/g]) for (const m of (subj+'\n'+body).match(re)||[]) if (!(loc==='en' && re.source.includes('Order'))) probs.push(m);
  if (r.status() >= 400 || !body || probs.length) console.log(loc, t, r.status(), subj.slice(0,80), 'bodylen=' + body.length, JSON.stringify([...new Set(probs)].slice(0,8)));
  if (process.env.DUMP === t) console.log(body); }
 console.log(log.join('\n')); await b.close(); })();

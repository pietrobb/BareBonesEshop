// R76 #8/#9 in every admin language. INST=sq node langs.js '{"sk":{"inv":ID,"rma":R,"ret":ID2},...}' CODID
const L = require('./lib.js');
(async () => { const plan = JSON.parse(process.argv[2]); const cod = process.argv[3]; const b = await L.chromium.launch(); const ctx = await L.adminContext(b);
 const p = await ctx.newPage(); p.on('dialog', d => d.accept()); const log = []; L.watch(p, log);
 const submit = async (form) => { await Promise.all([p.waitForLoadState(), form.locator('button[type=submit]').first().click()]); await p.waitForLoadState(); return L.flash(p); };
 for (const [lg, o] of Object.entries(plan)) {
   console.log('==== ' + lg);
   for (const st of ['approved', 'received', 'refunded']) { await p.goto(`/admin.php?p=rma&lang=${lg}`);
     const f = p.locator(`form:has(input[name=rma_id][value="${o.rma}"]):has(input[name=status][value=${st}])`).first(); console.log(' rma', st, '->', await submit(f)); }
   // stale "Mark as paid" (the row is no longer listed: posted as the stale tab would)
   await p.goto(`/admin.php?p=awaiting_payment&lang=${lg}`); console.log(' listed:', await p.locator(`input[name=id][value="${o.inv}"]`).count());
   await p.evaluate(id => { const f = document.createElement('form'); f.method = 'post'; f.action = 'admin.php?p=awaiting_payment&action=confirm';
     for (const [k, v] of [['csrf_token', document.querySelector('input[name=csrf_token]').value], ['id', id], ['note', '']]) { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.append(i); }
     const bt = document.createElement('button'); bt.type = 'submit'; f.append(bt); document.body.append(f); }, String(o.inv));
   console.log(' stale confirm ->', await submit(p.locator('body > form').last()));
   // over-payment of the whole total on an order owing less, then the manual refund prefill
   await p.goto(`/admin.php?p=order&id=${o.ret}&lang=${lg}`); const pf = p.locator('form[action$="action=payment_transition"]');
   await pf.locator('select[name=new_payment_status]').selectOption('paid'); await pf.locator('input[name=amount]').fill(o.total); await pf.locator('input[name=note]').fill('x');
   console.log(' over ->', await submit(pf));
   console.log(' manual refund prefill:', await p.locator('form[data-manual-refund] input[name=amount]').inputValue(), '| label:', await p.locator('form[data-manual-refund] input[name=amount]').getAttribute('aria-label'));
   // partial on the COD order with door cash, the door-cash line
   await p.goto(`/admin.php?p=order&id=${cod}&lang=${lg}`); const cf = p.locator('form[action$="action=payment_transition"]');
   console.log(' door line:', await p.locator('[data-cod-collected]').innerText().catch(() => 'MISSING'));
   await cf.locator('select[name=new_payment_status]').selectOption('paid'); await cf.locator('input[name=amount]').fill('1'); await cf.locator('input[name=note]').fill('x');
   console.log(' partial ->', await submit(cf)); console.log(' RAW', JSON.stringify(await L.rawKeys(p)));
 }
 if (log.length) console.log(log.join('\n')); await b.close(); })();

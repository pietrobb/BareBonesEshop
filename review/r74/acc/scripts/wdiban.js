// R71 #4: withdrawal form keeps item choice after an IBAN error. node wdiban.js ORDER EMAIL [badIban] [js:0|1]
const L = require('./lib.js');
(async () => { const [ord, em, bad, js] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await b.newContext({ baseURL: L.BASE, javaScriptEnabled: js !== '0', viewport: { width: +(process.env.W || 1280), height: 800 } }); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto((process.env.PFX||'') + '/?page=withdrawal' + (process.env.LANGQ||'')); const rej = p.locator('#cc-banner [value=banner_reject_all]'); if (await rej.isVisible().catch(()=>false)) { await rej.click(); await p.waitForLoadState(); }
 await p.fill('#withdrawal-order', ord); await p.fill('#withdrawal-email', em); await p.fill('#withdrawal-reason', 'Nepáči sa mi');
 await Promise.all([p.waitForLoadState(), p.locator('main form button[type=submit]').first().click()]);
 const state = async (label) => { const rows = await p.locator('main form input[name^="items"], main form input[name^="qty"], main form select[name^="qty"]').evaluateAll(es => es.map(e => `${e.name}=${e.type==='checkbox'?(e.checked?'[x]':'[ ]'):e.value}${e.max?'/max'+e.max:''}`));
   console.log(label, JSON.stringify(rows), '| iban=', await p.locator('[name=refund_iban]').inputValue().catch(()=>'-'), '| err:', (await p.locator('main .error, main [role=alert], main .flash-err, main .form-error').allInnerTexts()).join(' / ').replace(/\s+/g,' ')); };
 await state('REVIEW');
 const fm = p.locator('main form:has([name=withdrawal_step][value=confirm])');
 // untick the white T-shirt, take 1 of 2 black ones
 const boxes = fm.locator('input[type=checkbox][name^=items]'); const n = await boxes.count(); if (n > 1) await boxes.nth(1).uncheck();
 const q = fm.locator('[name^=qty]').first(); if (await q.evaluate(e=>e.tagName) === 'SELECT') await q.selectOption('1'); else await q.fill('1');
 await fm.locator('[name=refund_iban]').fill(bad || 'SK00 1234 5678 9012 3456 7890');
 await Promise.all([p.waitForLoadState(), fm.locator('button[type=submit]').last().click()]);
 await state('AFTER IBAN ERROR');
 console.log('focus on', await p.evaluate(() => document.activeElement && (document.activeElement.name || document.activeElement.id || document.activeElement.tagName)), '| aria-invalid iban', await p.locator('[name=refund_iban]').getAttribute('aria-invalid').catch(()=>null), '| describedby', await p.locator('[name=refund_iban]').getAttribute('aria-describedby').catch(()=>null), '| #withdrawal-error', JSON.stringify(await p.locator('#withdrawal-error').allInnerTexts()), '| other aria-invalid', JSON.stringify(await p.locator('main [aria-invalid=true]').evaluateAll(es=>es.map(e=>e.name))));
 // keyboard: Tab from the focused IBAN goes on to the submit button
 await p.keyboard.press('Tab'); console.log('after Tab', await p.evaluate(() => document.activeElement && (document.activeElement.outerHTML.slice(0, 80))));
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p)), 'RAW', JSON.stringify(await L.rawKeys(p))); await p.screenshot({ path: L.S + '/shots/wdiban-' + (process.env.PFX||'').replace('/','') + '-' + (js==='0'?'nojs':'js') + '.png', fullPage: true });
 if (process.env.SUBMIT) { const fm2 = p.locator('main form:has([name=withdrawal_step][value=confirm])'); await fm2.locator('[name=refund_iban]').fill(process.env.SUBMIT);
   await Promise.all([p.waitForLoadState(), fm2.locator('button[type=submit]').last().click()]); await state('AFTER 2nd');
   if (await p.locator('main form:has([name=withdrawal_step][value=confirm])').count()) { await Promise.all([p.waitForLoadState(), p.locator('main form:has([name=withdrawal_step][value=confirm]) button[type=submit]').last().click()]); await state('AFTER 3rd'); }
   console.log('RESULT', (await p.locator('main').innerText()).replace(/\s+/g,' ').slice(0,700)); }
 console.log(log.join('\n')); await b.close(); })();

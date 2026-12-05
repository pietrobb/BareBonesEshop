// backups page action as WHO: node bkact.js create|download|restore [index=0] [codeFrom=who|secretKey|''|literal:XXXX]
const L = require('./lib.js'); const WHO = process.env.WHO || 'admin'; const [act, idx = '0', codeFrom = WHO] = process.argv.slice(2);
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: WHO, acceptDownloads: true }); const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 await p.goto('/admin.php?p=backups&lang=' + (process.env.LG || 'en'));
 const rows = await p.locator('main table tr:has(input[name=path])').evaluateAll(rs => rs.map(r => r.querySelector('input[name=path]').value + ' | ' + r.innerText.replace(/\s+/g, ' ').trim())); if (act !== 'create') console.log('ROWS', JSON.stringify(rows));
 const f = p.locator(act === 'create' ? 'form[action$="action=create"]' : 'form[action$="action=download"]');
 if (act !== 'create') { if (/^\d+$/.test(idx)) await f.locator('[name=path]').nth(+idx).check(); else await f.locator('[name=path][value*="' + idx + '"]').check(); }
 await f.locator('[name=current_password]').fill(L.STATE[WHO].password);
 if (await f.locator('[name=current_mfa]').count()) { let c = ''; if (codeFrom.startsWith('literal:')) c = codeFrom.slice(8); else if (codeFrom.startsWith('cur:')) c = L.totp(L.STATE[codeFrom.slice(4)].secret, Math.floor(Date.now() / 30000)); else if (codeFrom.includes('.')) { const [w, k] = codeFrom.split('.'); c = L.totp(L.STATE[w][k], await L.freshStep()); } else if (codeFrom) c = await L.code(codeFrom); await f.locator('[name=current_mfa]').fill(c); console.log('code from', codeFrom || '(empty)'); }
 else console.log('no MFA field');
 if (act === 'restore') await f.locator('[name=confirm_restore]').check();
 const btn = act === 'restore' ? f.locator('button[formaction*=restore]') : f.locator('button[type=submit]').first();
 if (act === 'download') { const dl = p.waitForEvent('download', { timeout: 15000 }).catch(() => null); await btn.click(); const d = await dl; if (d) { const path = L.S + '/tmp/dl-' + Date.now() + '.tar'; await d.saveAs(path); console.log('DOWNLOADED', d.suggestedFilename(), L.fs.statSync(path).size); L.fs.unlinkSync(path); } else { await p.waitForLoadState(); console.log('NO DOWNLOAD:', await L.flash(p)); } }
 else { await Promise.all([p.waitForLoadState(), btn.click()]); console.log('FLASH', (await L.flash(p)).slice(0, 400)); }
 await b.close(); })();

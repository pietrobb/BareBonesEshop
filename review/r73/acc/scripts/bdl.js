// backup download with the second factor (R71 #15)
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, {acceptDownloads: true}); const p = await ctx.newPage();
 await p.goto('/admin.php?p=backups'); const f = p.locator('form[action$="action=download"]'); await f.locator('#backup-1').check(); await f.locator('[name=current_password]').fill('OwnerPassw0rd!2026');
 const fsx = require('node:fs'); const stepFile = L.S + '/totp-step-' + L.INST; const last = fsx.existsSync(stepFile) ? +fsx.readFileSync(stepFile,'utf8') : -1;
 let wait = (last + 1) * 30000 - Date.now(); if (wait > 0) await new Promise(r => setTimeout(r, wait + 300)); const step = Math.floor(Date.now()/30000); fsx.writeFileSync(stepFile, String(step));
 await f.locator('[name=current_mfa]').fill(L.totp(fsx.readFileSync(L.S + '/secret-' + L.INST, 'utf8').trim(), step));
 const [dl] = await Promise.all([p.waitForEvent('download', {timeout: 15000}).catch(()=>null), f.locator('button', {hasText: 'Stiahnuť'}).click()]);
 if (dl) { const path = L.S + '/tmp/dl.tar'; await dl.saveAs(path); console.log('DOWNLOADED', dl.suggestedFilename(), fsx.statSync(path).size); fsx.unlinkSync(path); } else console.log('NO DOWNLOAD', await L.flash(p));
 // the same code again (replay) must be refused
 await p.goto('/admin.php?p=backups'); const g = p.locator('form[action$="action=download"]'); await g.locator('#backup-1').check(); await g.locator('[name=current_password]').fill('OwnerPassw0rd!2026');
 await g.locator('[name=current_mfa]').fill(L.totp(fsx.readFileSync(L.S + '/secret-' + L.INST, 'utf8').trim(), step));
 const [dl2] = await Promise.all([p.waitForEvent('download', {timeout: 5000}).catch(()=>null), g.locator('button', {hasText: 'Stiahnuť'}).click()]); await p.waitForLoadState();
 console.log('REPLAY', dl2 ? 'DOWNLOADED (replay accepted)' : 'refused: ' + await L.flash(p)); await b.close(); })();

// R71 #15: restore in the admin, then what the admin sees (result after sign-out). node restore.js [index] [files:0|1]
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log); p.on('dialog', d => { console.log('DIALOG', d.message()); d.accept(); });
 await p.goto('/admin.php?p=backups'); const f = p.locator('form[action$="action=download"]');
 // download without the second factor first
 await f.locator('#backup-' + (process.argv[2]||'1')).check(); await f.locator('[name=current_password]').fill('OwnerPassw0rd!2026');
 const [dl] = await Promise.all([p.waitForEvent('download', {timeout: 5000}).catch(()=>null), f.locator('button', {hasText: 'Stiahnuť'}).click()]); await p.waitForLoadState();
 console.log('DOWNLOAD w/o MFA ->', dl ? 'DOWNLOADED ' + dl.suggestedFilename() : 'refused: ' + await L.flash(p));
 const f2 = p.locator('form[action$="action=download"]'); await f2.locator('#backup-' + (process.argv[2]||'1')).check(); await f2.locator('[name=current_password]').fill('OwnerPassw0rd!2026');
 if (process.argv[3] === '1') await f2.locator('[name=files]').check(); await f2.locator('[name=confirm_restore]').check();
 const t0 = Date.now(); await Promise.all([p.waitForLoadState(), f2.locator('button', {hasText: 'Obnoviť'}).click()]); await p.waitForLoadState('networkidle').catch(()=>{});
 console.log('AFTER RESTORE', ((Date.now()-t0)/1000).toFixed(1)+'s', p.url()); console.log((await p.innerText('body')).replace(/\s+/g,' ').slice(0, 900));
 await p.screenshot({ path: L.S + '/shots/restore-after.png', fullPage: true });
 await ctx.close(); try { L.fs.unlinkSync(L.S + '/admin-state-' + L.INST + '.json'); } catch {}
 const c2 = await L.adminContext(b); const q = await c2.newPage(); await q.goto('/admin.php?p=backups');
 console.log('AFTER RE-LOGIN', (await q.locator('main').innerText()).replace(/\s+/g,' ').slice(0, 1200)); await q.screenshot({ path: L.S + '/shots/restore-relogin.png', fullPage: true });
 await q.goto('/admin.php?p=dashboard'); console.log('DASH flash', await L.flash(q));
 console.log(log.join('\n')); await b.close(); })();

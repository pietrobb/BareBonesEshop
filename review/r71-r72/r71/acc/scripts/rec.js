const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, viewport:{width:375,height:800}, ...(process.env.STATE?{storageState:L.S+'/admin-state-sk.json'}:{})}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php'); console.log('ADMIN1:', (await p.innerText('body')).replace(/\n+/g,' | ').slice(0,900)); await p.screenshot({path:L.S+'/shots/recovery-login.png', fullPage:true});
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 if (await p.locator('input[name="admin_username"]').count()) {
  await p.fill('input[name="admin_username"]','owner'); await p.fill('input[name="admin_password"]','OwnerPassw0rd!2026');
  if (await p.locator('input[name="admin_mfa"]').count()) { const s = Math.floor(Date.now()/30000); const f = L.S+'/totp-step-sk'; const last = L.fs.existsSync(f)?Number(L.fs.readFileSync(f,'utf8')):-1; if (s<=last) await new Promise(r=>setTimeout(r,(last+1)*30000-Date.now()+300)); const st=Math.floor(Date.now()/30000); L.fs.writeFileSync(f,String(st)); await p.fill('input[name="admin_mfa"]', L.totp(L.fs.readFileSync(L.S+'/secret-sk','utf8').trim(), st)); }
  await Promise.all([p.waitForLoadState(), p.click('button[type=submit]')]);
  console.log('AFTER LOGIN', p.url(), (await p.innerText('body')).replace(/\n+/g,' | ').slice(0,2500));
  await p.screenshot({path:L.S+'/shots/recovery-backups.png', fullPage:true}); console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
  await p.goto('/admin.php?p=orders'); console.log('ORDERS:', p.url(), (await p.innerText('body')).replace(/\n+/g,' | ').slice(0,400));
  await ctx.storageState({path: L.S+'/admin-state-sk-rec.json'});
 }
 console.log(log.join('\n')); await b.close(); })();

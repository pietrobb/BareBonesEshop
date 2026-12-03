const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php'); await p.fill('input[name="admin_username"]', 'sklad'); await p.fill('input[name="admin_password"]', 'Sklad-Passw0rd-2026');
 const step = Math.floor(Date.now()/30000); await p.fill('input[name="admin_mfa"]', L.totp('Y7CEDV6OVCMLUM4XSTUYBNRGX27NYCPI', step));
 await Promise.all([p.waitForLoadState(), p.click('button[type="submit"]')]);
 console.log(p.url()); console.log((await p.innerText('body')).replace(/\s+/g,' ').slice(0,1200));
 await ctx.storageState({path:L.S+'/tmp/sklad.json'});
 for (const u of ['orders','order&id=5','products','customers','admin_users','stores','payments','reports']) { const r = await p.goto('/admin.php?p='+u); console.log(u, r.status(), (await p.locator('main').innerText().catch(()=>'')).replace(/\s+/g,' ').slice(0,140)); }
 console.log(log.join('\n')); await b.close(); })();

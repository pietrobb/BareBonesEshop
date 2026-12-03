const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto('/admin.php?p=import'); await p.setInputFiles('input[name=csv_file]', process.argv[2]);
 await Promise.all([p.waitForLoadState(), p.click('main button[type=submit]')]); await p.waitForTimeout(1500);
 console.log(p.url()); console.log((await p.innerText('main')).slice(0,3000)); await p.screenshot({path:L.S+'/shots/'+L.INST+'-import.png',fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto('/admin.php?p=import'); const f = p.locator('#form-admin-import'); await f.locator('[name=csv_file]').setInputFiles(process.argv[2]);
 await Promise.all([p.waitForLoadState(), f.locator('button').click()]); console.log('FLASH', await L.flash(p)); await b.close(); })();

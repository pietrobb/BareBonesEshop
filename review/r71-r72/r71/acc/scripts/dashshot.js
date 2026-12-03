const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, {viewport:{width:375,height:800}}); const p = await ctx.newPage();
 await p.goto('/admin.php'); const li = p.locator('#setup-checklist li[data-check="backup.set_aside"]'); await li.locator('details').evaluate(d=>d.open=true).catch(()=>{}); await li.scrollIntoViewIfNeeded();
 console.log('OVERFLOW', JSON.stringify(await L.overflow(p))); const bb = await li.boundingBox(); console.log('li width', bb && bb.width, 'scrollW', await li.evaluate(e=>e.scrollWidth));
 await li.screenshot({path:L.S+'/shots/setaside-de-375.png'}); await b.close(); })();

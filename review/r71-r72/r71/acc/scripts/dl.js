const L = require('./lib.js');
(async () => { const [url, linkText] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto(url);
 const a = p.locator('a, button').filter({hasText: new RegExp(linkText,'i')}).first(); console.log('HREF', await a.getAttribute('href'));
 const [d] = await Promise.all([p.waitForEvent('download',{timeout:8000}).catch(e=>null), a.click()]);
 if (d) { const fn = L.S+'/tmp/'+d.suggestedFilename(); await d.saveAs(fn); console.log('DOWNLOAD', fn, L.fs.statSync(fn).size, L.fs.readFileSync(fn).slice(0,8).toString()); } else { await p.waitForTimeout(1000); console.log('NO DOWNLOAD', p.url(), (await p.innerText('body')).slice(0,300)); }
 await b.close(); })();

const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); await p.goto(process.argv[2]);
 const all = await p.locator('main form').evaluateAll(fs => fs.map(f => (f.getAttribute('action')||'') + ' :: ' + [...f.elements].map(e => e.name + ':' + e.type + (e.tagName === 'BUTTON' ? '[' + e.innerText + ']' : '')).join(' ')));
 console.log(all.filter(s => !process.argv[3] || s.includes(process.argv[3])).join('\n')); await b.close(); })();

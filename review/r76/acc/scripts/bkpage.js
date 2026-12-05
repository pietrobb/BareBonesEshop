// admin backups page: forms, the MFA field and its label/hint, for WHO=admin|nomfa. node bkpage.js [lang]
const L = require('./lib.js'); const WHO = process.env.WHO || 'admin';
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b, { who: WHO }); const p = await ctx.newPage(); const log = []; L.watch(p, log);
 await p.goto('/admin.php?p=backups&lang=' + (process.argv[2] || 'sk'));
 console.log(WHO, 'FORMS\n' + (await p.locator('main form').evaluateAll(fs => fs.map(f => (f.getAttribute('action') || '') + ' :: ' + [...f.elements].filter(e => e.type !== 'hidden').map(e => e.name + ':' + e.type + (e.labels && e.labels.length ? '<' + e.labels[0].innerText.trim().slice(0, 40) + '>' : '<NO LABEL>')).join(' ')))).join('\n'));
 console.log('MFA hints', JSON.stringify([...new Set(await p.locator('main small.muted').allInnerTexts())].slice(0, 3)));
 console.log('RAW', JSON.stringify(await L.rawKeys(p)), 'OVERFLOW375?');
 await p.setViewportSize({ width: 375, height: 800 }); console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 await p.screenshot({ path: L.S + '/shots/backups-' + WHO + '.png', fullPage: true });
 if (log.length) console.log(log.join('\n')); await b.close(); })();

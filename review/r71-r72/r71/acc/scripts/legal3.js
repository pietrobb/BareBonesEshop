const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const p = await b.newPage();
 for (const pg of process.argv.slice(2)) { await p.goto(L.BASE + '/?page=' + pg); const t = await p.innerText('main'); console.log('== '+pg, JSON.stringify(t.split('\n').filter(l=>/2026|\.\./.test(l)).map(l=>l.length>200? '…'+l.slice(-160):l))); }
 await b.close(); })();

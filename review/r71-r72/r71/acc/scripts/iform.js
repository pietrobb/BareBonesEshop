const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const p = await b.newPage(); await p.goto(L.BASE + '/install.php?lang=' + process.argv[2]);
 console.log(JSON.stringify(await p.locator('input,select').evaluateAll(es=>es.map(e=>e.name+'|'+e.type+'|'+e.value+(e.tagName==='SELECT'?'|opts:'+[...e.options].map(o=>o.value).join(','):'')))));
 await b.close(); })();

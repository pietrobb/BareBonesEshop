const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const p = await b.newPage(); const log=[]; L.watch(p,log);
 await p.goto(L.BASE + '/install.php?lang=' + (process.argv[2]||'sk'));
 console.log(await p.locator('input,select,textarea').evaluateAll(es=>es.map(e=>`${e.tagName}[${e.type}] ${e.name}=${e.value} ${e.tagName==='SELECT'?'{'+[...e.options].map(o=>o.value).join(',')+'}':''} label=${(e.labels&&e.labels[0]?e.labels[0].innerText:'').replace(/\s+/g,' ').slice(0,60)}`).join('\n')));
 await p.screenshot({path: L.S+'/shots/install-'+L.INST+'.png', fullPage:true});
 console.log((await p.innerText('body')).slice(0,3000)); console.log(log.join('\n')); await b.close(); })();

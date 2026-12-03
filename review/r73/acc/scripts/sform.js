// INST=xx node sform.js url [state]  -> storefront form dump
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await b.newContext({baseURL:L.BASE, ...(process.argv[3]?{storageState:process.argv[3]}:{})}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(process.argv[2]); if (process.env.TXT) console.log((await p.innerText('main')).slice(0,+process.env.TXT));
 console.log(await p.locator('main form').evaluateAll(fs=>fs.map(f=>'FORM '+f.getAttribute('action')+' '+f.method+'\n  '+[...f.elements].filter(e=>e.name).map(e=>`${e.name}:${e.type}=${(e.type==='checkbox'||e.type==='radio')?(e.checked?'[x]':'[ ]')+e.value:e.value.slice(0,40)}${e.tagName==='SELECT'?'{'+[...e.options].map(o=>o.value).slice(0,12).join('|')+'}':''}${e.required?'*':''} «${(e.labels&&e.labels[0]?e.labels[0].innerText:'').replace(/\s+/g,' ').slice(0,50)}»`).join('\n  ')).join('\n')));
 console.log(log.join('\n')); await b.close(); })();

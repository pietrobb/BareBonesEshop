// INST=sk node forms2.js url : list forms with action + fields
const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage();
 await p.goto(process.argv[2]);
 const fs_ = await p.locator('form').evaluateAll(fs=>fs.map(f=>({a:f.getAttribute('action'),m:f.method,id:f.id,f:[...f.elements].filter(e=>e.name&&e.type!=='hidden'||e.name==='action').map(e=>e.name+(e.type==='hidden'?'(h)='+e.value:'')+(e.tagName==='SELECT'?'['+[...e.options].slice(0,6).map(o=>o.value).join(',')+']':'')).join(' '), btn:[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('|')})));
 for (const f of fs_) console.log(JSON.stringify(f)); await b.close(); })();

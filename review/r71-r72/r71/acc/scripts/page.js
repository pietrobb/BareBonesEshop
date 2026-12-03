// INST=xx node page.js url [shot] [w]  -> admin page text + forms
const L = require('./lib.js');
(async () => { const [url, shot, w] = process.argv.slice(2); const b = await L.chromium.launch(); const ctx = await L.adminContext(b, w ? {viewport:{width:+w,height:800}} : {}); const p = await ctx.newPage(); const log=[]; L.watch(p,log);
 await p.goto(url); console.log('URL', p.url(), 'TITLE', await p.title());
 console.log((await p.innerText('main').catch(()=>p.innerText('body'))).slice(0, Number(process.env.LEN||3000)));
 if (process.env.FORMS) console.log(JSON.stringify(await p.locator('main form').evaluateAll(fs=>fs.map(f=>(f.getAttribute('action')||'')+' :: '+[...f.elements].filter(e=>e.name).map(e=>e.name+'='+(e.type==='hidden'?e.value.slice(0,30):'['+e.type+(e.tagName==='SELECT'?':'+[...e.options].map(o=>o.value).join(','):'')+']')).join('&')+' :: '+[...f.querySelectorAll('button')].map(x=>x.innerText.trim()).join('/'))),null,0));
 if (w) console.log('OVERFLOW', JSON.stringify(await L.overflow(p)));
 console.log('RAWKEYS', JSON.stringify(await L.rawKeys(p)));
 if (shot) await p.screenshot({path:L.S+'/shots/'+shot+'.png', fullPage:true});
 console.log(log.join('\n')); await b.close(); })();

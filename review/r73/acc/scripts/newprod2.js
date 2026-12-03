const L = require('./lib.js');
(async () => { const b = await L.chromium.launch(); const ctx = await L.adminContext(b); const p = await ctx.newPage(); p.on('dialog', d => d.accept());
 await p.goto('/admin.php?p=product'); await p.fill('[name=sku]', 'MIK-ZEL'); await p.fill('[name=name]', 'Zelená mikina Ľahká'); await p.selectOption('[name=category_id]', {label:'oblecenie/mikiny'});
 await p.selectOption('[name=product_type]', 'clothing'); await p.fill('[name=price]', '29.90'); await p.fill('[name=compare_price]', '39.90'); await p.fill('[name=stock]', '10'); await p.selectOption('[name=status]', 'active');
 await Promise.all([p.waitForLoadState(), p.click('main form button[type=submit]:has-text("Uložiť")')]); await p.waitForTimeout(500);
 console.log('URL', p.url()); console.log('FLASH', JSON.stringify(await p.locator('.flash').evaluateAll(es=>es.map(e=>e.className+': '+e.innerText.replace(/\s+/g,' ')))));
 const pr = await b.newPage(); await pr.goto(L.BASE + '/product/zelena-mikina-lahka'); console.log('PDP', (await pr.locator('[data-product-price], .product-price, .price').first().innerText().catch(()=>'?')).replace(/\s+/g,' '), '| del/s:', await pr.locator('main del, main s, .compare-price').count());
 await b.close(); })();

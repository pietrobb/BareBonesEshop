// node smoke.js <base> <statefile> <country,...> [admin]: storefront + checkout per country (+ admin pages)
const { chromium } = require('playwright'); const crypto = require('node:crypto'); const fs = require('node:fs');
const [base, statePath, countries, doAdmin] = process.argv.slice(2);
const state = JSON.parse(fs.readFileSync(statePath, 'utf8'));
function totp(secret, step) { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = '';
  for (const c of secret.replace(/[=\s-]/g, '').toUpperCase()) bits += a.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.alloc(Math.floor(bits.length / 8)); for (let i = 0; i < key.length; i++) key[i] = parseInt(bits.slice(i * 8, i * 8 + 8), 2);
  const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(step)); const d = crypto.createHmac('sha1', key).update(m).digest(); const o = d[19] & 15;
  return String((d.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); }
const zips = { SK: '81101', CZ: '11000', DE: '10115', AT: '1010', HU: '1011', PL: '30-001' };
let bad = 0; const log = (...a) => console.log(...a);
function check(resp, body, what) { const s = resp ? resp.status() : 0;
  const err = /Fatal error|Uncaught|Warning: |Notice: |Deprecated: |Call to undefined/.exec(body || '');
  if (s >= 500 || s === 0 || err) { bad++; log('BAD', what, s, err ? body.slice(Math.max(0, err.index - 200), err.index + 300) : ''); } else log('ok', what, s); }
(async () => {
  const b = await chromium.launch(); const ctx = await b.newContext({ baseURL: base }); const p = await ctx.newPage();
  p.on('pageerror', e => { bad++; log('PAGEERROR', e.message); });
  let r = await p.goto('/'); check(r, await p.content(), 'home');
  const rej = p.locator('#cc-reject'); if (await rej.isVisible().catch(() => false)) await rej.click();
  for (const cc of countries.split(',')) {
    await p.goto('/'); await p.locator('[data-storefront-action="cart-add"]').first().click();
    await p.waitForTimeout(800);
    r = await p.goto('/?page=checkout'); check(r, await p.content(), 'checkout ' + cc);
    await p.locator('input[name="name"]').fill('R62 Ops ' + cc); await p.locator('input[name="email"]').fill('r62-' + cc.toLowerCase() + '@example.test');
    await p.locator('input[name="phone"]').fill('+421900000062'); await p.locator('input[name="street"]').fill('Ops 62');
    await p.locator('input[name="city"]').fill('Mesto'); await p.locator('input[name="zip"]').fill(zips[cc] || '12345');
    const sel = p.locator('select[name="country"]'); if (await sel.count()) { await sel.selectOption(cc); await p.waitForTimeout(1500); }
    await p.locator('input[name="shipping_method"]').first().waitFor({ timeout: 10000 });
    const ships = await p.locator('input[name="shipping_method"]').evaluateAll(n => n.map(x => x.value));
    const pickShip = ships.find(v => /standard|express/.test(v)) || ships[0];
    await p.locator(`input[name="shipping_method"][value="${pickShip}"]`).check(); await p.waitForTimeout(1000);
    const pays = await p.locator('input[name="payment"]').evaluateAll(n => n.map(x => x.value));
    const pay = pays.find(v => v === 'bank_transfer') || pays.find(v => v !== 'card') || pays[0];
    await p.locator(`input[name="payment"][value="${pay}"]`).check();
    for (const t of ['terms', 'gdpr', 'accept_terms']) { const c = p.locator(`input[type=checkbox][name="${t}"]`); if (await c.count()) await c.check(); }
    await p.locator('form.checkout-form button.btn-checkout').click();
    await p.waitForURL(u => u.searchParams.get('page') === 'order-done' || u.origin !== new URL(base).origin, { timeout: 15000 }).catch(() => {});
    const body = await p.content(); const num = await p.locator('.order-done > p strong').textContent().catch(() => null);
    log(num ? 'ok' : 'BAD', 'order', cc, 'ships', ships.join('/'), 'picked', pickShip, 'pays', pays.join('/'), '->', num || p.url()); if (!num) { bad++; log((await p.innerText('body')).slice(0, 800)); }
    check(null === null ? { status: () => 200 } : null, body, 'order-done ' + cc);
  }
  if (doAdmin) {
    const a = await b.newContext({ baseURL: base }); const q = await a.newPage();
    await q.goto('/admin.php'); await q.locator('input[name="admin_username"]').fill(state.admin.username);
    await q.locator('input[name="admin_password"]').fill(state.admin.password);
    const stepFile = statePath + '.totp'; const last = fs.existsSync(stepFile) ? Number(fs.readFileSync(stepFile, 'utf8')) : -1;
    const wait = (last + 1) * 30000 - Date.now(); if (wait > 0) await new Promise(r => setTimeout(r, wait + 300));
    const step = Math.floor(Date.now() / 30000); fs.writeFileSync(stepFile, String(step));
    await q.locator('input[name="admin_mfa"]').fill(totp(state.admin.secret, step)); await q.locator('button[type="submit"]').click(); await q.waitForLoadState();
    if (await q.locator('input[name="admin_username"]').count()) { bad++; log('BAD admin login', (await q.innerText('body')).slice(0, 400)); }
    for (const pg of ['dashboard', 'orders', 'products', 'reports', 'rma', 'stores', 'shipping', 'payments', 'import']) {
      r = await q.goto('/admin.php?p=' + pg); check(r, await q.content(), 'admin ' + pg);
    }
    const link = await q.goto('/admin.php?p=orders').then(() => q.locator('a[href*="p=order&id="], a[href*="p=order_detail"], a[href*="order&id"]').first().getAttribute('href')).catch(() => null);
    if (link) { r = await q.goto(link.startsWith('/') || link.startsWith('http') ? link : '/' + link); check(r, await q.content(), 'admin order ' + link); } else log('no order link found');
  }
  await b.close(); log(bad ? `SMOKE FAIL (${bad})` : 'SMOKE OK'); process.exit(bad ? 1 : 0);
})().catch(e => { console.log('SMOKE EXC', e.message); process.exit(2); });

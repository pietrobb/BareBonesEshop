# R74 acceptance (acc) — Playwright/PHP repro scripts (main @ dbf58e8)

Installs (all built with tests/e2e/prepare.php + cli/migrate.php + cli/seed.php --count=30 + tests/e2e/seed.php, vat_validator=MockVatIdValidator):
- `app-sq` SQLite :18901, `app-my` MySQL 8.4 (db bbe_r74_acc_my_e2e_test) :18902, `app-ma` MariaDB 11.4 (bbe_r74_acc_ma_e2e_test) :18903
- `app-up` :18904 — ffbe94e install with a customized child theme `acme` (old copies of cart/checkout/withdrawal.html) and a
  `blocks/stores/cz/storefront/cart.html` override, upgraded to dbf58e8 with a signed package (cli/build-update.php + cli/update.php apply)
- `app-in` :18905 — web installer (install.js) for R72 #16
`../start.sh sq my ma up in` starts the php -S servers. Select an install with `INST=sq|my|ma|up`. lib.js = R73 lib adapted
(admin = e2e g12-operator with TOTP from state-<inst>.json; `who: 'nomfa'` = an owner without TOTP made by mkadmin.php).

Fixtures: mkcust.php (verified customer, any store), mkorder.php (order through apiCheckout, then paid/shipped/delivered), mkadmin.php, q.php (SQL on any install).
Product 7 has no CZK price (not sold in /cs); `e2e-oss-mug` is not sold in /hu, /pl, /en.

| script | checks |
|---|---|
| mixco.js [js] [pfx] [slugs] | R73 #8: cart names the line, no checkout link, checkout page / no-JS POST / API refuse by name |
| mix375.js, soldout.js, onlyns.js | #8 at 375 px (reason under name), saved-for-later afterwards, summary lists only ordered lines; #18 cart with nothing to order |
| noship2.js, heavy.js | #18 free shipping vs no delivery method, JS and no-JS, all stores |
| b2b.js, b2bnojs.js, b2border.js | #21 invoice credit-limit notice (JSON + storefront.js + no-JS), B2B invoice order with JS |
| erase.js | #22 erase word per language (VYMAZAT, smazat, torles, USUN, Loschen OK; LOESCHEN refused) |
| wdiban.js | #23 withdrawal IBAN error: aria-invalid, aria-describedby, focus, Tab order (W=375, LANGQ=&lang=en) |
| r71-18.sh, wdpanel.js | R71 #18 UI: panel states, settled panel, reversal labels |
| acctret.js, cust.js | account returns + "credited"/"partly credited" labels in the account |
| wdcancel.sh | NEW: withdrawal before shipping + merchant cancels -> IBAN link dead, panel "settled" while money held |
| acctiban.js | NEW (sibling #23): account returns form loses everything after a refused IBAN, no aria-invalid/focus |
| catsel.js | R72 #15: main category picker still slug paths (extra categories fixed) |
| bkpage.js, upl.js, rst.js, aucreate.js | backups page MFA field (TOTP / non-TOTP), reason_detail in 6 languages, restore refused without code, admin creation |
| admlang.js | R63 g GDPR title in sk/cs/hu/en/de/pl |
| maint.php | #20 hold maintenance (curl with Accept-Language) |
| install.js | R72 #16 installer health table |

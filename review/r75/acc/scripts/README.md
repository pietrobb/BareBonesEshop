# R75 acceptance (acc) — main @ 17a8ce6
Installs (tests/e2e/prepare.php + cli/migrate.php + cli/seed.php --count=30 + tests/e2e/seed.php, vat_validator=MockVatIdValidator):
`app-sq` SQLite :18901, `app-my` MySQL 8.4 (bbe_r75_acc_my_e2e_test) :18902, `app-ma` MariaDB 11.4 (bbe_r75_acc_ma_e2e_test) :18903.
`../start.sh sq my ma` starts them; `INST=sq|my|ma`. Helpers copied from R74 (lib.js, mkorder.php, mkcust.php, mkadmin.php, q.php, fsub2.js ...).
Product 7 has no CZK price (deleted from both CZK price lists) -> not sold in /cs.
NOTE: all three installs share ../bareboneseshop-private/restore-recovery (default RestoreRecovery dir = dirname(app)/bareboneseshop-private).

| script | checks |
|---|---|
| wdcancel.sh | R74 #5: withdrawal + cancel of a paid order: link alive, panel not settled (then ibanlink.js + manual refund -> settled, link dead) |
| r71-18.sh | R74 #15: panel through approved/received/refunded/payout/storno |
| catsel.js, catsel2.js | R74 #14: main category picker by names; selected = DB; save keeps the choice |
| erase.js | R74 #16: LOESCHEN etc. |
| mix375.js, sfl.js | R74 #17: saved line not sold here: label, no price, "move" disabled; hu/pl/cs |
| acctiban.js, acctiban2.js | R74 #18: account return form keeps data, aria-invalid, focus, describedby, reload clears, 375 px |
| mkmoney.php | fixtures: cod-cancel, cod-open, inv-return, inv-open |
| forms.js, page.js | admin order payment/refund forms; any admin page text (+ W=375 overflow) |
| invall.sh | NEW: fully credited unpaid invoice order listed at 0,00 € in Awaiting payments; "Mark as paid" books Paid 0 €; "awaits its payout" flash |
| overpay.sh | NEW: "more/less than the order total {debt}" wording; manual refund pre-filled with the whole balance; door cash not shown |
| myacct.js, enroll.js, login.js | My account TOTP change needs the current code; new secret works, old refused |
| bkact.js | backups create/download/restore as WHO with a code from any state secret (pre-restore snapshot rules) |
| arm.php, recov.js | simulated failed admin restore window: record sign-in, backups page without MFA field, restore with the password |
| complaint.js | complaint receipt (storefront form) |
